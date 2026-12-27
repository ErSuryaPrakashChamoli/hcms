<?php

namespace App\Domain\Letters\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Concerns\ScopedByEmployee;
use App\Domain\Identity\Models\User;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Documents and letters — e-signature: one request to sign an issued letter (LetterSigning). Its signers sign in order;
 * `document_sha256` is the issued letter's hash when the request started (every signature checks it again). Once the last
 * signer signs, the signed PDF (the letter and its evidence certificate) is a new file, `signed_file_path` (the letter's
 * own copy) and `signed_document_id` (the employee's copy), with its own `signed_sha256`. `open_letter_id` holds the
 * letter's id while the request is open (unique: one open request per letter).
 */
#[Fillable(['tenant_id', 'letter_id', 'employee_id', 'open_letter_id', 'driver', 'provider_reference', 'status', 'document_id', 'document_sha256', 'employee_signs', 'expires_at',
    'started_by', 'completed_at', 'closed_at', 'closed_by', 'close_reason', 'signed_file_disk', 'signed_file_path', 'signed_sha256', 'signed_document_id', 'certificate', 'last_synced_at',
    'acceptance_required', 'access_withdrawn_at', 'access_status_before', 'access_restored_at', 'access_restored_by',
    'letter_signatory_id', 'signatory_name', 'signatory_designation', 'signatory_signature_disk', 'signatory_signature_path'])]
class LetterSigningRequest extends Model
{
    use Auditable, BelongsToTenant;
    use ScopedByEmployee;

    public const PENDING = 'pending';

    public const COMPLETED = 'completed';

    public const DECLINED = 'declined';

    public const CANCELLED = 'cancelled';

    public const EXPIRED = 'expired';

    public const STATUSES = [self::PENDING => 'Waiting for signatures', self::COMPLETED => 'Signed', self::DECLINED => 'Declined', self::CANCELLED => 'Cancelled', self::EXPIRED => 'Expired'];

    protected $attributes = ['status' => self::PENDING, 'acceptance_required' => false];

    protected function casts(): array
    {
        return [
            'employee_signs' => 'boolean',
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
            'closed_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'certificate' => 'array',
            'acceptance_required' => 'boolean',
            'access_withdrawn_at' => 'datetime',
            'access_restored_at' => 'datetime',
        ];
    }

    public function auditModule(): string
    {
        return 'letters';
    }

    public function auditLabel(): string
    {
        $number = $this->relationLoaded('letter') ? $this->letter?->number : null;

        return 'E-signing of '.($number ?? 'letter #'.$this->letter_id);
    }

    public function auditExcludedAttributes(): array
    {
        return [...config('humiq.audit.ignored_attributes', []), 'signed_file_path', 'signed_file_disk', 'certificate', 'open_letter_id', 'signatory_signature_path', 'signatory_signature_disk'];
    }

    public function letter(): BelongsTo
    {
        return $this->belongsTo(Letter::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function signers(): HasMany
    {
        return $this->hasMany(LetterSigner::class)->orderBy('position');
    }

    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function restorer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'access_restored_by');
    }

    /** The employee did not accept the letter, and nobody has given their access back yet. */
    public function accessIsWithdrawn(): bool
    {
        return $this->access_withdrawn_at !== null && $this->access_restored_at === null;
    }

    public function signedDocument(): BelongsTo
    {
        return $this->belongsTo(EmployeeDocument::class, 'signed_document_id');
    }

    public function isOpen(): bool
    {
        return $this->status === self::PENDING;
    }

    /** Finished with the employee's own signature: the letter is not sent to them again. */
    public function employeeHasSigned(): bool
    {
        return $this->isCompleted() && $this->signers->contains(fn (LetterSigner $signer) => $signer->isEmployee());
    }

    public function isCompleted(): bool
    {
        return $this->status === self::COMPLETED;
    }

    public function isPastExpiry(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    /** The signer whose turn it is (the first one still pending), when the request is open. Needs `signers` loaded. */
    public function currentSigner(): ?LetterSigner
    {
        if (! $this->isOpen()) {
            return null;
        }

        return $this->signers->sortBy('position')->first(fn (LetterSigner $signer) => $signer->status === LetterSigner::PENDING);
    }
}
