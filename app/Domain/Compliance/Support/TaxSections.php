<?php

namespace App\Domain\Compliance\Support;

use App\Domain\Compliance\Services\ComplianceRules;
use Illuminate\Support\Carbon;

/**
 * The names people see for tax-saving sections, forms and provisions, by tax year (statutory closure 2026-12-16,
 * notice "TDS v4: deduction sections still labelled under the Income-tax Act, 1961").
 *
 * Stored keys ('80C', '80D', '24B' …) stay the identifiers payroll, declarations and imports use. What a person reads
 * follows the law of the year: from tax year 2026-27 the Income-tax Act, 2025 numbers them (s.123, s.126 …; Income Tax
 * Department FAQs on Interplay and Transition Q6.24: "the employer's payroll system should be updated to reflect the
 * new section numbering from April 2026"). The names come from the TDS rule version in force on the year's first day
 * (`section_labels`); a year whose rule carries none keeps the 1961 Act's names below. Labels only: no figure is read here.
 */
final class TaxSections
{
    /** Income-tax Act, 1961 names (up to FY 2025-26). */
    public const ACT_1961 = [
        'act' => 'Income-tax Act, 1961',
        'chapter' => 'Chapter VI-A',
        '80C' => 'Section 80C',
        '80CCD1B' => 'Section 80CCD(1B)',
        '80CCD2' => 'Section 80CCD(2)',
        '80D' => 'Section 80D',
        '80E' => 'Section 80E',
        '80G' => 'Section 80G',
        '80TTA' => 'Section 80TTA',
        'HRA' => 'Section 10(13A)',
        '24B' => 'Section 24(b)',
        'other_income' => 'Section 192(2B)',
        'declaration_form' => 'Form No. 12BB',
        'declaration_rule' => 'rule 26C',
        'previous_employer_form' => 'Form No. 12B',
        'certificate_form' => 'Form No. 16',
    ];

    /** The short codes shown beside a section under the 1961 Act ("80C", "80CCD(1B)", "24(b)"). */
    private const SHORT_1961 = ['80C' => '80C', '80CCD1B' => '80CCD(1B)', '80CCD2' => '80CCD(2)', '80D' => '80D', '80E' => '80E', '80G' => '80G', '80TTA' => '80TTA', 'HRA' => 'HRA', '24B' => '24(b)'];

    /** Catalogue keys that are not themselves label keys. */
    private const ALIASES = ['HRA_RENT' => 'HRA'];

    /**
     * Every name for a financial / tax year ("2026-27"); null means the year today falls in.
     *
     * @return array<string, string>
     */
    public static function forYear(?string $financialYear = null): array
    {
        $year = $financialYear ?: self::currentYear();
        $rules = app(ComplianceRules::class);

        // Memoised on the request-scoped rule service, so a law change published or synced is read afresh (forget()).
        return $rules->remember("tax-sections|{$year}", function () use ($rules, $year): array {
            $start = self::startOf($year);
            $labels = [];
            if ($start !== null) {
                try {
                    $labels = (array) ($rules->resolve('TDS', $start)?->parameters['section_labels'] ?? []);
                } catch (\Throwable) {
                    $labels = []; // no rules table yet (fresh install): the 1961 names
                }
            }

            return array_filter($labels, 'is_string') + self::ACT_1961;
        });
    }

    /** "Section 123" (2026-27) or "Section 80C" (2025-26). */
    public static function label(string $key, ?string $financialYear = null): string
    {
        $key = self::ALIASES[$key] ?? $key;

        return self::forYear($financialYear)[$key] ?? $key;
    }

    /** The code shown beside a section: "80C" under the 1961 Act, the full "Section 123" once the 2025 Act numbers it. */
    public static function code(string $key, ?string $financialYear = null): string
    {
        $key = self::ALIASES[$key] ?? $key;
        $label = self::label($key, $financialYear);

        return $label === (self::ACT_1961[$key] ?? null) ? (self::SHORT_1961[$key] ?? $label) : $label;
    }

    /** Whether the year's names are the Income-tax Act, 2025's. */
    public static function newAct(?string $financialYear = null): bool
    {
        return self::forYear($financialYear)['act'] !== self::ACT_1961['act'];
    }

    /**
     * A sentence written with the 1961 Act's names ("counted under 80C", "kept for Form 12BB") in the year's names
     * ("counted under section 123", "kept for Form No. 124"). Unchanged for a year still under the 1961 Act.
     */
    public static function translate(string $text, ?string $financialYear = null): string
    {
        if ($text === '' || ! self::newAct($financialYear)) {
            return $text;
        }
        $year = self::forYear($financialYear);

        // Longest first, so "80CCD(1B)" is replaced before "80C" and "Form 12BB" before "Form 12B".
        $pairs = [];
        foreach (self::ACT_1961 as $key => $old) {
            if (! in_array($key, ['act'], true) && isset($year[$key]) && $year[$key] !== $old) {
                $pairs[] = [$old, $year[$key]];
                if (isset(self::SHORT_1961[$key]) && $key !== 'HRA') {
                    $pairs[] = [self::SHORT_1961[$key], lcfirst($year[$key])];
                }
            }
        }
        foreach (['80CCC' => $year['80CCC'] ?? null, 'Form 12BB' => $year['declaration_form'], 'Form 12B' => $year['previous_employer_form'], 'Form 16' => $year['certificate_form']] as $old => $new) {
            if (is_string($new) && $new !== '') {
                $pairs[] = [$old, $new];
            }
        }
        usort($pairs, fn (array $a, array $b) => mb_strlen($b[0]) <=> mb_strlen($a[0]));

        $marks = [];
        foreach ($pairs as $i => [$old, $new]) {
            // Whole codes only ("80C" not inside "80CCD"); "Section"/"section" keeps its case.
            $pattern = '/(?<!\w)'.preg_quote($old, '/').'(?![\w(])/'.(str_starts_with($old, 'Section ') ? 'i' : '');
            $text = (string) preg_replace_callback($pattern, function (array $m) use ($i, $new, &$marks): string {
                [$found, $at] = $m[0];
                $word = match (true) {
                    $at === 0 => ucfirst($new),
                    ctype_lower($found[0]) => lcfirst($new),
                    default => $new,
                };
                $mark = "\u{E000}{$i}.".count($marks)."\u{E001}";
                $marks[$mark] = $word;

                return $mark;
            }, $text, flags: PREG_OFFSET_CAPTURE);
        }

        return strtr($text, $marks);
    }

    private static function currentYear(): string
    {
        $today = Carbon::today();
        $start = $today->month >= 4 ? $today->year : $today->year - 1;

        return $start.'-'.substr((string) ($start + 1), -2);
    }

    private static function startOf(string $year): ?string
    {
        return preg_match('/^(\d{4})/', $year, $m) === 1 ? $m[1].'-04-01' : null;
    }
}
