<?php

namespace App\Domain\Grievance\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Grievance\Models\Grievance;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\ServiceDesk\Events\ServiceDeskEvent;
use App\Domain\ServiceDesk\Services\EscalationNotices;
use App\Domain\ServiceDesk\Services\EscalationRecipients;
use App\Domain\ServiceDesk\Support\EscalationLadder;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * HCM programme K (2026-12-14): grievance escalation on the scheduled service-desk run (ServiceDeskProcessor).
 *
 * - A category with escalation levels (EscalationLadder) escalates an open case level by level once its first response
 *   (first_response_due_at, without a handler action yet) or its resolution (the end of the due date) is overdue by the
 *   level's hours. Each level fires once (claimed in service_desk_reminder_logs) and only above the level reached; the
 *   case records the level and when, its history records who was told, and the audit trail records both.
 * - A category without levels keeps the earlier behaviour: once a day, past the due date, to the case handler.
 *
 * Confidentiality: a confidential category's case is told only to people who handle it (Grievances::handles) — the
 * others a level names are left out and counted. The message carries the case number, the level, what is overdue and
 * the due date; never the subject, the details, the complainant or anyone named in it.
 */
final class GrievanceEscalations
{
    public const TEMPLATE_KEY = 'grievance_escalated';

    public function __construct(
        private readonly Grievances $grievances,
        private readonly EscalationRecipients $recipients,
        private readonly EscalationNotices $notices,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * One open case on the scheduled run (category eager-loaded).
     *
     * @param  Closure(string $reminder, string $bucket): bool  $claim  claims a reminder slot once (ServiceDeskProcessor::claim)
     * @return int escalations made
     */
    public function process(Grievance $case, CarbonInterface $now, Closure $claim): int
    {
        $levels = $case->category?->escalationLevels();
        if ($levels === null) {
            if ($case->due_on === null || ! $case->due_on->lt($now->copy()->startOfDay()) || ! $claim('grievance_overdue', 'd'.$now->toDateString())) {
                return 0;
            }
            $this->audit->record(AuditAction::Escalated, 'grievance', $case, [], 'Past due date', metadata: ['due_on' => $case->due_on->toDateString()]);
            ServiceDeskEvent::dispatch('grievance.escalated', $case, ['number' => $case->number, 'due_on' => $case->due_on->toDateString()], array_filter([$case->assignee_id]));

            return 1;
        }

        $overdue = $this->overdueSince($case);
        $made = 0;
        foreach (EscalationLadder::due($levels, $overdue, (int) $case->escalation_level, $now) as $n => $level) {
            if ($claim('grievance_escalation', 'L'.$n.':'.$level['trigger'].'@'.$overdue[$level['trigger']]->timestamp) && $this->escalate($case, $n, $level)) {
                $made++;
            }
        }

        return $made;
    }

    /** @return array{first_response: ?CarbonInterface, resolution: ?CarbonInterface} when each clock became overdue */
    public function overdueSince(Grievance $case): array
    {
        return [
            'first_response' => $case->first_responded_at === null ? $case->first_response_due_at : null,
            // Due on a date = resolved by the end of it.
            'resolution' => $case->due_on === null ? null : Carbon::parse($case->due_on->toDateString())->addDay()->startOfDay(),
        ];
    }

    /** @param  array{trigger: string, after_hours: int, notify: list<string>, user_ids: list<int>, role_ids: list<int>, permission: ?string, channels: list<string>}  $level */
    private function escalate(Grievance $case, int $n, array $level): bool
    {
        $done = DB::transaction(function () use ($case, $n, $level) {
            $fresh = Grievance::query()->withoutGlobalScope(AccessScope::class)->with('category')->whereKey($case->id)->lockForUpdate()->first();
            if ($fresh === null || ! $fresh->isOpen() || $n <= (int) $fresh->escalation_level || ($level['trigger'] === 'first_response' && $fresh->first_responded_at !== null)) {
                return null;
            }
            $confidential = (bool) $fresh->category?->is_confidential;
            ['users' => $users, 'skipped' => $skipped] = $this->recipients->resolve($level, $fresh->assignee_id === null ? null : (int) $fresh->assignee_id,
                $confidential ? fn (User $u) => $this->grievances->handles($u, $fresh) : null);
            $ids = $users->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
            $before = (int) $fresh->escalation_level;
            $what = EscalationLadder::TRIGGERS[$level['trigger']];
            $fresh->withoutAuditing()->forceFill(['escalation_level' => $n, 'escalated_at' => now()])->save();
            $this->grievances->log($fresh, 'escalation', (string) $before, (string) $n, null, 'system', $what, recipients: $ids);
            $this->audit->record(AuditAction::Escalated, 'grievance', $fresh, [['field' => 'escalation_level', 'before' => $before, 'after' => $n]], $what,
                metadata: ['level' => $n, 'trigger' => $level['trigger'], 'after_hours' => $level['after_hours'], 'recipient_user_ids' => $ids, 'left_out' => $skipped, 'channels' => $level['channels']]);

            return [$fresh, $users];
        });
        if ($done === null) {
            return false;
        }
        [$fresh, $users] = $done;
        $case->setRawAttributes($fresh->getAttributes(), true);

        $what = EscalationLadder::TRIGGERS[$level['trigger']];
        $this->notices->send($users, $level['channels'], self::TEMPLATE_KEY, "Grievance case {$fresh->number}: ".strtolower($what)." (level {$n})",
            ['number' => $fresh->number, 'level' => $n, 'overdue' => $what, 'due' => $fresh->due_on?->format('d M Y'), 'priority' => $fresh->severity], 'grievance.escalated', $fresh);
        // Tenant notification rules on grievance.escalated still run (the bridge keeps a confidential case to its handlers).
        ServiceDeskEvent::dispatch('grievance.escalated', $fresh, ['number' => $fresh->number, 'level' => $n, 'overdue' => $what, 'due_on' => $fresh->due_on?->toDateString()], []);

        return true;
    }
}
