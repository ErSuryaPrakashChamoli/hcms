<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Platform\Models\Tenant;
use App\Domain\Platform\Services\FailedJobs;
use App\Filament\Pages\PlatformFailedJobsPage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\TenantAwareTestJob;

/*
| Operability: the failed-job screen for platform operators. Queue, job, tenant, when and the exception's first line;
| one job's payload redacted; retry and forget, one or many, with a reason, audited on the platform chain. Tenants never
| reach it.
*/

/** A real job payload (pushed for the tenant, so it carries the tenant like any job), moved to the failed jobs. */
function failedJobsScreenFixture(Tenant $tenant, string $queue, string $companyName): string
{
    actAsTenant($tenant);
    Queue::connection('database')->pushOn($queue, new TenantAwareTestJob($companyName));
    actAsTenant(null);
    $row = DB::table('jobs')->orderByDesc('id')->first();
    DB::table('jobs')->where('id', $row->id)->delete();
    $uuid = json_decode($row->payload, true)['uuid'];
    $base = base_path();
    DB::table('failed_jobs')->insert([
        'uuid' => $uuid, 'connection' => 'database', 'queue' => $queue, 'payload' => $row->payload, 'failed_at' => now(),
        'exception' => "RuntimeException: Could not mail \"Asha Verma\" at asha.verma@acme.test in {$base}/tests/Support/TenantAwareTestJob.php:37\n"
            ."Stack trace:\n#0 {$base}/vendor/laravel/framework/src/Illuminate/Container/BoundMethod.php(36): Tests\\Support\\TenantAwareTestJob->handle('asha.verma@acme...')\n#1 {main}",
    ]);

    return $uuid;
}

beforeEach(function () {
    $this->operator = platformAdmin();
    $this->acme = provisionTenant('Acme');
    actAsTenant($this->acme);
    $this->acmeAdmin = tenantUser($this->acme, ['*']);
    actAsTenant(null);
    $this->first = failedJobsScreenFixture($this->acme, 'mail', 'Payroll of Asha Verma');
    $this->second = failedJobsScreenFixture($this->acme, 'default', 'Payroll of Ravi Kumar');
});

it('is for platform operators only', function () {
    $this->actingAs($this->acmeAdmin)->get(PlatformFailedJobsPage::getUrl())->assertForbidden();
    $this->actingAs($this->acmeAdmin)->get(PlatformFailedJobsPage::getUrl(['job' => $this->first]))->assertForbidden();
    expect(fn () => app(FailedJobs::class)->retry([$this->first], $this->acmeAdmin, 'Let my job run'))->toThrow(RuntimeException::class, 'Only platform operators')
        ->and(fn () => app(FailedJobs::class)->forget([$this->first], $this->acmeAdmin, 'Hide my failure'))->toThrow(RuntimeException::class, 'Only platform operators')
        ->and(DB::table('failed_jobs')->count())->toBe(2);

    $this->actingAs($this->operator)->get(PlatformFailedJobsPage::getUrl())->assertOk()
        ->assertSee('TenantAwareTestJob')->assertSee('Acme')->assertSee('mail')
        ->assertSee('Could not mail "?" at [email]')
        ->assertDontSee('asha.verma@acme.test')->assertDontSee('Asha Verma');
});

it('shows one failed job with its payload redacted and its trace without arguments', function () {
    $this->actingAs($this->operator);
    Livewire::test(PlatformFailedJobsPage::class)->set('job', $this->first)
        ->assertSee('Payload (redacted)')->assertSee('serialized job')->assertSee($this->first)
        ->assertSee('TenantAwareTestJob->handle()')
        ->assertDontSee('Payroll of Asha Verma')->assertDontSee('asha.verma@acme')->assertDontSee('Asha Verma');

    $detail = app(FailedJobs::class)->find($this->first);
    expect($detail)->toMatchArray(['queue' => 'mail', 'tenant_id' => $this->acme->id, 'tenant' => 'Acme', 'job' => 'TenantAwareTestJob'])
        ->and($detail['payload']['context'])->toContain('tenant_id')
        ->and(json_encode($detail))->not->toContain('Asha')->not->toContain('asha.verma');
});

it('retries one and many, back on their queues, audited on the platform chain', function () {
    $this->actingAs($this->operator);
    Livewire::test(PlatformFailedJobsPage::class)->set('selected', [$this->first, $this->second])
        ->callAction('retrySelected', data: ['reason' => 'Mail server back'])->assertNotified('2 job(s) sent back to the queue')
        ->assertSet('selected', []);

    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->orderBy('queue')->pluck('queue')->all())->toBe(['default', 'mail'])
        ->and(DB::table('jobs')->pluck('attempts')->map(fn ($a) => (int) $a)->all())->toBe([0, 0])
        ->and(DB::table('jobs')->pluck('payload')->map(fn ($p) => json_decode($p, true)['uuid'])->all())->toEqualCanonicalizing([$this->first, $this->second]);

    $event = AuditEvent::query()->withoutTenancy()->where('action', 'FAILED_JOBS_RETRIED')->sole();
    expect($event->tenant_id)->toBeNull()->and($event->actor_id)->toBe($this->operator->id)->and($event->reason)->toBe('Mail server back')
        ->and($event->metadata)->toMatchArray(['selected' => 2, 'count' => 2, 'jobs' => ['TenantAwareTestJob' => 2], 'subject_tenant_id' => $this->acme->id])
        ->and($event->metadata['uuids'])->toEqualCanonicalizing([$this->first, $this->second])
        ->and(json_encode($event->metadata))->not->toContain('Asha');

    // One, from its detail.
    $third = failedJobsScreenFixture($this->acme, 'mail', 'Payroll of Meera Iyer');
    Livewire::test(PlatformFailedJobsPage::class)->set('job', $third)
        ->callAction('retryOne', data: ['reason' => 'Retry the last one'])->assertNotified('1 job(s) sent back to the queue')
        ->assertSet('job', null);
    expect(DB::table('failed_jobs')->count())->toBe(0)->and(DB::table('jobs')->count())->toBe(3);
});

it('forgets one and many, audited on the platform chain, and refuses without a reason', function () {
    $this->actingAs($this->operator);
    Livewire::test(PlatformFailedJobsPage::class)->set('job', $this->first)
        ->callAction('forgetOne', data: ['reason' => ''])->assertHasActionErrors(['reason' => 'required']);
    expect(DB::table('failed_jobs')->count())->toBe(2);

    Livewire::test(PlatformFailedJobsPage::class)->set('job', $this->first)
        ->callAction('forgetOne', data: ['reason' => 'Obsolete payslip run'])->assertNotified('1 job(s) forgotten');
    Livewire::test(PlatformFailedJobsPage::class)->set('selected', [$this->second])
        ->callAction('forgetSelected', data: ['reason' => 'Superseded by the rerun'])->assertNotified('1 job(s) forgotten');

    expect(DB::table('failed_jobs')->count())->toBe(0)->and(DB::table('jobs')->count())->toBe(0);
    $events = AuditEvent::query()->withoutTenancy()->where('action', 'FAILED_JOBS_FORGOTTEN')->orderBy('occurred_at')->get();
    expect($events)->toHaveCount(2)
        ->and($events->every(fn (AuditEvent $e) => $e->tenant_id === null && $e->actor_id === $this->operator->id && $e->metadata['count'] === 1))->toBeTrue()
        ->and($events->pluck('reason')->all())->toEqualCanonicalizing(['Obsolete payslip run', 'Superseded by the rerun']);

    // Already gone: refused, nothing audited.
    expect(fn () => app(FailedJobs::class)->forget([$this->first], $this->operator, 'Forget it again'))->toThrow(RuntimeException::class, 'no longer listed');
    expect(AuditEvent::query()->withoutTenancy()->where('action', 'FAILED_JOBS_FORGOTTEN')->count())->toBe(2);
});

it('filters by queue', function () {
    $this->actingAs($this->operator);
    Livewire::test(PlatformFailedJobsPage::class)->set('queue', 'mail')
        ->assertSee($this->first, false)->assertDontSee($this->second, false);
});
