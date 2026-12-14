<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Employment\Events\EmploymentEvent;
use App\Domain\Employment\Models\ContractExtension;
use App\Domain\Employment\Models\EmployeeContract;
use App\Domain\Employment\Services\ContractExtensions;
use App\Domain\Employment\Services\EmployeeContracts;
use App\Domain\Experience\Services\ApprovalCenter;
use App\Domain\Experience\Sources\ContractExtensionApprovalSource;
use App\Domain\Identity\Models\UserAccessScope;
use App\Domain\Letters\Models\Letter;
use App\Domain\Letters\Models\LetterTemplate;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Models\EmployeeTimelineEntry;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Organisation\Models\Company;
use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Workflow\Enums\TaskStatus;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Domain\Workflow\Services\WorkflowEngine;
use App\Filament\Resources\EmployeeContracts\EmployeeContractResource;
use App\Filament\Resources\EmployeeContracts\Pages\EditEmployeeContract;
use App\Filament\Resources\EmployeeContracts\Pages\ListEmployeeContracts;
use App\Filament\Resources\EmployeeContracts\RelationManagers\ExtensionsRelationManager;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';

/* Fixed-term contracts: extending a contract (at once or with approval, by the Approval Center or a workflow), the history
   and letter it leaves, and the daily expiry alerts to HR and the line manager. */

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*'], ['name' => 'HR One']);
    $this->otherHr = tenantUser($this->tenant, ['employee.view', 'employee.update', 'employee.contract_extend', 'task.view', 'task.act'], ['name' => 'HR Two']);
    $this->actingAs($this->hr);
    $this->manager = employeeWithUser();
    forceLifecycle($this->manager, LifecycleState::Active, ['joining_date' => '2024-01-01']);
    $this->employee = employeeWithUser($this->manager);
    forceLifecycle($this->employee, LifecycleState::Active, ['joining_date' => '2026-01-01']);
    $this->contract = app(EmployeeContracts::class)->save($this->employee, ['contract_number' => 'FT-001', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31'], $this->hr);
    $this->extensions = app(ContractExtensions::class);
});

function cexSet(string $key, mixed $value): void
{
    app(SettingsRepository::class)->set($key, $value, 'contract test');
}

it('extends a contract at once by default, keeps the extended period as history, audits it and drafts the chosen letter', function () {
    $template = LetterTemplate::create(['name' => 'Contract extension', 'code' => 'CONTRACT_EXT', 'type' => 'contract', 'format' => LetterTemplate::HTML,
        'subject' => 'Extension for {{ employee.name }}', 'body' => '<p>Your contract {{ contract.number }} now ends on {{ contract.end_date }}.</p>', 'requires_approval' => false]);
    Event::fake([EmploymentEvent::class]);

    $extension = $this->extensions->extend($this->contract, '2027-06-30', 'Project extended', $this->hr, $template->id);

    expect($extension->status)->toBe('approved')
        ->and($extension->previous_end_date->toDateString())->toBe('2026-12-31')
        ->and($extension->effective_from->toDateString())->toBe('2027-01-01')
        ->and($extension->effective_to->toDateString())->toBe('2027-06-30')
        ->and($extension->decided_by)->toBe($this->hr->id)
        ->and($this->contract->refresh()->end_date->toDateString())->toBe('2027-06-30')
        ->and(ContractExtension::query()->effectiveOn('2027-03-01')->pluck('id')->all())->toBe([$extension->id])
        ->and(EmployeeTimelineEntry::query()->where('employee_id', $this->employee->id)->where('title', 'Contract extended')->value('description'))->toContain('31 Dec 2026 → 30 Jun 2027');

    $letter = Letter::query()->findOrFail($extension->letter_id);
    expect($letter->employee_id)->toBe($this->employee->id)->and($letter->body)->toContain('30 Jun 2027');

    $change = AuditEvent::query()->where('entity_type', EmployeeContract::class)->where('entity_id', $this->contract->id)->where('reason', 'like', '%'.$extension->reference().'%')->sole();
    expect($change->fieldChanges()->where('field', 'end_date')->first())->before->toContain('2026-12-31')->after->toContain('2027-06-30');
    Event::assertDispatched(EmploymentEvent::class, fn (EmploymentEvent $e) => $e->name === 'employee.contract_extended' && $e->subject->is($extension));

    // A second extension moves it again, from where the first left it.
    $second = $this->extensions->extend($this->contract->refresh(), '2027-12-31', 'Second phase', $this->hr);
    expect($second->previous_end_date->toDateString())->toBe('2027-06-30')->and($this->contract->refresh()->end_date->toDateString())->toBe('2027-12-31')
        ->and($this->contract->extensions()->count())->toBe(2);
});

it('refuses an extension without a reason, to an earlier date, of an open-ended contract, into a later contract or of a leaver', function () {
    $open = app(EmployeeContracts::class)->save($this->manager, ['contract_number' => 'OPEN-1', 'start_date' => '2025-01-01'], $this->hr);
    app(EmployeeContracts::class)->save($this->employee, ['contract_number' => 'FT-002', 'start_date' => '2027-03-01', 'end_date' => '2027-12-31'], $this->hr);
    $nobody = tenantUser($this->tenant, ['employee.view', 'employee.update']);

    expect(fn () => $this->extensions->extend($this->contract, '2027-01-31', '  ', $this->hr))->toThrow(RuntimeException::class, 'reason for the extension')
        ->and(fn () => $this->extensions->extend($this->contract, '2026-11-30', 'Shorter', $this->hr))->toThrow(RuntimeException::class, 'after the current one')
        ->and(fn () => $this->extensions->extend($open, '2027-01-31', 'Why', $this->hr))->toThrow(RuntimeException::class, 'open-ended')
        ->and(fn () => $this->extensions->extend($this->contract, '2027-06-30', 'Overlap', $this->hr))->toThrow(RuntimeException::class, 'FT-002 starts on 01 Mar 2027')
        ->and(fn () => $this->extensions->extend($this->contract, '2027-01-31', 'No right', $nobody))->toThrow(RuntimeException::class)
        ->and($this->extensions->mayExtend($nobody, $this->contract))->toBeFalse();

    forceLifecycle($this->employee, LifecycleState::Exited);
    expect(fn () => $this->extensions->extend($this->contract, '2027-01-31', 'Too late', $this->hr))->toThrow(RuntimeException::class, 'still employed')
        ->and(ContractExtension::query()->count())->toBe(0)
        ->and($this->contract->refresh()->end_date->toDateString())->toBe('2026-12-31');
});

it('keeps an extension waiting for someone else when approval is on, in the Approval Center, and locks the end date meanwhile', function () {
    cexSet('employee.contract.extension_requires_approval', true);
    Event::fake([EmploymentEvent::class]);

    $extension = $this->extensions->extend($this->contract, '2027-03-31', 'Bridge to renewal', $this->hr);
    expect($extension->status)->toBe('pending')->and($extension->open_key)->toBe('contract:'.$this->contract->id)
        ->and($this->contract->refresh()->end_date->toDateString())->toBe('2026-12-31')
        ->and(fn () => $this->extensions->extend($this->contract, '2027-04-30', 'Again', $this->otherHr))->toThrow(RuntimeException::class, 'already waiting')
        ->and(fn () => app(EmployeeContracts::class)->save($this->employee, ['end_date' => '2027-05-31'], $this->hr, $this->contract))->toThrow(ValidationException::class);
    Event::assertDispatched(EmploymentEvent::class, fn (EmploymentEvent $e) => $e->name === 'employee.contract_extension_requested');

    // Never the requester, nor the employee; another holder in scope sees it in the Approval Center.
    expect($this->extensions->mayDecide($this->hr, $extension))->toBeFalse()
        ->and($this->extensions->mayDecide($this->employee->user, $extension))->toBeFalse()
        ->and(app(ContractExtensionApprovalSource::class)->pending($this->hr))->toBe([])
        ->and(app(ApprovalCenter::class)->pending($this->otherHr)->pluck('type'))->toContain('contract_extension')
        ->and(fn () => $this->extensions->approve($extension, $this->hr))->toThrow(RuntimeException::class, 'cannot decide')
        ->and(fn () => $this->extensions->reject($extension, $this->otherHr, ''))->toThrow(RuntimeException::class, 'reason for rejecting');

    $item = collect(app(ContractExtensionApprovalSource::class)->pending($this->otherHr))->sole();
    app(ContractExtensionApprovalSource::class)->decide($item, $this->otherHr, 'approve', 'Fine');
    expect($extension->refresh()->status)->toBe('approved')->and($extension->decided_by)->toBe($this->otherHr->id)->and($extension->open_key)->toBeNull()
        ->and($this->contract->refresh()->end_date->toDateString())->toBe('2027-03-31')
        ->and(NotificationDelivery::query()->where('user_id', $this->hr->id)->where('event', 'employee.contract_extension_approved')->exists())->toBeTrue();

    // Rejected: the end date stays.
    $next = $this->extensions->extend($this->contract->refresh(), '2027-06-30', 'More', $this->hr);
    $this->extensions->reject($next, $this->otherHr, 'Budget closed');
    expect($next->refresh()->status)->toBe('rejected')->and($this->contract->refresh()->end_date->toDateString())->toBe('2027-03-31');

    // The requester may call off their own waiting extension.
    $third = $this->extensions->extend($this->contract->refresh(), '2027-05-31', 'Try again', $this->hr);
    expect(fn () => $this->extensions->cancel($third, $this->otherHr))->toThrow(RuntimeException::class, 'Only the person');
    $this->extensions->cancel($third, $this->hr);
    expect($third->refresh()->status)->toBe('cancelled');
});

it('lets a workflow on employee.contract_extension_requested decide the extension, out of the Approval Center meanwhile', function () {
    cexSet('employee.contract.extension_requires_approval', true);
    [$nodes, $edges] = linear([['id' => 'approve', 'type' => 'approval', 'name' => 'Approve', 'config' => ['mode' => 'single', 'approver' => ['type' => 'user', 'user_id' => $this->manager->user_id]]]]);
    publishWorkflow($nodes, $edges, ['trigger_event' => 'employee.contract_extension_requested', 'subject_type' => null]);
    expect(config('humiq.workflows.trigger_events'))->toHaveKey('employee.contract_extension_requested')
        ->and(config('humiq.workflows.subject_types'))->toHaveKey(ContractExtension::class);

    $extension = $this->extensions->extend($this->contract, '2027-02-28', 'Short bridge', $this->hr);
    expect(app(ContractExtensionApprovalSource::class)->pending($this->otherHr))->toBe([])
        ->and(fn () => $this->extensions->approve($extension, $this->otherHr))->toThrow(RuntimeException::class, 'workflow decides');

    $instance = WorkflowInstance::query()->where('subject_type', $extension->getMorphClass())->where('subject_id', $extension->id)->sole();
    app(WorkflowEngine::class)->completeTask($instance->tasks()->where('status', TaskStatus::Pending)->firstOrFail(), 'approved', 'Agreed', $this->manager->user);

    expect($extension->refresh()->status)->toBe('approved')->and($extension->decided_by)->toBe($this->manager->user_id)
        ->and($this->contract->refresh()->end_date->toDateString())->toBe('2027-02-28');
});

it('keeps extensions within the organisation scope', function () {
    cexSet('employee.contract.extension_requires_approval', true);
    $scoped = tenantUser($this->tenant, ['employee.view', 'employee.contract_extend']);
    UserAccessScope::create(['user_id' => $scoped->id, 'dimension' => 'company', 'scope_id' => Company::factory()->create()->id]);

    expect($this->extensions->mayExtend($scoped, $this->contract))->toBeFalse()
        ->and(fn () => $this->extensions->extend($this->contract, '2027-01-31', 'Out of scope', $scoped))->toThrow(RuntimeException::class, 'outside your organisation scope');

    $extension = $this->extensions->extend($this->contract, '2027-01-31', 'In scope', $this->hr);
    expect($this->extensions->mayDecide($scoped, $extension))->toBeFalse()
        ->and(app(ContractExtensionApprovalSource::class)->pending($scoped))->toBe([]);
});

it('alerts HR in scope and the line manager once per end date, never the employee, and exits nobody', function () {
    Event::fake([EmploymentEvent::class]);
    $this->travelTo('2026-12-05 07:00:00');
    $leaver = employeeWithUser($this->manager);
    forceLifecycle($leaver, LifecycleState::Exited, ['joining_date' => '2025-01-01']);
    app(EmployeeContracts::class)->save($leaver, ['contract_number' => 'FT-LEFT', 'start_date' => '2025-01-01', 'end_date' => '2026-12-20'], $this->hr);
    $renewed = employeeWithUser($this->manager);
    forceLifecycle($renewed, LifecycleState::Active, ['joining_date' => '2025-01-01']);
    app(EmployeeContracts::class)->save($renewed, ['contract_number' => 'FT-R1', 'start_date' => '2025-01-01', 'end_date' => '2026-12-20'], $this->hr);
    app(EmployeeContracts::class)->save($renewed, ['contract_number' => 'FT-R2', 'start_date' => '2026-12-21', 'end_date' => '2027-12-20'], $this->hr);
    $outOfScope = tenantUser($this->tenant, ['employee.contract_extend']);
    UserAccessScope::create(['user_id' => $outOfScope->id, 'dimension' => 'company', 'scope_id' => Company::factory()->create()->id]);

    $this->artisan('humiq:contracts:expiry-alerts')->assertSuccessful();
    $this->artisan('humiq:contracts:expiry-alerts')->assertSuccessful();

    $alerts = NotificationDelivery::query()->where('event', 'employee.contract_expiring')->where('channel', 'in_app')->get();
    expect($alerts->pluck('user_id')->sort()->values()->all())->toBe(collect([$this->hr->id, $this->otherHr->id, $this->manager->user_id])->sort()->values()->all())
        ->and($alerts->first()->subject)->toContain('Contract ending')
        ->and($alerts->first()->body)->toContain('FT-001')->toContain('31 Dec 2026')
        ->and($alerts->pluck('user_id'))->not->toContain($this->employee->user_id)->not->toContain($outOfScope->id)
        ->and($this->employee->refresh()->lifecycle_state)->toBe(LifecycleState::Active);
    expect(Event::dispatched(EmploymentEvent::class, fn (EmploymentEvent $e) => $e->name === 'employee.contract_expiring'))->toHaveCount(1);

    // Extended: the new end date is announced again when it comes within the window.
    $this->extensions->extend($this->contract->refresh(), '2027-01-20', 'Short', $this->hr);
    $this->travelTo('2026-12-26 07:00:00');
    $this->artisan('humiq:contracts:expiry-alerts')->assertSuccessful();
    expect(NotificationDelivery::query()->where('event', 'employee.contract_expiring')->where('channel', 'in_app')->where('user_id', $this->manager->user_id)->count())->toBe(2);

    // 0 days: no alerts.
    cexSet('employee.contract.expiry_alert_days', 0);
    $this->travelTo('2027-01-15 07:00:00');
    EmployeeContract::query()->whereKey($this->contract->id)->update(['end_date' => '2027-01-19']);
    $this->artisan('humiq:contracts:expiry-alerts')->assertSuccessful();
    expect(NotificationDelivery::query()->where('event', 'employee.contract_expiring')->where('channel', 'in_app')->where('user_id', $this->manager->user_id)->count())->toBe(2);
});

it('offers Extend on the contracts list and shows the extensions of a contract', function () {
    Filament::getPanel('admin')->boot();
    cexSet('employee.contract.extension_requires_approval', true);
    $extension = $this->extensions->extend($this->contract, '2027-01-31', 'Bridge', $this->hr);

    $this->get(EmployeeContractResource::getUrl())->assertOk();
    Livewire::test(ListEmployeeContracts::class)->assertActionVisible(TestAction::make('extend')->table($this->contract))
        ->callAction(TestAction::make('extend')->table($this->contract), ['new_end_date' => '2027-02-28', 'reason' => 'Dup'])
        ->assertNotified();
    expect(ContractExtension::query()->count())->toBe(1);

    $this->get(EmployeeContractResource::getUrl('edit', ['record' => $this->contract]))->assertOk();
    Livewire::test(ExtensionsRelationManager::class, ['ownerRecord' => $this->contract, 'pageClass' => EditEmployeeContract::class])
        ->assertOk()->assertSee($extension->reference())->assertSee('Bridge')->assertSee('Waiting');

    $this->actingAs($this->otherHr);
    Livewire::test(EditEmployeeContract::class, ['record' => $this->contract->id]);
    expect($extension->refresh()->status)->toBe('pending');
});
