<?php

use App\Domain\Compensation\Imports\SalaryImports;
use App\Domain\Compensation\Models\CompensationChange;
use App\Domain\Compensation\Models\CompensationCycle;
use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Compensation\Services\CompensationCycles;
use App\Domain\Compensation\Support\CompensationDuties;
use App\Domain\Compensation\Support\CycleProgress;
use App\Domain\Employment\Imports\EmployeeImport;
use App\Domain\Employment\Imports\EmployeeImports;
use App\Domain\Employment\Imports\Workbooks\WorkbookCatalogue;
use App\Domain\Experience\Services\ApprovalCenter;
use App\Domain\Experience\Services\RequestTimeline;
use App\Domain\Experience\Services\WorkInbox;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Platform\Services\SettingsRepository;
use App\Filament\Pages\RecentUploads;
use App\Filament\Pages\SalaryStructureRegister;
use App\Filament\Pages\SetupCentre;
use App\Filament\Resources\CompensationCycles\CompensationCycleResource;
use App\Filament\Resources\SalaryImports\Pages\ViewSalaryImport;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';

/*
 * Owner, 2026-12-10: "the uploader cannot see to whom it is pending … it is not showing in the approver's inbox … need clear
 * transparency: what is pending, at whom, since when, and the timeline". Every upload is sent for review as it runs, and the
 * upload, the cycle, the approver's inbox and the employee's pay changes tell the same story (CycleProgress).
 */

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local']);
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->company = payrollCompany();
    $this->uploader = tenantUser($this->tenant, ['compensation.cycles', 'compensation.propose', 'compensation.review', 'compensation.approve', 'compensation.execute', 'compensation.view'], ['name' => 'Uma Uploader']);
    $this->reviewer = tenantUser($this->tenant, ['compensation.review', 'compensation.approve', 'compensation.execute', 'compensation.view'], ['name' => 'Shivangi Rajawat']);
    $this->approver = tenantUser($this->tenant, ['compensation.approve', 'compensation.view'], ['name' => 'Arun Approver']);
    $this->actingAs($this->uploader);
    $this->employee = employeeWithUser(null, ['task.view']);
    forceLifecycle($this->employee, LifecycleState::Active, ['joining_date' => '2025-01-01']);
    $this->upload = function (): EmployeeImport {
        $imports = app(SalaryImports::class);
        $path = EmployeeImports::directory().'/'.uniqid().'.csv';
        Storage::disk('local')->put($path, "Employee code,Salary structure,Annual CTC,Effective from,CONV\n{$this->employee->employee_code},STANDARD,600000,2026-10-01,1600\n");
        $import = $imports->inspect($imports->register($path, 'consultants.csv', $this->uploader));

        return $imports->run($imports->approve($imports->validate($imports->map($import, $import->mapping)), $this->uploader, 'Consultants'), $this->uploader);
    };
    $this->toDraft = function (CompensationCycle $cycle): CompensationCycle {
        // An upload run before uploads sent themselves for review.
        CompensationCycle::query()->whereKey($cycle->id)->update(['status' => 'draft', 'submitted_at' => null]);
        CompensationChange::query()->withoutGlobalScope(AccessScope::class)->where('compensation_cycle_id', $cycle->id)->update(['status' => 'draft', 'submitted_at' => null]);

        return $cycle->refresh();
    };
});

it('tells what an uploaded cycle waits for, with whom and since when, and every step so far', function () {
    $cycle = CycleProgress::ofImport(($this->upload)())->sole();
    $p = CycleProgress::of($cycle);

    expect($cycle->status)->toBe('submitted')
        ->and($p['stage'])->toBe('Waiting for review')->and($p['open'])->toBeTrue()
        ->and($p['waiting'])->toContain('Shivangi Rajawat')->not->toContain('Uma Uploader')->not->toContain('Arun Approver')
        ->and($p['not_with'])->toBe(['Uma Uploader (uploaded it)'])
        ->and($p['since']->toDateTimeString())->toBe('2026-09-21 09:00:00')
        ->and(CycleProgress::line($cycle))->toBe('Waiting for review · Shivangi Rajawat · since 21 Sep 2026, 09:00')
        ->and(collect(CycleProgress::timeline($cycle))->map(fn ($e) => $e['title'].' — '.$e['by'])->all())
        ->toBe(['Uploaded: 1 employee — Uma Uploader', 'Sent for review — Uma Uploader']);

    // Four people: whoever reviewed may not approve too, so the cycle now waits with someone else.
    $this->travelTo('2026-09-22 11:30:00');
    app(CompensationCycles::class)->review($cycle->refresh(), $this->reviewer);
    $p = CycleProgress::of($cycle->refresh());
    expect($p['stage'])->toBe('Waiting for approval')->and($p['waiting'])->toBe(['Arun Approver'])
        ->and($p['not_with'])->toBe(['Shivangi Rajawat (reviewed it)', 'Uma Uploader (uploaded it)'])
        ->and($p['since']->toDateTimeString())->toBe('2026-09-22 11:30:00')
        ->and(collect(CycleProgress::timeline($cycle))->pluck('title')->last())->toBe('Reviewed');
});

it('names the one other person at every step when the organisation asks for two', function () {
    app(SettingsRepository::class)->set(CompensationDuties::SETTING, 2);
    $cycle = CycleProgress::ofImport(($this->upload)())->sole();
    expect(CycleProgress::stage($cycle))->toBe('Waiting for approval')->and(CycleProgress::of($cycle)['waiting'])->toContain('Shivangi Rajawat');

    app(CompensationCycles::class)->review($cycle->refresh(), $this->reviewer);
    expect(CycleProgress::of($cycle->refresh())['waiting'])->toContain('Shivangi Rajawat')->not->toContain('Uma Uploader');
});

it('ends the story with the decision and its reason', function () {
    $cycle = CycleProgress::ofImport(($this->upload)())->sole();
    app(CompensationCycles::class)->reject($cycle->refresh(), $this->reviewer, 'Wrong file');

    $p = CycleProgress::of($cycle->refresh());
    $last = collect(CycleProgress::timeline($cycle))->last();
    expect($p['open'])->toBeFalse()->and($p['stage'])->toBe('Rejected')->and($p['waiting'])->toBe([])
        ->and($last['title'])->toBe('Rejected')->and($last['by'])->toBe('Shivangi Rajawat')->and($last['note'])->toBe('Wrong file')
        ->and(CycleProgress::line($cycle))->not->toContain('since');
});

it('shows the approver whom the cycle waits with, since when, and its steps in the inbox trail', function () {
    $cycle = CycleProgress::ofImport(($this->upload)())->sole();
    $item = app(ApprovalCenter::class)->find($this->reviewer, 'compensation_cycle:'.$cycle->id);
    expect($item)->not->toBeNull()->and($item->facts)->toContain('Waiting for review since 21 Sep 2026, 09:00');

    $trail = app(RequestTimeline::class)->forItem($this->reviewer, $item);
    expect($trail['pending'])->toBeTrue()->and($trail['waiting'])->toContain('Shivangi Rajawat')
        ->and(collect($trail['entries'])->pluck('title')->all())->toBe(['Uploaded: 1 employee', 'Sent for review']);

    $html = view('filament.partials.request-chrome.timeline', ['trail' => $trail, 'fallback' => null])->render();
    expect($html)->toContain('Waiting with:')->toContain('Shivangi Rajawat')->toContain('since 21 Sep 2026, 09:00')->toContain('Uploaded: 1 employee')
        ->toContain('data-cannot-act')->toContain('Uma Uploader (uploaded it)');
});

it('tells the uploader in My work whom the upload waits with', function () {
    $cycle = CycleProgress::ofImport(($this->upload)())->sole();
    $row = app(WorkInbox::class)->for($this->uploader)['waiting']->firstWhere('key', 'mine-cycle:'.$cycle->id);

    expect($row)->not->toBeNull()->and($row['detail'])->toContain('Waiting for review')->toContain('Shivangi Rajawat');
});

it('shows the pay changes on the upload page, and lets an upload left in draft be sent for review from there', function () {
    $import = ($this->upload)();
    $cycle = CycleProgress::ofImport($import)->sole();

    Livewire::test(ViewSalaryImport::class, ['record' => $import->getRouteKey()])->assertOk()
        ->assertSee('Pay changes')->assertSee($cycle->code)->assertSee('Waiting for review')->assertSee('Shivangi Rajawat')->assertSee('Sent for review')
        ->assertActionVisible('openCycle')->assertActionHidden('submitCycles');
    expect(RecentUploads::statusDetail($import))->toBe('Pay changes: Waiting for review · Shivangi Rajawat · since 21 Sep 2026, 09:00');

    ($this->toDraft)($cycle);
    expect(app(ApprovalCenter::class)->find($this->reviewer, 'compensation_cycle:'.$cycle->id))->toBeNull();
    Livewire::test(ViewSalaryImport::class, ['record' => $import->getRouteKey()])
        ->assertSee('Not sent for review')
        ->assertActionVisible('submitCycles')->callAction('submitCycles')->assertHasNoActionErrors();

    expect($cycle->refresh()->status)->toBe('submitted')
        ->and(app(ApprovalCenter::class)->find($this->reviewer, 'compensation_cycle:'.$cycle->id))->not->toBeNull();

    // Only the uploader sends their own upload.
    ($this->toDraft)($cycle);
    $this->actingAs($this->reviewer);
    expect(CycleProgress::of($cycle->refresh())['waiting'])->toBe(['Uma Uploader']);
});

it('finds the cycles of the sheets of a workbook upload', function () {
    $sheet = ($this->upload)();
    $cycle = CycleProgress::ofImport($sheet)->sole();
    $workbook = EmployeeImport::query()->create(collect($sheet->getAttributes())->only(['tenant_id', 'source', 'original_name', 'disk', 'path', 'status', 'uploaded_by'])->all()
        + ['type' => WorkbookCatalogue::TYPE_PREFIX.'payroll', 'options' => []]);
    $sheet->forceFill(['parent_id' => $workbook->id])->save();

    expect(CycleProgress::ofImport($workbook->refresh())->pluck('id')->all())->toBe([$cycle->id])
        ->and(RecentUploads::statusDetail($workbook))->toStartWith('Pay changes: Waiting for review · Shivangi Rajawat');
});

it('names the cycle and where it stands beside the employee\'s pay change, on the cycle page and in the salary register', function () {
    $cycle = CycleProgress::ofImport(($this->upload)())->sole();
    $change = CompensationChange::query()->withoutGlobalScope(AccessScope::class)->with('cycle')->where('compensation_cycle_id', $cycle->id)->sole();

    expect(CycleProgress::lineOfChange($change->cycle))->toBe('In '.$cycle->code.' · Waiting for review · Shivangi Rajawat · since 21 Sep 2026, 09:00')
        ->and(CycleProgress::lineOfChange(null))->toBeNull();

    $this->get(CompensationCycleResource::getUrl('view', ['record' => $cycle]))->assertOk()
        ->assertSee('Where it stands')->assertSee('Shivangi Rajawat')->assertSee('Uploaded: 1 employee');

    Livewire::test(SalaryStructureRegister::class)->assertOk()->assertSee('In '.$cycle->code.' · Waiting for review');
});

it('keeps the reason an upload could not be sent for review, on its timeline, on deploy and from the upload page', function () {
    $import = ($this->upload)();
    $cycle = ($this->toDraft)(CycleProgress::ofImport($import)->sole());
    SalaryStructure::query()->where('code', 'STANDARD')->update(['status' => 'inactive']);

    $this->artisan('humiq:compensation:submit-draft-uploads')->expectsOutputToContain('not submitted: The salary structure is not active.')->assertSuccessful();
    actAsTenant($this->tenant);
    $this->actingAs($this->uploader);
    $last = collect(CycleProgress::timeline($cycle->refresh()))->last();
    expect($cycle->status)->toBe('draft')->and(CycleProgress::stage($cycle))->toBe('Not sent for review')
        ->and($last['title'])->toBe('Could not be sent for review')->and($last['note'])->toBe('The salary structure is not active.')->and($last['by'])->toBe('Uma Uploader');

    Livewire::test(ViewSalaryImport::class, ['record' => $import->getRouteKey()])
        ->assertSee('Could not be sent for review')->assertSee('The salary structure is not active.')
        ->callAction('submitCycles')->assertNotified('Not allowed');
    expect($cycle->refresh()->status)->toBe('draft');

    SalaryStructure::query()->where('code', 'STANDARD')->update(['status' => 'active']);
    Livewire::test(ViewSalaryImport::class, ['record' => $import->getRouteKey()])->callAction('submitCycles')->assertNotified('Sent for review');
    expect($cycle->refresh()->status)->toBe('submitted');
});

it('opens Setup scrolled to the setting a link names', function () {
    $this->actingAs(tenantUser($this->tenant, ['settings.view', 'settings.update']));

    $this->get(SetupCentre::getUrl(['module' => 'payroll', 'setting' => CompensationDuties::SETTING]))->assertOk()
        ->assertSee('id="setup-settings"', false)->assertSee('scrollIntoView', false)->assertSee('People needed to change pay');
    $this->get(SetupCentre::getUrl(['module' => 'payroll']))->assertOk()->assertDontSee('scrollIntoView', false);
});
