<?php

namespace App\Domain\Documents\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Documents\Scopes\RestrictedDocumentScope;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Concerns\ScopedByEmployee;
use App\Domain\Identity\Models\User;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Metadata only; the file itself is on a private disk and served through signed, authorised URLs. */
#[Fillable(['tenant_id', 'employee_id', 'document_type_id', 'title', 'disk', 'path', 'original_name', 'mime_type', 'size_bytes', 'sha256', 'source', 'source_reference', 'version', 'status', 'issued_on', 'expires_on', 'uploaded_by', 'verified_by', 'verified_at', 'review_note', 'upload_comment', 'legal_hold_at', 'legal_hold_by', 'legal_hold_reason', 'file_deleted_at'])]
class EmployeeDocument extends Model
{
    use Auditable, BelongsToTenant;
    use ScopedByEmployee;

    public const STATUSES = ['pending' => 'Pending verification', 'verified' => 'Verified', 'rejected' => 'Rejected', 'archived' => 'Archived'];

    /** Documents governance: documents of a restricted type reach only the people DocumentAccess names (RestrictedDocumentScope). */
    protected static function booted(): void
    {
        static::addGlobalScope(new RestrictedDocumentScope);
    }

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'version' => 'integer',
            'issued_on' => 'date',
            'expires_on' => 'date',
            'verified_at' => 'datetime',
            'legal_hold_at' => 'datetime',
            'file_deleted_at' => 'datetime',
        ];
    }

    public function auditModule(): string
    {
        return 'documents';
    }

    public function auditLabel(): string
    {
        return "{$this->title} v{$this->version}";
    }

    public function auditExcludedAttributes(): array
    {
        return [...config('humiq.audit.ignored_attributes', []), 'path', 'disk'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class, 'document_type_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function isExpired(): bool
    {
        return $this->expires_on !== null && $this->expires_on->isPast();
    }

    public function isSensitive(): bool
    {
        return $this->type?->isSensitive() ?? false;
    }

    public function holder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'legal_hold_by');
    }

    /** Documents governance: a legal hold stops retention and deletion of this document until it is released. */
    public function isOnLegalHold(): bool
    {
        return $this->legal_hold_at !== null;
    }

    /** Retention deleted the file; the record, its metadata and its audit trail stay. */
    public function isFileDeleted(): bool
    {
        return $this->file_deleted_at !== null;
    }
}
