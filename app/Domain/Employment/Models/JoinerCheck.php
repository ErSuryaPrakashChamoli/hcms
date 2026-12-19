<?php

namespace App\Domain\Employment\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Identity\Concerns\ScopedByEmployee;
use App\Domain\Identity\Models\User;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * HR's check of one section of an upcoming joiner's details before they join (JoinerChecks): who, when, and the keyed
 * fingerprint of the section as they saw it. Written only by JoinerChecks.
 */
#[Fillable(['tenant_id', 'employee_id', 'section', 'fingerprint', 'checked_by', 'checked_at'])]
class JoinerCheck extends Model
{
    use Auditable, BelongsToTenant, ScopedByEmployee;

    protected function casts(): array
    {
        return ['checked_at' => 'datetime', 'employee_id' => 'integer', 'checked_by' => 'integer'];
    }

    public function auditModule(): string
    {
        return 'employment';
    }

    public function auditLabel(): string
    {
        return "Joiner details checked: {$this->section}";
    }

    /** The fingerprint is bookkeeping: what changed is audited on the records themselves. */
    public function auditExcludedAttributes(): array
    {
        return [...config('humiq.audit.ignored_attributes', []), 'fingerprint'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }
}
