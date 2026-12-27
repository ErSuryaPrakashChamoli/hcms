<?php

namespace App\Domain\Chat;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Something the person may not do or that no longer applies, in words they can read. */
final class ChatRefused extends RuntimeException
{
    /** An answer, not a fault: never reported as an error. */
    public function report(): bool
    {
        return true;
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
