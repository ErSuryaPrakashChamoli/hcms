<?php

namespace App\Domain\Letters\Support\ESign;

use App\Domain\Letters\Contracts\LetterSignatureProvider;
use App\Domain\Letters\Models\LetterSigner;
use App\Domain\Letters\Models\LetterSigningRequest;
use App\Support\Http\SafeHttp;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A generic external e-sign adapter over REST — a skeleton for a provider (or an integration gateway in front of one)
 * that speaks HumIQ's own contract below. It is NOT any vendor's API: NOT verified against a live provider; it needs a
 * provider's sandbox credentials, and a vendor such as Leegality or Digio needs either a gateway that maps this contract
 * or its own adapter written against the vendor's documentation. Tested only with Http::fake.
 *
 * Inactive (available() false) until all of HUMIQ_ESIGN_REST_BASE_URL (https), HUMIQ_ESIGN_REST_API_TOKEN and
 * HUMIQ_ESIGN_REST_WEBHOOK_SECRET are set. Calls go through SafeHttp (SSRF guard, pinned address, no redirects) with the
 * token as a Bearer token.
 *
 * The contract:
 * - POST {base}/signing-requests — {reference, document {name, mime, sha256, content_base64}, signers [{order, name,
 *   email, role: company|employee}], sequential: true, expires_at, callback_url}; Idempotency-Key = reference. Answers
 *   {id} (the provider's reference).
 * - GET {base}/signing-requests/{id} — {id, status, signers [{order, status, signed_at|declined_at, reason}]}.
 * - POST {base}/signing-requests/{id}/cancel — {reason}.
 * - GET {base}/signing-requests/{id}/signed-document — the signed PDF.
 * - Callback to POST /webhooks/esign/rest — the same body as the GET, plus event_id; headers X-ESign-Timestamp (Unix
 *   seconds) and X-ESign-Signature: sha256=<hex HMAC-SHA256 of "{timestamp}.{raw body}" with the webhook secret>.
 *   Refused unless the signature matches (constant-time) and the timestamp is within the tolerance (default 300 s).
 *
 * Statuses: pending, completed, declined, cancelled, expired; signer statuses pending, signed, declined.
 */
final class RestSignatureDriver implements LetterSignatureProvider
{
    public function __construct(private readonly SafeHttp $http) {}

    public function key(): string
    {
        return 'rest';
    }

    public function label(): string
    {
        return 'External e-sign provider';
    }

    /** @return array{base_url: ?string, api_token: ?string, webhook_secret: ?string, timeout: int, tolerance_seconds: int} */
    private function settings(): array
    {
        $settings = (array) config('humiq.letters.esign.drivers.rest', []);

        return [
            'base_url' => filled($settings['base_url'] ?? null) ? rtrim((string) $settings['base_url'], '/') : null,
            'api_token' => filled($settings['api_token'] ?? null) ? (string) $settings['api_token'] : null,
            'webhook_secret' => filled($settings['webhook_secret'] ?? null) ? (string) $settings['webhook_secret'] : null,
            'timeout' => max(1, (int) ($settings['timeout'] ?? 20)),
            'tolerance_seconds' => max(30, (int) ($settings['tolerance_seconds'] ?? 300)),
        ];
    }

    public function available(): bool
    {
        $s = $this->settings();

        return $s['base_url'] !== null && str_starts_with($s['base_url'], 'https://') && $s['api_token'] !== null && $s['webhook_secret'] !== null;
    }

    public function signsInHumiq(): bool
    {
        return false;
    }

    public function start(LetterSigningRequest $request, array $file): ?string
    {
        $reference = self::reference($request);
        $response = $this->client($url = $this->url('signing-requests'))->acceptJson()->withHeaders(['Idempotency-Key' => $reference])->post($url, [
            'reference' => $reference,
            'document' => ['name' => $file['name'], 'mime' => $file['mime'], 'sha256' => hash('sha256', $file['content']), 'content_base64' => base64_encode($file['content'])],
            'signers' => $request->signers->sortBy('position')->values()->map(fn (LetterSigner $s) => [
                'order' => $s->position, 'name' => $s->name, 'email' => $s->email, 'role' => $s->kind === LetterSigner::EMPLOYEE ? 'employee' : 'company',
            ])->all(),
            'sequential' => true,
            'expires_at' => $request->expires_at?->toIso8601String(),
            'callback_url' => route('esign.callback', ['driver' => $this->key()]),
        ]);
        $id = $this->ok($response, 'start the signing request')->json('id');
        if (! is_scalar($id) || trim((string) $id) === '' || mb_strlen((string) $id) > 191) {
            throw new RuntimeException('The e-sign provider did not return a reference for the request.');
        }

        return trim((string) $id);
    }

    public function refresh(LetterSigningRequest $request): ?SigningUpdate
    {
        $url = $this->url('signing-requests/'.rawurlencode((string) $request->provider_reference));
        $data = $this->ok($this->client($url)->acceptJson()->get($url), 'read the signing request')->json();

        return SigningUpdate::fromArray(is_array($data) ? $data : []);
    }

    public function cancel(LetterSigningRequest $request, string $reason): void
    {
        if (blank($request->provider_reference)) {
            return;
        }
        $url = $this->url('signing-requests/'.rawurlencode((string) $request->provider_reference).'/cancel');
        $this->ok($this->client($url)->acceptJson()->post($url, ['reason' => mb_substr($reason, 0, 500)]), 'cancel the signing request');
    }

    public function callback(string $body, array $headers): SigningUpdate
    {
        $secret = $this->settings()['webhook_secret'];
        if ($secret === null) {
            throw new InvalidSigningCallback('The e-sign provider is not set up.', 'not_configured', 404);
        }
        $timestamp = self::header($headers, 'x-esign-timestamp');
        $signature = self::header($headers, 'x-esign-signature');
        if ($timestamp === null || $signature === null || ! ctype_digit($timestamp)) {
            throw new InvalidSigningCallback('The callback is not signed.', 'unsigned');
        }
        if (abs(now()->timestamp - (int) $timestamp) > $this->settings()['tolerance_seconds']) {
            throw new InvalidSigningCallback('The callback signature is too old.', 'stale');
        }
        $expected = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
        if (! hash_equals($expected, $signature)) {
            throw new InvalidSigningCallback('The callback signature does not match.', 'bad_signature');
        }
        $data = json_decode($body, true);
        if (! is_array($data)) {
            throw new InvalidSigningCallback('The callback body is not JSON.', 'invalid_payload', 422);
        }

        return SigningUpdate::fromArray($data);
    }

    public function signedFile(LetterSigningRequest $request): ?array
    {
        $url = $this->url('signing-requests/'.rawurlencode((string) $request->provider_reference).'/signed-document');
        $response = $this->ok($this->client($url)->accept('application/pdf')->get($url), 'fetch the signed document');
        $content = $response->body();
        if (! str_starts_with($content, '%PDF-')) {
            throw new RuntimeException('The e-sign provider did not return a PDF.');
        }

        return ['content' => $content, 'name' => 'signed.pdf', 'mime' => 'application/pdf'];
    }

    /** The reference HumIQ gives the provider for a request: unique across tenants, stable on retries. */
    public static function reference(LetterSigningRequest $request): string
    {
        return 'humiq-'.$request->tenant_id.'-'.$request->id;
    }

    /** The signature a provider puts on a callback (for the provider's side and tests). */
    public static function sign(string $body, int $timestamp, string $secret): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    private function url(string $path): string
    {
        $base = $this->settings()['base_url'];
        if (! $this->available() || $base === null) {
            throw new RuntimeException('The e-sign provider is not set up.');
        }

        return $base.'/'.ltrim($path, '/');
    }

    private function client(string $url): PendingRequest
    {
        $settings = $this->settings();

        return $this->http->to($url)->withToken((string) $settings['api_token'])->asJson()->timeout($settings['timeout']);
    }

    private function ok(Response $response, string $what): Response
    {
        if (! $response->successful()) {
            throw new RuntimeException("The e-sign provider could not {$what} (HTTP {$response->status()}).");
        }

        return $response;
    }

    /** @param  array<string, string|list<string>|null>  $headers */
    private static function header(array $headers, string $name): ?string
    {
        $value = $headers[$name] ?? $headers[Str::lower($name)] ?? null;
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }
}
