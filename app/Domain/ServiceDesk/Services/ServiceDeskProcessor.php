<?php

namespace App\Domain\ServiceDesk\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Employment\Models\Employee;
use App\Domain\Grievance\Models\Grievance;
use App\Domain\Grievance\Services\GrievanceEscalations;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Knowledge\Services\KnowledgeBase;
use App\Domain\ServiceDesk\Events\ServiceDeskEvent;
use App\Domain\ServiceDesk\Exceptions\ServiceDeskRuleViolation;
use App\Domain\ServiceDesk\Models\ServiceDeskReminderLog;
use App\Domain\ServiceDesk\Models\Ticket;
use App\Domain\ServiceDesk\Support\EscalationLadder;
use App\Support\Tenancy\ViewerClock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Phase 12: the scheduled service-desk run for one tenant (`humiq:service-desk:process`, hourly,
 * withoutOverlapping, onOneServer).
 *
 * **What it does:**
 * - promotes due catalogue versions;
 * - warns of approaching SLAs;
 * - escalates breaches by level;
 * - reminds about requests waiting too long for the employee or for HR;
 * - auto-closes resolved requests;
 * - escalates overdue grievances;
 * - sends a weekly policy-acknowledgement reminder.
 *
 * **Escalation levels (HCM programme K).** An SLA policy or a grievance category may name escalation levels
 * (EscalationLadder): each fires once, when the first response or the resolution is overdue by its hours, to the people
 * it names. Without levels, requests escalate to the policy's role every repeat interval up to its maximum, and
 * grievances remind their handler once a day past the due date, as before.
 *
 * **Deterministic and idempotent.** Each notification first claims a service_desk_reminder_logs row
 * keyed by kind, subject and a deterministic bucket (the due time, the escalation level, the
 * waiting-period number, the week). A second run, a retried job or a concurrent worker cannot send it
 * twice. Escalation levels move under the request lock (RequestLifecycle). A reminder never triggers
 * another.
 *
 * **Bounded.** It reads open requests through the (tenant, status, due_at) index in id chunks; it never
 * scans the full ticket table. Each request is processed in its own transaction.
 */
final class ServiceDeskProcessor
{
    /** HCM programme K: the notification template (key) an SLA policy's escalation levels use when the tenant has one. */
    public const TICKET_TEMPLATE_KEY = 'servicedesk_ticket_escalated';

    public function __construct(
        private readonly SlaClock $sla,
        private readonly RequestLifecycle $lifecycle,
        private readonly CaseAccess $access,
        private readonly ServiceCatalogue $catalogue,
        private readonly GrievanceEscalations $grievanceEscalations,
        private readonly EscalationRecipients $recipients,
        private readonly EscalationNotices $notices,
    ) {}

    /** @return array<string, int> */
    public function run(): array
    {
        $result = ['promoted' => $this->catalogue->promoteDue(), 'warned' => 0, 'escalated' => 0, 'waiting_employee' => 0, 'waiting_hr' => 0, 'auto_closed' => 0, 'grievances' => 0, 'acknowledgements' => 0];
        $now = Carbon::now();

        // Approaching SLA: due within the next week, not paused, past the policy's warning share.
        Ticket::query()->withoutGlobalScope(AccessScope::class)->with('slaPolicy')->whereIn('status', Ticket::OPEN)->whereNull('sla_paused_at')
            ->where('due_at', '>', $now)->where('due_at', '<=', $now->copy()->addDays(7))->chunkById(200, function ($tickets) use (&$result) {
                foreach ($tickets as $ticket) {
                    $warn = (int) ($ticket->slaPolicy?->warn_percent ?? 75);
                    if (($this->sla->usedPercent($ticket) ?? 0) >= $warn && $this->claim('sla_warning', $ticket, 'due:'.$ticket->due_at->timestamp)) {
                        ServiceDeskEvent::dispatch('servicedesk.ticket.sla_warning', $ticket, $this->lifecycle->context($ticket) + ['due_at' => $ticket->due_at->toDateTimeString()], $this->workers($ticket));
                        $result['warned']++;
                    }
                }
            });

        // Breached: escalate one level per repeat interval, up to the policy's maximum (policies without escalation levels).
        Ticket::query()->withoutGlobalScope(AccessScope::class)->with(['slaPolicy.escalationRole', 'category.escalationRole'])->whereIn('status', Ticket::OPEN)->whereNull('sla_paused_at')
            ->where('due_at', '<', $now)->chunkById(200, function ($tickets) use (&$result, $now) {
                foreach ($tickets as $ticket) {
                    $policy = $ticket->slaPolicy;
                    if ($policy?->escalationLevels() !== null) {
                        continue;
                    }
                    $repeat = max(1, (int) ($policy?->escalation_repeat_hours ?? 24));
                    $max = max(1, (int) ($policy?->max_escalation_level ?? 1));
                    $level = min($max, 1 + intdiv((int) floor($ticket->due_at->diffInHours($now, true)), $repeat));
                    if ($level <= (int) $ticket->escalation_level || ! $this->claim('escalation', $ticket, 'L'.$level.'@'.$ticket->due_at->timestamp)) {
                        continue;
                    }
                    try {
                        $role = $policy?->escalationRole ?? $ticket->category?->escalationRole;
                        $recipients = array_values(array_unique(array_filter([...($role?->users()->get()->filter(fn (User $u) => $u->isActive() && $this->access->canView($u, $ticket))->pluck('id')->all() ?? []), $ticket->assignee_id])));
                        $this->lifecycle->move($ticket, null, null, AuditAction::RequestEscalated, 'SLA breached', ['escalation_level' => $level, 'escalated_at' => now()], 'system',
                            guard: fn (Ticket $fresh) => $fresh->isOpen() && $fresh->sla_paused_at === null && (int) $fresh->escalation_level < $level ?: throw new ServiceDeskRuleViolation('Already handled.'),
                            notify: ['event' => 'servicedesk.ticket.escalated', 'context' => ['due_at' => $ticket->due_at->toDateTimeString(), 'level' => $level], 'recipients' => $recipients],
                            metadata: ['level' => $level, 'due_at' => $ticket->due_at->toDateTimeString()]);
                        $result['escalated']++;
                    } catch (ServiceDeskRuleViolation) {
                        // moved or escalated by someone else since it was read
                    }
                }
            });

        // HCM programme K: a policy with escalation levels — each level once, when its first response or resolution is overdue.
        Ticket::query()->withoutGlobalScope(AccessScope::class)->with(['slaPolicy', 'service', 'category'])->whereIn('status', Ticket::OPEN)->whereNull('sla_paused_at')
            ->whereHas('slaPolicy', fn ($q) => $q->whereNotNull('escalation_levels'))
            ->where(fn ($q) => $q->where('due_at', '<', $now)->orWhere(fn ($f) => $f->whereNull('first_responded_at')->where('first_response_due_at', '<', $now)))
            ->chunkById(200, function ($tickets) use (&$result, $now) {
                foreach ($tickets as $ticket) {
                    $result['escalated'] += $this->escalateByLevels($ticket, $now);
                }
            });

        // Waiting too long for the employee: every N days, at most M reminders.
        $days = max(1, (int) config('humiq.servicedesk.waiting_employee_reminder_days', 3));
        $maxReminders = max(1, (int) config('humiq.servicedesk.waiting_employee_max_reminders', 3));
        Ticket::query()->withoutGlobalScope(AccessScope::class)->where('status', 'waiting_employee')->where('status_changed_at', '<=', $now->copy()->subDays($days))
            ->chunkById(200, function ($tickets) use (&$result, $days, $maxReminders, $now) {
                foreach ($tickets as $ticket) {
                    $n = intdiv((int) floor($ticket->status_changed_at->diffInDays($now, true)), $days);
                    if ($n >= 1 && $n <= $maxReminders && $ticket->visible_to_employee && $this->claim('waiting_employee', $ticket, 'n'.$n.'@'.$ticket->status_changed_at->timestamp)) {
                        ServiceDeskEvent::dispatch('servicedesk.reminder.waiting_for_employee', $ticket, $this->lifecycle->context($ticket), array_filter([$this->employeeUserId($ticket)]));
                        $result['waiting_employee']++;
                    }
                }
            });

        // Waiting too long for HR: once per interval.
        $hours = max(1, (int) config('humiq.servicedesk.waiting_hr_reminder_hours', 24));
        Ticket::query()->withoutGlobalScope(AccessScope::class)->where('status', 'waiting_hr')->where('status_changed_at', '<=', $now->copy()->subHours($hours))
            ->chunkById(200, function ($tickets) use (&$result, $hours, $now) {
                foreach ($tickets as $ticket) {
                    $n = intdiv((int) floor($ticket->status_changed_at->diffInHours($now, true)), $hours);
                    if ($n >= 1 && $this->claim('waiting_hr', $ticket, 'n'.$n.'@'.$ticket->status_changed_at->timestamp)) {
                        ServiceDeskEvent::dispatch('servicedesk.reminder.waiting_for_hr', $ticket, $this->lifecycle->context($ticket), $this->workers($ticket));
                        $result['waiting_hr']++;
                    }
                }
            });

        // Resolved and not reopened: closed automatically.
        Ticket::query()->withoutGlobalScope(AccessScope::class)->where('status', 'resolved')->where('resolved_at', '<', $now->copy()->subDays((int) config('humiq.servicedesk.auto_close_days', 5)))
            ->chunkById(200, function ($tickets) use (&$result) {
                foreach ($tickets as $ticket) {
                    try {
                        app(ServiceDesk::class)->close($ticket);
                        $result['auto_closed']++;
                    } catch (ServiceDeskRuleViolation) {
                        // reopened since it was read
                    }
                }
            });

        // Grievances with an overdue first response or past their due date: the category's escalation levels, else once a
        // day to the assignee (GrievanceEscalations).
        Grievance::query()->withoutGlobalScope(AccessScope::class)->with('category')->whereIn('status', Grievance::OPEN)
            ->where(fn ($q) => $q->whereDate('due_on', '<', $now->toDateString())->orWhere(fn ($f) => $f->whereNull('first_responded_at')->where('first_response_due_at', '<=', $now)))
            ->chunkById(200, function ($cases) use (&$result, $now) {
                foreach ($cases as $case) {
                    $result['grievances'] += $this->grievanceEscalations->process($case, $now, fn (string $reminder, string $bucket) => $this->claim($reminder, $case, $bucket));
                }
            });

        $result['acknowledgements'] = $this->acknowledgementReminders();

        return $result;
    }

    /** HCM programme K: the SLA policy's escalation levels for one open, unpaused request; each level once, above the level reached. */
    private function escalateByLevels(Ticket $ticket, Carbon $now): int
    {
        $overdue = ['first_response' => $ticket->first_responded_at === null ? $ticket->first_response_due_at : null, 'resolution' => $ticket->due_at];
        $made = 0;
        foreach (EscalationLadder::due($ticket->slaPolicy?->escalationLevels(), $overdue, (int) $ticket->escalation_level, $now) as $n => $level) {
            $trigger = $level['trigger'];
            if (! $this->claim('escalation', $ticket, 'S'.$n.':'.$trigger.'@'.$overdue[$trigger]->timestamp)) {
                continue;
            }
            // Only people who can open the request are told (a restricted case: its explicit access holders).
            ['users' => $users, 'skipped' => $skipped] = $this->recipients->resolve($level, $ticket->assignee_id === null ? null : (int) $ticket->assignee_id, fn (User $u) => $this->access->canView($u, $ticket));
            $what = EscalationLadder::TRIGGERS[$trigger];
            try {
                $this->lifecycle->move($ticket, null, null, AuditAction::RequestEscalated, $what, ['escalation_level' => $n, 'escalated_at' => now()], 'system',
                    guard: fn (Ticket $fresh) => $fresh->isOpen() && $fresh->sla_paused_at === null && (int) $fresh->escalation_level < $n && ($trigger !== 'first_response' || $fresh->first_responded_at === null) ?: throw new ServiceDeskRuleViolation('Already handled.'),
                    notify: ['event' => 'servicedesk.ticket.escalated', 'context' => ['level' => $n, 'overdue' => $what, 'due_at' => $ticket->due_at?->toDateTimeString()], 'recipients' => []],
                    metadata: ['level' => $n, 'trigger' => $trigger, 'recipient_user_ids' => $users->pluck('id')->map(fn ($id) => (int) $id)->values()->all(), 'left_out' => $skipped]);
            } catch (ServiceDeskRuleViolation) {
                continue; // responded, paused, closed or escalated since it was read
            }
            $this->notices->send($users, $level['channels'], self::TICKET_TEMPLATE_KEY, 'HR request '.$ticket->number.' ('.$ticket->serviceName().'): '.strtolower($what)." (level {$n})",
                ['number' => $ticket->number, 'level' => $n, 'overdue' => $what, 'due' => ViewerClock::at($ticket->due_at)?->format('d M Y H:i'), 'priority' => $ticket->priority], 'servicedesk.ticket.escalated', $ticket);
            $made++;
        }

        return $made;
    }

    /** Weekly: remind employees of policies they have not acknowledged (one sweep per tenant per week). */
    private function acknowledgementReminders(): int
    {
        $week = Carbon::now()->format('o-\WW');
        // HROne setup parity HP-9a: from the handbook's due days when set (kb.acknowledgement.due_days), else as before.
        $days = app(KnowledgeBase::class)->reminderDays();
        if (! app(KnowledgeBase::class)->hasAcknowledgementsDue($days) || ! $this->claimRaw('kb_ack_sweep', 'Tenant', 0, $week)) {
            return 0;
        }

        return app(KnowledgeBase::class)->remindPendingAcknowledgements($days, fn (Employee $e, int $articleId) => $this->claimRaw('kb_ack', 'Employee', $e->id, $week.':'.$articleId));
    }

    /** Claim a reminder slot; false if it was already sent (unique key — safe across concurrent runs). */
    public function claim(string $reminder, Model $subject, string $bucket): bool
    {
        return $this->claimRaw($reminder, class_basename($subject), (int) $subject->getKey(), $bucket);
    }

    private function claimRaw(string $reminder, string $type, int $id, string $bucket): bool
    {
        if (ServiceDeskReminderLog::query()->where('reminder', $reminder)->where('subject_type', $type)->where('subject_id', $id)->where('bucket', $bucket)->exists()) {
            return false;
        }
        try {
            ServiceDeskReminderLog::query()->create(['reminder' => $reminder, 'subject_type' => $type, 'subject_id' => $id, 'bucket' => $bucket]);

            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /** @return list<int> the assignee, else active team members who can work the case */
    private function workers(Ticket $ticket): array
    {
        if ($ticket->assignee_id) {
            return [(int) $ticket->assignee_id];
        }

        return $ticket->loaded('team')?->users()->get()->filter(fn (User $u) => $this->access->eligibleAgent($u, $ticket))->take(25)->pluck('id')->map(fn ($id) => (int) $id)->values()->all() ?? [];
    }

    private function employeeUserId(Ticket $ticket): ?int
    {
        $id = Employee::query()->withoutGlobalScope(AccessScope::class)->whereKey($ticket->employee_id)->value('user_id');

        return $id === null ? null : (int) $id;
    }
}
