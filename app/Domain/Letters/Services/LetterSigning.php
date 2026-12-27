<?php

namespace App\Domain\Letters\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Documents\Scopes\RestrictedDocumentScope;
use App\Domain\Documents\Services\Documents;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Letters\Contracts\LetterSignatureProvider;
use App\Domain\Letters\Models\Letter;
use App\Domain\Letters\Models\LetterSignatory;
use App\Domain\Letters\Models\LetterSigner;
use App\Domain\Letters\Models\LetterSigningRequest;
use App\Domain\Letters\Support\ESign\InvalidSigningCallback;
use App\Domain\Letters\Support\ESign\SigningUpdate;
use App\Domain\Notifications\Jobs\DeliverNotification;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Notifications\Services\Notifier;
use App\Domain\Platform\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\ViewerClock;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Documents and letters — e-signature of issued letters, the same for every driver (LetterSignatureDrivers):
 *
 * - start(): only an issued letter, by someone who issues letters (letter.issue); one open request per letter (the unique
 *   open_letter_id). Signers in order: the chosen people of the organisation first, then the employee when they sign their
 *   own letter. The SHA-256 of the issued letter (Letters::file, the very bytes the employee's document was stored from) is
 *   kept; a letter whose stored document no longer matches it is refused.
 * - sign() / decline(): only the signer whose turn it is, on their own step. A signature needs the signer's full name typed
 *   as recorded and the consent statement; the letter's hash is computed again first and a changed letter is refused
 *   (audited). Time, IP address, browser, consent version and text, and the hash signed are kept.
 * - After the last signature: the signed PDF (SignedLetterPdf: the letter and the evidence certificate) is stored as a new
 *   file under letters/signed and as a new employee document of the letter's type that does not replace the issued one;
 *   its SHA-256 is kept. The issued letter, its file and its document are never touched.
 * - cancel() (letter.issue), expiry (expireDue, humiq:letters:esign-expire) and a revoked or superseded letter
 *   (letterWithdrawn, from Letters) close an open request; a revoked letter's signed copy is archived like its document.
 *
 * The employee signs from the link e-mailed to them (LetterAcceptance): consent, a drawn or typed signature and the one-time
 * code sent to the same address, with or without a sign-in. They may decline only an appointment letter, and that takes their
 * access away (AppointmentAcceptance). Their copy of the signed PDF opens with a password.
 *
 * Every step is audited on the letter (metadata `esign`: started, signed, declined, cancelled, expired, completed,
 * signature_refused) and on the request and signer rows (their field changes). Signers who cannot otherwise see the letter
 * (access scope) reach it only through their own signing step: the access scope is set aside here deliberately, after
 * checking that the person is that signer; tenancy always applies.
 */
final class LetterSigning
{
    /** Refusals decided inside a transaction whose own record (expiry, audit) must still be kept. */
    private const REFUSALS = [
        'expired' => 'This signing request has expired.',
        'tampered' => 'The letter has changed since it was sent for signing, so it cannot be signed. Ask HR to cancel and send it again.',
        'withdrawn' => 'The letter is no longer issued, so it cannot be signed.',
    ];

    public function __construct(
        private readonly LetterSignatureDrivers $drivers,
        private readonly Letters $letters,
        private readonly Documents $documents,
        private readonly SignedLetterPdf $pdf,
        private readonly AuditRecorder $audit,
        private readonly Notifier $notifier,
    ) {}

    /** Whether new requests can be started (the configured driver is set up). */
    public function available(): bool
    {
        return $this->drivers->default()->available();
    }

    public function driver(): LetterSignatureProvider
    {
        return $this->drivers->default();
    }

    public function driverOf(LetterSigningRequest $request): LetterSignatureProvider
    {
        return $this->drivers->driver($request->driver);
    }

    /** @return array{version: string, text: string} the consent statement signers agree to */
    public static function consent(): array
    {
        return ['version' => (string) config('humiq.letters.esign.consent_version', 'v1'), 'text' => (string) config('humiq.letters.esign.consent', '')];
    }

    /** The SHA-256 of the letter as issued: the bytes Letters::file returns (and the employee's document was stored from). */
    public function documentHash(Letter $letter): string
    {
        return hash('sha256', $this->letters->file($letter)['content']);
    }

    /** The open request of a letter, if any. */
    public function openFor(Letter $letter): ?LetterSigningRequest
    {
        return self::requests()->where('open_letter_id', $letter->id)->with('signers')->first();
    }

    /**
     * @param  list<int>  $userIds  people who sign for the organisation, in order
     * @param  string  $sendTo  the employee's address: auto (their sign-in, else work, else personal), signin, work or personal
     * @param  bool  $sendAgain  the letter goes again to the address it went to before (AppointmentAcceptance::restore)
     * @param  LetterSignatory|null  $signatory  the signing authority; null: the letter's own (LetterAuthority::suggested)
     */
    public function start(Letter $letter, User $actor, array $userIds, bool $employeeSigns, ?int $expiresInDays = null, string $sendTo = 'auto', bool $sendAgain = false, ?LetterSignatory $signatory = null): LetterSigningRequest
    {
        if (! $actor->hasPermission('letter.issue')) {
            throw new RuntimeException('You cannot send letters for e-signature.');
        }
        $driver = $this->drivers->default();
        if (! $driver->available()) {
            throw new RuntimeException('E-signing is not set up.');
        }
        $days = $expiresInDays ?? (int) config('humiq.letters.esign.default_expiry_days', 14);
        $maxDays = (int) config('humiq.letters.esign.max_expiry_days', 90);
        if ($days < 1 || $days > $maxDays) {
            throw new RuntimeException("The request must expire within 1 to {$maxDays} days.");
        }
        $ids = array_values(array_map('intval', array_filter($userIds, fn ($id) => filled($id))));
        if (count($ids) !== count(array_unique($ids))) {
            throw new RuntimeException('Each person signs once.');
        }
        $max = (int) config('humiq.letters.esign.max_signers', 6);
        if (count($ids) > $max) {
            throw new RuntimeException("At most {$max} people sign for the organisation.");
        }
        $employee = Employee::query()->withoutGlobalScope(AccessScope::class)->with('person')->findOrFail($letter->employee_id);
        $users = User::forCurrentTenant()->whereIn('id', $ids)->get()->keyBy('id');
        $signers = [];
        foreach ($ids as $id) {
            $user = $users->get($id);
            if (! $user instanceof User || ! $user->isActive()) {
                throw new RuntimeException('Choose active people of your organisation to sign.');
            }
            if ($employeeSigns && (int) $employee->user_id === $id) {
                throw new RuntimeException('The employee signs as the employee: take them off the people signing for the organisation.');
            }
            $signers[] = ['kind' => LetterSigner::USER, 'user_id' => $user->id, 'employee_id' => null, 'name' => mb_substr((string) $user->name, 0, 255), 'email' => $user->email];
        }
        if ($employeeSigns) {
            $own = $employee->user_id ? User::forCurrentTenant()->find($employee->user_id) : null;
            [$address, $addressKind] = $this->employeeAddress($employee, $own, $sendTo, $sendAgain ? null : $actor);
            $signers[] = ['kind' => LetterSigner::EMPLOYEE, 'user_id' => $own?->id, 'employee_id' => $employee->id,
                'name' => mb_substr((string) ($employee->person?->full_name ?: $own?->name), 0, 255), 'email' => $address, 'email_kind' => $addressKind];
        }
        if ($signers === []) {
            throw new RuntimeException('Choose who signs.');
        }

        return DB::transaction(function () use ($letter, $actor, $driver, $days, $signers, $employeeSigns, $signatory) {
            $locked = Letter::query()->withoutGlobalScope(AccessScope::class)->lockForUpdate()->findOrFail($letter->id);
            if ($locked->status !== 'issued') {
                throw new RuntimeException('Only an issued letter can be sent for e-signature.');
            }
            if ($employeeSigns && $locked->latestSigningRequest?->employeeHasSigned() === true) {
                throw new RuntimeException('The employee has already signed this letter.');
            }
            if (self::requests()->where('open_letter_id', $locked->id)->exists()) {
                throw new RuntimeException('This letter is already out for signing.');
            }
            $file = $this->letters->file($locked);
            $sha = hash('sha256', $file['content']);
            $issued = $locked->document_id ? EmployeeDocument::query()->withoutGlobalScopes([AccessScope::class, RestrictedDocumentScope::class])->find($locked->document_id) : null;
            if (filled($issued?->sha256) && ! hash_equals((string) $issued->sha256, $sha)) {
                throw new RuntimeException('The letter no longer matches the copy issued to the employee, so it cannot be sent for signing.');
            }

            $authority = LetterAuthority::snapshot(LetterAuthority::resolve($locked, $signatory));

            $request = LetterSigningRequest::create($authority + [
                'letter_id' => $locked->id,
                'employee_id' => $locked->employee_id,
                'open_letter_id' => $locked->id,
                'driver' => $driver->key(),
                'status' => LetterSigningRequest::PENDING,
                'document_id' => $locked->document_id,
                'document_sha256' => $sha,
                'employee_signs' => $employeeSigns,
                'acceptance_required' => $employeeSigns && LetterAcceptance::canBeDeclined($locked),
                'expires_at' => now()->addDays($days),
                'started_by' => $actor->id,
            ]);
            $request->setRelation('letter', $locked);
            foreach ($signers as $i => $signer) {
                $request->signers()->create($signer + ['position' => $i + 1]);
            }
            $request->load('signers');

            $reference = $driver->start($request, $file);
            if ($reference !== null) {
                $request->update(['provider_reference' => $reference]);
            }
            $this->audit->record(AuditAction::Submitted, 'letters', $locked, [], null, actor: $actor, metadata: [
                'esign' => 'started', 'request_id' => $request->id, 'driver' => $driver->key(), 'document_sha256' => $sha,
                'signers' => count($signers), 'employee_signs' => $employeeSigns, 'expires_at' => $request->expires_at->toIso8601String(), 'signing_authority' => $request->signatory_name,
            ]);
            if ($driver->signsInHumiq() && ($first = $request->currentSigner()) !== null) {
                $this->notifyTurn($request, $first);
            }

            return $request;
        });
    }

    /**
     * "Send to employee": an approved letter is issued first, then sent (both or neither).
     *
     * @param  list<int>  $userIds
     */
    public function send(Letter $letter, User $actor, array $userIds = [], bool $employeeSigns = true, ?int $expiresInDays = null, string $sendTo = 'auto', ?LetterSignatory $signatory = null): LetterSigningRequest
    {
        if (! $actor->hasPermission('letter.issue')) {
            throw new RuntimeException('You cannot send letters for e-signature.');
        }

        return DB::transaction(function () use ($letter, $actor, $userIds, $employeeSigns, $expiresInDays, $sendTo, $signatory) {
            $issued = $letter->status === 'approved' ? $this->letters->issue($letter, $actor) : $letter;

            return $this->start($issued, $actor, $userIds, $employeeSigns, $expiresInDays, $sendTo, signatory: $signatory);
        });
    }

    /** The addresses an employee's letter can go to. */
    public const SEND_TO = ['auto' => 'Their sign-in e-mail, else work, else personal', 'signin' => 'Sign-in e-mail', 'work' => 'Work e-mail', 'personal' => 'Personal e-mail'];

    /**
     * Where the employee's letter, one-time code and signed copy go. $actor null: an address already chosen before.
     *
     * @return array{0: string, 1: string} address and kind
     */
    private function employeeAddress(Employee $employee, ?User $own, string $sendTo, ?User $actor): array
    {
        if (! array_key_exists($sendTo, self::SEND_TO)) {
            throw new RuntimeException('Choose where the letter goes.');
        }
        $valid = fn (?string $address) => filled($address) && filter_var($address, FILTER_VALIDATE_EMAIL) ? $address : null;
        $found = array_filter([
            // A sign-in turned off because an appointment letter was not accepted still gets that letter, or the new one.
            'signin' => $valid($own !== null && ($own->isActive() || self::requests()->where('employee_id', $employee->id)
                ->whereNotNull('access_withdrawn_at')->whereNull('access_restored_at')->exists()) ? $own->email : null),
            'work' => $valid($employee->work_email),
            'personal' => $valid($employee->person?->personal_email),
        ]);
        $kind = $sendTo === 'auto' ? array_key_first($found) : $sendTo;
        if ($kind === null || ! isset($found[$kind])) {
            throw new RuntimeException($sendTo === 'auto' ? 'The employee has no e-mail address on file.' : 'The employee has no '.mb_strtolower(self::SEND_TO[$sendTo]).' on file.');
        }
        if ($kind === 'personal' && $actor !== null && ! $actor->hasPermission('employee.sensitive.view')) {
            throw new RuntimeException('Writing to the personal e-mail needs access to sensitive personal data.');
        }

        return [$found[$kind], $kind];
    }

    /** The employee's own step from the link e-mailed to them (the link is signed; tenancy applies). */
    public function employeeStep(int $signerId): ?LetterSigner
    {
        $signer = LetterSigner::query()->with(['request' => fn ($q) => $q->withoutGlobalScope(AccessScope::class)
            ->with(['signers', 'letter' => fn ($l) => $l->withoutGlobalScope(AccessScope::class)])])->find($signerId);

        return $signer !== null && $signer->isEmployee() && $signer->request?->letter !== null ? $signer : null;
    }

    /** E-mails the employee their link again (letter.issue). */
    public function remind(LetterSigningRequest $request, User $actor): void
    {
        if (! $actor->hasPermission('letter.issue')) {
            throw new RuntimeException('You cannot send letters for e-signature.');
        }
        $this->loadFor($request);
        $signer = $request->currentSigner();
        if ($signer === null || ! $signer->isEmployee() || $request->isPastExpiry() || ! $this->driverOf($request)->signsInHumiq()) {
            throw new RuntimeException('The letter is not waiting for the employee.');
        }
        $this->mailEmployee($request, $signer, LetterSigner::MAIL_LINK);
        $this->audit->record(AuditAction::LetterEmailed, 'letters', $request->letter, [], null, actor: $actor, metadata: ['esign' => 'reminded', 'request_id' => $request->id]);
    }

    /**
     * The signer's step, for that signer only (tenancy applies; the access scope is set aside after the identity check).
     */
    public function stepFor(int $signerId, User $user): ?LetterSigner
    {
        $signer = LetterSigner::query()->with(['request' => fn ($q) => $q->withoutGlobalScope(AccessScope::class)
            ->with(['signers', 'letter' => fn ($l) => $l->withoutGlobalScope(AccessScope::class)])])->find($signerId);

        return $signer !== null && (int) $signer->user_id === (int) $user->id && (int) $signer->tenant_id === (int) $user->tenant_id && $signer->request?->letter !== null ? $signer : null;
    }

    /** Whether it is this signer's turn now (open request, not past expiry, signed in HumIQ). */
    public function mayAct(LetterSigner $signer): bool
    {
        $request = $signer->request;

        return $request !== null && $request->isOpen() && ! $request->isPastExpiry() && $this->driverOf($request)->signsInHumiq()
            && $request->currentSigner()?->id === $signer->id;
    }

    /** Records that the signer opened the letter (once per signer in ten minutes). */
    public function viewed(LetterSigner $signer, ?User $user): void
    {
        if (Cache::add("letters:esign:view:{$user?->id}:{$signer->id}", true, now()->addMinutes(10))) {
            $this->audit->record(AuditAction::View, 'letters', $signer->request->letter, [], null, actor: $user, metadata: ['esign' => 'viewed', 'request_id' => $signer->letter_signing_request_id, 'position' => $signer->position]);
        }
    }

    /**
     * The letter as issued, for the signer to read in full (a Word letter's own file). Audited.
     *
     * @return array{content: string, name: string, mime: string}
     */
    public function letterFor(LetterSigner $signer, User $user): array
    {
        $step = $this->stepFor($signer->id, $user) ?? throw new RuntimeException('This letter is not yours to sign.');
        $this->audit->record(AuditAction::Download, 'letters', $step->request->letter, [], null, actor: $user, metadata: ['esign' => 'signer_download', 'request_id' => $step->letter_signing_request_id]);

        return $this->letters->file($step->request->letter);
    }

    /**
     * $user is null for an employee without a sign-in, who signs from the link e-mailed to them. An employee signs only
     * through LetterAcceptance: with a signature and the one-time code from their e-mail.
     *
     * @param  array{kind: string, disk: ?string, path: ?string}|null  $signature  the employee's signature
     */
    public function sign(LetterSigner $signer, ?User $user, string $typedName, bool $consent, ?string $ip = null, ?string $userAgent = null, ?array $signature = null): LetterSigningRequest
    {
        $typedName = trim((string) preg_replace('/\s+/u', ' ', $typedName));
        if (! $consent) {
            throw new RuntimeException('Agree to sign electronically first.');
        }
        $written = [];
        try {
            $outcome = DB::transaction(function () use ($signer, $user, $typedName, $ip, $userAgent, $signature, &$written) {
                $request = $this->lockForStep($signer, $user);
                if (is_string($request)) {
                    return $request;
                }
                $mine = $request->signers->firstWhere('id', $signer->id);
                if (! self::sameName($typedName, (string) $mine->name)) {
                    throw new RuntimeException("Type your full name as {$mine->name}.");
                }
                if ($mine->isEmployee()) {
                    self::requireCode($mine);
                    if ($signature === null) {
                        throw new RuntimeException('Sign the letter first.');
                    }
                }
                $sha = $this->documentHash($request->letter);
                if (! hash_equals($request->document_sha256, $sha)) {
                    $this->audit->record(AuditAction::Rejected, 'letters', $request->letter, [], 'The letter changed after it was sent for signing', actor: $user, metadata: [
                        'esign' => 'signature_refused', 'request_id' => $request->id, 'position' => $mine->position, 'expected_sha256' => $request->document_sha256, 'found_sha256' => $sha,
                    ]);

                    return 'tampered';
                }
                $consent = $mine->isEmployee() ? LetterAcceptance::consentFor($request->letter) : self::consent();
                $mine->withAuditAction(AuditAction::Approved)->update([
                    'status' => LetterSigner::SIGNED, 'signed_at' => now(), 'typed_name' => mb_substr($typedName, 0, 255),
                    'ip' => $ip !== null ? mb_substr($ip, 0, 45) : null, 'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 500) : null,
                    'consent_version' => mb_substr($consent['version'], 0, 32), 'consent_text' => $consent['text'], 'document_sha256' => $sha,
                    'signature_kind' => $signature['kind'] ?? null, 'signature_disk' => $signature['disk'] ?? null, 'signature_path' => $signature['path'] ?? null,
                ]);
                $this->audit->record(AuditAction::Approved, 'letters', $request->letter, [], null, actor: $user, metadata: [
                    'esign' => 'signed', 'request_id' => $request->id, 'position' => $mine->position, 'signer' => $mine->name, 'role' => $mine->kind,
                    'document_sha256' => $sha, 'consent_version' => $consent['version'],
                ]);

                $next = $request->currentSigner();
                if ($next === null) {
                    $this->complete($request, $user, $written);
                } else {
                    $this->notifyTurn($request, $next);
                }

                return $request;
            });
        } catch (Throwable $e) {
            self::discard($written);
            throw $e;
        }
        if (is_string($outcome)) {
            throw new RuntimeException(self::REFUSALS[$outcome]);
        }

        return $outcome;
    }

    /** An employee declines only a letter they must accept (humiq.letters.acceptance.decline_types), with the one-time code. */
    public function decline(LetterSigner $signer, ?User $user, string $reason, ?string $ip = null, ?string $userAgent = null): LetterSigningRequest
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw new RuntimeException('Say why you decline (3 to 500 characters).');
        }
        $outcome = DB::transaction(function () use ($signer, $user, $reason, $ip, $userAgent) {
            $request = $this->lockForStep($signer, $user);
            if (is_string($request)) {
                return $request;
            }
            $mine = $request->signers->firstWhere('id', $signer->id);
            if ($mine->isEmployee()) {
                if (! LetterAcceptance::canBeDeclined($request->letter)) {
                    throw new RuntimeException('This letter cannot be declined.');
                }
                self::requireCode($mine);
            }
            $mine->withAuditAction(AuditAction::Rejected)->update([
                'status' => LetterSigner::DECLINED, 'declined_at' => now(), 'decline_reason' => $reason,
                'ip' => $ip !== null ? mb_substr($ip, 0, 45) : null, 'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 500) : null,
            ]);
            $this->close($request, LetterSigningRequest::DECLINED, $user, $reason, AuditAction::Rejected, 'declined', ['position' => $mine->position, 'signer' => $mine->name]);

            return $request;
        });
        if (is_string($outcome)) {
            throw new RuntimeException(self::REFUSALS[$outcome]);
        }

        return $outcome;
    }

    /** Stops an open request (letter.issue), with a reason. */
    public function cancel(LetterSigningRequest $request, User $actor, string $reason): LetterSigningRequest
    {
        if (! $actor->hasPermission('letter.issue')) {
            throw new RuntimeException('You cannot cancel e-signing.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw new RuntimeException('Say why the signing is cancelled (3 to 500 characters).');
        }

        return DB::transaction(function () use ($request, $actor, $reason) {
            $locked = self::requests()->lockForUpdate()->findOrFail($request->id);
            if (! $locked->isOpen()) {
                throw new RuntimeException('Only a request waiting for signatures can be cancelled.');
            }
            $this->loadFor($locked);
            $this->driverOf($locked)->cancel($locked, $reason);
            $this->close($locked, LetterSigningRequest::CANCELLED, $actor, $reason, AuditAction::Cancelled, 'cancelled');

            return $locked;
        });
    }

    /**
     * Called by Letters when a letter is revoked or superseded (inside its transaction): an open request is cancelled, and a
     * signed copy is archived like the letter's own document (kept, hidden from the employee).
     */
    public function letterWithdrawn(Letter $letter, ?User $actor, string $reason): void
    {
        foreach (self::requests()->where('letter_id', $letter->id)->where('status', LetterSigningRequest::PENDING)->lockForUpdate()->get() as $request) {
            $request->setRelation('letter', $letter);
            $request->load('signers');
            try {
                $this->driverOf($request)->cancel($request, 'Letter revoked');
            } catch (Throwable $e) {
                report($e);
            }
            $this->close($request, LetterSigningRequest::CANCELLED, $actor, mb_substr('Letter revoked: '.$reason, 0, 500), AuditAction::Cancelled, 'cancelled', ['by' => 'revoke']);
        }
        foreach (self::requests()->where('letter_id', $letter->id)->where('status', LetterSigningRequest::COMPLETED)->whereNotNull('signed_document_id')->get() as $request) {
            $document = EmployeeDocument::query()->withoutGlobalScopes([AccessScope::class, RestrictedDocumentScope::class])->find($request->signed_document_id);
            if ($document !== null && $document->status !== 'archived') {
                $document->withAuditReason("Letter {$letter->number} revoked")->update(['status' => 'archived']);
            }
        }
    }

    /** Requests past their expiry become expired (humiq:letters:esign-expire). Returns how many. */
    public function expireDue(?CarbonInterface $now = null): int
    {
        $now ??= now();
        $expired = 0;
        foreach (self::requests()->where('status', LetterSigningRequest::PENDING)->where('expires_at', '<=', $now)->orderBy('id')->pluck('id') as $id) {
            $expired += DB::transaction(function () use ($id, $now) {
                $request = self::requests()->lockForUpdate()->find($id);
                if ($request === null || ! $request->isOpen() || $request->expires_at->gt($now)) {
                    return 0;
                }
                $this->loadFor($request);
                $this->close($request, LetterSigningRequest::EXPIRED, null, 'Not signed by '.ViewerClock::at($request->expires_at)?->format('j M Y, H:i'), AuditAction::StatusChange, 'expired');

                return 1;
            });
        }

        return $expired;
    }

    /**
     * The signed copy (a completed request), for people who read letters, the signers, and the employee while the letter is
     * issued. Its hash is checked against the one recorded. Audited.
     *
     * @return array{content: string, name: string, mime: string}
     */
    public function downloadSigned(LetterSigningRequest $request, User $user): array
    {
        if (! $request->isCompleted() || blank($request->signed_file_path)) {
            throw new RuntimeException('The signed copy is not ready.');
        }
        $this->loadFor($request);
        $letter = $request->letter;
        $readsLetters = $user->hasPermission('letter.view') || $user->hasPermission('letter.issue') || $user->hasPermission('letter.manage');
        $signed = $request->signers->contains(fn (LetterSigner $s) => (int) $s->user_id === (int) $user->id);
        $isEmployee = (int) (Employee::query()->withoutGlobalScope(AccessScope::class)->whereKey($request->employee_id)->value('user_id')) === (int) $user->id;
        $own = $letter->status === 'issued' && $isEmployee;
        if (! $readsLetters && ! $signed && ! $own) {
            throw new RuntimeException('You cannot download this signed letter.');
        }
        $content = $this->signedContent($request);
        // The employee's own copy opens with their password; HR's is the file as signed.
        if ($isEmployee) {
            $content = $this->pdf->protect($content, SignedLetterPdf::passwordFor($request->employee_id));
        }
        $this->audit->record(AuditAction::Download, 'letters', $letter, [], null, actor: $user, metadata: ['esign' => 'signed_copy', 'request_id' => $request->id, 'signed_sha256' => $request->signed_sha256]);

        return ['content' => $content, 'name' => Str::slug($letter->number).'-signed.pdf', 'mime' => 'application/pdf'];
    }

    /** The signed copy as stored, checked against the hash recorded when it was made. */
    public function signedContent(LetterSigningRequest $request): string
    {
        if (! $request->isCompleted() || blank($request->signed_file_path)) {
            throw new RuntimeException('The signed copy is not ready.');
        }
        $disk = Storage::disk($request->signed_file_disk ?: config('humiq.documents.disk'));
        $content = $disk->exists($request->signed_file_path) ? (string) $disk->get($request->signed_file_path) : null;
        if ($content === null) {
            throw new RuntimeException('The signed copy is missing.');
        }
        if (! hash_equals((string) $request->signed_sha256, hash('sha256', $content))) {
            throw new RuntimeException('The signed copy no longer matches its recorded hash.');
        }

        return $content;
    }

    /**
     * Signing steps waiting for this person now (their turn, not past expiry, signed in HumIQ): the My work / Task inbox
     * items (LetterSigningTaskSource) and the "waiting for you" marks.
     *
     * @return Collection<int, LetterSigner>
     */
    public function waitingFor(User $user, int $limit = 50): Collection
    {
        $inHumiq = array_values(array_filter(array_keys(LetterSignatureDrivers::DRIVERS), fn (string $key) => $this->drivers->driver($key)->signsInHumiq()));

        return LetterSigner::query()->where('user_id', $user->id)->where('status', LetterSigner::PENDING)
            ->whereHas('request', fn (Builder $q) => $q->withoutGlobalScope(AccessScope::class)->where('status', LetterSigningRequest::PENDING)->where('expires_at', '>', now())->whereIn('driver', $inHumiq))
            ->with(['request' => fn ($q) => $q->withoutGlobalScope(AccessScope::class)->with(['signers', 'letter' => fn ($l) => $l->withoutGlobalScope(AccessScope::class)])])
            ->orderBy('id')->limit($limit)->get()
            ->filter(fn (LetterSigner $s) => $s->request?->letter !== null && $s->request->currentSigner()?->id === $s->id)->values();
    }

    /** Asks an external provider for the request's state and applies it (nothing for the built-in driver). */
    public function refresh(LetterSigningRequest $request, User $actor): LetterSigningRequest
    {
        if (! $actor->hasPermission('letter.issue')) {
            throw new RuntimeException('You cannot check e-signing.');
        }
        $update = $this->driverOf($request)->refresh($request);

        return $update !== null ? $this->applyUpdate($request, $update) : $request;
    }

    /**
     * An external provider's report on a request (callback or status read): signer statuses, then the request's outcome. A
     * closed request ignores later reports; a repeated report changes nothing (idempotent).
     */
    public function applyUpdate(LetterSigningRequest $request, SigningUpdate $update): LetterSigningRequest
    {
        $written = [];
        try {
            return DB::transaction(function () use ($request, $update, &$written) {
                $locked = self::requests()->lockForUpdate()->findOrFail($request->id);
                if (! $locked->isOpen() || $locked->provider_reference !== $update->providerReference) {
                    return $locked;
                }
                $this->loadFor($locked);
                foreach ($update->signers as $reported) {
                    $signer = $locked->signers->firstWhere('position', $reported['position']);
                    if ($signer === null || $signer->status !== LetterSigner::PENDING || $reported['status'] === LetterSigner::PENDING) {
                        continue;
                    }
                    $at = $reported['at'] !== null ? rescue(fn () => Carbon::parse($reported['at']), now(), false) : now();
                    $signed = $reported['status'] === LetterSigner::SIGNED;
                    $signer->withAuditAction($signed ? AuditAction::Approved : AuditAction::Rejected)->update($signed
                        ? ['status' => LetterSigner::SIGNED, 'signed_at' => $at, 'document_sha256' => $locked->document_sha256]
                        : ['status' => LetterSigner::DECLINED, 'declined_at' => $at, 'decline_reason' => $reported['reason']]);
                    $this->audit->record($signed ? AuditAction::Approved : AuditAction::Rejected, 'letters', $locked->letter, [], $signed ? null : $reported['reason'], metadata: [
                        'esign' => $signed ? 'signed' : 'declined_signer', 'request_id' => $locked->id, 'position' => $signer->position, 'signer' => $signer->name, 'via' => $locked->driver,
                    ]);
                }
                $locked->forceFill(['last_synced_at' => now()])->saveQuietly();
                match ($update->status) {
                    LetterSigningRequest::COMPLETED => $this->complete($locked, null, $written),
                    LetterSigningRequest::DECLINED => $this->close($locked, LetterSigningRequest::DECLINED, null,
                        $locked->signers->firstWhere('status', LetterSigner::DECLINED)?->decline_reason ?? 'Declined at the provider', AuditAction::Rejected, 'declined', ['via' => $locked->driver]),
                    LetterSigningRequest::CANCELLED => $this->close($locked, LetterSigningRequest::CANCELLED, null, 'Cancelled at the provider', AuditAction::Cancelled, 'cancelled', ['via' => $locked->driver]),
                    LetterSigningRequest::EXPIRED => $this->close($locked, LetterSigningRequest::EXPIRED, null, 'Expired at the provider', AuditAction::StatusChange, 'expired', ['via' => $locked->driver]),
                    default => null,
                };

                return $locked;
            });
        } catch (Throwable $e) {
            self::discard($written);
            throw $e;
        }
    }

    /**
     * A provider callback (POST /webhooks/esign/{driver}): the driver checks the signature before anything is read; the
     * request is then found by the provider's reference and updated in its own tenant.
     *
     * @param  array<string, mixed>  $headers
     * @return array{0: int, 1: string} HTTP status and outcome
     */
    public function receiveCallback(string $driverKey, string $body, array $headers): array
    {
        if (strlen($body) > (int) config('humiq.letters.esign.callback_max_bytes', 262144)) {
            return [413, 'too_large'];
        }
        $driver = $this->drivers->has($driverKey) ? $this->drivers->driver($driverKey) : null;
        if ($driver === null || $driver->signsInHumiq() || ! $driver->available()) {
            return [404, 'unknown_driver'];
        }
        try {
            $update = $driver->callback($body, array_change_key_case($headers, CASE_LOWER));
        } catch (InvalidSigningCallback $e) {
            Log::warning('E-sign callback rejected', ['driver' => $driverKey, 'reason' => $e->reason]);

            return [$e->status, $e->reason];
        }
        $request = LetterSigningRequest::query()->withoutGlobalScopes()->where('driver', $driverKey)->where('provider_reference', $update->providerReference)->first();
        $tenant = $request !== null ? Tenant::query()->find($request->tenant_id) : null;
        if ($request === null || $tenant === null) {
            return [404, 'unknown_request'];
        }
        try {
            app(TenantContext::class)->runAs($tenant, fn () => $this->applyUpdate(self::requests()->findOrFail($request->id), $update));
        } catch (Throwable $e) {
            report($e);

            return [500, 'not_applied'];
        }

        return [200, 'applied'];
    }

    /**
     * What the evidence certificate says (printed on the signed PDF's last page and kept on the request).
     *
     * @return array<string, mixed>
     */
    public function certificate(LetterSigningRequest $request, CarbonInterface $completedAt): array
    {
        $this->loadFor($request);
        $letter = $request->letter;
        $employee = Employee::query()->withoutGlobalScope(AccessScope::class)->with('person')->find($request->employee_id);
        $driver = $this->driverOf($request);
        $at = fn (?CarbonInterface $time) => $time?->format('j M Y, H:i:s P');

        return [
            'letter_number' => $letter->number,
            'subject' => $letter->subject,
            'employee' => trim(($employee?->person?->full_name ?? '').' ('.($employee?->employee_code ?? '').')'),
            'method' => $driver->label().($driver->signsInHumiq() ? ' — simple electronic signature with consent' : ''),
            'request' => '#'.$request->id.($request->provider_reference ? ' · '.$request->provider_reference : ''),
            'started_at' => $at($request->created_at),
            'started_by' => $request->started_by ? User::query()->whereKey($request->started_by)->value('name') : null,
            'completed_at' => $at($completedAt),
            'document_sha256' => $request->document_sha256,
            'document_name' => $this->letters->file($letter)['name'],
            'authority' => filled($request->signatory_name) ? trim($request->signatory_name.' · '.$request->signatory_designation, ' ·') : null,
            'signers' => $request->signers->sortBy('position')->values()->map(fn (LetterSigner $s) => [
                'position' => $s->position, 'name' => $s->name, 'role' => $s->roleLabel(), 'email' => $s->email, 'typed_name' => $s->typed_name,
                'signed_at' => $at($s->signed_at), 'ip' => $s->ip, 'user_agent' => $s->user_agent, 'consent_version' => $s->consent_version,
                'consent_text' => $s->consent_text, 'document_sha256' => $s->document_sha256,
                'signature' => match ($s->signature_kind) {
                    'drawn' => 'Drawn by the signer', 'typed' => 'Typed name', default => null
                }, 'code_verified_at' => $at($s->otp_verified_at),
            ])->all(),
        ];
    }

    /**
     * Every signer has signed: the signed copy is made (HumIQ e-sign) or fetched (an external provider), stored as a new
     * file and a new employee document, never over the issued ones. Runs with the access scope set aside: it is a system
     * step, and a signer outside the employee's scope must not change what is stored (document versions count every copy).
     *
     * @param  list<array{0: string, 1: string}>  $written  files stored so far, removed by the caller on failure
     */
    private function complete(LetterSigningRequest $request, ?User $actor, array &$written): void
    {
        AccessScope::withoutScoping(function () use ($request, $actor, &$written) {
            $this->loadFor($request);
            $letter = $request->letter;
            $employee = Employee::query()->with('person')->findOrFail($request->employee_id);
            $completedAt = now();
            $certificate = $this->certificate($request, $completedAt);
            $external = $this->driverOf($request)->signedFile($request);
            $content = $external['content'] ?? $this->pdf->render($letter, $certificate, $request->signers, LetterAuthority::under($request));
            $sha = hash('sha256', $content);

            $disk = (string) config('humiq.documents.disk');
            $path = Letters::directory('signed').'/'.Str::ulid().'.pdf';
            Storage::disk($disk)->put($path, $content);
            $written[] = [$disk, $path];
            $tmp = tempnam(sys_get_temp_dir(), 'signed');
            file_put_contents($tmp, $content);
            try {
                $document = $this->documents->store($employee, new UploadedFile($tmp, Str::slug($letter->number).'-signed.pdf', 'application/pdf', null, true),
                    $this->letters->documentType((string) $letter->type), mb_substr($letter->subject.' (signed)', 0, 255), null, $completedAt->toDateString(),
                    'Signed letter '.$letter->number, generatedBySystem: true, supersede: false, notify: false, origin: ['source' => 'esign', 'reference' => (string) $request->id]);
            } finally {
                @unlink($tmp);
            }
            $written[] = [(string) $document->disk, (string) $document->path];

            $request->withAuditAction(AuditAction::StatusChange)->update([
                'status' => LetterSigningRequest::COMPLETED, 'completed_at' => $completedAt, 'closed_at' => $completedAt, 'open_letter_id' => null,
                'signed_file_disk' => $disk, 'signed_file_path' => $path, 'signed_sha256' => $sha, 'signed_document_id' => $document->id, 'certificate' => $certificate,
            ]);
            $this->audit->record(AuditAction::StatusChange, 'letters', $letter, [], null, actor: $actor, metadata: [
                'esign' => 'completed', 'request_id' => $request->id, 'document_sha256' => $request->document_sha256, 'signed_sha256' => $sha, 'signed_document_id' => $document->id,
            ]);
            $this->tell([$request->started_by, $employee->user_id], "Letter {$letter->number} is signed", $request);
            $signer = $request->signers->first(fn (LetterSigner $s) => $s->isEmployee());
            if ($signer !== null) {
                $this->mailEmployee($request, $signer, LetterSigner::MAIL_SIGNED);
            }
        });
    }

    /** Closes an open request (declined, cancelled, expired) and tells whoever started it. */
    private function close(LetterSigningRequest $request, string $status, ?User $actor, ?string $reason, AuditAction $action, string $event, array $metadata = []): void
    {
        $request->withAuditAction($action)->withAuditReason($reason)->update([
            'status' => $status, 'closed_at' => now(), 'closed_by' => $actor?->id, 'close_reason' => $reason !== null ? mb_substr($reason, 0, 500) : null, 'open_letter_id' => null,
        ]);
        $this->audit->record($action, 'letters', $request->letter, [], $reason, actor: $actor, metadata: ['esign' => $event, 'request_id' => $request->id] + $metadata);
        $refusedBy = $status === LetterSigningRequest::DECLINED && $request->acceptance_required
            ? $request->signers->first(fn (LetterSigner $s) => $s->isEmployee() && $s->status === LetterSigner::DECLINED) : null;
        if ($refusedBy !== null) {
            // The employee did not accept their appointment letter: access goes and HR is alerted, in this same transaction.
            app(AppointmentAcceptance::class)->refused($request, $refusedBy);

            return;
        }
        $label = LetterSigningRequest::STATUSES[$status] ?? $status;
        if ((int) $request->started_by !== (int) $actor?->id) {
            $this->tell([$request->started_by], "Signing of letter {$request->letter->number}: ".mb_strtolower($label), $request);
        }
    }

    /**
     * Locks the signer's request and checks that it is this person's turn on an open, unexpired request of an issued letter.
     * Returns a refusal key when the refusal leaves a record behind (the request expired, the letter was withdrawn).
     */
    private function lockForStep(LetterSigner $signer, ?User $user): LetterSigningRequest|string
    {
        $request = self::requests()->lockForUpdate()->find($signer->letter_signing_request_id);
        if ($request === null || ($user !== null && (int) $request->tenant_id !== (int) $user->tenant_id)) {
            throw new RuntimeException('This letter is not yours to sign.');
        }
        $this->loadFor($request);
        $mine = $request->signers->firstWhere('id', $signer->id);
        if ($mine === null || ($user === null ? ! $mine->isEmployee() || $mine->user_id !== null : (int) $mine->user_id !== (int) $user->id)) {
            throw new RuntimeException('This letter is not yours to sign.');
        }
        if (! $this->driverOf($request)->signsInHumiq()) {
            throw new RuntimeException('This letter is signed at the e-sign provider, not in HumIQ.');
        }
        if (! $request->isOpen()) {
            throw new RuntimeException('This signing request is '.mb_strtolower($request->statusLabel()).'.');
        }
        if ($request->isPastExpiry()) {
            $this->close($request, LetterSigningRequest::EXPIRED, null, 'Not signed by '.ViewerClock::at($request->expires_at)?->format('j M Y, H:i'), AuditAction::StatusChange, 'expired');

            return 'expired';
        }
        if ($request->letter->status !== 'issued') {
            $this->letterWithdrawn($request->letter, null, (string) ($request->letter->revoke_reason ?? 'The letter is no longer issued'));

            return 'withdrawn';
        }
        if ($mine->status !== LetterSigner::PENDING) {
            throw new RuntimeException('You have already '.($mine->status === LetterSigner::SIGNED ? 'signed' : 'declined').' this letter.');
        }
        if ($request->currentSigner()?->id !== $mine->id) {
            throw new RuntimeException('It is not your turn to sign yet.');
        }

        return $request;
    }

    private function loadFor(LetterSigningRequest $request): void
    {
        $request->loadMissing(['signers', 'letter' => fn ($q) => $q->withoutGlobalScope(AccessScope::class)]);
        if ($request->letter === null) {
            throw new RuntimeException('The letter of this signing request is missing.');
        }
    }

    private function notifyTurn(LetterSigningRequest $request, LetterSigner $signer): void
    {
        if ($signer->isEmployee()) {
            $this->mailEmployee($request, $signer, LetterSigner::MAIL_LINK);
        }
        $due = $request->expires_at?->format('j M Y');
        $this->tell([$signer->user_id], "Letter to sign: {$request->letter->number}".($due ? " (by {$due})" : ''), $request);
        $signer->forceFill(['notified_at' => now()])->saveQuietly();
    }

    /** The e-mail address was proved with a one-time code moments ago (LetterCodes). */
    private static function requireCode(LetterSigner $signer): void
    {
        $minutes = (int) config('humiq.letters.acceptance.otp_verified_minutes', 15);
        if ($signer->otp_verified_at === null || $signer->otp_verified_at->lt(now()->subMinutes($minutes))) {
            throw new RuntimeException('Enter the code sent to your e-mail.');
        }
    }

    /**
     * An e-mail to the employee about their step (the link, or the signed copy) on the delivery log: sent after the
     * transaction commits, retried and resendable like any other. The signer row is its envelope.
     */
    private function mailEmployee(LetterSigningRequest $request, LetterSigner $signer, string $event): void
    {
        $letter = $request->letter;
        $company = (string) ($letter->context['company']['name'] ?? '');
        $type = mb_strtolower((string) config("humiq.letters.types.{$letter->type}", 'letter'));
        $type = str_ends_with($type, 'letter') || str_ends_with($type, 'certificate') || str_ends_with($type, 'statement') ? $type : "{$type} letter";
        [$subject, $body] = $event === LetterSigner::MAIL_SIGNED
            ? ["Your signed letter {$letter->number}", "Dear {$signer->name},\n\nYour signed {$type} is attached.\n\n".SignedLetterPdf::passwordRule((int) $request->employee_id)]
            : ["Please read and sign: {$letter->subject}", "Dear {$signer->name},\n\n".($company !== '' ? "{$company} has sent you" : 'You have')." your {$type}. Please read it and sign it by "
                .ViewerClock::at($request->expires_at)?->format('j M Y').'.'];
        $delivery = NotificationDelivery::create([
            'user_id' => $signer->user_id, 'channel' => 'email', 'event' => $event, 'subject' => mb_substr($subject, 0, 200), 'body' => $body, 'status' => 'queued',
            'recipient' => $signer->email, 'source_type' => $signer->getMorphClass(), 'source_id' => $signer->getKey(), 'correlation_id' => Context::get('request_id'),
        ]);
        DeliverNotification::dispatch($delivery->id)->afterCommit();
    }

    /** In-app notices only; a failure never stops signing. @param  list<int|null>  $userIds */
    private function tell(array $userIds, string $title, LetterSigningRequest $request): void
    {
        $users = User::forCurrentTenant()->whereIn('id', array_values(array_unique(array_filter(array_map('intval', $userIds)))))->get()->filter(fn (User $u) => $u->isActive());
        if ($users->isNotEmpty()) {
            rescue(fn () => $this->notifier->send($users, ['in_app'], $title, $title.'.', 'letter.esign', $request), null, true);
        }
    }

    /** @param  list<array{0: string, 1: string}>  $written */
    private static function discard(array $written): void
    {
        foreach ($written as [$disk, $path]) {
            rescue(fn () => Storage::disk($disk)->delete($path), null, false);
        }
    }

    public static function sameName(string $typed, string $recorded): bool
    {
        $normal = fn (string $name) => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));

        return $normal($typed) !== '' && $normal($typed) === $normal($recorded);
    }

    /** Signing requests with the access scope set aside (callers check who is asking); tenancy still applies. */
    private static function requests(): Builder
    {
        return LetterSigningRequest::query()->withoutGlobalScope(AccessScope::class);
    }
}
