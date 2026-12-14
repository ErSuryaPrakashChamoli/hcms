<?php

use App\Domain\Analytics\Models\Report;
use App\Domain\Analytics\Models\ReportRun;
use App\Domain\Analytics\Models\ReportSchedule;
use App\Domain\Analytics\Services\ReportExports;
use App\Domain\Analytics\Services\ReportSchedules;
use App\Domain\Exit\Services\Exits;
use App\Domain\Exit\Services\SeparationDesk;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Integration\Services\ApiKeys;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Notifications\Services\Notifier;
use App\Domain\Platform\Services\SettingsRepository;
use App\Filament\Resources\Reports\Pages\ViewReport;
use App\Filament\Resources\Reports\RelationManagers\SchedulesRelationManager;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';

/*
 * Programme M3 (docs/hcm-programme/04-roadmap.md): the security findings S1–S4 of the December 2026 audit.
 */

beforeEach(function () {
    $this->travelTo('2026-12-14 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
});

// ── S1: an API key never exceeds its issuer ───────────────────────────────────────────────────────────────────────────

it('refuses to give an API key a scope beyond the issuer\'s own permissions, and lets them keep or rotate what it has', function () {
    $keys = app(ApiKeys::class);
    $limited = tenantUser($this->tenant, ['api_key.manage', 'employee.view']);
    // Issued earlier by someone with every right (here the console: provisioning, seeders).
    $wide = $keys->issue('Payroll feed', ['employees.read', 'payroll.read'])['key'];

    $this->actingAs($limited);
    expect($keys->issue('Directory', ['employees.read'])['key']->scopes)->toBe(['employees.read'])
        ->and(fn () => $keys->issue('Payroll', ['employees.read', 'payroll.read']))->toThrow(RuntimeException::class, 'access you do not have yourself: payroll.read')
        ->and(fn () => $keys->issue('Write', ['employees.write']))->toThrow(RuntimeException::class, 'employees.write');

    $narrow = $keys->issue('Narrow', ['employees.read'])['key'];
    expect(fn () => $keys->update($narrow, ['scopes' => ['employees.read', 'payroll.read']], $limited, 'More'))->toThrow(RuntimeException::class, 'payroll.read');

    // Keeping a scope the key already has, and rotating its secret, raise nobody.
    expect($keys->update($wide, ['name' => 'Payroll feed (renamed)', 'scopes' => ['employees.read', 'payroll.read']], $limited, 'Rename')->scopes)->toBe(['employees.read', 'payroll.read'])
        ->and($keys->regenerate($wide->refresh(), $limited, 'Rotation')['key']->scopes)->toBe(['employees.read', 'payroll.read']);

    expect($keys->beyond($limited, ['employees.read', 'payroll.read', 'unknown.scope']))->toBe(['payroll.read', 'unknown.scope'])
        ->and($keys->beyond(tenantUser($this->tenant, ['integration.manage']), ['integrations.read', 'integrations.write']))->toBe([]);
});

// ── S2: no fake "sent" ────────────────────────────────────────────────────────────────────────────────────────────────

it('records a message on a channel with no provider as not sent, and says so where channels are chosen', function () {
    $user = tenantUser($this->tenant);

    app(Notifier::class)->send([$user], ['in_app', 'sms', 'whatsapp'], 'Subject', 'Body', 'test.event');

    $statuses = NotificationDelivery::query()->where('event', 'test.event')->pluck('status', 'channel')->all();
    expect($statuses)->toBe(['in_app' => 'sent', 'sms' => 'not_sent', 'whatsapp' => 'not_sent'])
        ->and(NotificationDelivery::query()->where('channel', 'sms')->value('error'))->toBe(Notifier::NO_PROVIDER)
        ->and(NotificationDelivery::query()->where('channel', 'sms')->value('sent_at'))->toBeNull()
        ->and(Notifier::channelOptions())->toMatchArray(['email' => 'Email', 'sms' => 'SMS (not set up: nothing is sent)']);
});

// ── S4: exports checked where they happen ─────────────────────────────────────────────────────────────────────────────

it('exports a report only for someone allowed to export, also when a schedule runs as its owner', function () {
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local']);
    $viewer = tenantUser($this->tenant, ['analytics.view', 'analytics.reports', 'employee.view']);
    $report = Report::create(['name' => 'Headcount', 'dataset' => 'employees', 'definition' => ['fields' => ['department'], 'group_by' => 'department', 'aggregations' => [['fn' => 'count']]],
        'is_shared' => true, 'owner_id' => $viewer->id]);

    $run = app(ReportExports::class)->export($report, $viewer);
    expect($run->status)->toBe('failed')->and($run->error)->toBe('This needs the right to export reports.')->and($run->hasFile())->toBeFalse();

    $schedule = ReportSchedule::create(['report_id' => $report->id, 'frequency' => 'daily', 'time' => '07:00', 'recipient_user_ids' => [$viewer->id]]);
    $this->travelTo('2026-12-15 07:30:00');
    app(ReportSchedules::class)->runDue();
    $scheduled = ReportRun::query()->where('report_schedule_id', $schedule->id)->sole();
    expect($scheduled->status)->toBe('failed')->and($scheduled->error)->toBe('The report owner may no longer export reports.')->and($scheduled->hasFile())->toBeFalse();

    // Someone who may run but not export reports cannot add or change a schedule, only delete it; an exporter can.
    $this->actingAs($viewer);
    Livewire::test(SchedulesRelationManager::class, ['ownerRecord' => $report, 'pageClass' => ViewReport::class])
        ->assertCanSeeTableRecords([$schedule])
        ->assertActionHidden(TestAction::make('create')->table())
        ->assertActionHidden(TestAction::make('edit')->table($schedule))
        ->assertActionVisible(TestAction::make('delete')->table($schedule));
    $exporter = tenantUser($this->tenant, ['analytics.reports', 'analytics.export', 'employee.view']);
    $theirs = Report::create(['name' => 'Joiners', 'dataset' => 'employees', 'definition' => ['fields' => ['employee_code']], 'is_shared' => false, 'owner_id' => $exporter->id]);
    $their = ReportSchedule::create(['report_id' => $theirs->id, 'frequency' => 'daily', 'time' => '07:00', 'recipient_user_ids' => [$exporter->id]]);
    $this->actingAs($exporter);
    Livewire::test(SchedulesRelationManager::class, ['ownerRecord' => $theirs, 'pageClass' => ViewReport::class])
        ->assertActionVisible(TestAction::make('create')->table())
        ->assertActionVisible(TestAction::make('edit')->table($their));
    expect($exporter->can('update', $schedule))->toBeFalse()->and($exporter->can('delete', $schedule))->toBeFalse();
});

// ── S3: a leaver's sign-in ends after the last working day ────────────────────────────────────────────────────────────

it('ends a leaver\'s sign-in once the last working day has passed, though the exit is still open, and gives it back on withdrawal', function () {
    $this->actingAs(tenantUser($this->tenant, ['*']));
    $leaver = employeeWithUser();
    forceLifecycle($leaver, LifecycleState::Active, ['joining_date' => '2024-01-01']);
    $case = app(Exits::class)->initiate($leaver, 'resignation', 'Higher studies', null, '2026-12-20');

    app(Exits::class)->tick();
    expect($leaver->user->refresh()->status)->toBe(UserStatus::Active); // still before the last day

    $this->travelTo('2026-12-21 04:00:00');
    app(Exits::class)->tick();
    expect($leaver->user->refresh()->status)->not->toBe(UserStatus::Active)
        ->and($leaver->user->maySignIn())->toBeFalse()
        ->and($case->refresh()->isOpen())->toBeTrue()
        ->and($case->access_ended_at)->not->toBeNull();

    app(Exits::class)->withdraw($case->refresh(), 'Stays with us');
    expect($leaver->user->refresh()->status)->toBe(UserStatus::Active)->and($case->refresh()->access_ended_at)->toBeNull();
});

it('gives the sign-in back when HR moves the last working day to come, and leaves it alone when the organisation switched the rule off', function () {
    $hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($hr);
    $leaver = employeeWithUser();
    forceLifecycle($leaver, LifecycleState::Active, ['joining_date' => '2024-01-01']);
    $case = app(Exits::class)->initiate($leaver, 'resignation', 'Higher studies', null, '2026-12-15');
    $this->travelTo('2026-12-16 04:00:00');
    app(Exits::class)->tick();
    expect($leaver->user->refresh()->status)->not->toBe(UserStatus::Active);

    app(SeparationDesk::class)->changeLastWorkingDay($case->refresh(), '2026-12-31', 'Handover needs two more weeks', $hr);
    expect($leaver->user->refresh()->status)->toBe(UserStatus::Active)->and($case->refresh()->access_ended_at)->toBeNull();

    app(SettingsRepository::class)->set('exit.end_access_after_last_day', false, 'Off');
    $this->travelTo('2027-01-02 04:00:00');
    app(Exits::class)->tick();
    expect($leaver->user->refresh()->status)->toBe(UserStatus::Active);
});
