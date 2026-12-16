<?php

use App\Domain\Documents\Models\DocumentType;
use App\Domain\Documents\Services\Documents;
use App\Domain\Employment\Actions\ConfirmJoiningAction;
use App\Domain\Employment\Actions\CreatePreEmployeeAction;
use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Employment\Exceptions\JoiningNotReady;
use App\Domain\Employment\Imports\EmployeeImport;
use App\Domain\Employment\Imports\EmployeeImports;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Services\JoiningReadiness;
use App\Domain\Integration\Models\IntegrationSystem;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Designation;
use App\Domain\Organisation\Models\Location;
use App\Domain\Platform\Services\FeatureFlags;
use App\Domain\Platform\Services\SettingsRepository;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/*
 * RecruitmentEdge integration closure, section 5: HumIQ's own intake works with no recruitment system at all, and the
 * three channels (hire form, bulk upload, recruitment hand-over) meet the same joining rule. RMS is optional.
 */

beforeEach(function () {
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local']);
    $this->travelTo('2026-12-14 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    app(FeatureFlags::class)->setForTenant($this->tenant, EmployeeImports::FEATURE, true, platformAdmin(), 'Data migration agreed');
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->checker = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    $this->company = Company::factory()->create(['code' => 'ALPHA']);
    Location::factory()->create(['company_id' => $this->company->id, 'code' => 'DEL', 'name' => 'Delhi']);
    Department::factory()->create(['company_id' => $this->company->id, 'code' => 'ENG', 'name' => 'Engineering']);
    Designation::factory()->create(['code' => 'SE', 'name' => 'Software Engineer']);
    $this->pan = DocumentType::query()->where('code', 'PAN')->firstOrFail();
    DocumentType::query()->where('mandatory_for_onboarding', true)->where('id', '!=', $this->pan->id)->update(['mandatory_for_onboarding' => false]);
    $this->pan->update(['mandatory_for_onboarding' => true]);
    app(SettingsRepository::class)->set(JoiningReadiness::SETTING_VERIFIED, true, 'Verified documents first');
});

/** A joiner through the bulk upload pipeline, exactly as HR runs it (upload, check, approve, import). */
function uploadedJoiner(string $email, string $doj): Employee
{
    $path = EmployeeImports::directory().'/'.uniqid().'.csv';
    Storage::disk('local')->put($path, "First Name,Last Name,Email,DOJ,Company Code,Location Code,Department Code,Designation Code\n"
        ."Vikram,Sen,{$email},{$doj},ALPHA,DEL,ENG,SE\n");
    $imports = app(EmployeeImports::class);
    $import = $imports->inspect($imports->register($path, 'joiners.csv', auth()->user()));
    $import = $imports->validate($imports->map($import, $import->mapping + ['Email' => 'employee.work_email']));
    expect($import->error_count)->toBe(0);
    $import = $imports->run($imports->approve($import, test()->hr, 'January joiners'), test()->hr);
    expect($import)->toBeInstanceOf(EmployeeImport::class)->and($import->status)->toBe('imported');

    return Employee::query()->where('work_email', $email)->firstOrFail();
}

function channelPdf(): UploadedFile
{
    return UploadedFile::fake()->create('pan.pdf', 20, 'application/pdf');
}

it('takes joiners through the hire form and the bulk upload with no recruitment system connected', function () {
    expect(IntegrationSystem::query()->count())->toBe(0);

    $manual = app(HireEmployeeAction::class)->handle(['first_name' => 'Asha', 'last_name' => 'Rao'], ['joining_date' => '2026-12-21'], ['company_id' => $this->company->id]);
    $uploaded = uploadedJoiner('vikram@alpha.test', '2026-12-21');

    foreach ([$manual, $uploaded] as $joiner) {
        // A future joining date makes an upcoming joiner, never an employee.
        expect($joiner->refresh()->lifecycle_state)->toBe(LifecycleState::Preboarding)
            ->and(fn () => app(ConfirmJoiningAction::class)->handle($joiner->refresh(), '2026-12-14'))->toThrow(JoiningNotReady::class, 'must be verified before joining: PAN card');

        $document = app(Documents::class)->store($joiner->refresh(), channelPdf(), $this->pan);
        app(Documents::class)->review($document, true, 'Matches', $this->checker);
        expect(app(ConfirmJoiningAction::class)->handle($joiner->refresh(), '2026-12-14')->lifecycle_state)->toBe(LifecycleState::Probation);
    }

    expect($manual->refresh()->source)->not->toBe('rms')->and($uploaded->refresh()->source)->toBe('import')
        ->and(IntegrationSystem::query()->count())->toBe(0);
});

it('holds all three channels at the same joining rule, and a recruitment hand-over never arrives as an employee', function () {
    $manual = app(HireEmployeeAction::class)->handle(['first_name' => 'Asha', 'last_name' => 'Rao'], ['joining_date' => '2026-12-21'], ['company_id' => $this->company->id]);
    $uploaded = uploadedJoiner('vikram@alpha.test', '2026-12-21');
    $handedOver = app(CreatePreEmployeeAction::class)->handle([
        'person' => ['first_name' => 'Meera', 'last_name' => 'Iyer'],
        'offer' => ['external_reference' => 'OFR-1', 'expected_joining_date' => '2026-12-21'],
        'position_ids' => ['company_id' => $this->company->id],
        'source' => 'rms',
    ], 'Recruitment hand-over');

    expect($handedOver->lifecycle_state)->not->toBeIn([LifecycleState::Joined, LifecycleState::Probation, LifecycleState::Confirmed]);

    $refusals = [];
    foreach (['manual' => $manual, 'upload' => $uploaded, 'rms' => $handedOver] as $channel => $joiner) {
        try {
            app(ConfirmJoiningAction::class)->handle($joiner->refresh(), '2026-12-14');
        } catch (JoiningNotReady $e) {
            $refusals[$channel] = $e->getMessage();
        }
    }
    expect($refusals)->toHaveCount(3)->and(array_unique($refusals))->toHaveCount(1);

    // A document the recruitment system says it verified is still HumIQ's to verify.
    $document = app(Documents::class)->store($handedOver->refresh(), channelPdf(), $this->pan, uploadComment: 'Verified in RecruitmentEdge', origin: ['source' => 'rms', 'reference' => 'DOC-1']);
    expect($document->status)->not->toBe('verified')
        ->and(fn () => app(ConfirmJoiningAction::class)->handle($handedOver->refresh(), '2026-12-14'))->toThrow(JoiningNotReady::class, 'must be verified before joining');

    app(Documents::class)->review($document, true, 'Original seen', $this->checker);
    expect(app(ConfirmJoiningAction::class)->handle($handedOver->refresh(), '2026-12-14')->lifecycle_state)->toBe(LifecycleState::Probation);
});

it('has no database connection to the recruitment system: the integration is HTTP and signed events only', function () {
    $connections = array_keys(config('database.connections'));
    expect(collect($connections)->filter(fn (string $name) => preg_match('~rms|recruit|fynnrct~i', $name)))->toBeEmpty();

    $offenders = collect(File::allFiles(app_path()))
        ->filter(fn ($file) => preg_match('~DB::connection\(\s*[\'"](?:rms|recruit)|fynnrctdb~i', $file->getContents()))
        ->map(fn ($file) => $file->getRelativePathname())->values()->all();
    expect($offenders)->toBe([]);
});
