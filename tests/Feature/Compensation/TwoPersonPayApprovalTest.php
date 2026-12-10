<?php

use App\Domain\Compensation\Imports\SalaryImports;
use App\Domain\Compensation\Models\CompensationChange;
use App\Domain\Compensation\Models\CompensationCycle;
use App\Domain\Compensation\Models\EmployeeSalaryAssignment;
use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Compensation\Services\CompensationChanges;
use App\Domain\Compensation\Services\CompensationCycles;
use App\Domain\Compensation\Support\CompensationDuties;
use App\Domain\Configuration\Services\SetupCatalogue;
use App\Domain\Employment\Imports\EmployeeImports;
use App\Domain\Employment\Models\Employee;
use App\Domain\Experience\Services\ApprovalCenter;
use App\Domain\Experience\Services\ApprovalDecisions;
use App\Domain\Experience\Services\UnifiedInbox;
use App\Domain\Experience\Services\WorkInbox;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Platform\Services\SettingsRepository;
use App\Filament\Pages\Inbox;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';

/* Owner, 2026-12-07: a change of pay needs four people (default) or, when the organisation chooses, two. */

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local']);
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->company = payrollCompany();
    $this->uploader = tenantUser($this->tenant, ['compensation.cycles', 'compensation.propose', 'compensation.review', 'compensation.approve', 'compensation.execute', 'compensation.view']);
    $this->second = tenantUser($this->tenant, ['compensation.review', 'compensation.approve', 'compensation.execute', 'compensation.view']);
    $this->actingAs($this->uploader);
    $this->employee = employeeWithUser(null, ['task.view']);
    forceLifecycle($this->employee, LifecycleState::Active, ['joining_date' => '2025-01-01']);
    $this->inForce = fn (Employee $e) => (float) EmployeeSalaryAssignment::query()->withoutGlobalScope(AccessScope::class)->active()->where('employee_id', $e->id)->effectiveOn('2026-10-15')->value('ctc_annual');
    $this->uploadCycle = function (?Employee $employee = null): CompensationCycle {
        $employee ??= $this->employee;
        $imports = app(SalaryImports::class);
        $path = EmployeeImports::directory().'/'.uniqid().'.csv';
        Storage::disk('local')->put($path, "Employee code,Salary structure,Annual CTC,Effective from,CONV\n{$employee->employee_code},STANDARD,600000,2026-10-01,1600\n");
        $import = $imports->inspect($imports->register($path, 'consultants.csv', $this->uploader));
        $import = $imports->run($imports->approve($imports->validate($imports->map($import, $import->mapping)), $this->uploader, 'Consultants'), $this->uploader);

        return CompensationCycle::query()->findOrFail($import->options['compensation_cycle_id']);
    };
});

it('needs four different people by default', function () {
    expect(CompensationDuties::people())->toBe(4);
    $cycles = app(CompensationCycles::class);
    $cycle = ($this->uploadCycle)();
    $cycles->review($cycle->refresh(), $this->second);

    expect(fn () => $cycles->approve($cycle->refresh(), $this->second))->toThrow(RuntimeException::class, 'The reviewer of a compensation cycle cannot approve it.')
        ->and(CompensationDuties::mayAct($this->second->id, $this->uploader->id, [$this->second->id]))->toBeFalse();
});

it('lets one other person review, approve and execute a salary upload when the organisation asks for two', function () {
    app(SettingsRepository::class)->set(CompensationDuties::SETTING, 2);
    $cycles = app(CompensationCycles::class);
    $cycle = ($this->uploadCycle)();
    expect($cycle->status)->toBe('submitted');

    // The uploader still never decides their own upload, whatever permissions they hold.
    expect(fn () => $cycles->review($cycle->refresh(), $this->uploader))->toThrow(RuntimeException::class, 'preparer');

    $cycles->review($cycle->refresh(), $this->second);
    expect(CompensationDuties::mayAct($this->second->id, $this->uploader->id, [$this->second->id]))->toBeTrue()
        ->and(CompensationDuties::mayAct($this->uploader->id, $this->uploader->id))->toBeFalse();
    $cycles->approve($cycle->refresh(), $this->second);
    $cycles->execute($cycle->refresh(), $this->second);

    expect($cycle->refresh()->status)->toBe('executed')
        ->and([(int) $cycle->reviewed_by, (int) $cycle->approved_by, (int) $cycle->executed_by])->toBe(array_fill(0, 3, $this->second->id))
        ->and(($this->inForce)($this->employee))->toBe(600000.0);
});

it('lets one other person take a single salary change through, and offers it to them in the approval centre', function () {
    app(SettingsRepository::class)->set(CompensationDuties::SETTING, 2);
    $changes = app(CompensationChanges::class);
    $structure = SalaryStructure::query()->where('code', 'STANDARD')->firstOrFail();
    $change = $changes->propose($this->employee, ['change_type' => 'hire', 'effective_from' => '2026-10-01', 'salary_structure_id' => $structure->id, 'ctc_annual' => 480000, 'component_values' => ['CONV' => 1600], 'reason' => 'Consultant'], $this->uploader);
    $changes->submit($change, $this->uploader);

    expect(fn () => $changes->review($change->refresh(), $this->uploader))->toThrow(RuntimeException::class, 'The proposer of a compensation change cannot review it.');
    $changes->review($change->refresh(), $this->second);

    $item = app(ApprovalCenter::class)->find($this->second, 'compensation:'.$change->id);
    expect($item)->not->toBeNull()->and($item->decisions)->toContain('approve');

    $changes->approve($change->refresh(), $this->second);
    $changes->schedule($change->refresh(), $this->second);
    expect($change->refresh()->status)->toBe('scheduled')->and(($this->inForce)($this->employee))->toBe(480000.0);
});

it('is chosen in Setup → Payroll', function () {
    $admin = tenantUser($this->tenant, ['*']);
    $catalogue = app(SetupCatalogue::class);
    $setting = collect($catalogue->settingsFor('payroll'))->firstWhere('key', CompensationDuties::SETTING);
    expect($setting)->toMatchArray(['label' => 'People needed to change pay', 'value' => 4]);

    expect($catalogue->save('payroll', [$setting['field'] => '2'], 'Small team', $admin))->toContain(CompensationDuties::SETTING)
        ->and(app(SettingsRepository::class)->get(CompensationDuties::SETTING))->toBe(2)
        ->and(CompensationDuties::people())->toBe(2)
        ->and(fn () => $catalogue->save('payroll', [$setting['field'] => '3'], 'Typo', $admin))->toThrow(RuntimeException::class, 'Choose a value');
});

it('puts an uploaded salary cycle in My work as one item, which the second person takes through in one go', function () {
    app(SettingsRepository::class)->set(CompensationDuties::SETTING, 2);
    $cycle = ($this->uploadCycle)();
    $id = 'compensation_cycle:'.$cycle->id;
    $lineIds = CompensationChange::query()->withoutGlobalScope(AccessScope::class)->where('compensation_cycle_id', $cycle->id)->pluck('id')->map(fn ($l) => 'compensation:'.$l)->all();

    $pending = app(ApprovalCenter::class)->pending($this->second);
    $item = $pending->firstWhere('id', $id);
    expect($item)->not->toBeNull()->and($item->label('approve'))->toBe('Approve and execute')->and($item->decisions)->toContain('reject')
        ->and($pending->pluck('id')->intersect($lineIds)->all())->toBe([])
        ->and(app(ApprovalCenter::class)->pending($this->uploader)->pluck('id'))->not->toContain($id);
    $waiting = app(WorkInbox::class)->for($this->uploader)['waiting']->firstWhere('key', 'mine-cycle:'.$cycle->id);
    // Owner, 2026-12-10: what it waits for, with whom and since when (two people: the one other person approves).
    expect($waiting['detail'])->toBe('Waiting for approval · '.$this->second->name.' · since 21 Sep 2026, 09:00');

    expect(app(ApprovalDecisions::class)->decide($this->second, $id, 'approve'))->toStartWith('Reviewed, approved and executed');
    expect($cycle->refresh()->status)->toBe('executed')->and(($this->inForce)($this->employee))->toBe(600000.0)
        ->and(app(ApprovalCenter::class)->pending($this->second)->pluck('id'))->not->toContain($id);
});

it('offers one step at a time from My work when four people are needed, and a rejection needs a reason', function () {
    $approver = tenantUser($this->tenant, ['compensation.approve', 'compensation.execute', 'compensation.view']);
    $executor = tenantUser($this->tenant, ['compensation.execute', 'compensation.view']);
    $decisions = app(ApprovalDecisions::class);
    $cycle = ($this->uploadCycle)();
    $id = 'compensation_cycle:'.$cycle->id;
    $label = fn ($user) => app(ApprovalCenter::class)->find($user, $id)?->label('approve');

    expect($label($this->second))->toBe('Mark reviewed')->and($label($approver))->toBeNull()
        ->and(fn () => $decisions->decide($this->second, $id, 'reject'))->toThrow(InvalidArgumentException::class);
    expect($decisions->decide($this->second, $id, 'approve'))->toBe('Reviewed');
    expect($cycle->refresh()->status)->toBe('under_review')->and($label($this->second))->toBeNull()->and($label($approver))->toBe('Approve');
    expect($decisions->decide($approver, $id, 'approve'))->toBe('Approved');
    expect($cycle->refresh()->status)->toBe('approved')->and($label($approver))->toBeNull()->and($label($executor))->toBe('Execute');
    expect($decisions->decide($executor, $id, 'approve'))->toContain('Executed')
        ->and($cycle->refresh()->status)->toBe('executed')->and(($this->inForce)($this->employee))->toBe(600000.0);

    $another = employeeWithUser(null, ['task.view']);
    forceLifecycle($another, LifecycleState::Active, ['joining_date' => '2025-01-01']);
    $other = ($this->uploadCycle)($another);
    $decisions->decide($this->second, 'compensation_cycle:'.$other->id, 'reject', 'Wrong file');
    expect($other->refresh()->status)->toBe('rejected')->and($other->decision_note)->toBe('Wrong file');
});

it('reminds the uploader of an upload still in draft', function () {
    $cycle = ($this->uploadCycle)();
    // An upload run before uploads submitted themselves.
    CompensationCycle::query()->whereKey($cycle->id)->update(['status' => 'draft', 'submitted_at' => null]);
    CompensationChange::query()->withoutGlobalScope(AccessScope::class)->where('compensation_cycle_id', $cycle->id)->update(['status' => 'draft', 'submitted_at' => null]);

    $row = app(WorkInbox::class)->for($this->uploader)['needs_attention']->firstWhere('key', 'cycle-draft:'.$cycle->id);
    expect($row['title'])->toBe('Send for review: '.$cycle->name)->and(app(ApprovalCenter::class)->find($this->second, 'compensation_cycle:'.$cycle->id))->toBeNull();

    app(CompensationCycles::class)->submit($cycle->refresh(), $this->uploader);
    expect(app(WorkInbox::class)->for($this->uploader)['needs_attention']->firstWhere('key', 'cycle-draft:'.$cycle->id))->toBeNull()
        ->and(app(ApprovalCenter::class)->find($this->second, 'compensation_cycle:'.$cycle->id))->not->toBeNull();
});

it('submits salary uploads left in draft before uploads submitted themselves, on deploy', function () {
    $cycle = ($this->uploadCycle)();
    CompensationCycle::query()->whereKey($cycle->id)->update(['status' => 'draft', 'submitted_at' => null]);
    CompensationChange::query()->withoutGlobalScope(AccessScope::class)->where('compensation_cycle_id', $cycle->id)->update(['status' => 'draft', 'submitted_at' => null]);
    expect(app(ApprovalCenter::class)->find($this->second, 'compensation_cycle:'.$cycle->id))->toBeNull();

    $this->artisan('humiq:compensation:submit-draft-uploads', ['--dry-run' => true])->expectsOutputToContain('would be submitted')->assertSuccessful();
    expect($cycle->refresh()->status)->toBe('draft');

    $this->artisan('humiq:compensation:submit-draft-uploads')->expectsOutputToContain('submitted for review as')->assertSuccessful();
    actAsTenant($this->tenant);
    expect($cycle->refresh()->status)->toBe('submitted')->and((int) $cycle->prepared_by)->toBe($this->uploader->id)
        ->and(CompensationChange::query()->withoutGlobalScope(AccessScope::class)->where('compensation_cycle_id', $cycle->id)->pluck('status')->unique()->all())->toBe(['submitted'])
        ->and(app(ApprovalCenter::class)->find($this->second, 'compensation_cycle:'.$cycle->id))->not->toBeNull();

    // Nothing left in draft: a second run changes nothing.
    $this->artisan('humiq:compensation:submit-draft-uploads')->doesntExpectOutputToContain('submitted for review')->assertSuccessful();
});

it('lists an uploaded cycle in the second person\'s Inbox', function () {
    app(SettingsRepository::class)->set(CompensationDuties::SETTING, 2);
    $cycle = ($this->uploadCycle)();
    $this->actingAs($this->second);

    expect(app(UnifiedInbox::class)->rows($this->second)->pluck('id'))->toContain('compensation_cycle:'.$cycle->id);
    Livewire::test(Inbox::class)->assertOk()->assertSee($cycle->code);
});

it('shows a plain message, never the SQL, when the database refuses a decision, and logs the error', function () {
    Exceptions::fake();
    app(SettingsRepository::class)->set(CompensationDuties::SETTING, 2);
    $cycle = ($this->uploadCycle)();
    // 2026-12-08: production's October check still demanded four people, so a two-person approval was refused by the
    // database and the Inbox showed the raw SQLSTATE text (server address included).
    CompensationChange::updating(fn () => throw new QueryException('mysql', 'update `compensation_changes` set `approved_by` = ?', [18], new PDOException('SQLSTATE[23000]: Integrity constraint violation: 4025 CONSTRAINT `comp_changes_sod_check` failed (Host: 192.168.1.246)')));

    expect(fn () => app(ApprovalDecisions::class)->decide($this->second, 'compensation_cycle:'.$cycle->id, 'approve'))
        ->toThrow(RuntimeException::class, 'This could not be saved. The error has been logged for your administrator.');
    Exceptions::assertReported(QueryException::class);
    expect($cycle->refresh()->status)->toBe('submitted');
});
