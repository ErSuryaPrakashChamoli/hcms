<?php

namespace App\Domain\Letters\Contracts;

use App\Domain\Letters\Models\LetterSigningRequest;
use App\Domain\Letters\Support\ESign\InvalidSigningCallback;
use App\Domain\Letters\Support\ESign\SigningUpdate;

/**
 * Documents and letters — the e-signature driver (HROne parity WO-13 seam, §23.7.1 #9, §23.7.2 #9: "Initiate Digital
 * Signature", signature expiry, "Employee will sign their own letter", signature status per signatory, audit). The
 * orchestration — who may start, order, expiry, the hash check, the signed copy as a new file, audit — is LetterSigning's
 * and the same for every driver; a driver only carries a request to where people sign and reports back.
 *
 * LetterSignatureDrivers picks the driver from `humiq.letters.esign.driver`:
 * - `humiq` (default): HumiqSignatureDriver, the built-in simple electronic signature — people sign inside HumIQ with a
 *   typed name and consent; HumIQ keeps the evidence and makes the signed PDF.
 * - `rest`: RestSignatureDriver, a generic external REST adapter, inactive until its .env keys are set.
 * - `none`: NoSignatureProvider — e-signing is not offered.
 *
 * A request keeps the driver it started with, so changing the setting never strands an open request.
 */
interface LetterSignatureProvider
{
    /** The driver's key (as in `humiq.letters.esign.driver`), kept on each request. */
    public function key(): string;

    /** The method's name on screens and on the evidence certificate. */
    public function label(): string;

    /** Whether e-signing can be offered at all (the driver is configured). */
    public function available(): bool;

    /** True when people sign inside HumIQ; false when they sign at the provider and HumIQ follows its status. */
    public function signsInHumiq(): bool;

    /**
     * Starts signing. The request and its signers (in order) are saved when this runs; $file is the issued letter exactly
     * as hashed into the request's document_sha256.
     *
     * @param  array{content: string, name: string, mime: string}  $file
     * @return string|null the provider's reference (null when the driver keeps none)
     */
    public function start(LetterSigningRequest $request, array $file): ?string;

    /** The provider's current state of a request, or null when the driver keeps none. */
    public function refresh(LetterSigningRequest $request): ?SigningUpdate;

    /** Stops a request at the provider (nothing to do when the driver keeps none). */
    public function cancel(LetterSigningRequest $request, string $reason): void;

    /**
     * Checks a provider callback's signature first, then reads it. Nothing in the body is trusted before the check.
     *
     * @param  array<string, string|list<string>|null>  $headers  lower-case names
     *
     * @throws InvalidSigningCallback
     */
    public function callback(string $body, array $headers): SigningUpdate;

    /**
     * The signed file kept by the provider once a request is completed there; null when HumIQ makes it (built-in).
     *
     * @return array{content: string, name: string, mime: string}|null
     */
    public function signedFile(LetterSigningRequest $request): ?array;
}
