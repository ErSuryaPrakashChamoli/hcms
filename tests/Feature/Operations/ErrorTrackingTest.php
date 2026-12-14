<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Platform\Models\PlatformError;
use App\Domain\Platform\Notifications\PlatformErrorAlert;
use App\Domain\Platform\Services\PlatformErrors;
use App\Filament\Pages\PlatformErrorsPage;
use App\Filament\Pages\PlatformOperationsPage;
use App\Support\Observability\ErrorTracker;
use App\Support\Observability\HealthChecks;
use App\Support\Observability\QueueHeartbeat;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/*
| Operability: provider-agnostic error tracking. Every reported exception is recorded once per fingerprint (count, first and
| last seen, environment, tenant, route / job / command, redacted sample); new, spiking and recurring errors alert platform
| operators; the screen is theirs only; the reporter never throws. (Off under the test runner unless a test turns it on.)
*/

beforeEach(function () {
    config(['humiq.errors.enabled' => true]);
    ErrorTracker::reset();
    $this->operator = platformAdmin();
    $this->acme = provisionTenant('Acme');
    actAsTenant($this->acme);
    $this->acmeAdmin = tenantUser($this->acme, ['*']);
    actAsTenant(null);
});

afterEach(function () {
    ErrorTracker::reset();
});

/** The same fault (same class, line and message shape) for any payslip and person. */
function errorTrackingPayslipFault(int $payslip, string $email): RuntimeException
{
    return new RuntimeException("Payslip {$payslip} could not be mailed to {$email}");
}

it('records an exception once per fingerprint with a count, first and last seen, environment and tenant', function () {
    actAsTenant($this->acme);
    report(errorTrackingPayslipFault(101, 'asha@acme.test'));
    report(errorTrackingPayslipFault(202, 'ravi@acme.test'));
    report(errorTrackingPayslipFault(303, 'meera@acme.test'));
    actAsTenant(null);
    // Inside the test's transaction nothing is written yet: it is counted, then written once.
    expect(PlatformError::query()->count())->toBe(0)->and(ErrorTracker::pendingCount())->toBe(1);
    ErrorTracker::flush(force: true);

    $error = PlatformError::query()->sole();
    expect($error->occurrences)->toBe(3)
        ->and($error->exception_class)->toBe(RuntimeException::class)
        ->and($error->message)->toBe('Payslip N could not be mailed to [email]')
        ->and($error->file)->toBe('tests/Feature/Operations/ErrorTrackingTest.php')
        ->and($error->environment)->toBe('testing')
        ->and($error->last_tenant_id)->toBe($this->acme->id)
        ->and($error->status)->toBe('open')
        ->and($error->alert_pending)->toBe('new')
        ->and($error->first_seen_at)->not->toBeNull();

    // Bounded writes: a repeat within the throttle waits in memory, then lands on the same row.
    $this->travel(5)->seconds();
    report(errorTrackingPayslipFault(404, 'asha@acme.test'));
    ErrorTracker::flush();
    expect(PlatformError::query()->sole()->occurrences)->toBe(3)->and(ErrorTracker::pendingCount())->toBe(1);
    ErrorTracker::flush(force: true);
    $error->refresh();
    expect($error->occurrences)->toBe(4)->and(PlatformError::query()->count())->toBe(1)
        ->and($error->last_seen_at->gt($error->first_seen_at))->toBeTrue();

    // A different fault is another row; a storm of distinct faults is held to 50 in memory.
    report(new LogicException('Another fault'));
    for ($i = 1; $i <= 60; $i++) {
        report(new RuntimeException('Fault '.str_repeat('x', $i)));
    }
    expect(ErrorTracker::pendingCount())->toBe(50);
    ErrorTracker::flush(force: true);
    expect(PlatformError::query()->count())->toBe(51);
});

it('keeps secrets, personal data, request bodies and query strings out of what it stores', function () {
    Route::post('/_errors/payslips/{payslip}', fn () => throw new RuntimeException(
        "Login failed for asha.verma@example.com password hunter2 with Bearer abcdefghijklmnopqrstuv PAN ABCDE1234F card 4111111111111111 at https://acme.test/reset?token=s3cr3tvalue for 'Asha Verma' born 1990-01-15"
    ))->name('errors.test.boom');
    report(new QueryException('sqlite', 'insert into users (email, password) values (?, ?)', ['bound.person@acme.test', 'bound-password-9'],
        new PDOException('SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: users.email')));
    // Written after the response (terminating), together with what was waiting.
    $this->post('/_errors/payslips/42?token=supersecretquery&email=ravi@acme.test', ['password' => 'body-password-1', 'salary' => '987654'])->assertStatus(500);

    $stored = json_encode(PlatformError::query()->get()->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    foreach (['asha.verma@example.com', 'hunter2', 'abcdefghijklmnopqrstuv', 'ABCDE1234F', '4111111111111111', 's3cr3tvalue', 'Asha Verma', '1990-01-15',
        'supersecretquery', 'ravi@acme.test', 'body-password-1', '987654', 'bound.person@acme.test', 'bound-password-9', '/payslips/42'] as $secret) {
        expect($stored)->not->toContain($secret);
    }

    $web = PlatformError::query()->where('last_source', 'web')->sole();
    expect($web->last_context)->toBe('errors.test.boom')
        ->and($web->sample)->toMatchArray(['method' => 'POST', 'route' => 'errors.test.boom', 'path' => '/_errors/payslips/N', 'user' => 'guest'])
        ->and($web->message)->toContain('[email]')->toContain('https://acme.test/…');
    $query = PlatformError::query()->where('exception_class', QueryException::class)->sole();
    expect($query->message)->toBe('SQLSTATE[23000]: Integrity constraint violation: N UNIQUE constraint failed: users.email [SQL: insert into users (email, password) values (?, …)]');
});

it('never throws, never stops the response and pauses itself when it cannot write', function () {
    Route::get('/_errors/boom', fn () => throw new RuntimeException('Boom'));
    Schema::drop('platform_errors');

    expect(fn () => ErrorTracker::report(new RuntimeException('Cannot be written')))->not->toThrow(Throwable::class)
        ->and(fn () => ErrorTracker::flush(force: true))->not->toThrow(Throwable::class)
        ->and(ErrorTracker::pendingCount())->toBe(0);
    $this->get('/_errors/boom')->assertStatus(500);
    // Paused for a minute: nothing is even counted.
    report(new RuntimeException('While paused'));
    expect(ErrorTracker::pendingCount())->toBe(0);

    // A lost database connection is never written (it would wait on the same dead database).
    ErrorTracker::reset();
    ErrorTracker::report(new PDOException('SQLSTATE[HY000] [2002] Connection refused'));
    expect(ErrorTracker::pendingCount())->toBe(0);
});

it('names the worker job and its tenant, or the console command, an error belongs to', function () {
    $job = Mockery::mock(Job::class);
    $job->shouldReceive('resolveName')->andReturn('App\\Jobs\\SendPayslips');
    $job->shouldReceive('getQueue')->andReturn('mail');
    $job->shouldReceive('payload')->andReturn(['illuminate:log:context' => ['data' => [], 'hidden' => ['tenant_id' => serialize($this->acme->id)]]]);

    ErrorTracker::observe(new JobProcessing('database', $job));
    report(new RuntimeException('Mail transport refused'));
    ErrorTracker::observe(new Looping('database', 'mail')); // between jobs: written
    $queued = PlatformError::query()->sole();
    expect($queued->last_source)->toBe('queue')->and($queued->last_context)->toBe('App\\Jobs\\SendPayslips')
        ->and($queued->last_tenant_id)->toBe($this->acme->id)->and($queued->sample['queue'])->toBe('mail');

    ErrorTracker::observe(new CommandStarting('humiq:payroll:auto-calculate', new ArrayInput([]), new NullOutput));
    report(new LogicException('Nightly calculation failed'));
    ErrorTracker::flush(force: true);
    expect(PlatformError::query()->where('exception_class', LogicException::class)->sole())
        ->last_source->toBe('console')->last_context->toBe('humiq:payroll:auto-calculate')->last_tenant_id->toBeNull();
});

it('alerts active platform operators once per new, spiking or recurring error, in-app, by e-mail and the webhook', function () {
    Notification::fake();
    Http::fake(['alerts.example.com/*' => Http::response(['ok' => true])]);
    config(['humiq.errors.spike_threshold' => 3, 'humiq.errors.alert_webhook_url' => 'https://alerts.example.com/hooks/humiq']);
    $retired = platformAdmin();
    $retired->forceFill(['status' => UserStatus::Suspended])->save();

    report(errorTrackingPayslipFault(1, 'asha@acme.test'));
    ErrorTracker::flush(force: true);
    Artisan::call('humiq:errors:alert');

    Notification::assertSentTo($this->operator, PlatformErrorAlert::class);
    Notification::assertSentTo($this->operator, DatabaseNotification::class);
    Notification::assertNotSentTo($this->acmeAdmin, PlatformErrorAlert::class);
    Notification::assertNotSentTo($retired, PlatformErrorAlert::class);
    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://alerts.example.com/hooks/humiq' && $r['errors'][0]['kind'] === 'new'
        && $r['errors'][0]['message'] === 'Payslip N could not be mailed to [email]' && ! str_contains($r->body(), 'asha@acme.test'));
    $error = PlatformError::query()->sole();
    expect($error->alert_pending)->toBeNull()->and($error->alerted_at)->not->toBeNull();

    // Nothing new: nothing sent. More occurrences within the cool-down: no spike alert.
    Artisan::call('humiq:errors:alert');
    for ($i = 0; $i < 4; $i++) {
        report(errorTrackingPayslipFault($i, 'ravi@acme.test'));
    }
    ErrorTracker::flush(force: true);
    expect($error->fresh()->alert_pending)->toBeNull();
    Http::assertSentCount(1);

    // After the cool-down, a burst over the threshold within the window is a spike, alerted once.
    $this->travel(61)->minutes();
    for ($i = 0; $i < 3; $i++) {
        report(errorTrackingPayslipFault($i, 'ravi@acme.test'));
    }
    ErrorTracker::flush(force: true);
    expect($error->fresh())->alert_pending->toBe('spike')->window_count->toBe(3)->occurrences->toBe(8);
    Artisan::call('humiq:errors:alert');
    Artisan::call('humiq:errors:alert');
    Http::assertSentCount(2);
    Http::assertSent(fn (HttpRequest $r) => $r['errors'][0]['kind'] === 'spike');

    // Resolved, then seen again: open again and alerted as back.
    app(PlatformErrors::class)->resolve($error->fresh(), $this->operator, 'Fixed in the mail settings');
    expect($error->fresh()->status)->toBe('resolved');
    report(errorTrackingPayslipFault(9, 'meera@acme.test'));
    ErrorTracker::flush(force: true);
    expect($error->fresh())->status->toBe('open')->alert_pending->toBe('regressed')->resolved_at->toBeNull();
    Artisan::call('humiq:errors:alert');
    Http::assertSent(fn (HttpRequest $r) => $r['errors'][0]['kind'] === 'regressed');
    Http::assertSentCount(3);
});

it('keeps working when alert mail and the webhook fail', function () {
    Http::fake(['alerts.example.com/*' => Http::response('down', 503)]);
    config(['humiq.errors.alert_webhook_url' => 'https://alerts.example.com/hooks/humiq', 'mail.default' => 'no-such-mailer']);
    report(new RuntimeException('Disk full'));
    ErrorTracker::flush(force: true);

    expect(Artisan::call('humiq:errors:alert'))->toBe(0)
        ->and(PlatformError::query()->sole()->alert_pending)->toBeNull()
        ->and(DB::table('notifications')->where('notifiable_id', $this->operator->id)->count())->toBe(1);
});

it('shows recorded errors to platform operators only, and audits "mark resolved" on the platform chain', function () {
    report(new RuntimeException('Leave balance job failed for asha@acme.test'));
    ErrorTracker::flush(force: true);
    $error = PlatformError::query()->sole();

    $this->actingAs($this->acmeAdmin)->get(PlatformErrorsPage::getUrl())->assertForbidden();
    $this->actingAs($this->operator)->get(PlatformErrorsPage::getUrl())->assertOk()
        ->assertSee('RuntimeException')->assertSee('Leave balance job failed for [email]')->assertDontSee('asha@acme.test');
    expect(fn () => app(PlatformErrors::class)->resolve($error, $this->acmeAdmin, 'Not mine to resolve'))->toThrow(RuntimeException::class, 'Only platform operators');

    $this->actingAs($this->operator);
    Livewire::test(PlatformErrorsPage::class)->set('error', $error->id)
        ->assertSee('Application frames')
        ->callAction('resolve', data: ['reason' => 'Fixed in release 12'])->assertNotified('Marked resolved')
        ->assertActionHidden('resolve');

    expect($error->fresh())->status->toBe('resolved')->resolved_by->toBe($this->operator->id);
    $event = AuditEvent::query()->withoutTenancy()->where('action', 'PLATFORM_ERROR_RESOLVED')->sole();
    expect($event->tenant_id)->toBeNull()->and($event->actor_id)->toBe($this->operator->id)->and($event->reason)->toBe('Fixed in release 12')
        ->and($event->metadata['error_id'])->toBe($error->id);
    Livewire::test(PlatformErrorsPage::class)->set('status', 'resolved')->assertSee('Leave balance job failed');
});

it('shows the queue worker and scheduler heartbeats in the health check and on the operations page', function () {
    QueueHeartbeat::reset();
    expect(app(HealthChecks::class)->run()['checks']['queue_worker']['status'])->toBe('ok'); // sync queue: no worker needed

    config(['queue.default' => 'database']);
    cache()->forget(QueueHeartbeat::KEY);
    expect(app(HealthChecks::class)->run()['checks']['queue_worker'])->toMatchArray(['status' => 'warn', 'critical' => false]);
    QueueHeartbeat::beat();
    Artisan::call('humiq:scheduler:heartbeat');
    $checks = app(HealthChecks::class)->run()['checks'];
    expect($checks['queue_worker']['status'])->toBe('ok')->and($checks['scheduler']['status'])->toBe('ok');

    config(['humiq.health.token' => 'probe-token-123']);
    $ready = $this->withHeaders(['X-Health-Token' => 'probe-token-123'])->get('/health/ready')->json();
    expect($ready['checks']['queue_worker']['detail'])->toHaveKey('last_beat_seconds_ago');
    $this->flushHeaders();

    $this->actingAs($this->operator)->get(PlatformOperationsPage::getUrl())->assertOk()->assertSee('queue worker')->assertSee('Open errors');
});

it('prunes errors not seen within the retention window', function () {
    report(new RuntimeException('Old fault'));
    ErrorTracker::flush(force: true);
    $this->travel(91)->days();
    report(new LogicException('Recent fault'));
    ErrorTracker::flush(force: true);

    $this->artisan('humiq:operations:prune')->assertSuccessful();

    expect(PlatformError::query()->pluck('exception_class')->all())->toBe([LogicException::class]);
});
