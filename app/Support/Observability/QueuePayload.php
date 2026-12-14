<?php

namespace App\Support\Observability;

use Illuminate\Support\Str;

/**
 * Operability: what may be read from a queued job's payload (failed jobs screen, error reporter). The serialized job and
 * the values of its carried context are never shown: they can hold personal data, URLs and secrets.
 */
final class QueuePayload
{
    /** The job's display name (class). @param  array<mixed>  $payload */
    public static function name(array $payload): string
    {
        return (string) ($payload['displayName'] ?? $payload['job'] ?? 'unknown');
    }

    /**
     * The tenant the job was dispatched for: the tenant id carried in its hidden context (TenantContext), or the job's
     * tenantId property. Read without instantiating any class.
     *
     * @param  array<mixed>  $payload
     */
    public static function tenantId(array $payload): ?int
    {
        $hidden = $payload['illuminate:log:context']['hidden']['tenant_id'] ?? null;
        if (is_string($hidden)) {
            $value = @unserialize($hidden, ['allowed_classes' => false]);
            if (is_int($value) || (is_string($value) && ctype_digit($value))) {
                return (int) $value;
            }
        }
        $command = $payload['data']['command'] ?? null;
        if (is_string($command) && preg_match('/tenantId";i:(\d+);/', $command, $m) === 1) {
            return (int) $m[1];
        }

        return null;
    }

    /**
     * The payload as operators may see it: the queue's settings and names; the serialized job as its size only, the
     * carried context as its key names only, every other value through the log redaction.
     *
     * @param  array<mixed>  $payload
     * @return array<string, mixed>
     */
    public static function redacted(array $payload): array
    {
        $out = [];
        foreach ($payload as $key => $value) {
            if ($key === 'data') {
                $data = is_array($value) ? $value : [];
                $out['data'] = [
                    'commandName' => $data['commandName'] ?? null,
                    'command' => is_string($data['command'] ?? null) ? '[serialized job, '.strlen($data['command']).' bytes, not shown]' : null,
                ];

                continue;
            }
            if ($key === 'illuminate:log:context') {
                $context = is_array($value) ? $value : [];
                $out['context'] = array_values(array_unique(array_map('strval', [...array_keys((array) ($context['data'] ?? [])), ...array_keys((array) ($context['hidden'] ?? []))])));

                continue;
            }
            $out[(string) $key] = match (true) {
                is_array($value) => RedactSensitiveLogData::clean($value),
                is_string($value) => RedactSensitiveLogData::scrub(Str::limit($value, 300)),
                default => $value,
            };
        }

        return RedactSensitiveLogData::clean($out);
    }
}
