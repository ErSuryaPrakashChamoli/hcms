<?php

use App\Domain\Exit\Models\FinalSettlement;
use App\Domain\Exit\Services\Exits;
use App\Domain\Exit\Services\FinalSettlements;
use App\Domain\Exit\Services\SettlementStatements;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Letters\Models\Letter;
use App\Domain\Letters\Models\LetterTemplate;
use App\Domain\Letters\Services\Letters;
use App\Domain\Organisation\Models\Company;
use App\Filament\Resources\ExitCases\Pages\ViewExitCase;
use App\Filament\Resources\ExitCases\RelationManagers\SettlementRelationManager;
use Filament\Facades\Filament;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';

/*
| The printable full & final statement: an "F&F statement" letter generated from an approved settlement through the
| letter factory (template made on first use, approval by a second person, issue to the employee's documents). The
| settlement's lines reach the letter as {{ settlement.statement }} and the settlement.* figures.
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
    $this->case = app(Exits::class)->initiate($this->leaver, 'resignation', 'New role', '2026-09-21', '2026-10-01', 30, $this->hr);
    $this->settlements = app(FinalSettlements::class);
    $this->statements = app(SettlementStatements::class);
    $this->settlement = $this->settlements->calculate($this->case->refresh(), $this->hr);
    $this->settlements->addLine($this->settlement, 'earning', 'Joining bonus clawback waiver', 2500.0, null);
    $this->settlement = $this->settlements->calculate($this->case->refresh(), $this->hr);
});

it('prints an approved settlement as an F&F statement letter through the letter factory', function () {
    expect(LetterTemplate::query()->where('type', 'fnf_statement')->exists())->toBeFalse()
        ->and(fn () => $this->statements->generate($this->settlement, $this->hr))->toThrow(RuntimeException::class, 'Approve the settlement first');

    $settlement = $this->settlements->approve($this->settlement, $this->hr);
    $letter = $this->statements->generate($settlement, $this->hr);
    $lines = $settlement->lines()->get();

    expect(LetterTemplate::query()->where('type', 'fnf_statement')->sole()->code)->toBe('FNF_STATEMENT')
        ->and($letter->type)->toBe('fnf_statement')
        ->and($letter->status)->toBe('pending_approval')
        ->and($letter->process)->toBe('exit.fnf_statement')
        ->and($letter->source_id)->toBe($settlement->id)
        ->and($letter->body)->toContain('salary-annexure')
        ->and($letter->body)->toContain(e('Joining bonus clawback waiver'))
        ->and($letter->body)->toContain(number_format(abs((float) $settlement->net_amount), 2))
        ->and($letter->body)->toContain((float) $settlement->net_amount < 0 ? 'Net recoverable' : 'Net payable')
        ->and($letter->context['settlement']['statement'])->toBeArray();
    foreach ($lines as $line) {
        expect($letter->body)->toContain(e($line->name));
    }

    // One statement at a time until it is issued; the generic letter screens cannot print one without a settlement.
    expect(fn () => $this->statements->generate($settlement, $this->hr))->toThrow(RuntimeException::class, 'not issued yet')
        ->and(fn () => app(Letters::class)->generate('fnf_statement', $this->leaver, [], $this->hr))->toThrow(RuntimeException::class, 'Full & final tab');

    // Generated again from the letter screens: the same settlement figures.
    $again = app(Letters::class)->supersede($letter, $this->hr, 'Signatory changed');
    expect($again->body)->toContain('salary-annexure')->toContain(e('Joining bonus clawback waiver'))->and($letter->refresh()->status)->toBe('revoked');

    // A second person approves; issued, it reaches the employee.
    $letters = app(Letters::class);
    $letters->approve($again, tenantUser($this->tenant, ['letter.issue']), 'Checked');
    $issued = $letters->issue($again->refresh(), $this->hr);
    expect($issued->status)->toBe('issued')->and($issued->document_id)->not->toBeNull()
        ->and($this->leaver->user->can('view', $issued))->toBeTrue();

    // After payment a fresh statement replaces the issued one when it is issued.
    $paid = $this->settlements->markPaid($settlement->refresh(), 'UTR-778', $this->hr);
    $fresh = $this->statements->generate($paid, $this->hr);
    expect($fresh->supersedes_letter_id)->toBe($issued->id)
        ->and($this->statements->variables($paid)['settlement']['payment_reference'])->toBe('UTR-778');
});

it('leaves a template the organisation switched off alone and refuses people who do not issue letters', function () {
    $settlement = $this->settlements->approve($this->settlement, $this->hr);

    $clerk = tenantUser($this->tenant, ['exit.view', 'exit.settle']);
    $other = Company::factory()->create();
    $scoped = tenantUser($this->tenant, ['letter.issue', 'exit.view']);
    app(AccessScopes::class)->assign($scoped, ['company' => [$other->id]], 'Other company');
    expect(fn () => $this->statements->generate($settlement, $clerk))->toThrow(RuntimeException::class, 'cannot generate')
        ->and(fn () => $this->statements->generate($settlement, $scoped))->toThrow(RuntimeException::class, 'cannot generate')
        ->and($this->statements->mayGenerate($this->hr, $settlement))->toBeTrue();

    $template = $this->statements->template();
    $template->update(['status' => 'inactive']);
    expect($this->statements->template())->toBeNull()
        ->and(LetterTemplate::query()->where('type', 'fnf_statement')->count())->toBe(1)
        ->and(fn () => $this->statements->generate($settlement, $this->hr))->toThrow(RuntimeException::class, 'No active F&F statement template');
});

it('generates the statement from the Full & final tab', function () {
    $settlement = $this->settlements->approve($this->settlement, $this->hr);

    Livewire::test(SettlementRelationManager::class, ['ownerRecord' => $this->case->refresh(), 'pageClass' => ViewExitCase::class])
        ->assertTableActionVisible('statement', $settlement)
        ->callTableAction('statement', $settlement)
        ->assertHasNoTableActionErrors();
    expect(Letter::query()->where('type', 'fnf_statement')->count())->toBe(1);

    Livewire::test(SettlementRelationManager::class, ['ownerRecord' => $this->case->refresh(), 'pageClass' => ViewExitCase::class])
        ->assertTableActionHidden('statement', FinalSettlement::query()->find($settlement->id));
});
