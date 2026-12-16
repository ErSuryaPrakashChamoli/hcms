<?php

use App\Domain\Attendance\Imports\GeoLocationImports;
use App\Domain\Attendance\Models\GeoFence;
use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Configuration\Enums\VersionStatus;
use App\Domain\Configuration\Services\SetupCatalogue;
use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Employment\Enums\ImportMode;
use App\Domain\Employment\Imports\BankAccountImports;
use App\Domain\Employment\Imports\EmployeeImport;
use App\Domain\Employment\Imports\EmployeeImports;
use App\Domain\Employment\Imports\ImportDownloads;
use App\Domain\Employment\Imports\ImportGovernance;
use App\Domain\Employment\Imports\ImportTypes;
use App\Domain\Employment\Imports\RowImportTypes;
use App\Domain\Employment\Imports\UploadStanding;
use App\Domain\Experience\Services\ApprovalCenter;
use App\Domain\Experience\Services\ApprovalDecisions;
use App\Domain\Identity\Models\Role;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Organisation\Models\Company;
use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Workflow\Enums\InstanceStatus;
use App\Domain\Workflow\Exceptions\WorkflowException;
use App\Domain\Workflow\Models\Workflow;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Domain\Workflow\Services\WorkflowDefinition;
use App\Domain\Workflow\Services\WorkflowEngine;
use App\Domain\Workflow\Services\Workflows;
use App\Domain\Workflow\Support\StartConditions;
use App\Filament\Pages\DataImport;
use App\Filament\Pages\RecentUploads;
use App\Filament\Resources\BankAccountImports\BankAccountImportResource;
use App\Filament\Resources\BankAccountImports\Pages\ViewBankAccountImport;
use App\Filament\Resources\TimeOfficeImports\Pages\ViewTimeOfficeImport;
use App\Filament\Resources\Workflows\Pages\EditWorkflow;
use App\Filament\Resources\Workflows\RelationManagers\VersionsRelationManager;
use App\Filament\Support\RuleConditionsSchema;
use App\Http\Middleware\ReleaseFingerprint;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';

/*
| HROne setup parity P2 (Data import → Import approval, Recent imports): who approves an upload (the uploader as before,
| another person, or a workflow), per upload type; the Recent uploads page across modules; audited file downloads.
*/

beforeEach(function () {
    $this->travelTo('2026-10-20 09:00:00');
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local']);
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $perms = ['employee.view', 'employee.import', 'employee.sensitive.view', 'employee.sensitive.update', 'attendance.manage', 'task.view', 'task.act'];
    $this->maker = tenantUser($this->tenant, $perms);
    $this->checker = tenantUser($this->tenant, $perms);
    $this->actingAs($this->maker);
    $this->geo = app(GeoLocationImports::class);
});

/** A validated geo location upload by the signed-in person. */
function igovGeo(string $csv = "Name,Latitude,Longitude,Radius (m)\nHQ,28.6139,77.2090,150\n"): EmployeeImport
{
    $service = app(GeoLocationImports::class);
    $path = EmployeeImports::directory().'/'.uniqid().'.csv';
    Storage::disk('local')->put($path, $csv);
    $import = $service->inspect($service->register($path, 'geo.csv', auth()->user()));

    return $service->validate($service->map($import, $import->mapping));
}

function igovSet(array $settings): void
{
    foreach ($settings as $key => $value) {
        app(SettingsRepository::class)->set($key, $value, 'Import approval');
    }
}

it('keeps today\'s approval by default: the person working on the upload approves and runs it', function () {
    expect(config('humiq.settings')['imports.approval_mode'])->toBe('self')
        ->and(config('humiq.settings')['imports.approval_types'])->toBe([])
        ->and(ImportGovernance::mode(GeoLocationImports::TYPE))->toBe('self');

    $import = igovGeo();
    expect($import->source)->toBe('ui')->and(ImportGovernance::mayApproveNow($import, $this->maker))->toBeTrue()->and(ImportGovernance::waitingFor($import, $this->maker))->toBeNull();
    $import = $this->geo->run($this->geo->approve($import, $this->maker, 'Go-live'), $this->maker);

    expect($import->status)->toBe('imported')->and($import->approved_by)->toBe($this->maker->id)
        ->and($import->run_started_at)->not->toBeNull()->and($import->run_started_at->lte($import->imported_at))->toBeTrue()
        ->and(GeoFence::query()->count())->toBe(1);
});

it('needs another person under maker-checker, for the listed upload types only, and tells the uploader', function () {
    igovSet(['imports.approval_mode' => 'other_person']);
    $import = igovGeo();
    expect(ImportGovernance::waitingFor($import, $this->maker))->toContain('another person')
        ->and(ImportGovernance::mayApproveNow($import, $this->maker))->toBeFalse()
        ->and(ImportGovernance::mayApproveNow($import, $this->checker))->toBeTrue()
        ->and(fn () => $this->geo->approve($import, $this->maker, 'Mine'))->toThrow(RuntimeException::class, 'uploader cannot approve');
    expect($import->fresh()->status)->toBe('validated');

    $approved = $this->geo->approve($import->fresh(), $this->checker, 'Checked');
    expect($approved->approved_by)->toBe($this->checker->id)
        ->and(NotificationDelivery::query()->where('user_id', $this->maker->id)->where('event', 'import.approved')->exists())->toBeTrue();
    // The uploader runs it once approved.
    expect($this->geo->run($approved, $this->maker)->status)->toBe('imported');

    // Only the listed types follow the rule; the others stay with their uploader.
    igovSet(['imports.approval_types' => [BankAccountImports::TYPE]]);
    expect(ImportGovernance::mode(GeoLocationImports::TYPE))->toBe('self')->and(ImportGovernance::mode(BankAccountImports::TYPE))->toBe('other_person');
    $own = igovGeo("Name,Latitude,Longitude\nPlant,19.07,72.87\n");
    expect($this->geo->approve($own, $this->maker, 'Mine')->status)->toBe('approved');
});

it('narrows the checker to a role when one is set', function () {
    $role = Role::factory()->create(['name' => 'Data checker', 'slug' => 'data-checker']);
    igovSet(['imports.approval_mode' => 'other_person', 'imports.approver_role' => 'data-checker']);
    $import = igovGeo();

    expect(fn () => $this->geo->approve($import, $this->checker, 'No role'))->toThrow(RuntimeException::class, 'Data checker');
    $this->checker->roles()->attach($role);
    expect($this->geo->approve($import->fresh(), $this->checker->fresh(), 'With role')->status)->toBe('approved');
});

it('lets the checker of a bank details upload see and approve it, never before validation, and the uploader runs it', function () {
    $company = Company::factory()->create();
    $employee = app(HireEmployeeAction::class)->handle(['first_name' => 'Asha', 'last_name' => 'Test'], ['joining_date' => '2025-01-01', 'employee_code' => 'EMP1'], ['company_id' => $company->id]);
    $bank = app(BankAccountImports::class);
    $path = EmployeeImports::directory().'/bank.csv';
    Storage::disk('local')->put($path, "Employee code,Account holder name,Bank name,Account number,IFSC\nEMP1,Asha Test,HDFC Bank,000111222333,HDFC0001234\n");
    $staged = $bank->inspect($bank->register($path, 'bank.csv', $this->maker, mode: ImportMode::Both));
    $visible = fn ($user) => BankAccountImportResource::getEloquentQuery()->whereKey($staged->id)->exists();

    // Self (default): only the uploader, as before.
    $this->actingAs($this->checker);
    expect($visible($this->checker))->toBeFalse()->and($this->checker->can('view', $staged))->toBeFalse();

    igovSet(['imports.approval_mode' => 'other_person']);
    expect($visible($this->checker))->toBeFalse(); // still being prepared
    $this->actingAs($this->maker);
    $validated = $bank->validate($bank->map($staged, $staged->mapping));
    $this->actingAs($this->checker);
    expect($visible($this->checker))->toBeTrue()->and($this->checker->can('view', $validated))->toBeTrue();
    $outsider = tenantUser($this->tenant, ['employee.import', 'attendance.manage']);
    expect($outsider->can('view', $validated))->toBeFalse();

    // On the upload screen the checker approves or discards; the uploader sees what approval waits for.
    Livewire::actingAs($this->checker)->test(ViewBankAccountImport::class, ['record' => $validated->id])->assertOk()
        ->assertActionVisible('approve')->assertActionHidden('map')->assertActionHidden('validate')->assertActionVisible('downloadResults');
    $this->actingAs($this->maker);
    Livewire::actingAs($this->maker)->test(ViewBankAccountImport::class, ['record' => $validated->id])->assertOk()
        ->assertActionHidden('approve')->assertActionVisible('awaitingApproval')->assertActionVisible('map');

    expect(fn () => $bank->approve($validated, $this->maker, 'Mine'))->toThrow(RuntimeException::class, 'uploader cannot approve');
    $approved = $bank->approve($validated->fresh(), $this->checker, 'Checked against the forms');
    expect(fn () => $bank->run($approved, $this->checker))->toThrow(RuntimeException::class, 'Only the person who uploaded');
    $done = $bank->run($approved, $this->maker);
    expect($done->status)->toBe('imported')->and($employee->bankAccounts()->count())->toBe(1);
});

it('routes an upload through a workflow on "Data upload validated", and falls back to maker-checker without one', function () {
    igovSet(['imports.approval_mode' => 'workflow', 'imports.approval_types' => [GeoLocationImports::TYPE]]);
    // No workflow listens yet: another person approves.
    $plain = igovGeo();
    expect(ImportGovernance::openWorkflow($plain))->toBeNull()->and(fn () => $this->geo->approve($plain, $this->maker, 'Mine'))->toThrow(RuntimeException::class, 'uploader cannot approve');

    [$nodes, $edges] = linear([['id' => 'approve', 'type' => 'approval', 'name' => 'Upload approval', 'config' => ['mode' => 'single', 'approver' => ['type' => 'user', 'user_id' => $this->checker->id]]]]);
    publishWorkflow($nodes, $edges, ['name' => 'Upload approval', 'trigger_event' => 'import.validated', 'subject_type' => EmployeeImport::class]);

    $import = igovGeo();
    $run = ImportGovernance::openWorkflow($import);
    expect($run)->not->toBeNull()->and($run->started_by)->toBe($this->maker->id)
        ->and(ImportGovernance::waitingFor($import, $this->maker))->toBe('Waiting for '.$this->checker->name.' · Upload approval · since 20 Oct, 14:30')
        ->and(fn () => $this->geo->approve($import, $this->checker, 'By hand'))->toThrow(RuntimeException::class, 'approved through its workflow');

    // Approved in the workflow means in the system: the upload runs at once, as its uploader.
    app(WorkflowEngine::class)->completeTask($run->tasks()->first(), 'approved', 'Looks right', $this->checker);
    $import->refresh();
    expect($import->status)->toBe('imported')->and($import->approved_by)->toBe($this->checker->id)
        ->and(ImportGovernance::workflowStatus($import))->toBe('Completed: approved')
        ->and(NotificationDelivery::query()->where('user_id', $this->maker->id)->where('event', 'import.completed')->exists())->toBeTrue();

    // Changing the file after validation cancels its run; validating again starts a new one.
    $changed = igovGeo();
    $first = ImportGovernance::openWorkflow($changed);
    $this->geo->map($changed, $changed->mapping);
    expect($first->refresh()->status)->toBe(InstanceStatus::Cancelled);
    $this->geo->validate($changed->refresh());
    expect(ImportGovernance::openWorkflow($changed->refresh())->id)->not->toBe($first->id);

    // A rejected run discards the upload and tells the uploader.
    $rejected = igovGeo();
    app(WorkflowEngine::class)->completeTask(ImportGovernance::openWorkflow($rejected)->tasks()->first(), 'rejected', 'Wrong radius', $this->checker);
    expect($rejected->refresh()->status)->toBe('discarded')
        ->and(NotificationDelivery::query()->where('user_id', $this->maker->id)->where('event', 'import.rejected')->exists())->toBeTrue()
        ->and(WorkflowInstance::query()->where('subject_type', EmployeeImport::class)->count())->toBe(4);
});

it('sends an upload checked before its workflow was published to that workflow, from Recent uploads and the upload', function () {
    igovSet(['imports.approval_mode' => 'workflow', 'imports.approval_types' => [GeoLocationImports::TYPE]]);
    $early = igovGeo();
    $later = igovGeo();
    // No workflow listens yet: nothing to send it to, another person approves.
    expect(ImportGovernance::maySendForApproval($early, $this->maker))->toBeFalse()
        ->and(ImportGovernance::waitingFor($early, $this->maker))->toBe('Waiting for another person to approve (Inbox) · no published workflow');

    [$nodes, $edges] = linear([['id' => 'approve', 'type' => 'approval', 'name' => 'Upload approval', 'config' => ['mode' => 'single', 'approver' => ['type' => 'user', 'user_id' => $this->checker->id]]]]);
    publishWorkflow($nodes, $edges, ['name' => 'Upload approval', 'trigger_event' => 'import.validated', 'subject_type' => EmployeeImport::class]);

    expect(ImportGovernance::openWorkflow($early))->toBeNull()
        ->and(ImportGovernance::waitingFor($early, $this->maker))->toBe('Not sent for approval · Next: you send it for approval')
        ->and(UploadStanding::line($early, $this->checker))->toBe('Not sent for approval · Next: '.$this->maker->name.' sends it for approval')
        ->and(ImportGovernance::maySendForApproval($early, $this->maker))->toBeTrue()
        ->and(ImportGovernance::maySendForApproval($early, tenantUser($this->tenant, ['employee.view'])))->toBeFalse();

    Livewire::actingAs($this->maker)->test(RecentUploads::class)
        ->callAction(TestAction::make('sendForApproval')->table($early))->assertNotified('Sent for approval');
    $run = ImportGovernance::openWorkflow($early->refresh());
    expect($run)->not->toBeNull()->and($run->started_by)->toBe($this->maker->id)
        ->and(ImportGovernance::maySendForApproval($early, $this->maker))->toBeFalse()
        ->and(fn () => ImportGovernance::sendForApproval($early, $this->maker))->toThrow(RuntimeException::class, 'already with its workflow');

    app(WorkflowEngine::class)->completeTask($run->tasks()->first(), 'approved', 'Looks right', $this->checker);
    expect($early->refresh()->status)->toBe('imported')->and($early->approved_by)->toBe($this->checker->id);

    // From the upload's own screen; a run that ends without deciding it leaves the button to send it again.
    Livewire::actingAs($this->maker)->test(ViewTimeOfficeImport::class, ['record' => $later->id])->assertOk()
        ->assertActionVisible('sendForApproval')->callAction('sendForApproval')->assertNotified('Sent for approval')
        ->assertActionHidden('sendForApproval');
    app(WorkflowEngine::class)->cancel(ImportGovernance::openWorkflow($later->refresh()), 'Approver away');
    expect(ImportGovernance::maySendForApproval($later->refresh(), $this->maker))->toBeTrue()
        ->and(ImportGovernance::sendForApproval($later, $this->maker)->status)->toBeIn(InstanceStatus::inFlight());
});

it('explains an upload workflow drawn the wrong way (Start → End, End → HR Approval), starts no run, and publishes none', function () {
    igovSet(['imports.approval_mode' => 'workflow', 'imports.approval_types' => [GeoLocationImports::TYPE]]);
    // The production v2 of 2026-12-15: the approval step hangs after End, so a run ended at once and nobody approved.
    $broken = ['nodes' => [
        ['id' => 'start', 'type' => 'start', 'name' => 'Start', 'config' => []],
        ['id' => 'end', 'type' => 'end', 'name' => 'End', 'config' => []],
        ['id' => 'hr_approval', 'type' => 'approval', 'name' => 'HR Approval', 'config' => ['mode' => 'single', 'approver' => ['type' => 'user', 'user_id' => $this->checker->id]]],
    ], 'edges' => [['from' => 'start', 'to' => 'end'], ['from' => 'end', 'to' => 'hr_approval'], ['from' => 'hr_approval', 'to' => 'end']]];
    $errors = app(WorkflowDefinition::class)->validate($broken, 'import.validated');
    expect($errors[0])->toBe('Start must lead to HR Approval (Start → HR Approval → End), or nobody approves.')
        ->and($errors)->toContain('"End" is an End: nothing can come after it (remove End → HR Approval).')
        ->and($errors)->toContain('"HR Approval" is never reached from Start: draw an edge into it from the step before.')
        ->and(app(WorkflowDefinition::class)->validate(Workflows::skeleton()))->toBe([])
        ->and(app(WorkflowDefinition::class)->validate(Workflows::skeleton(), 'import.validated'))->toBe(['Add an approval step between Start and End, or nobody approves.']);

    // Publishing such a flow is refused; one published before this check (as on production) is explained, not run.
    $workflow = Workflow::create(['name' => 'Data Upload Approval', 'key' => 'data_upload_approval', 'trigger_event' => 'import.validated', 'subject_type' => EmployeeImport::class]);
    app(Workflows::class)->draft($workflow, $broken);
    expect(fn () => app(Workflows::class)->publish($workflow))->toThrow(WorkflowException::class, 'Start must lead to HR Approval');
    $workflow->draft()->first()->update(['status' => VersionStatus::Published, 'published_at' => now()]);
    Livewire::actingAs(tenantUser($this->tenant, ['workflow.view', 'workflow.update', 'workflow.publish']))
        ->test(VersionsRelationManager::class, ['ownerRecord' => $workflow, 'pageClass' => EditWorkflow::class])->assertOk()
        ->callTableAction('validate', $workflow->published()->first())->assertNotified('Problems found');

    $this->actingAs($this->maker);
    $import = igovGeo();
    expect(WorkflowInstance::query()->count())->toBe(0)
        ->and(ImportGovernance::waitingFor($import, $this->maker))->toBe('Workflow "Data Upload Approval" cannot take it: Start must lead to HR Approval (Start → HR Approval → End), or nobody approves · Next: an admin fixes the workflow, then you send it for approval')
        ->and(fn () => ImportGovernance::sendForApproval($import, $this->maker))->toThrow(RuntimeException::class, 'Workflow "Data Upload Approval" cannot approve it: Start must lead to HR Approval');
    Livewire::actingAs($this->maker)->test(RecentUploads::class)
        ->callAction(TestAction::make('sendForApproval')->table($import))->assertNotified('Not allowed');
    expect(WorkflowInstance::query()->count())->toBe(0);

    // Fixed in a new draft (Start → HR Approval → End) and published: the upload goes to HR Approval.
    app(Workflows::class)->draft($workflow, ['nodes' => $broken['nodes'], 'edges' => [['from' => 'start', 'to' => 'hr_approval'], ['from' => 'hr_approval', 'to' => 'end']]]);
    app(Workflows::class)->publish($workflow);
    expect(ImportGovernance::waitingFor($import->refresh(), $this->maker))->toBe('Not sent for approval · Next: you send it for approval');
    $run = ImportGovernance::sendForApproval($import, $this->maker);
    expect($run->status)->toBeIn(InstanceStatus::inFlight())->and($run->tasks()->first()->assignee_id)->toBe($this->checker->id);
});

it('refuses "Start only when" conditions an upload never meets (Company is A, Company is B), says so, and tests uploads by Upload type', function () {
    igovSet(['imports.approval_mode' => 'workflow', 'imports.approval_types' => [GeoLocationImports::TYPE]]);
    [$a, $b] = [Company::factory()->create(['name' => 'MarkEdge Technologies']), Company::factory()->create(['name' => 'FynnEdge Advisory'])];
    // Production, 2026-12-16: both conditions must hold, an upload has no company, so the workflow never started.
    $conditions = [['field' => 'company_id', 'operator' => 'equals', 'value' => (string) $a->id], ['field' => 'company_id', 'operator' => 'equals', 'value' => (string) $b->id]];
    expect(StartConditions::problems($conditions, 'import.validated'))->toBe([
        'A data upload has no company, so "Company is …" never holds: remove it from Start only when (an upload is tested by Upload type).',
        'Company cannot be two values at once: use one condition, "Company is any of".',
    ])->and(StartConditions::problems($conditions, 'leave.requested'))->toBe(['Company cannot be two values at once: use one condition, "Company is any of".'])
        ->and(StartConditions::problems([['field' => 'company_id', 'operator' => 'in', 'value' => [$a->id, $b->id]]], 'leave.requested'))->toBe([])
        ->and(StartConditions::problems([['field' => 'type', 'operator' => 'equals', 'value' => GeoLocationImports::TYPE]], 'import.validated'))->toBe([]);

    [$nodes, $edges] = linear([['id' => 'hr_approval', 'type' => 'approval', 'name' => 'HR Approval', 'config' => ['mode' => 'single', 'approver' => ['type' => 'user', 'user_id' => $this->checker->id]]]]);
    $workflow = publishWorkflow($nodes, $edges, ['name' => 'Data Upload Approval', 'trigger_event' => 'import.validated', 'subject_type' => EmployeeImport::class]);
    $admin = tenantUser($this->tenant, ['workflow.view', 'workflow.update', 'workflow.publish']);
    Livewire::actingAs($admin)->test(EditWorkflow::class, ['record' => $workflow->getRouteKey()])
        ->fillForm(['start_conditions' => $conditions])->call('save')->assertHasFormErrors(['start_conditions']);
    expect($workflow->refresh()->start_conditions ?? [])->toBe([]);

    // Saved before this check (as on production): the upload says why, starts no run, and Send names the reason.
    $workflow->update(['start_conditions' => $conditions]);
    $this->actingAs($this->maker);
    $import = igovGeo();
    expect(WorkflowInstance::query()->count())->toBe(0)
        ->and(ImportGovernance::waitingFor($import, $this->maker))->toBe('Workflow "Data Upload Approval" cannot take it: A data upload has no company, so "Company is …" never holds: remove it from Start only when (an upload is tested by Upload type) · Next: an admin fixes the workflow, then you send it for approval')
        ->and(fn () => ImportGovernance::sendForApproval($import, $this->maker))->toThrow(RuntimeException::class, 'Workflow "Data Upload Approval" cannot approve it: A data upload has no company');
    app(Workflows::class)->draft($workflow);
    expect(fn () => app(Workflows::class)->publish($workflow))->toThrow(WorkflowException::class, 'A data upload has no company');

    // An upload is tested by its own details (Upload type, rows): another type leaves it out, its own type takes it.
    expect(StartConditions::fieldSet('import.validated'))->toBe('upload')->and(StartConditions::fieldSet('leave.requested'))->toBe('employee')
        ->and(RuleConditionsSchema::optionsFor('type'))->toHaveKey(GeoLocationImports::TYPE);
    $workflow->update(['start_conditions' => [['field' => 'type', 'operator' => 'equals', 'value' => 'bank_accounts']]]);
    expect(fn () => ImportGovernance::sendForApproval($import, $this->maker))->toThrow(RuntimeException::class, 'its Start only when conditions leave this upload out');
    $workflow->update(['start_conditions' => [['field' => 'type', 'operator' => 'equals', 'value' => GeoLocationImports::TYPE]]]);
    expect(StartConditions::problems($workflow->start_conditions, 'import.validated'))->toBe([])
        ->and(RuleConditionsSchema::describe($workflow->start_conditions))->toBe('Upload type is '.ImportTypes::label(GeoLocationImports::TYPE));
    expect(ImportGovernance::waitingFor($import, $this->maker))->toBe('Not sent for approval · Next: you send it for approval')
        ->and(ImportGovernance::sendForApproval($import, $this->maker)->tasks()->first()->assignee_id)->toBe($this->checker->id);
});

it('says where each upload stands and with whom: you, the checker by name, who approved, rejected or discarded it', function () {
    $line = fn (EmployeeImport $import, $viewer = null) => UploadStanding::line($import->fresh(), $viewer ?? $this->maker);
    $staged = $this->geo->inspect($this->geo->register(tap(EmployeeImports::directory().'/'.uniqid().'.csv', fn ($p) => Storage::disk('local')->put($p, "Place,Lat\nHQ,1\n")), 'geo.csv', $this->maker));
    $own = igovGeo();
    expect($line($staged))->toBe('With you: columns to match')
        ->and($line($own))->toBe('Checked · Next: you import it')
        ->and($line($own, $this->checker))->toBe('Checked · Next: '.$this->maker->name.' imports it');

    // Maker-checker with an approver role: the role's holders by name (the uploader holds no such role: approvers do not upload).
    $role = Role::factory()->create(['name' => 'Data checker', 'slug' => 'data-checker']);
    $this->checker->roles()->attach($role);
    igovSet(['imports.approval_mode' => 'other_person', 'imports.approver_role' => 'data-checker']);
    $checked = igovGeo();
    expect($line($checked))->toBe('Waiting for '.$this->checker->name.' to approve (Inbox)')
        ->and(RecentUploads::statusDetail($checked->fresh()))->toBe('Waiting for '.$this->checker->name.' to approve (Inbox)');
    Livewire::actingAs($this->maker)->test(RecentUploads::class)->assertSee('Where it stands')->assertSee('Waiting for '.$this->checker->name.' to approve (Inbox)');

    $approved = $this->geo->approve($checked->fresh(), $this->checker->fresh(), 'Checked');
    expect($line($approved))->toStartWith('Approved by '.$this->checker->name.' on ')->toEndWith(' · Next: run it')
        ->and($line($this->geo->run($approved, $this->maker)))->toStartWith('Imported on ')->toEndWith(': 1 added');

    // Discarded: by whom and why, from the audit trail.
    $dropped = $this->geo->discard(igovGeo(), 'Wrong file');
    expect($line($dropped))->toBe('Discarded by you: Wrong file')
        ->and($line($dropped, $this->checker))->toBe('Discarded by '.$this->maker->name.': Wrong file');

    // Workflow approval: the step's approver by name; a rejection says who and why.
    igovSet(['imports.approval_mode' => 'workflow', 'imports.approver_role' => null]);
    [$nodes, $edges] = linear([['id' => 'approve', 'type' => 'approval', 'name' => 'Upload approval', 'config' => ['mode' => 'single', 'approver' => ['type' => 'role', 'role_id' => $role->id]]]]);
    publishWorkflow($nodes, $edges, ['name' => 'Upload approval', 'trigger_event' => 'import.validated', 'subject_type' => EmployeeImport::class]);
    $flow = igovGeo();
    expect($line($flow))->toStartWith('Waiting for ')->toContain(' · Upload approval · since ');
    app(WorkflowEngine::class)->completeTask(ImportGovernance::openWorkflow($flow)->tasks()->first(), 'rejected', 'Wrong radius', $this->checker);
    expect($line($flow))->toBe('Rejected by '.$this->checker->name.': Wrong radius · Next: upload a corrected file')
        ->and($line($flow, $this->checker))->toBe('Rejected by you: Wrong radius · Next: upload a corrected file');
});

it('stops an approver of an upload type from uploading it, before the file and on the model, and says why', function () {
    $role = Role::factory()->create(['name' => 'Data checker', 'slug' => 'data-checker']);
    $this->checker->roles()->attach($role);
    igovSet(['imports.approval_mode' => 'other_person', 'imports.approver_role' => 'data-checker']);

    expect(ImportGovernance::uploadRefusalFor(GeoLocationImports::TYPE, $this->checker))->toBe('You approve Geo location uploads, so you cannot upload them: another person uploads, you approve.')
        ->and(ImportGovernance::uploadRefusalFor(GeoLocationImports::TYPE, $this->maker))->toBeNull();
    $this->actingAs($this->checker);
    expect(fn () => igovGeo())->toThrow(RuntimeException::class, 'so you cannot upload them');
    expect(EmployeeImport::query()->count())->toBe(0);

    // Data import says so on the first step and goes no further.
    Livewire::actingAs($this->checker)->test(DataImport::class, ['process' => 'time_office.geo_locations'])->assertOk()
        ->assertSee('so you cannot upload them')->call('toPrepare')->assertNotified('Not allowed')->assertSet('step', 2);

    // Under workflow approval: whoever the published workflow's approval step names.
    igovSet(['imports.approval_mode' => 'workflow', 'imports.approver_role' => null]);
    expect(ImportGovernance::uploadRefusalFor(GeoLocationImports::TYPE, $this->checker))->toBeNull();
    [$nodes, $edges] = linear([['id' => 'approve', 'type' => 'approval', 'name' => 'Upload approval', 'config' => ['mode' => 'single', 'approver' => ['type' => 'user', 'user_id' => $this->checker->id]]]]);
    publishWorkflow($nodes, $edges, ['name' => 'Upload approval', 'trigger_event' => 'import.validated', 'subject_type' => EmployeeImport::class]);
    expect(ImportGovernance::uploadRefusalFor(GeoLocationImports::TYPE, $this->checker))->not->toBeNull()
        ->and(ImportGovernance::uploadRefusalFor(GeoLocationImports::TYPE, $this->maker))->toBeNull();
    $this->actingAs($this->maker);
    $sent = igovGeo();
    expect(ImportGovernance::openWorkflow($sent)->tasks()->first()->assignee_id)->toBe($this->checker->id);
});

it('lists an upload waiting for a person in the approver\'s Inbox; approving imports it, rejecting tells the uploader why', function () {
    igovSet(['imports.approval_mode' => 'other_person']);
    $import = igovGeo();
    $center = app(ApprovalCenter::class);
    $item = $center->find($this->checker, 'data_upload:'.$import->id);
    expect($item)->not->toBeNull()->and($item->decisionLabels['approve'])->toBe('Approve and import')->and($item->requestedBy)->toBe($this->maker->name)
        ->and($center->find($this->maker, 'data_upload:'.$import->id))->toBeNull()
        ->and($center->find(tenantUser($this->tenant, ['employee.view']), 'data_upload:'.$import->id))->toBeNull();

    $said = app(ApprovalDecisions::class)->decide($this->checker, 'data_upload:'.$import->id, 'approve');
    expect($said)->toStartWith('Approved and imported')->and($import->refresh()->status)->toBe('imported')->and($import->approved_by)->toBe($this->checker->id)
        ->and(GeoFence::query()->where('name', 'HQ')->exists())->toBeTrue()
        ->and($center->find($this->checker, 'data_upload:'.$import->id))->toBeNull();

    // Rejecting needs a reason, discards the upload and tells the uploader who and why.
    $wrong = igovGeo("Name,Latitude,Longitude\nPlant,19.07,72.87\n");
    expect(fn () => app(ApprovalDecisions::class)->decide($this->checker, 'data_upload:'.$wrong->id, 'reject'))->toThrow(InvalidArgumentException::class);
    app(ApprovalDecisions::class)->decide($this->checker, 'data_upload:'.$wrong->id, 'reject', 'Wrong plant');
    expect($wrong->refresh()->status)->toBe('discarded')
        ->and(UploadStanding::line($wrong, $this->maker))->toBe('Rejected by '.$this->checker->name.': Wrong plant · Next: upload a corrected file')
        ->and(NotificationDelivery::query()->where('user_id', $this->maker->id)->where('event', 'import.rejected')->exists())->toBeTrue();

    // The same from Recent uploads, for the approver only.
    $third = igovGeo("Name,Latitude,Longitude\nDepot,12.97,77.59\n");
    Livewire::actingAs($this->maker)->test(RecentUploads::class)
        ->assertActionHidden(TestAction::make('approve')->table($third))->assertActionHidden(TestAction::make('rejectUpload')->table($third));
    $this->actingAs($this->checker);
    Livewire::actingAs($this->checker)->test(RecentUploads::class)
        ->callAction(TestAction::make('approve')->table($third), ['audit_reason' => 'Checked'])->assertHasNoActionErrors();
    expect($third->refresh()->status)->toBe('imported');

    // Under a workflow, its run's own task is the Inbox item.
    igovSet(['imports.approval_mode' => 'workflow']);
    [$nodes, $edges] = linear([['id' => 'approve', 'type' => 'approval', 'name' => 'Upload approval', 'config' => ['mode' => 'single', 'approver' => ['type' => 'user', 'user_id' => $this->checker->id]]]]);
    publishWorkflow($nodes, $edges, ['name' => 'Upload approval', 'trigger_event' => 'import.validated', 'subject_type' => EmployeeImport::class]);
    $this->actingAs($this->maker);
    $flow = igovGeo("Name,Latitude,Longitude\nYard,13.08,80.27\n");
    expect($center->find($this->checker, 'data_upload:'.$flow->id))->toBeNull()->and(ImportGovernance::openWorkflow($flow))->not->toBeNull();
});

it('answers /up with the fingerprint of the release deploy.sh stamped, never the release itself', function () {
    config(['humiq.release' => 'abc1234 20261216T120000Z']);
    $this->get('/up')->assertOk()->assertHeader(ReleaseFingerprint::HEADER, substr(sha1('abc1234 20261216T120000Z'), 0, 12));
    $this->get('/health/live')->assertHeaderMissing(ReleaseFingerprint::HEADER);
    config(['humiq.release' => null]);
    $this->get('/up')->assertHeaderMissing(ReleaseFingerprint::HEADER);
});

it('downloads the file as uploaded and its result file, audited, only for people who may open the upload', function () {
    $import = $this->geo->run($this->geo->approve(igovGeo("Name,Latitude,Longitude\nHQ,28.6139,77.2090\nBad,95,77\n"), $this->maker, 'Go'), $this->maker);
    $downloads = app(ImportDownloads::class);

    [$name, $contents] = $downloads->original($import, $this->maker);
    expect($name)->toBe('geo.csv')->and($contents)->toContain('HQ,28.6139');
    [$resultName, $csv] = $downloads->results($import, $this->maker);
    expect($resultName)->toBe('geo-results.csv')
        ->and($csv)->toContain('Row,Name,Latitude,Longitude,Action,Status,Employee,"Errors / notes",Result')
        ->and($csv)->toContain('imported')->and($csv)->toContain('error');
    expect(AuditEvent::query()->withoutGlobalScopes()->where('action', AuditAction::Download->value)->where('entity_type', EmployeeImport::class)->where('entity_id', $import->id)->count())->toBe(2);

    $outsider = tenantUser($this->tenant, ['employee.import']);
    expect(fn () => $downloads->original($import, $outsider))->toThrow(AuthorizationException::class);
});

it('lists every upload type across modules on Recent uploads, month by month, as far as the viewer may see', function () {
    $geo = igovGeo();
    $other = EmployeeImport::query()->create(['type' => BankAccountImports::TYPE, 'original_name' => 'bank.csv', 'disk' => 'local', 'path' => 'x.csv', 'status' => 'validated', 'uploaded_by' => $this->checker->id]);
    $old = igovGeo();
    $old->forceFill(['created_at' => now()->subMonths(2)])->save();

    expect(ImportTypes::labels())->toHaveKeys(['employees', 'bank_accounts', 'punches', 'attendance_month', 'salaries', ...array_keys(RowImportTypes::TYPES)])
        ->and(ImportTypes::moduleLabel('salaries'))->toBe('Payroll')->and(ImportTypes::moduleLabel(GeoLocationImports::TYPE))->toBe('Time office')
        ->and(app(SetupCatalogue::class)->optionsFor(['type' => 'multiselect', 'options_from' => 'import_types']))->toBe(ImportTypes::labels());

    Livewire::actingAs($this->maker)->test(RecentUploads::class)->assertOk()
        ->assertCanSeeTableRecords([$geo])->assertCanNotSeeTableRecords([$other, $old])
        ->filterTable('month', now()->subMonths(2)->format('Y-m'))->assertCanSeeTableRecords([$old]);
    expect(RecentUploads::urlFor($geo))->toContain('time-office-uploads');

    // Someone who may not upload anything does not open the page.
    $this->actingAs(tenantUser($this->tenant, ['employee.view']));
    $this->get(RecentUploads::getUrl())->assertForbidden();
});

it('lists the import approval settings in Setup → Governance and validates them', function () {
    $admin = tenantUser($this->tenant, ['*']);
    $catalogue = app(SetupCatalogue::class);
    $changed = $catalogue->save('governance', [SetupCatalogue::field('imports.approval_mode') => 'other_person', SetupCatalogue::field('imports.approval_types') => [GeoLocationImports::TYPE]], 'Maker-checker for geo locations', $admin);
    expect($changed)->toEqualCanonicalizing(['imports.approval_mode', 'imports.approval_types'])
        ->and(fn () => $catalogue->save('governance', [SetupCatalogue::field('imports.approval_mode') => 'anyone'], 'x', $admin))->toThrow(RuntimeException::class, 'Choose a value')
        ->and(fn () => $catalogue->save('governance', [SetupCatalogue::field('imports.approval_types') => ['nothing']], 'x', $admin))->toThrow(RuntimeException::class, 'does not exist');
});
