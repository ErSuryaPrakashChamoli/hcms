<?php

namespace App\Domain\Letters\Support\ESign;

/**
 * What an external e-sign provider reports about one request (a callback or a status read), in HumIQ's words. Statuses
 * are the request's (pending, completed, declined, cancelled, expired); each signer is matched by its position.
 */
final readonly class SigningUpdate
{
    public const REQUEST_STATUSES = ['pending', 'completed', 'declined', 'cancelled', 'expired'];

    public const SIGNER_STATUSES = ['pending', 'signed', 'declined'];

    /**
     * @param  list<array{position: int, status: string, at: ?string, reason: ?string}>  $signers
     */
    public function __construct(
        public string $providerReference,
        public string $status,
        public array $signers = [],
        public ?string $eventId = null,
    ) {}

    /**
     * Reads the provider's JSON (the generic REST contract: id, status, signers[order, status, signed_at|declined_at,
     * reason], event_id) and refuses anything outside the known statuses.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $reference = is_scalar($data['id'] ?? null) ? trim((string) $data['id']) : '';
        $status = is_string($data['status'] ?? null) ? $data['status'] : '';
        if ($reference === '' || mb_strlen($reference) > 191 || ! in_array($status, self::REQUEST_STATUSES, true)) {
            throw new InvalidSigningCallback('The update names no known request or status.', 'invalid_payload', 422);
        }
        $signers = [];
        foreach ((array) ($data['signers'] ?? []) as $signer) {
            if (! is_array($signer) || ! is_int($signer['order'] ?? null) || ! in_array($signer['status'] ?? null, self::SIGNER_STATUSES, true)) {
                throw new InvalidSigningCallback('A signer in the update is not valid.', 'invalid_payload', 422);
            }
            $at = $signer['signed_at'] ?? $signer['declined_at'] ?? null;
            $signers[] = [
                'position' => $signer['order'],
                'status' => $signer['status'],
                'at' => is_string($at) ? $at : null,
                'reason' => is_string($signer['reason'] ?? null) ? mb_substr($signer['reason'], 0, 500) : null,
            ];
        }

        return new self($reference, $status, $signers, is_scalar($data['event_id'] ?? null) ? mb_substr((string) $data['event_id'], 0, 191) : null);
    }
}
