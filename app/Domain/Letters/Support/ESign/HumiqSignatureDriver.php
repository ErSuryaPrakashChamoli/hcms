<?php

namespace App\Domain\Letters\Support\ESign;

use App\Domain\Letters\Contracts\LetterSignatureProvider;
use App\Domain\Letters\Models\LetterSigningRequest;

/**
 * HumIQ e-sign: the built-in simple electronic signature. People sign inside HumIQ (Sign letter page) in order: they read
 * the letter, type their full name and agree to the consent statement. LetterSigning checks the letter's hash before every
 * signature, keeps the evidence (time, IP address, browser, consent version, the hash signed) and, after the last
 * signature, makes the signed PDF with an evidence certificate page. No third party is involved, so this driver only
 * says yes: it starts, keeps and receives nothing.
 *
 * It is an electronic signature with consent and an audit trail, not a certificate-based digital signature (no Aadhaar
 * eSign or DSC).
 */
final class HumiqSignatureDriver implements LetterSignatureProvider
{
    public function key(): string
    {
        return 'humiq';
    }

    public function label(): string
    {
        return 'HumIQ e-sign';
    }

    public function available(): bool
    {
        return true;
    }

    public function signsInHumiq(): bool
    {
        return true;
    }

    public function start(LetterSigningRequest $request, array $file): ?string
    {
        return null;
    }

    public function refresh(LetterSigningRequest $request): ?SigningUpdate
    {
        return null;
    }

    public function cancel(LetterSigningRequest $request, string $reason): void {}

    public function callback(string $body, array $headers): SigningUpdate
    {
        throw new InvalidSigningCallback('HumIQ e-sign takes no callbacks.', 'not_supported', 404);
    }

    public function signedFile(LetterSigningRequest $request): ?array
    {
        return null;
    }
}
