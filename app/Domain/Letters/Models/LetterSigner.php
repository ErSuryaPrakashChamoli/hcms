<?php

namespace App\Domain\Letters\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Identity\Models\User;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Documents and letters — e-signature: one person who signs a letter, at their position in the order. `kind` is `user`
 * (signs for the company) or `employee` (the employee signs their own letter). A signature keeps its evidence: the typed
 * name, the consent statement and its version, the time, IP address and browser, and the hash of the letter signed. It is
 * reached only through its request (scoped by employee), so it carries no employee relation of its own.
 */
#[Fillable(['tenant_id', 'letter_signing_request_id', 'position', 'kind', 'user_id', 'employee_id', 'name', 'email', 'status', 'signed_at', 'declined_at', 'typed_name', 'ip', 'user_agent',
    'consent_version', 'consent_text', 'decline_reason', 'document_sha256', 'provider_reference', 'notified_at'])]
class LetterSigner extends Model
{
    use Auditable, BelongsToTenant;

    public const PENDING = 'pending';

    public const SIGNED = 'signed';

    public const DECLINED = 'declined';

    public const USER = 'user';

    public const EMPLOYEE = 'employee';

    public const STATUSES = [self::PENDING => 'Waiting', self::SIGNED => 'Signed', self::DECLINED => 'Declined'];

    protected $attributes = ['status' => self::PENDING];

    protected function casts(): array
    {
        return ['position' => 'integer', 'signed_at' => 'datetime', 'declined_at' => 'datetime', 'notified_at' => 'datetime'];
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

    public function request(): BelongsTo
    {
        return $this->belongsTo(LetterSigningRequest::class, 'letter_signing_request_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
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
