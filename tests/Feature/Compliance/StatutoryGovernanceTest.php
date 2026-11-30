<?php

use App\Domain\Compliance\Models\ComplianceRule;
use App\Domain\Compliance\Models\StateLevyChange;
use App\Domain\Compliance\Services\ComplianceRules;
use App\Domain\Compliance\Services\RuleVerifications;
use App\Domain\Compliance\Services\StateLevyChanges;
use App\Domain\Payroll\Support\CodeWages;
use App\Domain\Website\Support\CalculatorRules;
use App\Filament\Pages\StatePtLwf;
use App\Filament\Resources\ComplianceRules\Pages\ListComplianceRules;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';

/*
| 2026-11-29 statutory audit: the controls around statutory rule versions — pack synchronisation (idempotent,
| insert-only, never over a version published on screen), publication races, no bypass of the platform-only actions
| through Livewire, forms that change nothing until confirmed, enforcement in production, the website cache, the release
| default of the wage definition, and the new migrations' rollback.
*/

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-11-29 09:00:00');
    syncComplianceRules();
    $this->workflow = app(RuleVerifications::class);
    $this->admin = platformAdmin();
    $this->bypass = fn (callable $fn) => app(TenantContext::class)->bypass($fn);
    $this->esi = app(ComplianceRules::class)->resolve('ESI', today());   // the version in force
    $this->v = (int) $this->esi->version;
});

/** A throwaway copy of database/data/compliance, used as the database path, so a test can change a pack safely. */
function scratchPacks(): string
{
    $root = storage_path('framework/testing/packs-'.uniqid());
    File::copyDirectory(database_path('data/compliance'), $root.'/data/compliance');
    app()->useDatabasePath($root);

    return $root;
}

it('synchronises the packs idempotently and never touches a version published on screen', function () {
    $count = ComplianceRule::query()->count();
    $checksums = ComplianceRule::query()->pluck('checksum', 'id')->all();
    syncComplianceRules();
    expect(ComplianceRule::query()->count())->toBe($count)
        ->and(ComplianceRule::query()->pluck('checksum', 'id')->all())->toBe($checksums);

    $v2 = ($this->bypass)(fn () => $this->workflow->publishLawChange($this->esi, ['wage_ceiling' => 25000] + $this->esi->payload(), '2027-04-01', 'Ceiling raised', $this->admin));
    syncComplianceRules();
    expect($v2->fresh()->checksum)->toBe($v2->checksum)->and($v2->fresh()->checksumIntact())->toBeTrue();

    // A later release whose pack reuses ESI v2: refused, naming the next free number; nothing is overwritten.
    $root = scratchPacks();
    try {
        $pack = $root.'/data/compliance/in.php';
        $next = $this->v + 1;
        File::put($pack, preg_replace('/\];\s*$/', "    ['code' => 'ESI', 'state' => null, 'name' => 'Employees State Insurance', 'version' => {$next}, 'effective_from' => '2027-01-01', 'parameters' => ['employee_rate' => 0.0075, 'employer_rate' => 0.0325, 'wage_ceiling' => 30000, 'round' => 'ceil', 'contribution_periods' => [[4, 9], [10, 3]]]],\n];\n", File::get($pack)));
        expect(fn () => ($this->bypass)(fn () => app(ComplianceRules::class)->sync()))->toThrow(RuntimeException::class, 'was published on the Compliance rules screen. Number the pack entry '.($next + 1));
        expect($v2->fresh()->param('wage_ceiling'))->toBe(25000);

        // An unknown status is refused too; rerun with a sound pack completes.
        File::put($pack, str_replace("'version' => {$next}, 'effective_from' => '2027-01-01'", "'version' => ".($next + 1).", 'status' => 'bogus', 'effective_from' => '2027-06-01'", File::get($pack)));
        expect(fn () => ($this->bypass)(fn () => app(ComplianceRules::class)->sync()))->toThrow(RuntimeException::class, 'unknown status bogus');
        File::put($pack, str_replace("'status' => 'bogus', ", '', File::get($pack)));
        ($this->bypass)(fn () => app(ComplianceRules::class)->sync());
        expect(ComplianceRule::query()->where('code', 'ESI')->pluck('version')->sort()->values()->all())->toBe(range(1, $next + 1));
    } finally {
        app()->useDatabasePath(base_path('database'));
        File::deleteDirectory($root);
    }
});

it('refuses, in plain words, a version two administrators publish at the same moment', function () {
    // The other administrator's version 2 lands between this one's numbering and its insert.
    ComplianceRule::creating(function (ComplianceRule $rule) {
        static $once = false;
        if (! $once && $rule->code === 'ESI' && $rule->version === $this->v + 1) {
            $once = true;
            DB::table('compliance_rules')->insert(['jurisdiction' => 'IN', 'country' => 'IN', 'code' => 'ESI', 'state' => null, 'state_key' => '', 'name' => 'Other', 'version' => $this->v + 1,
                'effective_from' => '2027-05-01', 'parameters' => json_encode($rule->parameters), 'status' => 'active', 'verification_status' => 'draft', 'checksum' => str_repeat('0', 64), 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    expect(fn () => ($this->bypass)(fn () => $this->workflow->publishLawChange($this->esi, ['wage_ceiling' => 25000] + $this->esi->payload(), '2027-04-01', 'Ceiling raised', $this->admin)))
        ->toThrow(RuntimeException::class, 'published at the same moment');
    // Nothing half-saved: this publication left no version, history or audit row behind.
    expect(ComplianceRule::query()->where('code', 'ESI')->where('version', $this->v + 1)->where('name', '!=', 'Other')->exists())->toBeFalse();
});

it('changes nothing when a form is opened or cancelled, and lets no one but a platform administrator act through Livewire', function () {
    Filament::getPanel('admin')->boot();
    $before = [ComplianceRule::query()->count(), StateLevyChange::query()->count()];
    $status = $this->esi->verification_status;

    // A platform administrator opening and closing the forms saves nothing.
    $this->actingAs($this->admin);
    Livewire::test(ListComplianceRules::class)->mountAction(TestAction::make('lawChange')->table($this->esi))->unmountAction()
        ->mountAction(TestAction::make('publishCorrection')->table($this->esi))->unmountAction()
        ->mountAction('addStateRule')->unmountAction();
    Livewire::test(StatePtLwf::class)->mountAction(TestAction::make('change')->table('OD'))->unmountAction();
    expect([ComplianceRule::query()->count(), StateLevyChange::query()->count()])->toBe($before);

    // An organisation's own super administrator (every permission) cannot reach them, even by calling them directly.
    $tenant = provisionTenant();
    actAsTenant($tenant);
    $this->actingAs(tenantUser($tenant, ['*']));
    $attempt = function (callable $call) {
        try {
            $call();
        } catch (Throwable) {
            // Refused one way or another: what matters is that nothing was saved.
        }
    };
    $attempt(fn () => Livewire::test(ListComplianceRules::class)->callAction(TestAction::make('lawChange')->table($this->esi), ['effective_from' => '2027-04-01', 'reason' => 'x', 'name' => 'x', 'timing' => 'now', 'params.wage_ceiling' => 30000]));
    $attempt(fn () => Livewire::test(ListComplianceRules::class)->callAction(TestAction::make('publishCorrection')->table($this->esi), ['effective_from' => '2019-07-01', 'reason' => 'x']));
    $attempt(fn () => Livewire::test(ListComplianceRules::class)->callAction('addStateRule', ['code' => 'PT', 'state' => 'UP', 'effective_from' => '2027-01-01', 'reason' => 'x', 'name' => 'x']));
    $attempt(fn () => Livewire::test(ListComplianceRules::class)->callAction(TestAction::make('verify')->table($this->esi), ['notes' => 'x']));
    $attempt(fn () => Livewire::test(StatePtLwf::class)->callAction(TestAction::make('change')->table('OD'), ['pt' => true, 'lwf' => true, 'effective_from' => '2027-04-01', 'reason' => 'x']));
    expect([ComplianceRule::query()->count(), StateLevyChange::query()->count()])->toBe($before)
        ->and($this->esi->fresh()->verification_status)->toBe($status);

    // And the services refuse them whoever calls.
    $member = tenantUser($tenant, ['*']);
    expect(fn () => $this->workflow->publishLawChange($this->esi, ['wage_ceiling' => 30000] + $this->esi->payload(), '2027-04-01', 'x', $member))->toThrow(RuntimeException::class, 'platform administrators')
        ->and(fn () => $this->workflow->publishStateRule('PT', 'UP', ['slabs' => [[null, 200]]], '2027-01-01', 'x', 'x', $member))->toThrow(RuntimeException::class, 'platform administrators')
        ->and(fn () => $this->workflow->publishCorrection($this->esi, $this->esi->payload(), '2019-07-01', null, 'x', $member))->toThrow(RuntimeException::class, 'platform administrators')
        ->and(fn () => app(StateLevyChanges::class)->record('OD', 'PT', true, '2027-04-01', 'x', null, $member))->toThrow(RuntimeException::class, 'platform administrators');
});

it('keeps verified-rule enforcement on in production whatever the configuration says', function () {
    config(['peopleos.payroll.enforce_verified_rules' => false]);
    expect(ComplianceRules::enforced())->toBeFalse();
    app()->detectEnvironment(fn () => 'production');
    try {
        expect(ComplianceRules::enforced())->toBeTrue();
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
});

it('refreshes the website calculator on every change: correction, rejection, verification, state levy and sync', function () {
    expect(CalculatorRules::value('esi_ceiling'))->toBe(21000);

    $corrected = ($this->bypass)(fn () => $this->workflow->publishCorrection($this->esi, ['wage_ceiling' => 22000] + $this->esi->payload(), '2019-07-01', null, 'Test correction', $this->admin));
    expect(CalculatorRules::value('esi_ceiling'))->toBe(22000);
    ($this->bypass)(fn () => $this->workflow->reject($corrected, platformAdmin(), 'Not supported by the gazette'));
    expect(CalculatorRules::value('esi_ceiling'))->toBe(21000);

    expect(CalculatorRules::states()['OD']['pt'])->toBeFalse();
    $change = ($this->bypass)(fn () => app(StateLevyChanges::class)->record('OD', 'PT', true, '2026-11-01', 'Re-enacted', null, $this->admin));
    expect(CalculatorRules::states()['OD']['pt'])->toBeFalse();   // waiting for the second administrator
    ($this->bypass)(fn () => app(StateLevyChanges::class)->verify($change, platformAdmin(), 'Checked'));
    expect(CalculatorRules::states()['OD']['pt'])->toBeNull();

    cache()->put('website.calculator.ctc.'.today()->toDateString(), ['esi_ceiling' => 1], 3600);
    syncComplianceRules();
    expect(CalculatorRules::value('esi_ceiling'))->toBe(21000);
});

it('lets the release default of the wage definition apply only until the rule packs are loaded', function () {
    config(['peopleos.payroll.code_wages.share' => 40, 'peopleos.payroll.code_wages.core' => ['basic']]);
    app(ComplianceRules::class)->forget();

    expect(CodeWages::share('2026-11-29'))->toBe(0.5)
        ->and(CodeWages::core('2026-11-29'))->toBe(['basic', 'da', 'retaining'])
        ->and(CodeWages::definition('2026-11-29')['rule'])->toBe('Wages under the Labour Codes v1');
});

it('rolls the two new migrations back and forward cleanly, keeping the data shape', function () {
    // Through the migrator's own loader (a migration file is required once per process).
    $migrator = app('migrator');
    $resolve = fn (string $file) => (new ReflectionMethod($migrator, 'resolvePath'))->invoke($migrator, database_path("migrations/{$file}.php"));
    $levies = $resolve('2027_02_12_100001_create_compliance_state_levies_table');
    $columns = $resolve('2027_02_11_100001_add_lwf_and_gratuity_statutory_columns');
    $verification = $resolve('2027_02_12_100002_add_verification_to_compliance_state_levies');
    $disability = $resolve('2027_02_12_100003_add_esi_disability_to_employee_statutory_details');

    $disability->down();
    $verification->down();
    expect(Schema::hasColumn('compliance_state_levies', 'status'))->toBeFalse()->and(Schema::hasColumn('employee_statutory_details', 'disability_category'))->toBeFalse();
    $levies->down();
    $columns->down();
    expect(Schema::hasTable('compliance_state_levies'))->toBeFalse()
        ->and(Schema::hasColumn('employee_statutory_details', 'lwf_applicable'))->toBeFalse()
        ->and(Schema::hasColumn('company_statutory_profiles', 'gratuity_in_ctc'))->toBeFalse();

    $columns->up();
    $levies->up();
    $verification->up();
    $disability->up();
    $columns->up(); // repeatable
    $levies->up();
    $verification->up();
    $disability->up();
    expect(Schema::hasColumns('compliance_state_levies', ['status', 'verified_by', 'verified_at', 'verification_notes']))->toBeTrue()
        ->and(Schema::hasColumns('employee_statutory_details', ['disability_category', 'disability_from', 'esi_relief_from']))->toBeTrue();
    expect(Schema::hasTable('compliance_state_levies'))->toBeTrue()
        ->and(Schema::hasColumns('compliance_state_levies', ['state', 'levy', 'levied', 'effective_from', 'reason', 'source_url', 'created_by']))->toBeTrue()
        ->and(Schema::hasColumn('employee_statutory_details', 'lwf_applicable'))->toBeTrue()
        ->and(Schema::hasColumn('company_statutory_profiles', 'gratuity_in_ctc'))->toBeTrue();
});
