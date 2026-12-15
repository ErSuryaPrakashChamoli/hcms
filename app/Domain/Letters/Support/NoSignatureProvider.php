<?php

namespace App\Domain\Letters\Support;

use App\Domain\Letters\Contracts\LetterSignatureProvider;
use App\Domain\Letters\Models\LetterSigningRequest;
use App\Domain\Letters\Support\ESign\InvalidSigningCallback;
use App\Domain\Letters\Support\ESign\SigningUpdate;
use RuntimeException;

/** E-signing switched off (`humiq.letters.esign.driver` = none): nothing offers it and nothing can start. */
final class NoSignatureProvider implements LetterSignatureProvider
{
    public function key(): string
    {
        return 'none';
    }

    public function label(): string
    {
        return 'Not set up';
    }

    public function available(): bool
    {
        return false;
    }

    public function signsInHumiq(): bool
    {
        return false;
    }

    public function start(LetterSigningRequest $request, array $file): ?string
    {
        throw new RuntimeException('E-signing is not set up.');
    }

    public function refresh(LetterSigningRequest $request): ?SigningUpdate
    {
        return null;
    }

    public function cancel(LetterSigningRequest $request, string $reason): void {}

    public function callback(string $body, array $headers): SigningUpdate
    {
        throw new InvalidSigningCallback('E-signing is not set up.', 'not_configured', 404);
    }

    public function signedFile(LetterSigningRequest $request): ?array
    {
        return null;
    }
}
