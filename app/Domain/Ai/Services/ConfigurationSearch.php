<?php

namespace App\Domain\Ai\Services;

/** "What do you want to configure?" (§103): keyword search over the admin configuration map. */
final class ConfigurationSearch
{
    /** Words too general to pick out a setting on their own ("probation period" is about probation; "working hours" is not about every limit counted in hours). */
    private const GENERIC_WORDS = ['period', 'setting', 'settings', 'policy', 'days', 'hours', 'time', 'change', 'rule', 'rules'];

    /** @return array<int, array{label: string, url: string, score: int}> */
    public function search(string $term, int $limit = 8): array
    {
        $words = array_filter(preg_split('/[^a-z0-9]+/', strtolower($term)));
        if ($words === []) {
            return [];
        }
        $results = [];
        foreach (config('humiq.ai.config_search', []) as $entry) {
            $haystack = strtolower($entry['keywords'].' '.$entry['label']);
            $score = 0;
            foreach ($words as $word) {
                if (str_contains($haystack, $word)) {
                    $score += strlen($word) >= 5 ? 3 : 2;
                } elseif (strlen($word) >= 4 && str_contains($haystack, substr($word, 0, 4))) {
                    $score += 1;
                }
            }
            if ($score > 0) {
                $results[] = ['label' => $entry['label'], 'url' => url($entry['url']), 'score' => $score];
            }
        }
        usort($results, fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_slice($results, 0, $limit);
    }

    /**
     * search() without the weak matches: a four-letter prefix alone (score 1: "peri" inside "experience") only
     * counts when nothing matches better.
     *
     * @return array<int, array{label: string, url: string, score: int}>
     */
    public function relevant(string $term, int $limit = 8): array
    {
        $found = $this->search($term, $limit);
        $best = max(array_column($found, 'score') ?: [0]);

        return array_values(array_filter($found, fn (array $r) => $r['score'] > 1 || $best <= 1));
    }

    /**
     * Tenant setting keys whose name matches the term. Names and keys only, never values.
     *
     * @return list<string>
     */
    public function settings(string $term): array
    {
        $all = array_filter(preg_split('/[^a-z0-9]+/', mb_strtolower($term)), fn ($w) => mb_strlen($w) >= 3);
        $words = array_diff(array_filter($all, fn ($w) => mb_strlen($w) >= 4), self::GENERIC_WORDS);
        // A plural finds the singular too ("approvers" → the "approver" of a choice).
        $all = array_map(fn (string $w) => mb_strlen($w) >= 5 && str_ends_with($w, 's') ? mb_substr($w, 0, -1) : $w, $all);
        if ($words === [] && $all === []) {
            return [];
        }

        // Any telling word in the key; or every word in the name Setup gives it, its heading and choices ("people needed",
        // "approvers" → "People needed to change pay"), so "working hours" is not every "last working day".
        return array_values(array_filter(array_keys(config('humiq.settings', [])), function (string $key) use ($words, $all) {
            $name = str_replace(['.', '_'], ' ', $key);
            if (collect($words)->contains(fn (string $w) => str_contains($name, $w))) {
                return true;
            }
            $setup = self::setupSetting($key);
            $haystack = $setup === null ? '' : mb_strtolower($setup['label'].' '.$setup['group'].' '.implode(' ', $setup['choices']));

            return $haystack !== '' && $all !== [] && collect($all)->every(fn (string $w) => str_contains($haystack, $w));
        }));
    }

    /**
     * Where Setup lists a setting (config humiq_setup): its module, the name and heading people see there, and the names
     * of its choices. Null for a setting Setup does not list.
     *
     * @return array{module: string, label: string, group: ?string, choices: list<string>}|null
     */
    public static function setupSetting(string $key): ?array
    {
        return once(function () {
            $out = [];
            foreach ((array) config('humiq_setup.modules', []) as $module => $definition) {
                foreach ((array) ($definition['settings'] ?? []) as $setting) {
                    $out[$setting['key']] ??= ['module' => (string) $module, 'label' => (string) $setting['label'], 'group' => $setting['group'] ?? null,
                        'choices' => is_array($setting['options'] ?? null) ? array_map('strval', array_values($setting['options'])) : []];
                }
            }

            return $out;
        })[$key] ?? null;
    }

    /**
     * A setting's name for people, as Setup gives it: Setup's own name, under Setup's heading when it has one, else
     * under what the key says it belongs to (settingParts). A setting Setup does not list is named from its key.
     *
     * @return array{group: string, label: string}
     */
    public static function settingName(string $key, ?string $within = null): array
    {
        $parts = self::settingParts($key, $within);
        $setup = self::setupSetting($key);

        return $setup === null ? $parts : ['group' => $setup['group'] ?? $parts['group'], 'label' => $setup['label']];
    }

    /** "employee.probation.default_months" → "Employee · probation · default months". */
    public static function settingLabel(string $key): string
    {
        return ucfirst(implode(' · ', array_map(fn ($s) => str_replace('_', ' ', $s), explode('.', $key))));
    }

    /** Words of setting keys that read differently in a name: abbreviations in capitals, run-together words apart. */
    private const SETTING_WORDS = [
        'ai' => 'AI', 'api' => 'API', 'bgv' => 'BGV', 'ctc' => 'CTC', 'esi' => 'ESI', 'ess' => 'ESS', 'hr' => 'HR', 'hra' => 'HRA',
        'id' => 'ID', 'ids' => 'IDs', 'ifsc' => 'IFSC', 'ip' => 'IP', 'it' => 'IT', 'kpi' => 'KPI', 'kra' => 'KRA', 'lop' => 'LOP',
        'lta' => 'LTA', 'lwf' => 'LWF', 'mfa' => 'MFA', 'nps' => 'NPS', 'pan' => 'PAN', 'pf' => 'PF', 'pt' => 'PT', 'sla' => 'SLA',
        'sso' => 'SSO', 'tds' => 'TDS', 'uom' => 'UOM', 'url' => 'URL', 'linkedin' => 'LinkedIn', 'max' => 'maximum',
        'min' => 'minimum', 'form12bb' => 'Form 12BB', 'form16' => 'Form 16', 'kb' => 'knowledge base', 'servicedesk' => 'service desk',
        'myspace' => 'My space', 'pct' => 'percent', 'checkin' => 'check-in',
    ];

    /**
     * A setting's name for people, split into what it belongs to and what it is:
     * "payroll.tax.form12bb_visibility" → ['group' => 'Payroll · Tax', 'label' => 'Form 12BB visibility']. Within a
     * place that already says it ($within = "payroll"), the group leaves that out: 'Tax'.
     *
     * @return array{group: string, label: string}
     */
    public static function settingParts(string $key, ?string $within = null): array
    {
        $words = fn (string $segment) => ucfirst(implode(' ', array_map(fn (string $w) => self::SETTING_WORDS[$w] ?? $w, explode('_', $segment))));
        $segments = explode('.', $key);
        $last = array_pop($segments);
        if ($within !== null && ($segments[0] ?? null) === $within) {
            array_shift($segments);
        }

        return ['group' => $segments === [] ? 'General' : implode(' · ', array_map($words, $segments)), 'label' => $words($last)];
    }
}
