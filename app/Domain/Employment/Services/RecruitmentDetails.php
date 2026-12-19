<?php

namespace App\Domain\Employment\Services;

use App\Domain\Configuration\Services\OptionLists;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeeStatutoryDetail;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Support\OnboardingDetails;
use App\Domain\Employment\Support\RecruitmentOffer;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Integration\Support\LinkableEntities;
use App\Domain\Onboarding\Support\ProfileSections;
use App\Support\Geography\Countries;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * RMS integration, contract 1.3: everything a recruitment system handed over about one joiner, in one place and in words, for
 * HR ("Details from recruitment" on the upcoming joiners register, the employee page and the connection page) and for the
 * notice HR gets. Values are shown as they were sent, with what HumIQ made of them where that differs.
 *
 * Statutory numbers are never shown whole: someone holding employee.sensitive.view sees the last four characters, anyone else
 * only which ones arrived. The offered pay needs compensation.view. Bank details are never part of a hand-over.
 */
final class RecruitmentDetails
{
    private const LABELS = ['pan' => 'PAN', 'aadhaar_reference' => 'Aadhaar', 'uan' => 'UAN', 'pf_number' => 'PF number', 'esic_number' => 'ESIC number',
        'is_fresher' => 'Fresher', 'is_dependent' => 'Dependent', 'is_highest' => 'Highest qualification', 'state_code' => 'State', 'country_code' => 'Country',
        'board_or_university' => 'Board or university', 'grade_or_score' => 'Grade or score', 'personal_email' => 'Personal e-mail', 'email' => 'E-mail', 'from_date' => 'From', 'to_date' => 'To'];

    /** Codes are shown by their name: field => [option list or config key, whether it is an option list]. */
    private const OPTIONS = ['salutation' => ['salutations', true], 'relation' => ['family_relations', true], 'mode' => ['qualification_modes', true],
        'gender' => ['humiq.people.genders', false], 'marital_status' => ['humiq.people.marital_statuses', false], 'type' => ['humiq.people.address_types', false], 'state_code' => ['humiq.compliance.states', false]];

    /** @var array<string, array<string, string>> */
    private array $options = [];

    public function __construct(private readonly LinkableEntities $entities, private readonly OptionLists $lists) {}

    /**
     * The hand-over for a screen: each section with its rows of label => value (one row for a set of fields, one per entry of
     * a list).
     *
     * @return list<array{key: string, title: string, note: ?string, rows: list<array<string, string>>}>
     */
    public function sections(RecruitmentHandOver $handOver, User $viewer): array
    {
        $employee = $this->employee($handOver);
        $sections = [$this->section('employment', 'Employment', [$this->employment($handOver, $employee)]), $this->section('hand_over', 'Hand-over', [$this->handOver($handOver)],
            $handOver->status === 'joined' && ! $handOver->returning ? 'They have joined: the details the candidate gave are on the employee\'s own record.' : null)];
        if ($viewer->hasPermission('compensation.view') && ($pay = $this->pay($handOver)) !== []) {
            $sections[] = $this->section('pay', 'Offered pay', [$pay], 'A draft for HR: it reaches payroll only through a salary you propose.');
        }

        $details = (array) ($handOver->onboarding ?? []);
        if (($details['candidate'] ?? []) !== []) {
            $sections[] = $this->section('candidate', 'Candidate', [$this->words($details['candidate'], RecruitmentOffer::CANDIDATE_FIELDS)]);
        }
        foreach (array_intersect(OnboardingDetails::SECTIONS, array_keys($details)) as $key) {
            $sections[] = $key === 'statutory'
                ? $this->section($key, ProfileSections::label($key), [$this->statutory($details[$key], $viewer)])
                : $this->section($key, ProfileSections::label($key), array_map(fn ($row) => $this->words((array) $row, OnboardingDetails::FIELDS[$key]),
                    in_array($key, OnboardingDetails::SINGLE, true) ? [$details[$key]] : array_values($details[$key])));
        }
        $documents = $this->documents($handOver);
        if ($documents !== []) {
            $sections[] = $this->section('documents', 'Documents', $documents);
        }

        return $sections;
    }

    /** @return array<string, string> label => value of the planned employment, what is missing left out */
    public function employment(RecruitmentHandOver $handOver, ?Employee $employee): array
    {
        $rows = ['Joining date' => (($employee !== null && ! $handOver->returning ? UpcomingJoiners::expectedDate($employee) : null) ?? $handOver->expected_joining_date)?->format('d M Y')];
        foreach (['company' => 'company_id'] + array_map(fn (array $d) => $d[1], RecruitmentMasters::DIMENSIONS) as $dimension => $column) {
            $rows[ucfirst(str_replace('_', ' ', $dimension))] = $this->placed($handOver, $dimension, $column);
        }
        $rows['Reports to'] = $this->manager($handOver);
        $rows['Shift'] = $this->placed($handOver, 'shift', 'shift_id');

        return array_filter($rows, fn (?string $v) => $v !== null && $v !== '');
    }

    /** @return list<string> the candidate's own sections received, by name */
    public function received(RecruitmentHandOver $handOver): array
    {
        return OnboardingDetails::labels(array_values(array_intersect(OnboardingDetails::SECTIONS, array_keys((array) ($handOver->onboarding ?? [])))));
    }

    /** Whether this viewer sees (the last characters of) statutory numbers on it: the view is then audited. */
    public function showsStatutory(RecruitmentHandOver $handOver, User $viewer): bool
    {
        return isset($handOver->onboarding['statutory']) && $viewer->hasPermission('employee.sensitive.view');
    }

    /** The name HumIQ placed it as; what was sent too when that differs or could not be placed. */
    private function placed(RecruitmentHandOver $handOver, string $dimension, string $column): ?string
    {
        $sent = $handOver->position[$dimension] ?? null;
        $id = (int) ($handOver->position_ids[$column] ?? 0);
        $record = $id > 0 ? $this->entities->find($dimension, $id) : null;
        if ($record === null) {
            return $sent === null ? null : ($handOver->employee_id !== null ? "{$sent} (not set here)" : (string) $sent);
        }
        $name = (string) $record->getAttribute('name');
        if ($dimension === 'shift' && $record->getAttribute('start_time') !== null && $record->getAttribute('end_time') !== null) {
            $name .= ' ('.substr((string) $record->getAttribute('start_time'), 0, 5).'–'.substr((string) $record->getAttribute('end_time'), 0, 5).')';
        }

        return $sent === null || in_array(mb_strtolower((string) $sent), [mb_strtolower((string) $record->getAttribute('name')), mb_strtolower((string) $record->getAttribute('code'))], true) ? $name : "{$name} (sent as {$sent})";
    }

    private function manager(RecruitmentHandOver $handOver): ?string
    {
        $id = (int) ($handOver->position_ids['manager_id'] ?? 0);
        $manager = $id > 0 ? AccessScope::withoutScoping(fn () => Employee::query()->with('person')->find($id)) : null;
        if ($manager !== null) {
            return "{$manager->person?->display_name} ({$manager->employee_code})";
        }
        $sent = $handOver->manager['employee_code'] ?? ($handOver->manager['email'] ?? null);

        return $sent === null ? null : "{$sent} (not set here)";
    }

    /** @return array<string, string> */
    private function handOver(RecruitmentHandOver $handOver): array
    {
        $when = fn (?Carbon $at) => $at?->format('d M Y, H:i');

        return array_filter(['From' => (string) $handOver->system()->value('name'), 'Application' => $handOver->application_reference, 'Offer' => $handOver->offer_reference,
            'Requisition' => $handOver->requisition_reference, 'Hand-over' => $handOver->handover_reference, 'Offer accepted' => $when($handOver->offer_accepted_at),
            'Preboarding completed' => $when($handOver->preboarding_completed_at), 'Handed over' => $when($handOver->handed_over_at)], fn ($v) => $v !== null && $v !== '');
    }

    /** @return array<string, string> */
    private function pay(RecruitmentHandOver $handOver): array
    {
        $currency = $handOver->offer_currency ? $handOver->offer_currency.' ' : '';
        $amount = fn (?string $v) => $v === null || (float) $v === 0.0 ? null : $currency.number_format((float) $v, 2);

        return array_filter(['CTC for one year' => $amount($handOver->offered_ctc), 'Of which variable' => $amount($handOver->offered_variable_pay),
            'Joining bonus (once)' => $amount($handOver->offered_joining_bonus), 'Salary structure' => $handOver->salary_template], fn ($v) => $v !== null && $v !== '');
    }

    /**
     * @param  array<string, string>  $numbers
     * @return array<string, string>
     */
    private function statutory(array $numbers, User $viewer): array
    {
        $reveal = $viewer->hasPermission('employee.sensitive.view');

        return collect(OnboardingDetails::FIELDS['statutory'])->filter(fn (string $f) => filled($numbers[$f] ?? null))
            ->mapWithKeys(fn (string $f) => [self::label($f) => $reveal ? (string) EmployeeStatutoryDetail::mask((string) $numbers[$f]) : 'Received'])->all();
    }

    /** @return list<array<string, string>> */
    private function documents(RecruitmentHandOver $handOver): array
    {
        $states = ['stored' => 'On file, to verify', 'queued' => 'Being fetched', 'failed' => 'Not taken', 'refused' => 'Not taken'];

        return collect((array) ($handOver->documents ?? []))->filter(fn ($d) => is_array($d))->map(fn (array $d) => array_filter([
            'Document' => RecruitmentDocuments::TYPES[$d['type'] ?? ''][1] ?? Str::headline((string) ($d['type'] ?? 'Document')),
            'File' => $d['file_name'] ?? null,
            'Status' => ($states[$d['status'] ?? ''] ?? 'Being fetched').(filled($d['problem'] ?? null) ? ': '.$d['problem'] : ''),
        ]))->values()->all();
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $order
     * @return array<string, string>
     */
    private function words(array $values, array $order): array
    {
        $rows = [];
        foreach ($order as $field) {
            $value = $values[$field] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            $rows[self::label($field)] = match (true) {
                is_bool($value) => $value ? 'Yes' : 'No',
                $field === 'country_code' => Countries::all()[$value] ?? (string) $value,
                isset(self::OPTIONS[$field]) => $this->option($field, (string) $value),
                preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value) === 1 => Carbon::parse((string) $value)->format('d M Y'),
                default => (string) $value,
            };
        }

        return $rows;
    }

    private function option(string $field, string $code): string
    {
        [$key, $list] = self::OPTIONS[$field];

        return (string) (($this->options[$field] ??= $list ? $this->lists->labels($key) : (array) config($key, []))[$code] ?? $code);
    }

    private static function label(string $field): string
    {
        return self::LABELS[$field] ?? ucfirst(str_replace('_', ' ', $field));
    }

    /**
     * @param  list<array<string, string>>  $rows
     * @return array{key: string, title: string, note: ?string, rows: list<array<string, string>>}
     */
    private function section(string $key, string $title, array $rows, ?string $note = null): array
    {
        return ['key' => $key, 'title' => $title, 'note' => $note, 'rows' => $rows];
    }

    private function employee(RecruitmentHandOver $handOver): ?Employee
    {
        return $handOver->employee_id === null ? null : AccessScope::withoutScoping(fn () => Employee::query()->find($handOver->employee_id));
    }
}
