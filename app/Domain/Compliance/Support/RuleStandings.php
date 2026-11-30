<?php

namespace App\Domain\Compliance\Support;

use App\Domain\Compliance\Models\ComplianceRule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Owner, 2026-11-29: where each statutory rule version stands today, in words — in force, starting on a later date,
 * replaced by a later version, ended, proposed, withdrawn or rejected. "In force" is the version payroll resolves today
 * for its law and state: the same choice as ComplianceRules::resolve() (active, not withdrawn or rejected, in effect
 * today; the latest start, then the latest version), worked out for a whole list at once.
 */
final class RuleStandings
{
    /** Standing → [label, tone, what it means]. Labels for dated standings get the date added. */
    public const MEANING = [
        'in_force' => ['In force', 'success', 'Payroll uses this version today.'],
        'upcoming' => ['Starts', 'info', 'Payroll starts using this version on its start date.'],
        'replaced' => ['Replaced', 'gray', 'A later version of the same rule applies today; this one still covers the months before it.'],
        'ended' => ['Ended', 'gray', 'Its end date has passed; it still covers the months it was in force.'],
        'proposed' => ['Proposed', 'warning', 'Prepared for review. Payroll does not use it until it is accepted.'],
        'superseded' => ['Withdrawn', 'gray', 'Replaced by a corrected version and no longer used.'],
        'rejected' => ['Rejected', 'danger', 'Rejected in verification and never used.'],
    ];

    /** Verification → what it means. */
    public const VERIFICATION = [
        'draft' => 'Figures entered; the official document has not been checked yet.',
        'review' => 'Evidence submitted; waiting for a second platform administrator to check it.',
        'verified' => 'Checked against an official source by a second platform administrator.',
        'superseded' => 'Replaced by a corrected version.',
        'rejected' => 'Rejected in verification.',
    ];

    /**
     * @param  Collection<int, ComplianceRule>  $rules  every version of the laws concerned (so "in force" is right)
     * @return array<int, array{key: string, label: string, tone: string, note: string, by: ?ComplianceRule}>
     */
    public static function of(Collection $rules, ?Carbon $today = null): array
    {
        $today = ($today ?? ComplianceLaws::today())->copy()->startOfDay();
        $inForce = $rules
            ->filter(fn (ComplianceRule $r) => $r->status === ComplianceRule::ACTIVE && $r->isResolvable() && self::effectiveOn($r, $today))
            ->groupBy(fn (ComplianceRule $r) => self::slot($r))
            ->map(fn (Collection $versions) => $versions->sort(fn (ComplianceRule $a, ComplianceRule $b) => [$b->effective_from, $b->version] <=> [$a->effective_from, $a->version])->first());

        $standings = [];
        foreach ($rules as $rule) {
            $current = $inForce->get(self::slot($rule));
            $key = match (true) {
                $rule->verification_status === ComplianceRule::REJECTED => 'rejected',
                $rule->verification_status === ComplianceRule::SUPERSEDED => 'superseded',
                $rule->status === ComplianceRule::PROPOSED => 'proposed',
                $current?->is($rule) === true => 'in_force',
                $rule->effective_from?->gt($today) === true => 'upcoming',
                $rule->effective_to !== null && $rule->effective_to->lt($today) => 'ended',
                default => 'replaced',
            };
            [$label, $tone, $note] = self::MEANING[$key];
            $label = match ($key) {
                'upcoming' => 'Starts '.$rule->effective_from->format('j M Y'),
                'ended' => 'Ended '.$rule->effective_to->format('j M Y'),
                'replaced' => $current ? 'Replaced by v'.$current->version : $label,
                'proposed' => $rule->effective_from?->gt($today) === true ? 'Proposed from '.$rule->effective_from->format('j M Y') : $label,
                default => $label,
            };
            $standings[$rule->id] = ['key' => $key, 'label' => $label, 'tone' => $tone, 'note' => $note, 'by' => $key === 'replaced' ? $current : null];
        }

        return $standings;
    }

    private static function slot(ComplianceRule $rule): string
    {
        return $rule->jurisdiction.'|'.$rule->code.'|'.($rule->state ?? '');
    }

    private static function effectiveOn(ComplianceRule $rule, Carbon $day): bool
    {
        return $rule->effective_from !== null && $rule->effective_from->lte($day) && ($rule->effective_to === null || $rule->effective_to->gte($day));
    }
}
