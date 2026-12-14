<?php

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Configuration\Models\Policy;
use App\Domain\Configuration\Models\PolicyAssignmentRule;
use App\Domain\Configuration\Services\Policies;
use App\Domain\Exit\Models\ExitCase;
use App\Domain\Exit\Models\ExitNoticeDecision;
use App\Domain\Exit\Services\Exits;
use App\Domain\Exit\Services\FinalSettlements;
use App\Domain\Exit\Services\NoticeDecisions;
use App\Domain\Exit\Services\RelievingReview;
use App\Domain\Exit\Services\SeparationDesk;
use App\Domain\Experience\Services\ApprovalCenter;
use App\Domain\Experience\Services\ApprovalDecisions;
use App\Domain\Experience\Sources\ExitApprovalSource;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Organisation\Models\Company;
use App\Domain\Payroll\Support\WholeRupees;
use App\Domain\Platform\Services\SettingsRepository;
use App\Filament\Resources\ExitCases\Pages\ViewExitCase;
use App\Filament\Resources\ExitCases\RelationManagers\NoticeDecisionsRelationManager;
use Filament\Facades\Filament;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';

/*
| Audit finding C7: the exit policy's `notice_buyout_allowed` is read. HR records a notice buy-out (the employee pays the
| shortfall: NOTICE_BUYOUT on the policy's recovery rule, else gross ÷ 30) or a waiver (no recovery line), with a reason,
| in force at once or — with exit.notice_decision.requires_approval — through the Approval Center. The settlement is never
| approved on an outdated or waiting decision.
*/

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    Filament::getPanel('admin')->boot();
    payrollCompany();
    $this->leaver = salariedEmployee(600000, ['exit.resign'], '2025-01-01', ['CONV' => 1600]);
    $this->exits = app(Exits::class);
    $this->decisions = app(NoticeDecisions::class);
    $this->settlements = app(FinalSettlements::class);
    // Resigned on 21 September with 30 days' notice, leaving on 1 October: 10 days served, 20 short.
    $this->case = $this->exits->initiate($this->leaver, 'resignation', 'Short notice', '2026-09-21', '2026-10-01', 30, $this->hr);
});

function nbExitPolicy(array $settings, string $from = '2020-01-01'): Policy
{
    $policy = Policy::query()->where('code', 'EXIT_NB')->first() ?? Policy::create(['type' => 'exit', 'name' => 'Separation', 'code' => 'EXIT_NB']);
    app(Policies::class)->draft($policy, $settings);
    app(Policies::class)->publish($policy, $from);
    PolicyAssignmentRule::query()->firstOrCreate(['policy_type' => 'exit', 'policy_id' => $policy->id], ['name' => 'All', 'conditions' => []]);

    return $policy;
}

/** @return array<string, float> the settlement's notice lines by code */
function nbNoticeLines(ExitCase $case): array
{
    return app(FinalSettlements::class)->calculate($case->refresh(), test()->hr)->lines
        ->whereIn('code', ['NOTICE_RECOVERY', 'NOTICE_BUYOUT'])->mapWithKeys(fn ($l) => [$l->code => (float) $l->amount])->all();
}

it('reads notice_buyout_allowed: no buy-out without the exit policy allowing it, a waiver always', function () {
    expect(config('humiq.settings')['exit.notice_decision.requires_approval'])->toBeFalse()
        ->and($this->decisions->buyoutAllowed($this->case))->toBeFalse()
        ->and(array_keys($this->decisions->options($this->case)))->toBe(['waiver'])
        ->and(fn () => $this->decisions->record($this->case, $this->hr, 'buyout', 'Agreed'))->toThrow(RuntimeException::class, 'does not allow a notice buy-out');

    nbExitPolicy(['notice_buyout_allowed' => true]);
    expect($this->decisions->buyoutAllowed($this->case))->toBeTrue()
        ->and(array_keys($this->decisions->options($this->case)))->toBe(['buyout', 'waiver']);

    nbExitPolicy(['notice_buyout_allowed' => false], '2026-09-01');
    expect($this->decisions->buyoutAllowed($this->case))->toBeFalse();

    // Without a decision the settlement is exactly as before: the built-in recovery on gross ÷ 30.
    expect(array_keys(nbNoticeLines($this->case)))->toBe(['NOTICE_RECOVERY']);
});

it('deducts a buy-out on the built-in rate (a whole rupee), even where the shortfall is otherwise not recovered', function () {
    nbExitPolicy(['notice_buyout_allowed' => true]);
    $recovery = nbNoticeLines($this->case)['NOTICE_RECOVERY'];

    $decision = $this->decisions->record($this->case, $this->hr, 'buyout', 'Employee asked to leave early and pays the notice');
    expect($decision->status)->toBe('in_force')->and($decision->shortfall_days)->toBe(20)->and($decision->open_key)->toBe('case:'.$this->case->id)
        ->and(nbNoticeLines($this->case))->toBe(['NOTICE_BUYOUT' => WholeRupees::line($recovery)]);
    $line = $this->settlements->calculate($this->case->refresh(), $this->hr)->lines->firstWhere('code', 'NOTICE_BUYOUT');
    expect($line->name)->toBe('Notice buy-out (20 days)')->and($line->basis['decision'])->toBe($decision->reference())
        ->and($this->case->settlement->refresh()->inputs['notice_decision'])->toBe(['id' => $decision->id, 'kind' => 'buyout', 'reference' => $decision->reference()]);

    // The organisation does not recover notice: the buy-out is still deducted (the employee agreed to pay it).
    app(SettingsRepository::class)->set('exit.notice_recovery', false, 'test');
    expect(nbNoticeLines($this->case))->toBe(['NOTICE_BUYOUT' => WholeRupees::line($recovery)]);

    // Audited with its reason, on the timeline, the employee told.
    expect(AuditEvent::query()->withoutGlobalScopes()->where('entity_type', $decision->getMorphClass())->where('entity_id', (string) $decision->id)->where('action', AuditAction::Create->value)->exists())->toBeTrue()
        ->and($this->leaver->timelineEntries()->where('title', 'Notice buy-out recorded')->exists())->toBeTrue()
        ->and(app(RelievingReview::class)->for($this->case->refresh(), $this->hr)['recovery_rule'])->toContain('Bought out');
});

it('deducts a buy-out on the exit policy\'s own rule, and recovers nothing on a waiver', function () {
    nbExitPolicy(['notice_buyout_allowed' => true, 'notice_recovery_rule' => 'policy', 'notice_recovery_basis' => 'basic', 'notice_recovery_divisor' => 'fixed', 'notice_recovery_days' => 30]);
    $policyLine = nbNoticeLines($this->case);
    expect(array_keys($policyLine))->toBe(['NOTICE_RECOVERY'])->and($policyLine['NOTICE_RECOVERY'])->toBe(round(20 * round(20000 / 30, 2), 2));

    $this->decisions->record($this->case, $this->hr, 'buyout', 'Pays the notice');
    expect(nbNoticeLines($this->case))->toBe(['NOTICE_BUYOUT' => WholeRupees::line(round(20 * round(20000 / 30, 2), 2))]);

    // A later waiver replaces the buy-out (kept as cancelled) and no shortfall is recovered at all.
    $waiver = $this->decisions->record($this->case, $this->hr, 'waiver', 'Project closed early at our request');
    expect(nbNoticeLines($this->case))->toBe([])
        ->and(ExitNoticeDecision::query()->where('exit_case_id', $this->case->id)->pluck('status', 'kind')->all())->toBe(['buyout' => 'cancelled', 'waiver' => 'in_force']);

    // The same waiver under the built-in rule.
    nbExitPolicy(['notice_buyout_allowed' => true], '2026-09-10');
    expect(nbNoticeLines($this->case))->toBe([]);

    // Cancelling the waiver brings the policy's rule back.
    $this->decisions->cancel($waiver, $this->hr, 'Entered by mistake');
    expect(array_keys(nbNoticeLines($this->case)))->toBe(['NOTICE_RECOVERY'])
        ->and($waiver->refresh()->status)->toBe('cancelled')->and($waiver->cancel_reason)->toBe('Entered by mistake');
});

it('refuses without exit.manage, out of scope, on one\'s own exit, without a shortfall and once the settlement is approved', function () {
    $clerk = tenantUser($this->tenant, ['exit.view', 'exit.settle']);
    $other = Company::factory()->create();
    $scoped = tenantUser($this->tenant, ['exit.manage', 'exit.view']);
    app(AccessScopes::class)->assign($scoped, ['company' => [$other->id]], 'Other company');

    expect(fn () => $this->decisions->record($this->case, $clerk, 'waiver', 'x'))->toThrow(RuntimeException::class, 'cannot decide')
        ->and(fn () => $this->decisions->record($this->case, $scoped, 'waiver', 'x'))->toThrow(RuntimeException::class, 'cannot decide')
        ->and(fn () => $this->decisions->record($this->case, $this->leaver->user, 'waiver', 'x'))->toThrow(RuntimeException::class, 'cannot decide')
        ->and(fn () => $this->decisions->record($this->case, $this->hr, 'waiver', ' '))->toThrow(RuntimeException::class, 'Give the reason')
        ->and(fn () => $this->decisions->record($this->case, $this->hr, 'forgive', 'x'))->toThrow(RuntimeException::class, 'buy-out or a waiver');

    // Relaxation that covers the whole shortfall leaves nothing to decide.
    app(SeparationDesk::class)->setNoticeRelaxation($this->case, 20, 'All relaxed', $this->hr);
    expect($this->decisions->options($this->case->refresh()))->toBe([])
        ->and(fn () => $this->decisions->record($this->case, $this->hr, 'waiver', 'x'))->toThrow(RuntimeException::class, 'no notice shortfall');
    app(SeparationDesk::class)->setNoticeRelaxation($this->case, 0, 'Back', $this->hr);

    // A termination has no shortfall to decide.
    $dismissed = employeeWithUser(null, ['exit.resign']);
    forceLifecycle($dismissed, LifecycleState::Active, ['joining_date' => '2025-01-01']);
    $termination = $this->exits->initiate($dismissed, 'termination', 'Breach', null, null, null, $this->hr);
    expect(fn () => $this->decisions->record($termination, $this->hr, 'waiver', 'x'))->toThrow(RuntimeException::class, 'resignations only');

    // Once the settlement is approved the decision is frozen with it.
    $waiver = $this->decisions->record($this->case->refresh(), $this->hr, 'waiver', 'Agreed');
    $this->settlements->approve($this->settlements->calculate($this->case->refresh(), $this->hr), $this->hr);
    expect(fn () => $this->decisions->record($this->case->refresh(), $this->hr, 'waiver', 'Again'))->toThrow(RuntimeException::class, 'already approved')
        ->and(fn () => $this->decisions->cancel($waiver, $this->hr, 'Undo'))->toThrow(RuntimeException::class, 'already approved');
});

it('sends buy-outs and waivers for approval when the organisation asks, through the Approval Center', function () {
    app(SettingsRepository::class)->set('exit.notice_decision.requires_approval', true, 'test');
    nbExitPolicy(['notice_buyout_allowed' => true]);
    $approver = tenantUser($this->tenant, ['exit.manage', 'exit.view', 'exit.settle']);
    $recovery = nbNoticeLines($this->case)['NOTICE_RECOVERY'];

    $pending = $this->decisions->record($this->case, $this->hr, 'buyout', 'Pays the notice');
    expect($pending->status)->toBe('pending')->and($pending->open_key)->toBe('case:'.$this->case->id.':pending')
        ->and(fn () => $this->decisions->record($this->case, $this->hr, 'waiver', 'Second'))->toThrow(RuntimeException::class, 'already waiting')
        // Not in force yet: the policy's recovery still applies.
        ->and(nbNoticeLines($this->case))->toBe(['NOTICE_RECOVERY' => $recovery]);

    // Listed for another HR, never for the person who recorded it nor the leaver; the recorder cannot approve it.
    expect(collect(app(ExitApprovalSource::class)->pending($approver))->pluck('id')->all())->toBe(['notice_decision:'.$pending->id])
        ->and(app(ExitApprovalSource::class)->pending($this->hr))->toBe([])
        ->and(app(ExitApprovalSource::class)->pending($this->leaver->user))->toBe([])
        ->and(fn () => $this->decisions->approve($pending, $this->hr))->toThrow(RuntimeException::class, 'cannot decide');

    // The settlement waits for the decision.
    $settlement = $this->case->settlement()->first();
    expect(fn () => $this->settlements->approve($settlement, $this->hr))->toThrow(RuntimeException::class, 'waiting for approval');

    app(ApprovalCenter::class)->forget($approver);
    app(ApprovalDecisions::class)->decide($approver, 'notice_decision:'.$pending->id, 'approve', 'Fine');
    expect($pending->refresh()->status)->toBe('in_force')->and($pending->decided_by)->toBe($approver->id)->and($pending->open_key)->toBe('case:'.$this->case->id)
        ->and(AuditEvent::query()->withoutGlobalScopes()->where('entity_id', (string) $pending->id)->where('entity_type', $pending->getMorphClass())->where('action', AuditAction::Approved->value)->exists())->toBeTrue();

    // Calculated before the approval: refused until recalculated, then approved with the buy-out.
    expect(fn () => $this->settlements->approve($settlement->refresh(), $this->hr))->toThrow(RuntimeException::class, 'recalculate');
    $settlement = $this->settlements->calculate($this->case->refresh(), $this->hr);
    expect($settlement->lines->firstWhere('code', 'NOTICE_BUYOUT'))->not->toBeNull();
    $this->settlements->approve($settlement, $this->hr);
    expect($settlement->refresh()->status)->toBe('approved');

    // A rejection needs a reason and leaves the earlier decision in force.
    $second = employeeWithUser(null, ['exit.resign']);
    forceLifecycle($second, LifecycleState::Active, ['joining_date' => '2025-01-01']);
    $case = $this->exits->initiate($second, 'resignation', 'Short', '2026-09-21', '2026-10-01', 30, $this->hr);
    $request = $this->decisions->record($case, $this->hr, 'waiver', 'Ask');
    expect(fn () => $this->decisions->reject($request, $approver, ''))->toThrow(RuntimeException::class, 'reason for rejecting');
    $this->decisions->reject($request, $approver, 'Not justified');
    expect($request->refresh()->status)->toBe('rejected')->and($request->open_key)->toBeNull()->and($this->decisions->inForce($case))->toBeNull();

    // A waiting decision closes when the resignation is withdrawn.
    $again = $this->decisions->record($case->refresh(), $this->hr, 'waiver', 'Ask again');
    $this->exits->withdraw($case->refresh(), 'Staying', $this->hr);
    expect($again->refresh()->status)->toBe('cancelled')->and(app(ExitApprovalSource::class)->pending($approver))->toBe([]);
});

it('records and decides notice decisions on the exit case page', function () {
    nbExitPolicy(['notice_buyout_allowed' => true]);
    Livewire::test(ViewExitCase::class, ['record' => $this->case->id])
        ->assertActionVisible('noticeDecision')
        ->callAction('noticeDecision', ['kind' => 'buyout', 'reason' => 'Pays the notice'])
        ->assertHasNoActionErrors();
    $decision = $this->decisions->inForce($this->case);
    expect($decision?->kind)->toBe('buyout');

    Livewire::test(NoticeDecisionsRelationManager::class, ['ownerRecord' => $this->case->refresh(), 'pageClass' => ViewExitCase::class])
        ->assertCanSeeTableRecords([$decision])
        ->assertTableActionVisible('cancelNoticeDecision', $decision)
        ->assertTableActionHidden('approveNoticeDecision', $decision);

    // The leaver sees their exit but cannot record a decision.
    $this->actingAs($this->leaver->user);
    Livewire::test(ViewExitCase::class, ['record' => $this->case->id])->assertActionHidden('noticeDecision');
});
