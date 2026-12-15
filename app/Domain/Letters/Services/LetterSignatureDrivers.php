<?php

namespace App\Domain\Letters\Services;

use App\Domain\Letters\Contracts\LetterSignatureProvider;
use App\Domain\Letters\Support\ESign\HumiqSignatureDriver;
use App\Domain\Letters\Support\ESign\RestSignatureDriver;
use App\Domain\Letters\Support\NoSignatureProvider;
use RuntimeException;

/**
 * Documents and letters — the e-signature driver registry. `humiq.letters.esign.driver` names the driver new requests use
 * (default `humiq`, the built-in HumIQ e-sign); a request keeps the driver it started with (driver()). An unknown name
 * falls back to `none`: e-signing is then not offered, never silently sent somewhere else.
 */
final class LetterSignatureDrivers
{
    /** @var array<string, class-string<LetterSignatureProvider>> */
    public const DRIVERS = [
        'humiq' => HumiqSignatureDriver::class,
        'rest' => RestSignatureDriver::class,
        'none' => NoSignatureProvider::class,
    ];

    /** The driver new requests use. */
    public function default(): LetterSignatureProvider
    {
        $key = (string) config('humiq.letters.esign.driver', 'humiq');

        return app(self::DRIVERS[$key] ?? NoSignatureProvider::class);
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, self::DRIVERS);
    }

    /** The driver a request started with. */
    public function driver(string $key): LetterSignatureProvider
    {
        if (! $this->has($key)) {
            throw new RuntimeException("Unknown e-sign driver {$key}.");
        }

        return app(self::DRIVERS[$key]);
    }
}
