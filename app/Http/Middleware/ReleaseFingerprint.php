<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Owner, 2026-12-16: /up answers with a fingerprint of the release deploy.sh stamped (humiq.release, read when the
 * configuration is cached), so the deploy can check the website's PHP serves the new release. A PHP that keeps the old
 * code in its opcode cache answers with the old fingerprint (or none) and the deploy says so, instead of the screens
 * quietly staying as they were. Only a hash is sent, never the commit.
 */
class ReleaseFingerprint
{
    public const HEADER = 'X-HumIQ-Release';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($request->is('up') && filled($release = config('humiq.release'))) {
            $response->headers->set(self::HEADER, self::of((string) $release));
        }

        return $response;
    }

    public static function of(string $release): string
    {
        return substr(sha1(trim($release)), 0, 12);
    }
}
