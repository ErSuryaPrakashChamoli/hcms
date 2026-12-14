<?php

namespace App\Domain\Alumni\Services;

use App\Domain\Alumni\Models\AlumniFeedback;
use App\Domain\Engagement\Services\GroupKeys;
use App\Domain\Identity\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Alumni feedback results for HR (alumni.feedback), on the survey rules (engagement.analytics_min_group k,
 * engagement.text_min_group):
 * - one calendar quarter at a time, and only quarters that have ended, so successive views never differ (no
 *   differencing a single answer out of two looks);
 * - nothing for a quarter with fewer than k answers; each question again needs k answers;
 * - comments and free-text answers only from text_min_group answers, sorted, without names or dates;
 * - only feedback of former employees in the viewer's access scope is counted (AccessScope on AlumniFeedback).
 */
final class AlumniFeedbackAnalytics
{
    public const QUARTERS = 8;

    public function __construct(private readonly GroupKeys $groups) {}

    public function k(): int
    {
        return $this->groups->minimum();
    }

    public function textK(): int
    {
        return max($this->k(), (int) config('humiq.engagement.text_min_group', 10));
    }

    public function canView(?User $user): bool
    {
        return $user !== null && $user->hasPermission('alumni.feedback');
    }

    /**
     * The latest quarters that have ended, newest first.
     *
     * @return list<array{key: string, label: string, from: string, to: string}>
     */
    public function periods(?CarbonInterface $today = null, int $count = self::QUARTERS): array
    {
        $from = Carbon::parse($today ?? now())->startOfQuarter()->subQuarterNoOverflow();
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $to = $from->copy()->endOfQuarter();
            $out[] = ['key' => $from->format('Y').'-Q'.$from->quarter, 'label' => $from->format('M').'–'.$to->format('M Y'), 'from' => $from->toDateString(), 'to' => $to->toDateString()];
            $from = $from->copy()->subQuarterNoOverflow();
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function results(User $viewer, string $periodKey, ?CarbonInterface $today = null): array
    {
        if (! $this->canView($viewer)) {
            throw new RuntimeException('You cannot see alumni feedback.');
        }
        $period = collect($this->periods($today))->firstWhere('key', $periodKey) ?? throw new RuntimeException('Choose a quarter that has ended.');
        $rows = AlumniFeedback::query()->where('created_at', '>=', $period['from'].' 00:00:00')->where('created_at', '<', Carbon::parse($period['to'])->addDay()->toDateString().' 00:00:00')
            ->get(['id', 'employee_id', 'rating', 'comments', 'questions', 'answers']);
        $k = $this->k();
        $n = $rows->count();
        $out = ['period' => $period, 'k' => $k, 'text_k' => $this->textK(), 'suppressed' => $n < $k, 'responses' => $n < $k ? null : $n,
            'average' => null, 'distribution' => [], 'questions' => [], 'comments' => null];
        if ($n < $k) {
            return $out;
        }

        $out['average'] = round((float) $rows->avg('rating'), 1);
        foreach (range(5, 1) as $score) {
            $out['distribution'][$score] = $rows->where('rating', $score)->count();
        }
        $comments = $rows->pluck('comments')->filter(fn ($c) => filled($c))->values();
        $out['comments'] = $comments->count() >= $this->textK() ? $comments->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all() : null;
        $out['questions'] = $this->questions($rows->all());

        return $out;
    }

    /**
     * Per question (key and wording, as asked): the number answering, then the average, the count per option or the
     * sorted free texts — each only above its group size.
     *
     * @param  list<AlumniFeedback>  $rows
     * @return list<array<string, mixed>>
     */
    private function questions(array $rows): array
    {
        $questions = [];
        $answers = [];
        foreach ($rows as $row) {
            foreach ((array) $row->questions as $q) {
                $id = $q['key'].'|'.$q['title'];
                $questions[$id] ??= $q;
                $value = ((array) $row->answers)[$q['key']] ?? null;
                if ($value !== null && $value !== '' && $value !== []) {
                    $answers[$id][] = $value;
                }
            }
        }

        $out = [];
        foreach ($questions as $id => $q) {
            $values = $answers[$id] ?? [];
            $m = count($values);
            $item = ['title' => $q['title'], 'type' => $q['type'], 'answered' => $m >= $this->k() ? $m : null, 'average' => null, 'counts' => null, 'texts' => null];
            if ($m < $this->k()) {
                $out[] = $item;

                continue;
            }
            match ($q['type']) {
                'rating', 'likert', 'number' => $item['average'] = round(array_sum(array_map('floatval', $values)) / $m, 1),
                'single_choice', 'multiple_choice', 'yes_no' => $item['counts'] = $this->counts($q, $values),
                'text' => $item['texts'] = $m >= $this->textK() ? collect($values)->map(fn ($v) => (string) $v)->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all() : null,
                default => null,
            };
            if (in_array($q['type'], ['rating', 'likert'], true)) {
                $item['scale_max'] = $q['type'] === 'likert' ? 5 : (int) ($q['scale_max'] ?? 5);
            }
            $out[] = $item;
        }

        return $out;
    }

    /** @return array<string, int> option label => answers, in the question's order */
    private function counts(array $q, array $values): array
    {
        $options = $q['type'] === 'yes_no' ? [['value' => 'yes', 'label' => 'Yes'], ['value' => 'no', 'label' => 'No']] : (array) ($q['options'] ?? []);
        $tally = [];
        foreach ($values as $value) {
            foreach ((array) $value as $one) {
                $tally[(string) $one] = ($tally[(string) $one] ?? 0) + 1;
            }
        }
        $out = [];
        foreach ($options as $option) {
            $out[(string) $option['label']] = $tally[(string) $option['value']] ?? 0;
        }

        return $out;
    }
}
