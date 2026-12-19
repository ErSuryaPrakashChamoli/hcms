<?php

namespace App\Domain\Employment\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Identity\Concerns\ScopedByEmployee;
use App\Support\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** Sensitive (blueprint §80): identifiers encrypted at rest, masked in audit, viewing audited. */
#[Fillable(['tenant_id', 'employee_id', 'pan', 'aadhaar_reference', 'uan', 'pf_number', 'esic_number', 'pf_applicable', 'esic_applicable', 'pt_applicable', 'lwf_applicable', 'gratuity_applicable', 'tax_regime', 'pt_state_code', 'metadata', 'disability_category', 'disability_from', 'esi_relief_from'])]
#[Hidden(['pan', 'aadhaar_reference', 'uan', 'pf_number', 'esic_number', 'pan_hash', 'aadhaar_hash'])]
class EmployeeStatutoryDetail extends Model
{
    use Auditable, BelongsToTenant;
    use ScopedByEmployee;

    public const SENSITIVE = ['pan', 'aadhaar_reference', 'uan', 'pf_number', 'esic_number'];

    /** Owner, 2026-11-28: LWF follows the employee's state unless switched off (null = applies where the state has one). */
    protected $attributes = ['lwf_applicable' => null, 'gratuity_applicable' => null];

    /**
     * Owner, 2026-12-19: whether gratuity applies to the employee — everyone, unless switched off for someone who is not
     * an employee, such as a consultant. The salary breakup, payroll, the settlement and the gratuity register all ask here.
     */
    public static function gratuityAppliesTo(Employee $employee): bool
    {
        return (bool) ($employee->loadMissing('statutoryDetail')->statutoryDetail?->gratuity_applicable ?? true);
    }

    /**
     * HROne parity WO-3: an Aadhaar reference shorter than this (a "last four digits" reference) is too short to identify
     * anyone, so it gets no lookup hash and is never compared.
     */
    public const AADHAAR_MATCH_MIN_LENGTH = 12;

    /** HROne parity WO-3: the lookup hashes follow the encrypted identifiers on every save (never filled from outside). */
    protected static function booted(): void
    {
        static::saving(function (self $detail): void {
            if ($detail->isDirty('pan') || ! $detail->exists) {
                $detail->pan_hash = self::panHash($detail->pan);
            }
            if ($detail->isDirty('aadhaar_reference') || ! $detail->exists) {
                $detail->aadhaar_hash = self::aadhaarHash($detail->aadhaar_reference);
            }
        });
    }

    /** Disability categories ESI recognises (S.O. 6339(E)): the Acts a person with disability is one under. */
    public const DISABILITY_CATEGORIES = ['rpwd' => 'Person with disability (Rights of Persons with Disabilities Act, 2016)', 'national_trust' => 'National Trust Act, 1999'];

    /** Whether the employee counts as a person with disability for ESI on the date. */
    public function isPersonWithDisability(CarbonInterface|string|null $on = null): bool
    {
        if (! array_key_exists((string) $this->disability_category, self::DISABILITY_CATEGORIES)) {
            return false;
        }

        return $this->disability_from === null || $this->disability_from->toDateString() <= Carbon::parse($on ?? now())->toDateString();
    }

    protected function casts(): array
    {
        return [
            'pan' => 'encrypted',
            'aadhaar_reference' => 'encrypted',
            'uan' => 'encrypted',
            'pf_number' => 'encrypted',
            'esic_number' => 'encrypted',
            'pf_applicable' => 'boolean',
            'esic_applicable' => 'boolean',
            'pt_applicable' => 'boolean',
            'lwf_applicable' => 'boolean',
            'gratuity_applicable' => 'boolean',
            // AUD-02 (R1): ESI for a person with disability.
            'disability_from' => 'date',
            'esi_relief_from' => 'date',
            'metadata' => 'array',
        ];
    }

    public function auditLabel(): string
    {
        return 'Statutory details';
    }

    public function auditSensitiveAttributes(): array
    {
        return self::SENSITIVE;
    }

    /** HROne parity WO-3: the lookup hashes are derived values, never audited. */
    public function auditExcludedAttributes(): array
    {
        return [...config('humiq.audit.ignored_attributes', []), 'pan_hash', 'aadhaar_hash'];
    }

    /** HROne parity WO-3: the normalised form identifiers are compared in (upper case, no spaces, dots or dashes). */
    public static function normaliseIdentifier(?string $value): string
    {
        return strtoupper(preg_replace('/[\s.\-\/]+/', '', trim((string) $value)) ?? '');
    }

    /** HMAC (app key) of the normalised PAN; null when blank. */
    public static function panHash(?string $pan): ?string
    {
        $value = self::normaliseIdentifier($pan);

        return $value === '' ? null : hash_hmac('sha256', 'pan|'.$value, (string) config('app.key'));
    }

    /** HMAC (app key) of the normalised Aadhaar reference; null when blank or too short to identify anyone. */
    public static function aadhaarHash(?string $reference): ?string
    {
        $value = self::normaliseIdentifier($reference);

        return mb_strlen($value) < self::AADHAAR_MATCH_MIN_LENGTH ? null : hash_hmac('sha256', 'aadhaar|'.$value, (string) config('app.key'));
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public static function mask(?string $value, int $keep = 4): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return str_repeat('•', max(mb_strlen($value) - $keep, 0)).mb_substr($value, -$keep);
    }
}
