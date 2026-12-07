<?php

namespace App\Domain\Compensation\Support;

use App\Domain\Platform\Services\SettingsRepository;

/**
 * Owner, 2026-12-07 ("four people is too many for a small company"): how many people a change of pay needs —
 * compensation changes, pay review cycles and salary uploads alike (setting compensation.approval_people).
 *
 * - Four (the default): the preparer, a reviewer, an approver and an executor are four different people.
 * - Two: the preparer, and one other person who reviews, approves and executes.
 *
 * Either way the preparer never decides their own change, and every step keeps its own permission and audit record.
 */
final class CompensationDuties
{
    public const SETTING = 'compensation.approval_people';

    public const OPTIONS = [4 => 'Four: preparer, reviewer, approver and executor', 2 => 'Two: preparer, and another person who reviews, approves and executes'];

    public static function people(): int
    {
        return (int) app(SettingsRepository::class)->get(self::SETTING, 4) === 2 ? 2 : 4;
    }

    /**
     * Of the duties kept apart from a step, those that still are: always the preparer ("proposer" on a change,
     * "prepared_by" on a cycle); with four people, the earlier deciders too.
     *
     * @param  list<string>  $duties
     * @return list<string>
     */
    public static function apart(array $duties): array
    {
        return self::people() === 2 ? array_values(array_intersect($duties, ['proposer', 'prepared_by'])) : $duties;
    }

    /**
     * Whether a person may take a step: never the preparer; with four people, nor whoever took an earlier step.
     *
     * @param  list<int|string|null>  $earlier  who reviewed, approved or executed so far
     */
    public static function mayAct(int|string|null $user, int|string|null $preparer, array $earlier = []): bool
    {
        return ! in_array((int) $user, self::except($preparer, $earlier), true);
    }

    /**
     * Who is left out when the holders of the next step are told: the preparer, and with four people the earlier deciders.
     *
     * @param  list<int|string|null>  $earlier
     * @return list<int>
     */
    public static function except(int|string|null $preparer, array $earlier = []): array
    {
        return array_values(array_map('intval', array_filter([$preparer, ...(self::people() === 2 ? [] : $earlier)])));
    }
}
