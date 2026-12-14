<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Audit\Services\AuditAnchors;
use App\Domain\Audit\Services\AuditIntegrityVerifier;
use App\Domain\Audit\Support\AuditChainKey;
use App\Domain\Organisation\Models\Company;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
| HCM programme M6 (audit S6): the audit chain was unkeyed SHA-256, so anyone able to write the database could change an
| event and recompute every later hash. New events are HMAC-SHA256 with the chain key (named on the row, so keys rotate),
| an unkeyed event after keyed ones is a downgrade, and each chain's head is anchored outside the database daily.
*/

beforeEach(function () {
    Storage::fake('local');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->actingAs(tenantUser($this->tenant, ['company.*']));
    $this->verifier = app(AuditIntegrityVerifier::class);
});

/** @return Collection<int, AuditEvent> */
function chainEvents(): Collection
{
    return app(TenantContext::class)->bypass(fn () => AuditEvent::query()->with('fieldChanges')->where('tenant_id', test()->tenant->id)->orderBy('id')->get());
}

/** What someone with database access but no key would do: rewrite the chain from $from on, recomputing each hash. */
function forgeChain(callable $hash, int $from = 0): void
{
    $previous = null;
    foreach (chainEvents()->values() as $i => $event) {
        if ($i >= $from) {
            $hashed = $hash($previous, $event);
            DB::table('audit_events')->where('id', $event->id)->update(['previous_hash' => $previous, 'hash' => $hashed['hash'], 'hash_scheme' => $hashed['scheme']]);
            $previous = $hashed['hash'];
        } else {
            $previous = $event->hash;
        }
    }
}

it('keys new events and still verifies the chain', function () {
    Company::factory()->count(3)->create();
    $events = chainEvents();

    expect($events)->not->toBeEmpty()
        ->and($events->pluck('hash_scheme')->unique()->all())->toBe([AuditChainKey::scheme()])
        ->and(AuditChainKey::scheme())->toStartWith('hmac1:')
        ->and($this->verifier->verify($this->tenant->id))->toMatchArray(['valid' => true, 'checked' => $events->count()]);
});

it('refuses a chain recomputed without the key: unkeyed rows after keyed ones, or a wrong key', function () {
    Company::factory()->count(3)->create();
    DB::table('audit_event_changes')->where('audit_event_id', chainEvents()->last()->id)->limit(1)->update(['after' => 'forged']);

    // Recomputed as plain SHA-256 from the changed event on: a downgrade.
    $last = chainEvents()->count() - 1;
    forgeChain(function (?string $previous, AuditEvent $event) {
        $copy = AuditEvent::query()->with('fieldChanges')->find($event->id);
        $copy->hash_scheme = null;
        $copy->previous_hash = $previous;

        return ['hash' => $copy->recomputeHash(), 'scheme' => null];
    }, $last);
    expect($this->verifier->verify($this->tenant->id))->toMatchArray(['valid' => false, 'reason' => 'unkeyed event after keyed events']);

    // Recomputed with a key of the forger's own, under the real key's name: the hash does not match.
    forgeChain(function (?string $previous, AuditEvent $event) {
        $copy = AuditEvent::query()->with('fieldChanges')->find($event->id);
        $copy->hash_scheme = null;
        $copy->previous_hash = $previous;
        $legacy = $copy->recomputeHash();

        return ['hash' => hash_hmac('sha256', $legacy, 'not-the-key'), 'scheme' => AuditChainKey::scheme()];
    }, $last);
    expect($this->verifier->verify($this->tenant->id))->toMatchArray(['valid' => false, 'reason' => 'stored hash does not match recomputed hash']);
});

it('keeps unkeyed events written before the change verifiable, and events of a rotated key while it is listed', function () {
    // An organisation whose chain began before keying: its first events are unkeyed.
    config(['humiq.audit.keyed_chain' => false]);
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->actingAs(tenantUser($this->tenant, ['company.*']));
    Company::factory()->create();
    config(['humiq.audit.keyed_chain' => true, 'humiq.audit.chain_key' => 'first-key-0123456789']);
    Company::factory()->create();
    expect(chainEvents()->first()->hash_scheme)->toBeNull()->and(chainEvents()->last()->hash_scheme)->toStartWith('hmac1:')
        ->and($this->verifier->verify($this->tenant->id)['valid'])->toBeTrue();

    config(['humiq.audit.chain_key' => 'second-key-0123456789']);
    Company::factory()->create();
    expect($this->verifier->verify($this->tenant->id))->toMatchArray(['valid' => false, 'reason' => 'signed with a chain key that is not configured']);
    config(['humiq.audit.chain_previous_keys' => 'first-key-0123456789']);
    expect($this->verifier->verify($this->tenant->id)['valid'])->toBeTrue();
});

it('finds a chain rewritten wholesale through the heads anchored outside the database', function () {
    Company::factory()->count(2)->create();
    expect(app(AuditAnchors::class)->write())->toBeGreaterThanOrEqual(1);
    $anchored = chainEvents()->last()->id;

    DB::table('audit_event_changes')->where('audit_event_id', chainEvents()->first()->id)->limit(1)->update(['after' => 'forged']);
    // The whole chain recomputed as an unkeyed chain: consistent link by link, so only the anchors can tell.
    forgeChain(function (?string $previous, AuditEvent $event) {
        $copy = AuditEvent::query()->with('fieldChanges')->find($event->id);
        $copy->hash_scheme = null;
        $copy->previous_hash = $previous;

        return ['hash' => $copy->recomputeHash(), 'scheme' => null];
    });

    $result = $this->verifier->verify($this->tenant->id);
    expect($result['valid'])->toBeFalse()->and($result['broken_event_id'])->toBe($anchored)
        ->and($result['reason'])->toStartWith('differs from the chain head anchored on');
});
