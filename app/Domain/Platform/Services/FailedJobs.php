<?php

namespace App\Domain\Platform\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Identity\Models\User;
use App\Domain\Platform\Models\Tenant;
use App\Domain\Platform\Support\PlatformOperator;
use App\Support\Observability\ErrorFingerprint;
use App\Support\Observability\QueuePayload;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Operability: failed queue jobs for platform operators (Platform → Failed jobs): the list (queue, job, tenant when the
 * payload carries one, when, the exception's first line redacted), one job's detail with its payload redacted
 * (QueuePayload) and its trace without arguments, and retry / forget of one or many. Retry and forget need an operator and
 * a reason and are audited on the platform chain (job names, queues, counts and ids; never the payload).
 */
final class FailedJobs
{
    public function __construct(private readonly AuditRecorder $audit) {}

    public function available(): bool
    {
        return Schema::connection(config('queue.failed.database'))->hasTable($this->tableName());
    }

    /** @return list<string> */
    public function queues(): array
    {
        return $this->available() ? $this->table()->distinct()->orderBy('queue')->pluck('queue')->map(fn ($q) => (string) $q)->all() : [];
    }

    public function count(): int
    {
        return $this->available() ? $this->table()->count() : 0;
    }

    /** @return list<array{uuid: string, connection: string, queue: string, job: string, job_class: string, tenant_id: ?int, tenant: ?string, failed_at: string, exception: string}> newest first */
    public function list(?string $queue = null, int $limit = 100): array
    {
        if (! $this->available()) {
            return [];
        }
        $rows = $this->table()->when(filled($queue), fn ($q) => $q->where('queue', $queue))
            ->orderByDesc('id')->limit(max(1, min($limit, 500)))
            ->get(['uuid', 'connection', 'queue', 'payload', 'exception', 'failed_at']);

        return $this->present($rows);
    }

    /** @return array<string, mixed>|null */
    public function find(string $uuid): ?array
    {
        if (! $this->available()) {
            return null;
        }
        $row = $this->table()->where('uuid', $uuid)->first(['uuid', 'connection', 'queue', 'payload', 'exception', 'failed_at']);
        if ($row === null) {
            return null;
        }
        $payload = $this->decode($row->payload);

        return $this->present(collect([$row]))[0] + [
            'payload' => QueuePayload::redacted($payload),
            'trace' => self::trace((string) $row->exception),
        ];
    }

    /** @param  list<string>  $uuids */
    public function retry(array $uuids, ?User $actor, ?string $reason): int
    {
        $actor = PlatformOperator::assert($actor, 'retry failed jobs');
        $reason = PlatformOperator::reason($reason);
        $jobs = $this->selected($uuids);

        $done = [];
        foreach ($jobs as $uuid => $job) {
            try {
                // The framework's retry: attempts reset, retry-until refreshed, pushed back on its connection and queue,
                // then removed from the failed jobs.
                Artisan::call('queue:retry', ['id' => [$uuid]]);
            } catch (Throwable $e) {
                Log::warning('Failed job could not be retried', ['uuid' => $uuid, 'exception' => $e::class]);

                continue;
            }
            if ($this->table()->where('uuid', $uuid)->doesntExist()) {
                $done[$uuid] = $job;
            }
        }
        $this->record(AuditAction::FailedJobsRetried, $actor, $reason, $done, count($jobs));

        return count($done);
    }

    /** @param  list<string>  $uuids */
    public function forget(array $uuids, ?User $actor, ?string $reason): int
    {
        $actor = PlatformOperator::assert($actor, 'forget failed jobs');
        $reason = PlatformOperator::reason($reason);
        $jobs = $this->selected($uuids);

        $done = [];
        foreach ($jobs as $uuid => $job) {
            if (app('queue.failer')->forget($uuid)) {
                $done[$uuid] = $job;
            }
        }
        $this->record(AuditAction::FailedJobsForgotten, $actor, $reason, $done, count($jobs));

        return count($done);
    }

    /**
     * The exception's trace as operators may see it: frames as path(line): Class->method(), never the arguments.
     *
     * @return list<string>
     */
    public static function trace(string $exception): array
    {
        return collect(array_slice(explode("\n", $exception), 1, 60))
            ->map(function (string $line) {
                if (preg_match('/^(#\d+) (.*?)(?:: (.*))?$/', trim($line), $m) !== 1) {
                    return null;
                }
                $call = isset($m[3]) && $m[3] !== '' ? Str::before($m[3], '(').'()' : '';

                return $m[1].' '.ErrorFingerprint::relative($m[2]).($call !== '' ? ': '.$call : '');
            })
            ->filter()->take(40)->values()->all();
    }

    /** The exception's first line, normalised and redacted like a recorded error's message. */
    public static function firstLine(?string $exception): string
    {
        return ErrorFingerprint::redact(Str::before((string) $exception, "\n"));
    }

    /**
     * @param  list<string>  $uuids
     * @return array<string, array{job: string, queue: string, tenant_id: ?int}>
     */
    private function selected(array $uuids): array
    {
        $uuids = array_values(array_unique(array_filter(array_map('strval', $uuids), fn (string $u) => $u !== '' && strlen($u) <= 64)));
        if ($uuids === [] || ! $this->available()) {
            throw new RuntimeException('Select at least one failed job.');
        }
        $jobs = collect($this->present($this->table()->whereIn('uuid', array_slice($uuids, 0, 500))->get(['uuid', 'connection', 'queue', 'payload', 'exception', 'failed_at'])))
            ->mapWithKeys(fn (array $row) => [$row['uuid'] => ['job' => $row['job'], 'queue' => $row['queue'], 'tenant_id' => $row['tenant_id']]])->all();
        if ($jobs === []) {
            throw new RuntimeException('Those failed jobs are no longer listed.');
        }

        return $jobs;
    }

    /** @param  array<string, array{job: string, queue: string, tenant_id: ?int}>  $done */
    private function record(AuditAction $action, User $actor, string $reason, array $done, int $selected): void
    {
        $tenants = collect($done)->pluck('tenant_id')->filter()->unique()->values()->all();
        $metadata = [
            'selected' => $selected,
            'count' => count($done),
            'jobs' => collect($done)->countBy('job')->all(),
            'queues' => collect($done)->pluck('queue')->unique()->values()->all(),
            'uuids' => array_slice(array_keys($done), 0, 100),
            'subject_tenant_ids' => $tenants,
        ] + (count($tenants) === 1 ? ['subject_tenant_id' => $tenants[0]] : []);

        $this->audit->record($action, 'platform', null, [], $reason, entityLabel: count($done).' failed job(s)', actor: $actor, metadata: $metadata, platform: true);
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return list<array{uuid: string, connection: string, queue: string, job: string, job_class: string, tenant_id: ?int, tenant: ?string, failed_at: string, exception: string}>
     */
    private function present(Collection $rows): array
    {
        $payloads = $rows->mapWithKeys(fn (object $row) => [(string) $row->uuid => $this->decode($row->payload)]);
        $tenantIds = $payloads->map(fn (array $p) => QueuePayload::tenantId($p))->filter()->unique()->values()->all();
        $names = $tenantIds === [] ? [] : Tenant::query()->whereKey($tenantIds)->pluck('name', 'id')->all();

        return $rows->map(function (object $row) use ($payloads, $names) {
            $payload = $payloads[(string) $row->uuid];
            $tenantId = QueuePayload::tenantId($payload);

            return [
                'uuid' => (string) $row->uuid,
                'connection' => (string) $row->connection,
                'queue' => (string) $row->queue,
                'job' => class_basename(QueuePayload::name($payload)),
                'job_class' => QueuePayload::name($payload),
                'tenant_id' => $tenantId,
                'tenant' => $tenantId === null ? null : ($names[$tenantId] ?? null),
                'failed_at' => (string) $row->failed_at,
                'exception' => self::firstLine($row->exception),
            ];
        })->values()->all();
    }

    /** @return array<mixed> */
    private function decode(mixed $payload): array
    {
        $decoded = json_decode((string) $payload, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function tableName(): string
    {
        return (string) config('queue.failed.table', 'failed_jobs');
    }

    private function table(): Builder
    {
        return DB::connection(config('queue.failed.database'))->table($this->tableName());
    }
}
