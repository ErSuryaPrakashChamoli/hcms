<?php

namespace App\Domain\Letters\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Identity\Models\User;
use App\Domain\Letters\Services\LetterAcceptance;
use App\Domain\Notifications\Contracts\MailAction;
use App\Domain\Notifications\Contracts\MailEnvelope;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Documents and letters — e-signature: one person who signs a letter, at their position in the order. `kind` is `user`
 * (signs for the company) or `employee` (the employee signs their own letter). A signature keeps its evidence: the typed
 * name, the consent statement and its version, the time, IP address and browser, and the hash of the letter signed. It is
 * reached only through its request (scoped by employee), so it carries no employee relation of its own.
 *
 * The employee also draws (or types) a signature and enters the one-time code e-mailed to them. It is the source of the
 * e-mails they get: the link to their letter (built when the mail is sent, so the delivery log never holds it) and, once
 * signed, the password-protected signed copy.
 */
#[Fillable(['tenant_id', 'letter_signing_request_id', 'position', 'kind', 'user_id', 'employee_id', 'name', 'email', 'status', 'signed_at', 'declined_at', 'typed_name', 'ip', 'user_agent',
    'consent_version', 'consent_text', 'decline_reason', 'document_sha256', 'provider_reference', 'notified_at',
    'email_kind', 'signature_kind', 'signature_disk', 'signature_path', 'otp_hash', 'otp_tries', 'otp_sent_at', 'otp_expires_at', 'otp_verified_at'])]
class LetterSigner extends Model implements MailAction, MailEnvelope
{
    use Auditable, BelongsToTenant;

    public const PENDING = 'pending';

    public const SIGNED = 'signed';

    public const DECLINED = 'declined';

    /** E-mails about this step (NotificationDelivery events). */
    public const MAIL_LINK = 'letter.sign_request';

    public const MAIL_SIGNED = 'letter.signed_copy';

    public const USER = 'user';

    public const EMPLOYEE = 'employee';

    public const STATUSES = [self::PENDING => 'Waiting', self::SIGNED => 'Signed', self::DECLINED => 'Declined'];

    protected $attributes = ['status' => self::PENDING];

    protected function casts(): array
    {
        return ['position' => 'integer', 'signed_at' => 'datetime', 'declined_at' => 'datetime', 'notified_at' => 'datetime',
            'otp_tries' => 'integer', 'otp_sent_at' => 'datetime', 'otp_expires_at' => 'datetime', 'otp_verified_at' => 'datetime'];
    }

    public function auditModule(): string
    {
        return 'letters';
    }

    public function auditLabel(): string
    {
        return "Signer {$this->position}: {$this->name}";
    }

    public function auditSensitiveAttributes(): array
    {
        return ['ip', 'user_agent', 'email'];
    }

    public function auditExcludedAttributes(): array
    {
        return [...config('humiq.audit.ignored_attributes', []), 'otp_hash', 'otp_tries', 'otp_sent_at', 'otp_expires_at', 'signature_disk', 'signature_path'];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(LetterSigningRequest::class, 'letter_signing_request_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isEmployee(): bool
    {
        return $this->kind === self::EMPLOYEE;
    }

    public function mailAddresses(NotificationDelivery $delivery): array
    {
        return ['to' => [], 'cc' => [], 'bcc' => []];
    }

    public function mailAttachments(NotificationDelivery $delivery): array
    {
        return $delivery->event === self::MAIL_SIGNED ? [app(LetterAcceptance::class)->signedCopy($this)] : [];
    }

    public function mailAction(NotificationDelivery $delivery): ?array
    {
        return $delivery->event === self::MAIL_LINK ? app(LetterAcceptance::class)->mailLink($this) : null;
    }

    public function roleLabel(): string
    {
        return $this->kind === self::EMPLOYEE ? 'Employee' : 'For the company';
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }
}
