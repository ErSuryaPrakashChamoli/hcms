<?php

use App\Support\Observability\HealthChecks;
use App\Support\Operations\DatabaseBackups;
use App\Support\Operations\ReleaseChecks;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;

/*
| Closure (runbook review): humiq:release:check turns the deployment runbook's prerequisites into checks — the backup
| taken for the release, the dump tool, the audit chain key and anchor disk, migrations, worker and scheduler
| heartbeats, mail delivery, failed notifications, and the day-one numbers to announce.
*/

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/humiq-release-check-'.uniqid();
    File::ensureDirectoryExists($this->dir.'/backups');
    config(['humiq.backup.path' => $this->dir.'/backups']);
});

afterEach(fn () => File::deleteDirectory($this->dir));

/** @return array<string, array{status: string, detail: string}> check label => result */
function releaseChecks(string $stage = 'before', ?string $mailTo = null, ?string $snapshot = null): array
{
    return collect(app(ReleaseChecks::class)->run($stage, $mailTo, $snapshot))->keyBy('check')->map(fn (array $c) => ['status' => $c['status'], 'detail' => $c['detail']])->all();
}

it('fails before a release until a verified backup or a provider snapshot is recorded', function () {
    $checks = releaseChecks();
    expect($checks['Backup taken for this release (12 h, verified)']['status'])->toBe('fail')
        ->and($checks['Backup folder is writable']['status'])->toBe('pass')
        ->and($checks['Migrations this release will run'])->toBe(['status' => 'info', 'detail' => '0']);
    $this->artisan('humiq:release:check', ['--stage' => 'before'])->assertFailed();

    expect(releaseChecks(snapshot: 'SNAP-2027-03-05')['Backup taken for this release']['detail'])->toContain('SNAP-2027-03-05');

    // A dump in the folder with a matching checksum counts; one whose checksum no longer matches does not.
    $probe = $this->dir.'/probe.sqlite';
    (new PDO('sqlite:'.$probe))->exec('create table t (id integer)');
    config(['database.connections.release_probe' => ['driver' => 'sqlite', 'database' => $probe, 'prefix' => '']]);
    $dump = app(DatabaseBackups::class)->dump('release_probe');
    expect(releaseChecks()['Backup taken for this release (12 h, verified)']['status'])->toBe('pass');
    file_put_contents($dump['file'].'.sha256', str_repeat('0', 64).'  '.basename($dump['file'])."\n");
    expect(releaseChecks()['Backup taken for this release (12 h, verified)']['status'])->toBe('fail');
});

it('asks for an audit chain key and an anchor disk of their own, failing in production', function () {
    $checks = releaseChecks();
    expect($checks['Audit chain key of its own (HUMIQ_AUDIT_CHAIN_KEY)'])->toBe(['status' => 'warn', 'detail' => 'not set: events are keyed with a key derived from APP_KEY'])
        ->and($checks['Audit anchors on a disk of their own (HUMIQ_AUDIT_ANCHOR_DISK)']['status'])->toBe('warn');

    app()->instance('env', 'production');
    try {
        $checks = releaseChecks();
        expect($checks['Audit chain key of its own (HUMIQ_AUDIT_CHAIN_KEY)']['status'])->toBe('fail')
            ->and($checks['Audit anchors on a disk of their own (HUMIQ_AUDIT_ANCHOR_DISK)']['status'])->toBe('fail');

        // The ready-made audit_anchors disk keeps its folder inside storage/ until HUMIQ_AUDIT_ANCHOR_ROOT moves it.
        config(['humiq.audit.anchor_disk' => 'audit_anchors']);
        expect(releaseChecks()['Audit anchors on a disk of their own (HUMIQ_AUDIT_ANCHOR_DISK)'])->toMatchArray(['status' => 'fail'])
            ->and(releaseChecks()['Audit anchors on a disk of their own (HUMIQ_AUDIT_ANCHOR_DISK)']['detail'])->toContain('HUMIQ_AUDIT_ANCHOR_ROOT');

        config(['humiq.audit.chain_key' => str_repeat('k', 64), 'humiq.audit.anchor_disk' => 'anchors',
            'filesystems.disks.anchors' => ['driver' => 'local', 'root' => $this->dir.'/anchors', 'throw' => true]]);
        $checks = releaseChecks();
        expect($checks['Audit chain key of its own (HUMIQ_AUDIT_CHAIN_KEY)'])->toBe(['status' => 'pass', 'detail' => 'set'])
            ->and($checks['Audit anchors on a disk of their own (HUMIQ_AUDIT_ANCHOR_DISK)'])->toBe(['status' => 'pass', 'detail' => 'anchors (local)'])
            ->and($checks['Audit anchors written in the last day']['status'])->toBe('info');

        provisionTenant(); // audit events to anchor
        Artisan::call('humiq:audit:anchor');
        expect(releaseChecks()['Audit anchors written in the last day']['status'])->toBe('pass');
    } finally {
        app()->instance('env', 'testing');
    }
});

it('needs the scheduler after the release and every migration run', function () {
    Cache::forget(HealthChecks::HEARTBEAT_KEY);
    $checks = releaseChecks('after');
    expect($checks['Every migration ran'])->toBe(['status' => 'pass', 'detail' => 'none pending'])
        ->and($checks['Scheduler heartbeat (cron runs schedule:run every minute)']['status'])->toBe('warn');

    app()->instance('env', 'production');
    try {
        expect(releaseChecks('after')['Scheduler heartbeat (cron runs schedule:run every minute)']['status'])->toBe('fail');
        Cache::put(HealthChecks::HEARTBEAT_KEY, now()->getTimestamp());
        expect(releaseChecks('after')['Scheduler heartbeat (cron runs schedule:run every minute)']['status'])->toBe('pass');
    } finally {
        app()->instance('env', 'testing');
    }
});

it('sends a test e-mail only when asked, and reports a mail server that refuses it', function () {
    expect(releaseChecks()['Test e-mail delivered to the mail server']['status'])->toBe('info');

    // A real SMTP transport to a closed port: the failure is reported, not hidden.
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'mail.mailers.smtp.timeout' => 2]);
    app('mail.manager')->purge('smtp');
    $check = releaseChecks(mailTo: 'ops@humiq.one')['Test e-mail delivered to the mail server'];
    expect($check['status'])->toBe('fail')->and($check['detail'])->toContain('TransportException');

    // A transport that takes the message: pass.
    config(['mail.default' => 'array']);
    expect(releaseChecks(mailTo: 'ops@humiq.one')['Test e-mail delivered to the mail server']['status'])->toBe('pass');
});

it('never passes a test e-mail that was not handed to the mail server (ops rehearsal finding)', function () {
    config(['mail.default' => 'array']);

    // A reserved address is taken off every message on production: it proves nothing, so it is refused up front.
    $reserved = releaseChecks(mailTo: 'ops@humiq-staging.example')['Test e-mail delivered to the mail server'];
    expect($reserved['status'])->toBe('fail')->and($reserved['detail'])->toContain('reserved address');

    // On production the suppression listener stops a message whose recipients are all reserved; any listener that
    // stops the message leaves no sent message, and that is a failure, not "accepted".
    Event::listen(MessageSending::class, fn () => false);
    $stopped = releaseChecks(mailTo: 'ops@humiq.one')['Test e-mail delivered to the mail server'];
    expect($stopped['status'])->toBe('fail')->and($stopped['detail'])->toContain('stopped before the mail server');
});
