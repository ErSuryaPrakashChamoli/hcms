<?php

namespace App\Domain\Employment\Services;

use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Support\OnboardingDetails;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Integration\Models\InboundEvent;
use App\Domain\Integration\Models\IntegrationSystem;
use App\Domain\Notifications\Services\Notifier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * RMS integration, contract 1.3: tells HR, in HumIQ and by e-mail, when a recruitment system hands someone over — who, when
 * they join, their role, reporting manager and shift, which of their own details arrived and what is still to collect — so
 * the onboarding can start without asking recruitment again.
 *
 * - received(): everyone who moves employees through the lifecycle (employee.lifecycle) and may see this employee.
 * - lateDocuments(): the same people, when documents follow for someone who has joined.
 * - parked(): an event HumIQ cannot apply until a question is answered (its own, or that of an earlier event of the same
 *   application), to those who answer it (integration.manage).
 *
 * A message names sections and organisation values only: never a statutory number, the offered pay or another personal value.
 * One that cannot be stored never holds up the hand-over.
 */
final class RecruitmentHandOverNotices
{
    private const CHANNELS = ['in_app', 'email'];

    public function __construct(private readonly Notifier $notifier, private readonly AccessScopes $scopes, private readonly RecruitmentDetails $details, private readonly UpcomingJoiners $joiners) {}

    /**
     * @param  bool  $first  false when the same hand-over is sent again
     * @param  array{candidate: list<string>, filed: list<string>, kept: list<string>}  $received  RecruitmentProfiles::receive()
     * @param  list<string>  $notes  what HumIQ could not place (RecruitmentMasters)
     */
    public function received(RecruitmentHandOver $handOver, Employee $employee, IntegrationSystem $system, InboundEvent $event, bool $first, array $received, array $notes = []): void
    {
        $name = (string) ($employee->person()->first()?->display_name ?? $employee->employee_code);
        $formal = $event->event_type === 'candidate.handed_over';
        $subject = match (true) {
            ! $first => "Handed over again: {$name}",
            $handOver->returning => "Returning employee handed over: {$name}",
            default => ($formal ? 'New joiner handed over' : 'New joiner from '.$system->name).": {$name}",
        };
        $this->send(fn (User $u) => $u->hasPermission('employee.lifecycle') && (int) $u->id !== (int) $employee->user_id && $this->scopes->allows($u, $employee),
            $subject, fn () => $this->body($handOver, $employee, $system, $name, $formal, $received, $notes), 'employee.recruitment_handed_over', $employee);
    }

    /** Letters and proofs sent for someone who has already joined: they only have to be verified. */
    public function lateDocuments(Employee $employee, IntegrationSystem $system, int $count): void
    {
        $name = (string) ($employee->person()->first()?->display_name ?? $employee->employee_code);
        $this->send(fn (User $u) => $u->hasPermission('employee.lifecycle') && (int) $u->id !== (int) $employee->user_id && $this->scopes->allows($u, $employee),
            "Documents to verify: {$name}", fn () => "{$system->name} sent {$count} more ".Str::plural('document', $count)." for {$name} ({$employee->employee_code}), who has already joined. Nothing else of their record changes.\n"
                .'Verify them on the employee\'s Documents once they are on file.', 'employee.recruitment_documents_late', $employee);
    }

    /** @param  list<string>  $reasons  why it waits, in words (RecruitmentAcknowledgements::REASONS) */
    public function parked(InboundEvent $event, IntegrationSystem $system, array $reasons): void
    {
        $candidate = is_array($event->payload) ? (array) ($event->payload['candidate'] ?? []) : [];
        $name = trim(collect(['first_name', 'last_name'])->map(fn (string $f) => is_string($candidate[$f] ?? null) ? mb_substr($candidate[$f], 0, 100) : '')->implode(' '));
        $who = $name !== '' ? $name : 'application '.$event->subject_reference;
        $formal = $event->event_type === 'candidate.handed_over';
        $what = str_replace(['.', '_'], ' ', $event->event_type);
        $this->send(fn (User $u) => $u->hasPermission('integration.manage'), ($formal ? 'Hand-over' : 'Recruitment update').' waiting for an answer: '.$who,
            fn () => implode("\n", [$formal ? "{$system->name} handed over {$who} (application {$event->subject_reference}), but it is not applied yet:"
                : "{$system->name} sent \"{$what}\" for {$who} (application {$event->subject_reference}), but it is not applied yet:", ...array_map(fn (string $r) => "- {$r}", $reasons),
                'Answer it in your Task inbox.']), 'employee.recruitment_hand_over_waiting', $event);
    }

    /**
     * @param  array{candidate: list<string>, filed: list<string>, kept: list<string>}  $received
     * @param  list<string>  $notes
     */
    private function body(RecruitmentHandOver $handOver, Employee $employee, IntegrationSystem $system, string $name, bool $formal, array $received, array $notes): string
    {
        $lines = [$formal ? "{$system->name} handed over {$name} ({$employee->employee_code})".($handOver->handed_over_at ? ' on '.$handOver->handed_over_at->format('d M Y') : '').'.'
            : "{$name} ({$employee->employee_code}) is an upcoming joiner from {$system->name}."];
        if ($handOver->returning) {
            $lines[] = 'They worked here before: their record was not changed. Compare the details and re-employ them on the day.';
        }
        $lines[] = '';
        foreach ($this->details->employment($handOver, $employee) as $label => $value) {
            $lines[] = "{$label}: {$value}";
        }

        $lines[] = '';
        $sections = $this->details->received($handOver);
        $lines[] = 'Details received: '.($sections !== [] ? implode(', ', $sections) : 'none besides the offer').'.';
        if ($received['kept'] !== []) {
            $lines[] = 'Already recorded here and not changed: '.implode(', ', OnboardingDetails::labels($received['kept'])).'.';
        }
        $documents = count((array) ($handOver->documents ?? []));
        if ($documents > 0) {
            $lines[] = "Documents sent: {$documents}. Verify them once they are on file.";
        }
        $missing = $handOver->returning ? [] : $this->joiners->missingProfileSections($employee);
        if ($missing !== []) {
            $lines[] = 'Still to collect: '.implode(', ', $missing).'.';
        }
        array_push($lines, ...$notes);
        $lines[] = '';
        $lines[] = $handOver->returning ? 'See everything under "Details from recruitment" on their record.'
            : 'Check everything, and correct what is wrong, under People → Upcoming joiners → "Check details" before marking them as joined.';

        return implode("\n", $lines);
    }

    /**
     * @param  callable(User): bool  $to
     * @param  callable(): string  $body
     */
    private function send(callable $to, string $subject, callable $body, string $event, Model $source): void
    {
        try {
            DB::transaction(function () use ($to, $subject, $body, $event, $source) {
                /** @var Collection<int, User> $users */
                $users = User::query()->forCurrentTenant()->orderBy('id')->get()->filter(fn (User $u) => $u->isActive() && $to($u))->values();
                if ($users->isNotEmpty()) {
                    $this->notifier->send($users, self::CHANNELS, $subject, $body(), $event, $source);
                }
            });
        } catch (Throwable $e) {
            report($e);
        }
    }
}
