<?php

namespace App\Domain\Employment\Services;

use App\Domain\Attendance\Models\Shift;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Support\DetailsInWords;
use App\Domain\Employment\Support\OnboardingDetails;
use App\Domain\Employment\Support\RecruitmentOffer;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Integration\Support\LinkableEntities;
use App\Domain\Onboarding\Support\ProfileSections;
use App\Filament\Support\Compensation\SalaryFormat;
use App\Support\Tenancy\ViewerClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * RMS integration, contract 1.3: everything a recruitment system handed over about one joiner, in one place and in words, for
 * HR ("Details from recruitment" on the upcoming joiners register, the employee page and the connection page) and for the
 * notice HR gets. Values are shown as they were sent, with what HumIQ made of them where that differs.
 *
 * Statutory numbers are shown whole to someone holding employee.sensitive.view (owner, 2026-12-19: HR checks them against the
 * documents; the view is audited), anyone else sees only which ones arrived. The offered pay needs compensation.view. Bank
 * details are never part of a hand-over.
 */
final class RecruitmentDetails
{
    public function __construct(private readonly LinkableEntities $entities, private readonly DetailsInWords $words) {}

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
            $sections[] = $this->section('candidate', 'Candidate', [$this->words->of($details['candidate'], RecruitmentOffer::CANDIDATE_FIELDS)]);
        }
        foreach (array_intersect(OnboardingDetails::SECTIONS, array_keys($details)) as $key) {
            $sections[] = $key === 'statutory'
                ? $this->section($key, ProfileSections::label($key), [$this->statutory($details[$key], $viewer)])
                : $this->section($key, ProfileSections::label($key), array_map(fn ($row) => $this->words->of((array) $row, OnboardingDetails::FIELDS[$key]),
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

    /** Whether this viewer sees the statutory numbers on it: the view is then audited. */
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
        $same = [$name, (string) $record->getAttribute('code')];
        if ($record instanceof Shift) {
            // "General" and "General (09:00–18:00)" are the same shift.
            $same[] = (string) preg_replace('/\s*\([^()]*\)$/u', '', $name);
            $name = DetailsInWords::shift($record);
        }

        return $sent === null || in_array(mb_strtolower((string) $sent), array_map(mb_strtolower(...), $same), true) ? $name : "{$name} (sent as {$sent})";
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
        $when = fn (?Carbon $at) => $at?->copy()->setTimezone(ViewerClock::zone())->format('d M Y, H:i T');

        return array_filter(['From' => (string) $handOver->system()->value('name'), 'Application' => $handOver->application_reference, 'Offer' => $handOver->offer_reference,
            'Requisition' => $handOver->requisition_reference, 'Hand-over' => $handOver->handover_reference, 'Offer accepted' => $when($handOver->offer_accepted_at),
            'Preboarding completed' => $when($handOver->preboarding_completed_at), 'Handed over' => $when($handOver->handed_over_at)], fn ($v) => $v !== null && $v !== '');
    }

    /** @return array<string, string> */
    private function pay(RecruitmentHandOver $handOver): array
    {
        $currency = $handOver->offer_currency;
        $amount = fn (?string $v) => $v === null || (float) $v === 0.0 ? null : SalaryFormat::money((float) $v, $currency, symbol: filled($currency));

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
            ->mapWithKeys(fn (string $f) => [DetailsInWords::label($f) => $reveal ? (string) $numbers[$f] : 'Received'])->all();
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
