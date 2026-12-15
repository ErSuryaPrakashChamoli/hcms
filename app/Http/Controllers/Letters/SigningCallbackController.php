<?php

namespace App\Http\Controllers\Letters;

use App\Domain\Letters\Services\LetterSigning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Documents and letters — e-signature: POST /webhooks/esign/{driver}, an external e-sign provider's callback. No session,
 * no CSRF, no API key: the driver checks the provider's signature over the raw body before anything is read
 * (LetterSigning::receiveCallback). Rate-limited per IP. Answers with an outcome only, never echoing the payload.
 */
final class SigningCallbackController
{
    public function __invoke(Request $request, string $driver, LetterSigning $signing): JsonResponse
    {
        [$status, $outcome] = $signing->receiveCallback($driver, $request->getContent(), $request->headers->all());

        return response()->json(['status' => $outcome], $status);
    }
}
