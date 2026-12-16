<?php

namespace App\Domain\Workflow\Support;

/**
 * Owner, 2026-12-16: "Start only when" conditions that can never hold, so the workflow never starts. A data upload has
 * no employee, so a condition on an employee field (Company, Department …) never holds for it; and one field "is" two
 * different values (Company is MarkEdge Technologies, Company is FynnEdge Advisory: both must hold) never holds for
 * anything. Checked when the workflow is saved, published and checked, and when an upload is sent to it.
 */
final class StartConditions
{
    /** Triggers whose subject carries no employee: only the event's own details can be tested. */
    public const WITHOUT_EMPLOYEE = ['import.validated' => 'A data upload'];

    /** Which condition fields a workflow on the trigger tests: "upload" (a data upload's own) or "employee". */
    public static function fieldSet(?string $trigger): string
    {
        return isset(self::WITHOUT_EMPLOYEE[$trigger]) ? 'upload' : 'employee';
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $conditions  the workflow's start_conditions
     * @return list<string> one line per problem; empty when the conditions can hold
     */
    public static function problems(array $conditions, ?string $trigger): array
    {
        $fields = (array) config('humiq.rules.fields');
        $operators = (array) config('humiq.rules.operators');
        $conditions = array_values(array_filter($conditions, fn ($c) => is_array($c) && filled($c['field'] ?? null)));
        $problems = [];

        if (($subject = self::WITHOUT_EMPLOYEE[$trigger] ?? null) !== null) {
            foreach (array_unique(array_column($conditions, 'field')) as $field) {
                if (isset($fields[$field])) {
                    $label = (string) $fields[$field]['label'];
                    $problems[] = "{$subject} has no ".mb_strtolower($label).", so \"{$label} {$operators['equals']} …\" never holds: remove it from Start only when (an upload is tested by Upload type).";
                }
            }
        }

        $equals = collect($conditions)->where('operator', 'equals')->groupBy('field');
        foreach ($equals as $field => $group) {
            if ($group->map(fn ($c) => is_scalar($c['value'] ?? null) ? (string) $c['value'] : json_encode($c['value'] ?? null))->unique()->count() > 1) {
                $label = (string) (($fields + (array) config('humiq.rules.upload_fields'))[$field]['label'] ?? $field);
                $problems[] = "{$label} cannot be two values at once: use one condition, \"{$label} {$operators['in']}\".";
            }
        }

        return $problems;
    }
}
