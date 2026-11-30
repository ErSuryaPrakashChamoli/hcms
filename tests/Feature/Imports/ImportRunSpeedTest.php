<?php

use App\Domain\Employment\Imports\EmployeeImport;
use App\Domain\Employment\Imports\EmployeeImports;
use App\Domain\Employment\Imports\ImportTypes;
use App\Domain\Employment\Imports\Workbooks\WorkbookCatalogue;
use App\Domain\Employment\Imports\Workbooks\WorkbookImports;
use App\Domain\Employment\Models\Employee;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Notifications\Models\NotificationRule;
use App\Domain\Notifications\Models\NotificationTemplate;
use App\Domain\Organisation\Models\Company;
use App\Domain\Platform\Services\FeatureFlags;
use App\Support\Database\RunMemo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/*
 * 2026-11-30 (owner: make the employee import faster). Each hire went through ~141 queries, a third of them reading the
 * same settings again (notification rules, policies, workflows, webhooks, the importer's roles) and building notification
 * context nobody listened for. A run now reads those settings once (RunMemo) and builds context only for a listening rule.
 */

beforeEach(function () {
    Storage::fake('local');
    config(['peopleos.documents.disk' => 'local', 'peopleos.imports.workbooks.queue' => false]);
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    app(FeatureFlags::class)->setForTenant($this->tenant, EmployeeImports::FEATURE, true, platformAdmin(), 'Data migration agreed');
    Company::factory()->create(['code' => 'SPD']);
});

/** An employees workbook of $n new hires, checked and approved. */
function approvedHiresWorkbook(int $n, $user): EmployeeImport
{
    $local = tempnam(sys_get_temp_dir(), 'spd').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($local);
    $writer->getCurrentSheet()->setName('Employees');
    $writer->addRow(Row::fromValues(['Employee code', 'First name', 'Last name', 'Joining date', 'Company code']));
    for ($i = 1; $i <= $n; $i++) {
        $writer->addRow(Row::fromValues(['SP'.$i, 'Hire'.$i, 'Speed', '2026-04-01', 'SPD']));
    }
    $writer->close();
    $path = EmployeeImports::directory().'/'.uniqid('spd').'.xlsx';
    Storage::disk('local')->put($path, fopen($local, 'rb'));
    @unlink($local);

    $service = app(WorkbookImports::class);
    $import = $service->check(ImportTypes::register(WorkbookCatalogue::type('employees'), $path, 'speed.xlsx', $user, ['mode' => 'new']));
    $service->approve($import->refresh(), $user, 'Joiners');

    return $import->refresh();
}

it('reads the settings every hire needs once per import run, and still notifies a listening rule', function () {
    $template = NotificationTemplate::create(['key' => 'joined', 'name' => 'Joined', 'subject' => '{{ employee.name }} joined', 'body' => 'Code {{ employee.code }}']);
    NotificationRule::create(['name' => 'Tell HR', 'event' => 'employee.joined', 'audience' => [['type' => 'user', 'user_id' => $this->hr->id]], 'channels' => ['in_app'], 'notification_template_id' => $template->id]);
    $import = approvedHiresWorkbook(10, $this->hr);

    $reads = [];
    DB::listen(function ($query) use (&$reads) {
        foreach (['notification_rules', 'policy_assignment_rules', 'webhook_endpoints', 'workflows', 'onboarding_templates', 'role_membership_rules'] as $table) {
            if (preg_match('/from [`"]'.$table.'[`"]/', $query->sql)) {
                $reads[$table] = ($reads[$table] ?? 0) + 1;
            }
        }
        if (preg_match('/select [`"]slug[`"] from [`"]roles[`"]/', $query->sql)) {
            $reads['actor roles'] = ($reads['actor roles'] ?? 0) + 1;
        }
    });
    app(WorkbookImports::class)->start($import, $this->hr);

    expect($import->refresh()->status)->toBe('imported')
        ->and(Employee::query()->where('employee_code', 'like', 'SP%')->count())->toBe(10);
    // A fixed handful per run (per event, policy type or trigger, and the workbook's own records around it), however
    // many people the file hires. Before, each was read two to eleven times per hire: 20 to 110 times here.
    foreach ($reads as $what => $count) {
        expect($count)->toBeLessThanOrEqual(8, "{$what} was read {$count} times for 10 hires");
    }
    // The rule that listens still gets its context: one message per hire, naming them.
    $sent = NotificationDelivery::query()->where('event', 'employee.joined')->pluck('subject');
    expect($sent)->toHaveCount(10)
        ->and($sent->sort()->first())->toBe('Hire1 Speed joined');
});

it('remembers settings only inside a run, per tenant, and forgets them when the run ends', function () {
    $reads = 0;
    $read = function () use (&$reads) {
        return RunMemo::remember('speed.test', function () use (&$reads) {
            return ++$reads;
        });
    };

    // Outside a run every call reads.
    expect($read())->toBe(1)->and($read())->toBe(2)->and(RunMemo::active())->toBeFalse();

    // Inside, once; a nested run shares the outer one's values.
    RunMemo::during(function () use ($read) {
        expect($read())->toBe(3)->and($read())->toBe(3);
        RunMemo::during(fn () => expect($read())->toBe(3));
        expect($read())->toBe(3);
    });

    // A run that fails forgets too, so a queue worker's next job reads afresh.
    try {
        RunMemo::during(function () use ($read) {
            expect($read())->toBe(4);
            throw new RuntimeException('stop');
        });
    } catch (RuntimeException) {
    }
    expect($read())->toBe(5);

    // Another tenant inside the same run reads its own.
    $other = provisionTenant();
    RunMemo::during(function () use ($read, $other) {
        expect($read())->toBe(6);
        actAsTenant($other);
        expect($read())->toBe(7)->and($read())->toBe(7);
        actAsTenant($this->tenant);
        expect($read())->toBe(6);
    });
});
