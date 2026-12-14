<?php

namespace App\Domain\Audit\Services;

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Platform\Models\Tenant;
use App\Support\Http\SafeHttp;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * HCM programme M6 (audit S6): the head of every audit chain (last event id, its hash, the count) written daily outside
 * the database — a monthly JSON-lines file on the anchor disk, the log, and optionally an operator's write-once URL. A
 * chain rewritten wholesale in the database (even recomputed) no longer matches its anchors, which the verifier checks.
 */
final class AuditAnchors
{
    public function __construct(private readonly TenantContext $tenants) {}

    /** Write today's anchors; returns how many chains were anchored. */
    public function write(): int
    {
        $lines = $this->tenants->bypass(function () {
            $chains = [null => 'platform'] + Tenant::query()->orderBy('id')->pluck('slug', 'id')->all();
            $lines = [];
            foreach ($chains as $tenantId => $slug) {
                $tenantId = $tenantId === '' ? null : $tenantId;
                $head = $this->chain($tenantId)->orderByDesc('id')->first(['id', 'hash']);
                if ($head !== null) {
                    $lines[] = ['tenant_id' => $tenantId, 'tenant' => (string) $slug, 'event_id' => $head->id, 'hash' => $head->hash,
                        'count' => $this->chain($tenantId)->count(), 'at' => now()->toIso8601String()];
                }
            }

            return $lines;
        });
        if ($lines === []) {
            return 0;
        }
        $text = implode("\n", array_map(fn (array $l) => json_encode($l, JSON_UNESCAPED_SLASHES), $lines))."\n";
        Storage::disk((string) config('humiq.audit.anchor_disk', 'local'))->append($this->file(now()->format('Y-m')), rtrim($text, "\n"));
        Log::info('Audit chain anchors written', ['chains' => count($lines)]);
        if (filled($url = config('humiq.audit.anchor_url'))) {
            rescue(fn () => app(SafeHttp::class)->to((string) $url)->timeout(10)->post((string) $url, ['anchors' => $lines])->throw(), null, true);
        }

        return count($lines);
    }

    /**
     * A sanctioned delete of a whole chain (the demo organisation's nightly reset) starts the chain over: an append-only
     * reset line, after which the verifier compares the chain only with anchors written later. The line itself stays as
     * evidence that the chain was started over, when and why.
     */
    public function reset(?int $tenantId, string $reason): void
    {
        $slug = $tenantId === null ? 'platform' : $this->tenants->bypass(fn () => Tenant::query()->whereKey($tenantId)->value('slug'));
        $line = ['tenant_id' => $tenantId, 'tenant' => (string) $slug, 'reset' => true, 'reason' => $reason, 'at' => now()->toIso8601String()];
        Storage::disk((string) config('humiq.audit.anchor_disk', 'local'))->append($this->file(now()->format('Y-m')), json_encode($line, JSON_UNESCAPED_SLASHES));
        Log::info('Audit chain anchors reset', ['tenant_id' => $tenantId, 'reason' => $reason]);
    }

    /**
     * Compare a chain with its anchors: every anchored event must still exist with the anchored hash.
     *
     * @return array{checked: int, mismatch: ?array{event_id: string, at: string}}
     */
    public function check(?int $tenantId): array
    {
        $checked = 0;
        $slug = $tenantId === null ? 'platform' : $this->tenants->bypass(fn () => Tenant::query()->whereKey($tenantId)->value('slug'));
        foreach ($this->anchors($tenantId, (string) $slug) as $anchor) {
            $checked++;
            $hash = $this->tenants->bypass(fn () => $this->chain($tenantId)->whereKey($anchor['event_id'])->value('hash'));
            if ($hash === null || ! hash_equals((string) $anchor['hash'], (string) $hash)) {
                return ['checked' => $checked, 'mismatch' => ['event_id' => (string) $anchor['event_id'], 'at' => (string) $anchor['at']]];
            }
        }

        return ['checked' => $checked, 'mismatch' => null];
    }

    /** @return list<array{tenant_id: ?int, tenant: string, event_id: string, hash: string, count: int, at: string}> */
    private function anchors(?int $tenantId, string $slug): array
    {
        try {
            $disk = Storage::disk((string) config('humiq.audit.anchor_disk', 'local'));
            $out = [];
            $files = $disk->files((string) config('humiq.audit.anchor_path', 'audit-anchors'));
            sort($files);
            foreach ($files as $file) {
                foreach (preg_split('/\R/', (string) $disk->get($file)) as $line) {
                    $row = json_decode($line, true);
                    if (! is_array($row) || ($row['tenant_id'] ?? null) !== $tenantId || ($row['tenant'] ?? null) !== $slug) {
                        continue;
                    }
                    if (! empty($row['reset'])) {
                        $out = []; // the chain was started over: only later anchors count
                    } elseif (isset($row['event_id'], $row['hash'])) {
                        $out[] = $row;
                    }
                }
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    private function chain(?int $tenantId)
    {
        return AuditEvent::query()->when($tenantId === null, fn ($q) => $q->whereNull('tenant_id'), fn ($q) => $q->where('tenant_id', $tenantId));
    }

    private function file(string $month): string
    {
        return trim((string) config('humiq.audit.anchor_path', 'audit-anchors'), '/').'/'.$month.'.jsonl';
    }
}
