<?php

use App\Domain\Letters\Services\LetterAcceptance;
use App\Http\Controllers\Billing\ProviderWebhookController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\Letters\EmployeeLetterController;
use App\Http\Controllers\Letters\SigningCallbackController;
use App\Http\Middleware\ApiDeprecation;
use App\Http\Middleware\ApiResponseContract;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\AuthenticateApiKey;
use App\Http\Middleware\EnforceIdempotency;
use App\Http\Middleware\EnsureSessionIsValid;
use App\Http\Middleware\ReleaseFingerprint;
use App\Http\Middleware\ResolveTenant;
use App\Http\Middleware\SecurityHeaders;
use App\Support\Observability\ErrorTracker;
use App\Support\Tenancy\Exceptions\MissingTenantException;
use App\Support\Tenancy\Exceptions\TenantMismatchException;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Phase 14: liveness and readiness. No session, cookies or tenant: probes never create sessions.
        then: function () {
            // Messages and calls: signed in like the workspace, but never writing the session.
            Route::group([], __DIR__.'/../routes/chat.php');
            Route::get('/health/live', [HealthController::class, 'live'])->name('health.live');
            Route::get('/health/ready', [HealthController::class, 'ready'])->middleware('throttle:60,1')->name('health.ready');
            // SaaS.7: payment-provider webhooks. Outside the web and api groups (no session, CSRF or API key): the
            // provider's signature over the raw body authenticates; rate-limited per IP.
            Route::post('/webhooks/billing/{provider}', ProviderWebhookController::class)->where('provider', '[a-z0-9_-]{1,32}')
                ->middleware('throttle:billing-webhooks')->name('billing.webhooks');
            // Documents and letters — e-signature: an external e-sign provider's callback, authenticated the same way (the
            // provider's HMAC over the raw body, checked by its driver); rate-limited per IP.
            // A letter sent to an employee: the private link e-mailed to them (EmployeeLetterController). No session, so it
            // works with or without a sign-in and never acts as whoever is signed in on that browser; the signed link opens
            // it and the one-time code sent to the same e-mail signs it.
            Route::match(['get', 'post'], '/letters/for/{tenant}/{signer}/{part?}', EmployeeLetterController::class)
                ->whereNumber(['tenant', 'signer'])->whereIn('part', EmployeeLetterController::PARTS)
                ->middleware(['signed:relative', 'throttle:60,1'])->name(LetterAcceptance::ROUTE);
            Route::post('/webhooks/esign/{driver}', SigningCallbackController::class)->where('driver', '[a-z0-9_-]{1,24}')
                ->middleware('throttle:60,1')->name('esign.callback');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(AssignRequestId::class);
        // SaaS.8: framing, sniffing, referrer and HSTS headers on every response.
        $middleware->append(SecurityHeaders::class);
        // Owner, 2026-12-16: /up says which release the website's PHP serves (deploy.sh checks it after reloading PHP).
        $middleware->append(ReleaseFingerprint::class);
        $middleware->alias(['api.key' => AuthenticateApiKey::class, 'api.idempotent' => EnforceIdempotency::class]);
        $middleware->throttleApi();
        // Phase 14: one error envelope for every /api/* error; idempotency only after the key has bound the tenant.
        $middleware->api(prepend: [ApiResponseContract::class], append: [ApiDeprecation::class]);
        $middleware->appendToPriorityList(AuthenticateApiKey::class, EnforceIdempotency::class);
        // Bind the tenant before implicit route-model binding so scoped lookups never run unbound.
        $middleware->prependToPriorityList(SubstituteBindings::class, ResolveTenant::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, AuthenticateApiKey::class);
        // SaaS.2: a dead session (suspended tenant, inactive account, ended epoch) is signed out before
        // authentication can merely refuse it.
        $middleware->prependToPriorityList(AuthenticatesRequests::class, EnsureSessionIsValid::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Operability: every reported exception (web, queue, console) is recorded once per fingerprint for platform
        // operators (Platform → Errors). ErrorTracker never throws and never stops the default logging.
        $exceptions->report(fn (Throwable $e) => ErrorTracker::report($e));
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // Tenancy violations are reported but rendered as a plain 403 without tenant details.
        $exceptions->render(fn (MissingTenantException|TenantMismatchException $e, Request $request) => $request->expectsJson() || $request->is('api/*')
            ? response()->json(['message' => 'Forbidden.'], 403)
            : abort(403));
    })->create();
