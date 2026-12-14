<?php

namespace App\Domain\Audit\Support;

/**
 * HCM programme M6 (audit S6): the audit chain is keyed. Each new event's hash is HMAC-SHA256 over the previous hash and
 * the canonical payload, with the chain key (HUMIQ_AUDIT_CHAIN_KEY, or one derived from APP_KEY when unset), so someone
 * who can write the database but not read the server's secrets cannot recompute a chain they changed. The scheme stored
 * on the row ("hmac1:<key id>") names the key, so keys can be rotated: earlier keys stay verifiable when listed in
 * HUMIQ_AUDIT_CHAIN_PREVIOUS_KEYS (keys derived from APP_KEY / APP_PREVIOUS_KEYS always are). Rows without a scheme are the original unkeyed SHA-256.
 */
final class AuditChainKey
{
    public const SCHEME = 'hmac1';

    /** The scheme for new events, or null when keying is switched off (humiq.audit.keyed_chain). */
    public static function scheme(): ?string
    {
        return config('humiq.audit.keyed_chain', true) ? self::SCHEME.':'.self::idOf(self::currentKey()) : null;
    }

    /** The key a stored scheme names (null when unknown or not configured here). */
    public static function keyFor(string $scheme): ?string
    {
        [$name, $id] = array_pad(explode(':', $scheme, 2), 2, null);
        if ($name !== self::SCHEME || $id === null) {
            return null;
        }
        foreach ([self::currentKey(), ...self::previousKeys()] as $key) {
            if (hash_equals(self::idOf($key), $id)) {
                return $key;
            }
        }

        return null;
    }

    public static function hash(string $key, ?string $previousHash, string $canonicalPayload): string
    {
        return hash_hmac('sha256', ($previousHash ?? '').'|'.$canonicalPayload, $key);
    }

    private static function currentKey(): string
    {
        $configured = (string) config('humiq.audit.chain_key', '');

        return $configured !== '' ? $configured : self::derived((string) config('app.key'));
    }

    /**
     * Keys earlier events may carry: those listed in HUMIQ_AUDIT_CHAIN_PREVIOUS_KEYS, and the keys derived from APP_KEY and
     * APP_PREVIOUS_KEYS, so rotating APP_KEY (or moving from the derived key to HUMIQ_AUDIT_CHAIN_KEY) never orphans them.
     *
     * @return list<string>
     */
    private static function previousKeys(): array
    {
        $listed = array_map('trim', explode(',', (string) config('humiq.audit.chain_previous_keys', '')));
        $derived = array_map(fn ($key) => self::derived((string) $key), [config('app.key'), ...(array) config('app.previous_keys', [])]);

        return array_values(array_unique(array_filter([...$listed, ...$derived], fn ($key) => $key !== '' && $key !== self::derived(''))));
    }

    private static function derived(string $appKey): string
    {
        return hash_hmac('sha256', 'humiq-audit-chain-v1', $appKey);
    }

    /** A short public id of a key (never the key itself). */
    private static function idOf(string $key): string
    {
        return substr(hash('sha256', 'humiq-audit-key-id|'.$key), 0, 12);
    }
}
