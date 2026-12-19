<?php

namespace App\Domain\Employment\Services;

use App\Domain\Attendance\Models\Shift;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Documents\Scopes\RestrictedDocumentScope;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Employment\Models\EmployeeStatutoryDetail;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Models\ReportingRelationship;
use App\Domain\Employment\Support\DetailsInWords;
use App\Domain\Employment\Support\OnboardingDetails;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\People\Models\Person;
use App\Domain\People\Models\PersonAddress;
use App\Domain\People\Models\PersonEmergencyContact;
use App\Domain\People\Models\PersonExperience;
use App\Domain\People\Models\PersonFamilyMember;
use App\Domain\People\Models\PersonQualification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * What HumIQ has recorded about an upcoming joiner, section by section: in words for HR's check before joining
 * (JoinerChecks), and as a keyed fingerprint that tells whether a section changed since. Dates of the plan (joining date,
 * the day a position starts) are not part of a fingerprint: confirming the joining on another day moves them.
 */
final class JoinerRecord
{
    /** The person's own particulars, as "Personal details" shows them. */
    public const PERSONAL = ['salutation', 'first_name', 'middle_name', 'last_name', 'date_of_birth', 'gender', 'marital_status', 'nationality', 'blood_group',
        'personal_email', 'personal_phone', 'is_fresher'];

    /** Sections that are lists => the person's records they hold. */
    public const LISTS = ['address' => PersonAddress::class, 'emergency_contact' => PersonEmergencyContact::class, 'family' => PersonFamilyMember::class,
        'education' => PersonQualification::class, 'previous_employment' => PersonExperience::class];

    public function __construct(private readonly DetailsInWords $words) {}

    /**
     * @param  bool  $reveal  statutory numbers whole; otherwise only which ones are recorded
     * @return list<array{id: ?int, values: array<string, string>}> one row for a set of fields, one per entry of a list
     */
    public function rows(Employee $employee, string $section, bool $reveal = false): array
    {
        if (isset(self::LISTS[$section])) {
            return $this->entries($employee, $section)->map(fn (Model $r) => ['id' => (int) $r->getKey(),
                'values' => $this->words->of($this->values($r, OnboardingDetails::FIELDS[$section]), OnboardingDetails::FIELDS[$section])])->values()->all();
        }
        $values = match ($section) {
            'employment' => $this->employment($employee),
            'personal' => $this->words->of($this->values($this->person($employee), self::PERSONAL), self::PERSONAL),
            'statutory' => $this->statutory($employee, $reveal),
            default => throw new RuntimeException("Unknown section {$section}."),
        };

        return $values === [] ? [] : [['id' => null, 'values' => $values]];
    }

    /** A keyed digest of the section as recorded now (no personal data in it); null when nothing is recorded. */
    public function fingerprint(Employee $employee, string $section): ?string
    {
        $values = match (true) {
            isset(self::LISTS[$section]) => $this->entries($employee, $section)->map(fn (Model $r) => RecruitmentProfiles::fingerprint($r))->all(),
            $section === 'employment' => $this->placement($employee),
            $section === 'personal' => $this->values($this->person($employee), self::PERSONAL),
            $section === 'statutory' => $this->values($this->statutoryDetail($employee), OnboardingDetails::FIELDS['statutory']),
            default => throw new RuntimeException("Unknown section {$section}."),
        };
        $values = array_filter($values, fn ($v) => $v !== null && $v !== '');

        return $values === [] ? null : hash_hmac('sha256', $section.'|'.json_encode($values), (string) config('app.key'));
    }

    /** @return Collection<int, Model> the person's records of a list section */
    public function entries(Employee $employee, string $section): Collection
    {
        return self::LISTS[$section]::query()->where('person_id', $employee->person_id)->orderBy('id')->get();
    }

    public function person(Employee $employee): ?Person
    {
        return Person::query()->find($employee->person_id);
    }

    public function statutoryDetail(Employee $employee): ?EmployeeStatutoryDetail
    {
        return EmployeeStatutoryDetail::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)->first();
    }

    /** The position they are hired into: the only one still open (null when there is none, or more than one). */
    public function plannedPosition(Employee $employee): ?EmployeePosition
    {
        $open = EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)->whereNull('effective_to')->limit(2)->get();

        return $open->count() === 1 ? $open->first() : null;
    }

    public function plannedManager(Employee $employee): ?Employee
    {
        $line = ReportingRelationship::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)->where('is_primary', true)
            ->whereNull('effective_to')->orderByDesc('effective_from')->orderByDesc('id')->first();

        return $line === null ? null : AccessScope::withoutScoping(fn () => Employee::query()->with('person')->find($line->manager_id));
    }

    /** The shift they are handed over for: it becomes their work schedule when they join (RecruitmentSchedules). */
    public function plannedShift(Employee $employee): ?Shift
    {
        $id = (int) (RecruitmentHandOver::forEmployee($employee)?->position_ids['shift_id'] ?? 0);

        return $id > 0 ? Shift::query()->find($id) : null;
    }

    /** Documents still waiting for HR to verify or reject them, restricted ones included. */
    public function documentsToVerify(Employee $employee): int
    {
        return EmployeeDocument::query()->withoutGlobalScopes([RestrictedDocumentScope::class, AccessScope::class])->where('employee_id', $employee->id)->where('status', 'pending')->count();
    }

    /** @return array<string, string> */
    private function employment(Employee $employee): array
    {
        $position = $this->plannedPosition($employee);
        $rows = ['Joining date' => UpcomingJoiners::expectedDate($employee)?->format('d M Y')];
        foreach (EmployeePosition::DIMENSIONS as [$relation, $label]) {
            $rows[$label] = $position?->{$relation}()->value('name');
        }
        $manager = $this->plannedManager($employee);
        $rows['Reports to'] = $manager === null ? null : "{$manager->person?->display_name} ({$manager->employee_code})";
        $shift = $this->plannedShift($employee);
        $rows['Shift'] = $shift === null ? null : DetailsInWords::shift($shift);

        return array_map(strval(...), array_filter($rows, fn ($v) => $v !== null && $v !== ''));
    }

    /** @return array<string, ?int> */
    private function placement(Employee $employee): array
    {
        $position = $this->plannedPosition($employee);

        return array_map(fn ($v) => $v === null ? null : (int) $v, array_intersect_key($position?->getAttributes() ?? [], EmployeePosition::DIMENSIONS))
            + ['manager_id' => $this->plannedManager($employee)?->id, 'shift_id' => $this->plannedShift($employee)?->id];
    }

    /** @return array<string, string> */
    private function statutory(Employee $employee, bool $reveal): array
    {
        $numbers = $this->words->of($this->values($this->statutoryDetail($employee), OnboardingDetails::FIELDS['statutory']), OnboardingDetails::FIELDS['statutory']);

        return $reveal ? $numbers : array_map(fn () => 'Recorded', $numbers);
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, mixed> plain values: dates as Y-m-d, enums as their value
     */
    private function values(?Model $record, array $fields): array
    {
        if ($record === null) {
            return [];
        }

        return collect($fields)->mapWithKeys(function (string $field) use ($record) {
            $value = $record->getAttribute($field);

            return [$field => $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : ($value instanceof \BackedEnum ? $value->value : $value)];
        })->all();
    }
}
