<?php

namespace App\Http\Controllers\Letters;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Letters\Models\LetterSigner;
use App\Domain\Letters\Services\LetterAcceptance;
use App\Domain\Letters\Services\LetterAuthority;
use App\Domain\Letters\Services\Letters;
use App\Domain\Letters\Services\LetterSigning;
use App\Domain\Letters\Services\SignedLetterPdf;
use App\Domain\Platform\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * A letter sent to an employee, opened from the signed link in their e-mail: read it, ask for the one-time code, then sign it
 * or (an appointment letter) decline it; afterwards, their password-protected signed copy. No session: the link opens the
 * letter, the code proves the e-mail, and the person is always the employee the letter is for.
 */
class EmployeeLetterController extends Controller
{
    /** How the letter sits on a narrow screen; its text and the file signed are not touched. */
    private const ON_A_PHONE = '<style>header{display:flow-root}@media(max-width:800px){body{margin:20px auto!important;padding:0 16px}}</style>';

    /** letter: the Word file as issued; copy: the signed copy. */
    public const PARTS = ['letter', 'copy'];

    public function __invoke(Request $request, TenantContext $tenants, int $tenant, int $signer, ?string $part = null): Response|JsonResponse
    {
        $organisation = Tenant::query()->find($tenant);
        if ($organisation === null || ! $organisation->isAccessible()) {
            return $this->page(['state' => 'unavailable'], 404);
        }

        return $tenants->runAs($organisation, function () use ($request, $signer, $part) {
            $step = app(LetterSigning::class)->employeeStep($signer);
            if ($step === null || $step->request->letter->status !== 'issued') {
                return $this->page(['state' => 'unavailable'], 404);
            }
            $user = $step->user_id !== null ? User::forCurrentTenant()->find($step->user_id) : null;
            // Everything written on the way (documents, audit) is by the employee, for this request only.
            if ($user !== null) {
                auth()->setUser($user);
            }
            if ($request->isMethod('post')) {
                return $this->act($request, $step, $user);
            }

            return $part !== null ? $this->file($step, $user, $part) : $this->show($step, $user);
        });
    }

    private function act(Request $request, LetterSigner $step, ?User $user): JsonResponse
    {
        $acceptance = app(LetterAcceptance::class);
        $text = fn (string $key) => is_string($value = $request->input($key)) ? $value : '';
        try {
            return match ($text('do')) {
                'code' => response()->json($acceptance->sendCode($step)),
                'accept' => response()->json(['done' => $acceptance->accept($step, $user, $text('name'), $request->boolean('consent'),
                    $text('signature_kind') === 'typed' ? null : $text('signature'), $text('code'), $request->ip(), $request->userAgent())->status]),
                'decline' => response()->json(['done' => $acceptance->decline($step, $user, $text('reason'), $text('code'), $request->ip(), $request->userAgent())->status]),
                default => response()->json(['message' => 'Not understood.'], 422),
            };
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    private function file(LetterSigner $step, ?User $user, string $part): Response
    {
        $acceptance = app(LetterAcceptance::class);
        try {
            $file = $part === 'copy' ? $acceptance->signedCopy($step) : $acceptance->letterFile($step, $user);
            if ($part === 'copy') {
                app(AuditRecorder::class)->record(AuditAction::Download, 'letters', $step->request->letter, actor: $user, metadata: ['esign' => 'signed_copy', 'request_id' => $step->request->id]);
            }
        } catch (RuntimeException) {
            return $this->page(['state' => 'unavailable'], 404);
        }

        return $this->closed(response($file['content'], 200, ['Content-Type' => $file['mime'], 'Content-Disposition' => 'attachment; filename="'.$file['name'].'"']));
    }

    private function show(LetterSigner $step, ?User $user): Response
    {
        $signing = app(LetterSigning::class);
        $letter = $step->request->letter;
        $state = match (true) {
            $signing->mayAct($step) => 'open',
            $step->request->isCompleted() => 'signed',
            $step->status === LetterSigner::SIGNED => 'waiting',
            $step->status === LetterSigner::DECLINED => 'declined',
            $step->request->isOpen() && $step->request->isPastExpiry(), $step->request->status === 'expired' => 'expired',
            default => 'unavailable',
        };
        if ($state === 'open') {
            $signing->viewed($step, $user);
        }
        $word = $letter->isDocx();

        return $this->page([
            'state' => $state,
            'step' => $step,
            'letter' => $letter,
            'company' => (string) ($letter->context['company']['name'] ?? ''),
            'page' => $state === 'open' && ! $word ? app(Letters::class)->html($letter).self::ON_A_PHONE : null,
            'text' => $state === 'open' && $word ? $letter->body : null,
            'authority' => $state === 'open' ? LetterAuthority::under($step->request) : null,
            'consent' => LetterAcceptance::consentFor($letter)['text'],
            'declinable' => LetterAcceptance::canBeDeclined($letter),
            'sendTo' => LetterAcceptance::masked((string) $step->email),
            'action' => LetterAcceptance::link($step),
            'fileLink' => $word && $state === 'open' ? LetterAcceptance::link($step, 'letter') : null,
            'copyLink' => $state === 'signed' ? LetterAcceptance::link($step, 'copy') : null,
            'passwordRule' => $state === 'signed' ? SignedLetterPdf::passwordRule((int) $step->request->employee_id) : null,
            'workspace' => $state === 'signed' && $user?->isActive() === true && Employee::query()->withoutGlobalScope(AccessScope::class)->where('user_id', $user->id)->exists() ? url('/admin') : null,
        ], $state === 'unavailable' ? 404 : 200);
    }

    /** @param  array<string, mixed>  $data */
    private function page(array $data, int $status = 200): Response
    {
        return $this->closed(response()->view('letters.employee', $data, $status));
    }

    private function closed(Response $response): Response
    {
        return $response->header('X-Robots-Tag', 'noindex, nofollow')->header('Referrer-Policy', 'no-referrer')->header('Cache-Control', 'no-store, private');
    }
}
