<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Audit\Services\AuditIntegrityVerifier;
use App\Domain\Employment\Actions\ConfirmJoiningAction;
use App\Domain\Employment\Exceptions\JoiningNotReady;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\JoinerCheck;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Services\JoinerChecks;
use App\Domain\Enterprise\Models\WebhookDelivery;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Integration\Models\ApiKey;
use App\Domain\Integration\Models\InboundEvent;
use App\Domain\Integration\Services\InboundEvents;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Designation;
use App\Domain\Organisation\Models\EmploymentType;
use App\Domain\Organisation\Models\Location;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/ConcurrencyHelpers.php';
require_once __DIR__.'/../Feature/Integration/RecruitmentTestHelpers.php';

/*
 | RMS integration: real concurrency on MySQL for the recruitment hand-over (one joiner per application, whatever arrives
 | at once). Same harness and opt-in as the earlier suites (HUMIQ_MYSQL_CONCURRENCY_DB, name containing "concurrency");
 | SQLite runs skip these and claim nothing about MySQL locking.
 */

beforeEach(function () {
    $database = (string) env('HUMIQ_MYSQL_CONCURRENCY_DB', '');
    if ($database === '' || ! str_contains($database, 'concurrency') || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('Set HUMIQ_MYSQL_CONCURRENCY_DB to a disposable MySQL database (name containing "concurrency") and enable pcntl.');
    }
    config(['database.connections.concurrency' => array_merge(config('database.connections.mysql'), ['database' => $database]), 'database.default' => 'concurrency', 'queue.default' => 'sync']);
    DB::purge('concurrency');
    if (! ($GLOBALS['humiq_concurrency_migrated'] ?? false)) {
        Artisan::call('migrate:fresh', ['--database' => 'concurrency', '--force' => true]);
        $GLOBALS['humiq_concurrency_migrated'] = true;
    }
    $this->travelTo('2026-12-08 10:00:00');
    $this->tenant = provisionTenant('Recruitment race '.uniqid());
    actAsTenant($this->tenant);
    $company = Company::factory()->create(['code' => 'C'.random_int(1000, 9999), 'name' => 'Acme India']);
    Location::factory()->create(['code' => 'L'.random_int(1000, 9999), 'name' => 'Bengaluru', 'company_id' => $company->id]);
    Department::factory()->create(['code' => 'D'.random_int(1000, 9999), 'name' => 'Engineering']);
    Designation::factory()->create(['code' => 'G'.random_int(1000, 9999), 'name' => 'Software Engineer']);
    EmploymentType::factory()->create(['code' => 'T'.random_int(1000, 9999), 'name' => 'Full Time']);
    $this->rms = rmsConnection([$company->id], webhookUrl: null);
    $this->receive = function (string $eventId, string $type, array $data) {
        $body = rmsBody($eventId, $type, $data);
        $key = ApiKey::query()->findOrFail($this->rms['system']->api_key_id);

        return fn () => app(InboundEvents::class)->receive($this->rms['system'], $key, $body, array_change_key_case(rmsHeaders($this->rms, $body, $eventId), CASE_LOWER));
    };
    $this->joiners = fn () => Employee::query()->withoutGlobalScope(AccessScope::class)->where('source', 'rms')->count();
});

afterEach(function () {
    if (isset($this->tenant)) {
        expect(app(AuditIntegrityVerifier::class)->verify($this->tenant->id)['valid'])->toBeTrue();
    }
});

/** Writes slowed down so a missing lock or unique key would let both writers through. */
function recruitmentSlowEvents(): array
{
    return ['eloquent.creating: '.InboundEvent::class, 'eloquent.updating: '.InboundEvent::class, 'eloquent.creating: '.RecruitmentHandOver::class,
        'eloquent.saving: '.RecruitmentHandOver::class, 'eloquent.creating: '.Employee::class];
}

it('1. creates one joiner when RMS delivers the same offer.released twice at once', function () {
    $receive = ($this->receive)('race-evt-1', 'offer.released', rmsPayload());

    expect(race([$receive, $receive], slow: recruitmentSlowEvents()))->toBe(['ok', 'ok'])
        ->and(InboundEvent::query()->where('external_event_id', 'race-evt-1')->count())->toBe(1)
        ->and(($this->joiners)())->toBe(1)
        ->and(RecruitmentHandOver::query()->withoutGlobalScope(AccessScope::class)->count())->toBe(1)
        ->and(AuditEvent::query()->where('tenant_id', $this->tenant->id)->where('action', 'INTEGRATION_EVENT_PROCESSED')->count())->toBe(1);
});

it('2. creates one joiner when two workers process the release and the acceptance of one application at once', function () {
    Queue::fake();
    $released = ($this->receive)('race-evt-2', 'offer.released', rmsPayload())()['event'];
    $accepted = ($this->receive)('race-evt-3', 'offer.accepted', rmsPayload(['offer' => ['status' => 'accepted', 'accepted_at' => now()->toIso8601String()]]))()['event'];
    $process = fn (InboundEvent $event) => fn () => app(InboundEvents::class)->process(InboundEvent::query()->findOrFail($event->id));

    race([$process($released), $process($accepted)], slow: recruitmentSlowEvents());
    // The event that had to wait for its turn is released by the sweep (as the scheduler does).
    $this->travel(10)->minutes();
    app(InboundEvents::class)->processDue();

    expect(($this->joiners)())->toBe(1)
        ->and(RecruitmentHandOver::query()->withoutGlobalScope(AccessScope::class)->count())->toBe(1)
        ->and(InboundEvent::query()->whereKey([$released->id, $accepted->id])->pluck('status')->unique()->values()->all())->toBe(['succeeded'])
        ->and(Employee::query()->withoutGlobalScope(AccessScope::class)->where('source', 'rms')->sole()->offer_accepted_at)->not->toBeNull()
        // One joiner, one acknowledgement: held (pending, no attempt spent) while the receiver URL is not entered, as
        // RecruitmentConnectionTest ("holds webhooks until it is entered") specifies.
        ->and(WebhookDelivery::query()->where('event', 'employee.created')->get(['status', 'attempts'])->map->only(['status', 'attempts'])->all())
        ->toBe([['status' => 'pending', 'attempts' => 0]]);
});

it('3. keeps one upcoming joiner when two applications of one candidate are released at once', function () {
    $first = ($this->receive)('race-evt-4', 'offer.released', rmsPayload());
    $second = ($this->receive)('race-evt-5', 'offer.released', rmsPayload(['application_id' => 'APP-0002', 'offer' => ['id' => 'OFF-0002']]));

    race([$first, $second], slow: recruitmentSlowEvents());
    $this->travel(10)->minutes();
    app(InboundEvents::class)->processDue();

    expect(($this->joiners)())->toBe(1)
        ->and(InboundEvent::query()->whereIn('external_event_id', ['race-evt-4', 'race-evt-5'])->where('status', 'succeeded')->count())->toBe(1);
});

it('4. keeps one check per section when two people confirm the same details at once, and the joiner can then join', function () {
    ($this->receive)('race-evt-6', 'offer.released', rmsPayload())();
    $joiner = Employee::query()->withoutGlobalScope(AccessScope::class)->where('source', 'rms')->sole();
    $checks = app(JoinerChecks::class);
    $seen = array_filter(array_map(fn (array $section) => $section['fingerprint'], $checks->sections($joiner)));
    expect(count($seen))->toBeGreaterThanOrEqual(2)
        ->and(fn () => app(ConfirmJoiningAction::class)->handle($joiner, '2026-12-08'))->toThrow(JoiningNotReady::class);

    $confirm = fn (User $hr) => fn () => app(JoinerChecks::class)->confirm(Employee::query()->withoutGlobalScope(AccessScope::class)->findOrFail($joiner->id), $seen, $hr);
    $both = [$confirm(tenantUser($this->tenant, ['employee.*'])), $confirm(tenantUser($this->tenant, ['employee.*']))];

    expect(race($both, slow: ['eloquent.creating: '.JoinerCheck::class]))->toBe(['ok', 'ok'])
        ->and(JoinerCheck::query()->where('employee_id', $joiner->id)->count())->toBe(count($seen))
        ->and($checks->open($joiner->refresh()))->toBe([])
        ->and(app(ConfirmJoiningAction::class)->handle($joiner, '2026-12-08')->lifecycle_state)->toBe(LifecycleState::Probation);
});
