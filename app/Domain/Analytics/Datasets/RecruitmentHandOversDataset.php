<?php

namespace App\Domain\Analytics\Datasets;

use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Services\UpcomingJoiners;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Programme M4: the recruitment hand-over pipeline — one row per application a recruitment system handed over (or offered):
 * where it stands, how long each step took, and how its documents fared. Offered pay is never a field. Rows follow the
 * reader's access scope (a hand-over without a joiner is seen only by unscoped readers).
 */
class RecruitmentHandOversDataset extends Dataset
{
    public function key(): string
    {
        return 'recruitment_hand_overs';
    }

    public function label(): string
    {
        return 'Recruitment hand-overs (status, days to hand over and to join, documents)';
    }

    public function category(): string
    {
        return 'Joining & exit';
    }

    public function permissions(): array
    {
        return ['onboarding.view', 'integration.view'];
    }

    public function fields(): array
    {
        $days = fn (?Carbon $from, ?Carbon $to) => $from !== null && $to !== null ? (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay(), false) : null;
        $joinedOn = fn (RecruitmentHandOver $h) => $h->status === 'joined' ? $h->employee?->joining_date : null;
        $reasons = null; // the not-joining reasons, read once per run
        $reason = function (string $code) use (&$reasons): string {
            $reasons ??= app(UpcomingJoiners::class)->reasons();

            return $reasons[$code] ?? $code;
        };
        $documents = fn (RecruitmentHandOver $h, ?string $status = null) => collect((array) ($h->documents ?? []))->filter(fn ($d) => is_array($d) && ($status === null || ($d['status'] ?? null) === $status))->count();

        return [
            'connection' => ['label' => 'Recruitment system', 'type' => 'string', 'value' => fn (RecruitmentHandOver $h) => $h->system?->name],
            'application' => ['label' => 'Application', 'type' => 'string', 'value' => fn (RecruitmentHandOver $h) => $h->application_reference],
            'candidate' => ['label' => 'Candidate reference', 'type' => 'string', 'value' => fn (RecruitmentHandOver $h) => $h->candidate_reference],
            'offer' => ['label' => 'Offer', 'type' => 'string', 'value' => fn (RecruitmentHandOver $h) => $h->offer_reference],
            'requisition' => ['label' => 'Requisition', 'type' => 'string', 'value' => fn (RecruitmentHandOver $h) => $h->requisition_reference],
            'handover_reference' => ['label' => 'Hand-over reference', 'type' => 'string', 'value' => fn (RecruitmentHandOver $h) => $h->handover_reference],
            'status' => ['label' => 'Status', 'type' => 'string', 'value' => fn (RecruitmentHandOver $h) => RecruitmentHandOver::STATUSES[$h->status] ?? $h->status],
            'returning' => ['label' => 'Returning employee', 'type' => 'boolean', 'value' => fn (RecruitmentHandOver $h) => (bool) $h->returning],
            'not_joined_reason' => ['label' => 'Not joining because', 'type' => 'string', 'value' => fn (RecruitmentHandOver $h) => $h->not_joined_reason !== null ? $reason($h->not_joined_reason) : null],
            'offer_released_on' => ['label' => 'Offer released on', 'type' => 'date', 'value' => fn (RecruitmentHandOver $h) => $h->offer_released_at],
            'offer_accepted_on' => ['label' => 'Offer accepted on', 'type' => 'date', 'value' => fn (RecruitmentHandOver $h) => $h->offer_accepted_at],
            'handed_over_on' => ['label' => 'Handed over on', 'type' => 'date', 'value' => fn (RecruitmentHandOver $h) => $h->handed_over_at],
            'preboarding_completed_on' => ['label' => 'Recruitment preboarding completed on', 'type' => 'date', 'value' => fn (RecruitmentHandOver $h) => $h->preboarding_completed_at],
            'expected_joining_date' => ['label' => 'Expected joining date', 'type' => 'date', 'value' => fn (RecruitmentHandOver $h) => $h->expected_joining_date],
            'joined_on' => ['label' => 'Joined on', 'type' => 'date', 'value' => $joinedOn],
            'month' => ['label' => 'Hand-over month', 'type' => 'string', 'value' => fn (RecruitmentHandOver $h) => ($h->handed_over_at ?? $h->offer_accepted_at ?? $h->offer_released_at)?->format('Y-m')],
            'days_release_to_acceptance' => ['label' => 'Days from release to acceptance', 'type' => 'number', 'value' => fn (RecruitmentHandOver $h) => $days($h->offer_released_at, $h->offer_accepted_at)],
            'days_acceptance_to_hand_over' => ['label' => 'Days from acceptance to hand-over', 'type' => 'number', 'value' => fn (RecruitmentHandOver $h) => $days($h->offer_accepted_at, $h->handed_over_at)],
            'days_hand_over_to_joining' => ['label' => 'Days from hand-over to joining', 'type' => 'number', 'value' => fn (RecruitmentHandOver $h) => $days($h->handed_over_at, $joinedOn($h))],
            'employee_code' => ['label' => 'Employee code', 'type' => 'string', 'value' => fn (RecruitmentHandOver $h) => $h->employee?->employee_code],
            'name' => ['label' => 'Name', 'type' => 'string', 'value' => fn (RecruitmentHandOver $h) => $h->employee?->person?->full_name],
            'company' => ['label' => 'Company', 'type' => 'string', 'value' => fn (RecruitmentHandOver $h) => $h->employee?->currentPosition?->company?->name],
            'department' => ['label' => 'Department', 'type' => 'string', 'value' => fn (RecruitmentHandOver $h) => $h->employee?->currentPosition?->department?->name],
            'designation' => ['label' => 'Designation', 'type' => 'string', 'value' => fn (RecruitmentHandOver $h) => $h->employee?->currentPosition?->designation?->name],
            'documents' => ['label' => 'Documents sent', 'type' => 'number', 'value' => fn (RecruitmentHandOver $h) => $documents($h)],
            'documents_failed' => ['label' => 'Documents not received', 'type' => 'number', 'value' => fn (RecruitmentHandOver $h) => $documents($h, 'failed') + $documents($h, 'refused')],
            'last_event' => ['label' => 'Last event', 'type' => 'string', 'value' => fn (RecruitmentHandOver $h) => $h->last_event_type],
            'last_event_on' => ['label' => 'Last event on', 'type' => 'date', 'value' => fn (RecruitmentHandOver $h) => $h->last_event_at],
            'count' => ['label' => 'Hand-overs (1 per row)', 'type' => 'number', 'value' => fn () => 1],
        ];
    }

    public function query(): Builder
    {
        return RecruitmentHandOver::query()->with(['system', 'employee.person', 'employee.currentPosition.company', 'employee.currentPosition.department', 'employee.currentPosition.designation'])
            ->orderByDesc('id');
    }
}
