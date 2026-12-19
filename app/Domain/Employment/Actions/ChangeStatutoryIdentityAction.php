<?php

namespace App\Domain\Employment\Actions;

use App\Domain\Employment\Concerns\ChangesProfileData;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeeStatutoryDetail;
use App\Domain\Employment\Services\ProfileChangeGuard;
use App\Domain\Employment\Support\ChangeOrigin;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use Illuminate\Support\Facades\DB;

/**
 * Phase 12: the one write path for an employee's statutory identifiers — PAN, Aadhaar reference, UAN,
 * PF number, ESIC number (Employment's EmployeeStatutoryDetail; highly sensitive, masked in audit).
 * Applicability flags and the tax regime are a separate action (ChangeStatutoryApplicabilityAction).
 * Only the fields given change; the action authorizes, validates, locks the employee, audits and
 * emits employee.statutory_identity_changed without values.
 */
final class ChangeStatutoryIdentityAction
{
    use ChangesProfileData;

    public const FIELDS = ['pan', 'aadhaar_reference', 'uan', 'pf_number', 'esic_number'];

    public function __construct(private readonly ProfileChangeGuard $guard) {}

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'pan' => ['nullable', 'string', 'size:10', 'regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/'],
            'aadhaar_reference' => ['nullable', 'string', 'max:16'],
            'uan' => ['nullable', 'string', 'max:12'],
            'pf_number' => ['nullable', 'string', 'max:32'],
            'esic_number' => ['nullable', 'string', 'max:32'],
        ];
    }

    /** @param  array<string, mixed>  $data  any of FIELDS */
    public function handle(Employee $employee, array $data, User $actor, ?string $reason = null, ?ChangeOrigin $origin = null): EmployeeStatutoryDetail
    {
        $this->guard->authorize($actor, $employee, 'employee.sensitive.update');
        $data = array_intersect_key($data, array_flip(self::FIELDS));
        $clean = $this->validated($data, self::rules());

        return DB::transaction(function () use ($employee, $clean, $reason, $origin) {
            $employee = $this->lockEmployee($employee);
            $detail = $this->detail($employee);
            $operation = $detail->exists ? 'updated' : 'added';
            // HROne setup parity CA-4: PAN, Aadhaar and UAN may need the matching document on file.
            foreach (['pan' => 'statutory.pan', 'aadhaar_reference' => 'statutory.aadhaar', 'uan' => 'statutory.uan'] as $column => $field) {
                if (filled($clean[$column] ?? null) && (string) $clean[$column] !== (string) ($detail->exists ? $detail->getAttribute($column) : '')) {
                    $this->guard->requireLinkedDocument($employee, $field);
                }
            }
            $detail->fill($clean)->withAuditReason($reason, $origin?->reference)->save();
            $this->recordChange($employee, 'employee.statutory_identity_changed', 'statutory', 'Statutory identifiers '.$operation, $detail, $operation, $origin);

            return $detail;
        });
    }

    /**
     * RMS integration: the numbers a recruitment system handed over for an upcoming joiner, written by HumIQ itself with nobody to
     * authorise (RecruitmentProfiles). The same rules and audit; the matching document is not asked for first (those of a
     * hand-over arrive after it) and the hand-over records one timeline entry for everything it files.
     *
     * @param  array<string, mixed>  $data  any of FIELDS
     */
    public function fileAsSystem(Employee $employee, array $data, string $reason): EmployeeStatutoryDetail
    {
        $clean = $this->validated(array_intersect_key($data, array_flip(self::FIELDS)), self::rules());

        return DB::transaction(function () use ($employee, $clean, $reason) {
            $detail = $this->detail($this->lockEmployee($employee));
            $detail->fill($clean)->withAuditReason($reason)->save();

            return $detail;
        });
    }

    private function detail(Employee $employee): EmployeeStatutoryDetail
    {
        return EmployeeStatutoryDetail::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)->lockForUpdate()->first()
            ?? new EmployeeStatutoryDetail(['employee_id' => $employee->id, 'pf_applicable' => true, 'pt_applicable' => true]);
    }
}
