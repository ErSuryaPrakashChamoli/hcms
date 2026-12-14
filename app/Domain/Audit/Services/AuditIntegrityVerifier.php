<?php

namespace App\Domain\Audit\Services;

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Audit\Support\AuditChainKey;
use App\Support\Tenancy\TenantContext;

final class AuditIntegrityVerifier
{
    public function __construct(private readonly TenantContext $tenants) {}

    /**
     * Walk a tenant's chain in insertion order, recomputing every hash.
     *
     * @return array{checked: int, valid: bool, broken_event_id: ?string, reason: ?string}
     */
    public function verify(?int $tenantId): array
    {
        return $this->tenants->bypass(function () use ($tenantId) {
            $checked = 0;
            $expectedPrevious = null;
            $keyed = false;

            $query = AuditEvent::query()
                ->with('fieldChanges')
                ->when($tenantId === null, fn ($q) => $q->whereNull('tenant_id'), fn ($q) => $q->where('tenant_id', $tenantId))
                ->orderBy('id');

            foreach ($query->lazy(500) as $event) {
                $checked++;

                if ($event->previous_hash !== $expectedPrevious) {
                    return $this->broken($checked, $event, 'previous_hash does not link to the preceding event');
                }

                // HCM programme M6: once a chain is keyed, an unkeyed event after it is a downgrade (a forged row).
                if ($event->hash_scheme === null && $keyed) {
                    return $this->broken($checked, $event, 'unkeyed event after keyed events');
                }
                if ($event->hash_scheme !== null && AuditChainKey::keyFor($event->hash_scheme) === null) {
                    return $this->broken($checked, $event, 'signed with a chain key that is not configured');
                }
                $keyed = $keyed || $event->hash_scheme !== null;

                if (! hash_equals((string) $event->hash, $event->recomputeHash())) {
                    return $this->broken($checked, $event, 'stored hash does not match recomputed hash');
                }

                $expectedPrevious = $event->hash;
            }

            // HCM programme M6: a chain rewritten wholesale still differs from the heads anchored outside the database.
            $anchors = app(AuditAnchors::class)->check($tenantId);
            if ($anchors['mismatch'] !== null) {
                return ['checked' => $checked, 'valid' => false, 'broken_event_id' => $anchors['mismatch']['event_id'],
                    'reason' => 'differs from the chain head anchored on '.$anchors['mismatch']['at']];
            }

            return ['checked' => $checked, 'valid' => true, 'broken_event_id' => null, 'reason' => null];
        });
    }

    /** @return array{checked: int, valid: bool, broken_event_id: ?string, reason: ?string} */
    private function broken(int $checked, AuditEvent $event, string $reason): array
    {
        return ['checked' => $checked, 'valid' => false, 'broken_event_id' => $event->id, 'reason' => $reason];
    }
}
