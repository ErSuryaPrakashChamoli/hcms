<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * HCM programme (API policy, docs/api/versioning-and-deprecation.md): a deprecated route keeps working until its sunset
 * and says so on every response: `Deprecation` (RFC 9745), `Sunset` (RFC 8594) and `Link` to the successor and the
 * policy. Each call is logged with the key's prefix, so operators know whom to tell before the sunset.
 */
class ApiDeprecation
{
    public function handle(Request $request, Closure $next): Response
    {
        $name = $request->route()?->getName();
        $rule = $name !== null ? (config('humiq.api.deprecations')[$name] ?? null) : null;
        if (! is_array($rule)) {
            return $next($request);
        }
        // After its sunset the route is gone: the successor is named, nothing is processed.
        if (filled($rule['sunset'] ?? null) && now()->greaterThan(Carbon::parse($rule['sunset'], 'UTC')->endOfDay())) {
            return response()->json(['message' => 'This endpoint was retired on '.$rule['sunset'].'.'.(filled($rule['successor'] ?? null) ? ' Use '.$rule['successor'].'.' : ''), 'code' => 'gone'], 410);
        }
        $response = $next($request);

        $response->headers->set('Deprecation', '@'.Carbon::parse($rule['since'], 'UTC')->startOfDay()->getTimestamp());
        if (filled($rule['sunset'] ?? null)) {
            $response->headers->set('Sunset', Carbon::parse($rule['sunset'], 'UTC')->endOfDay()->toRfc7231String());
        }
        $links = filled($policy = config('humiq.api.deprecation_policy_url')) ? ['<'.$policy.'>; rel="deprecation"; type="text/html"'] : [];
        if (filled($rule['successor'] ?? null)) {
            $links[] = '<'.url((string) $rule['successor']).'>; rel="successor-version"';
        }
        $response->headers->set('Link', implode(', ', array_filter([$response->headers->get('Link'), ...$links])));
        Log::notice('Deprecated API route called', ['route' => $name, 'sunset' => $rule['sunset'] ?? null, 'key' => self::keyPrefix($request)]);

        return $response;
    }

    /** The key's public prefix only (X-Api-Key: <prefix>.<secret>), never the secret. */
    private static function keyPrefix(Request $request): ?string
    {
        $key = (string) $request->header('X-Api-Key', '');

        return str_contains($key, '.') ? strstr($key, '.', true) : null;
    }
}
