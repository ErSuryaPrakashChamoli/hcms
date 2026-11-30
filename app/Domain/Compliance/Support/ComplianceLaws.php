<?php

namespace App\Domain\Compliance\Support;

use App\Domain\Compliance\Models\ComplianceRule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Owner, 2026-11-29 ("compliance rules are hard to find — segregate them, with a clear definition of what is for what"):
 * the laws the statutory rule versions belong to, in plain words. A rule's `code` names its law; this says what the law
 * is, the Act behind it (and the Labour Code or new Act that replaced it), who it covers, who pays, how often and who
 * runs it. The Compliance rules page groups the rule versions by these laws and explains each one.
 *
 * Deliberately no rates or limits here: the figures live in the rule versions (and change with the law), so the page
 * shows them from the version in force.
 */
final class ComplianceLaws
{
    /** How a law is set: one rule for the whole country, one per state, or another country's. */
    public const SCOPES = [
        'central' => ['label' => 'Central laws', 'note' => 'One rule for the whole of India'],
        'state' => ['label' => 'State-wise laws', 'note' => 'One rule for each state that charges it'],
        'abroad' => ['label' => 'Other countries', 'note' => 'Rules outside India'],
    ];

    /** Countries other than India that rules exist for. */
    public const COUNTRIES = ['IN' => 'India', 'AE' => 'United Arab Emirates'];

    /**
     * Code → the law. Keys: label, short (the navigator), scope, icon, hue (a --pos-hue-* token), summary (one line),
     * about (what it means in practice), acts (list of [Act, when]), covers, pays, when (how often), authority.
     */
    private const LAWS = [
        'EPF' => [
            'label' => 'Provident fund (EPF)', 'short' => 'Provident fund', 'scope' => 'central', 'icon' => 'heroicon-o-building-library', 'hue' => 'iris',
            'summary' => 'Retirement savings: the employee and the employer each pay a share of wages into the employee’s provident fund every month.',
            'about' => 'Part of the employer’s share goes to the pension scheme (EPS); the employer also pays for the deposit-linked insurance (EDLI) and the administration charge. Contributions are on PF wages up to the wage ceiling, unless the company chooses to contribute on more.',
            'acts' => [['Employees’ Provident Funds and Miscellaneous Provisions Act, 1952', 'until 20 Nov 2025'], ['Code on Social Security, 2020, with the schemes under it', 'from 21 Nov 2025']],
            'covers' => 'Establishments with 20 or more employees; compulsory for employees whose PF wages are within the wage ceiling when they join.',
            'pays' => 'Employee and employer',
            'when' => 'Every month, by the 15th of the next month (ECR)',
            'authority' => 'Employees’ Provident Fund Organisation (EPFO)',
        ],
        'ESI' => [
            'label' => 'Employees’ State Insurance (ESI)', 'short' => 'ESI', 'scope' => 'central', 'icon' => 'heroicon-o-heart', 'hue' => 'teal',
            'summary' => 'Health insurance and cash benefits (sickness, maternity, disablement) for lower-paid employees, funded by a share of wages from the employee and the employer.',
            'about' => 'An employee is covered while their gross wages are within the ESI wage ceiling. Coverage is fixed for each six-month contribution period: someone covered at its start stays covered to its end even after a raise.',
            'acts' => [['Employees’ State Insurance Act, 1948', 'until 20 Nov 2025'], ['Code on Social Security, 2020', 'from 21 Nov 2025']],
            'covers' => 'Establishments with 10 or more employees where ESI is in force; employees within the wage ceiling.',
            'pays' => 'Employee and employer (no employee share at a very low daily wage)',
            'when' => 'Every month, by the 15th of the next month',
            'authority' => 'Employees’ State Insurance Corporation (ESIC)',
        ],
        'GRATUITY' => [
            'label' => 'Gratuity', 'short' => 'Gratuity', 'scope' => 'central', 'icon' => 'heroicon-o-gift', 'hue' => 'green',
            'summary' => 'A lump sum paid when an employee leaves after the qualifying service: 15 days’ wages for every completed year, up to a ceiling.',
            'about' => 'Payroll sets aside a provision for it every month; the amount itself is worked out at exit. Under the Code on Social Security, employees on a fixed-term contract qualify after a shorter service.',
            'acts' => [['Payment of Gratuity Act, 1972', 'until 20 Nov 2025'], ['Code on Social Security, 2020', 'from 21 Nov 2025']],
            'covers' => 'Establishments with 10 or more employees; employees with the minimum continuous service (any service on death or disablement).',
            'pays' => 'Employer',
            'when' => 'A provision every month; paid at exit',
            'authority' => 'Ministry of Labour and Employment',
        ],
        'BONUS' => [
            'label' => 'Statutory bonus', 'short' => 'Bonus', 'scope' => 'central', 'icon' => 'heroicon-o-sparkles', 'hue' => 'gold',
            'summary' => 'A yearly bonus, between a minimum and a maximum share of wages, for employees within the eligibility wage limit.',
            'about' => 'Worked out for the accounting year on wages up to the calculation ceiling (or the minimum wage, if higher), and paid within the months after the year that the law allows.',
            'acts' => [['Payment of Bonus Act, 1965', 'until 20 Nov 2025'], ['Code on Wages, 2019', 'from 21 Nov 2025']],
            'covers' => 'Establishments with 20 or more persons; employees within the wage limit who worked the minimum days.',
            'pays' => 'Employer',
            'when' => 'Once a year',
            'authority' => 'Ministry of Labour and Employment',
        ],
        'CODE_WAGES' => [
            'label' => 'Wages under the Labour Codes', 'short' => 'Code wages', 'scope' => 'central', 'icon' => 'heroicon-o-scale', 'hue' => 'slate',
            'summary' => 'What counts as “wages” under the Labour Codes: the pay that counts in full, and the 50% rule that adds excluded allowances back.',
            'about' => 'Not a payment but a definition other rules use. Basic pay, dearness allowance and retaining allowance count in full; allowances the Codes exclude (house rent, conveyance and the like) are added back when together they pass the set share of total pay. PF, ESI and gratuity are worked out on these wages.',
            'acts' => [['Code on Wages, 2019, section 2(y)', 'from 21 Nov 2025'], ['Code on Social Security, 2020, section 2(88)', 'from 21 Nov 2025']],
            'covers' => 'Every employee',
            'pays' => 'Nobody: it defines the wages other contributions are worked out on',
            'when' => 'Every payroll run',
            'authority' => 'Ministry of Labour and Employment',
        ],
        'TDS' => [
            'label' => 'Income tax (TDS)', 'short' => 'Income tax', 'scope' => 'central', 'icon' => 'heroicon-o-calculator', 'hue' => 'blue',
            'summary' => 'Income tax the employer deducts from salary every month, on the employee’s estimated income for the year under the tax regime they choose.',
            'about' => 'Each version holds a tax year’s slabs for the new and the old regime, the standard deduction, the rebate, the cess and the surcharge. A new version follows each year’s Finance Act.',
            'acts' => [['Income-tax Act, 1961, section 192', 'until 31 Mar 2026'], ['Income-tax Act, 2025, section 392', 'from 1 Apr 2026']],
            'covers' => 'Every employee whose estimated taxable salary is above the tax-free limit',
            'pays' => 'Employee (deducted by the employer)',
            'when' => 'Every month; deposited by the 7th of the next month (30 April for March)',
            'authority' => 'Income Tax Department',
        ],
        'PT' => [
            'label' => 'Professional tax', 'short' => 'Professional tax', 'scope' => 'state', 'icon' => 'heroicon-o-receipt-percent', 'hue' => 'coral',
            'summary' => 'A small state tax on salaried employment, deducted from salary by the employer and paid to the state.',
            'about' => 'Only some states charge it, and each sets its own salary slabs, months and exemptions, so there is one rule for each state. The Constitution caps it at ₹2,500 a person a year.',
            'acts' => [['Each state’s professional tax Act', 'one rule per state'], ['Constitution of India, Article 276', 'at most ₹2,500 a year']],
            'covers' => 'Employees working in a state that charges it, by that state’s salary slabs',
            'pays' => 'Employee (deducted by the employer)',
            'when' => 'Monthly in most states; half-yearly or yearly in some',
            'authority' => 'The state’s tax department',
        ],
        'LWF' => [
            'label' => 'Labour welfare fund', 'short' => 'Labour welfare fund', 'scope' => 'state', 'icon' => 'heroicon-o-hand-raised', 'hue' => 'plum',
            'summary' => 'Small fixed contributions from the employee and the employer to the state’s labour welfare board, which runs welfare schemes for workers.',
            'about' => 'Only some states have a fund. Each sets the amounts, the wage limits and the months it is collected in (monthly, half-yearly or yearly), so there is one rule for each state.',
            'acts' => [['Each state’s Labour Welfare Fund Act', 'one rule per state']],
            'covers' => 'Employees in a state that has a fund, within that state’s wage limits',
            'pays' => 'Employee and employer (the employer usually pays more)',
            'when' => 'As the state sets: monthly, half-yearly or yearly',
            'authority' => 'The state’s labour welfare board',
        ],
        'SS' => [
            'label' => 'UAE pension and social security', 'short' => 'UAE pension', 'scope' => 'abroad', 'icon' => 'heroicon-o-globe-asia-australia', 'hue' => 'slate',
            'summary' => 'Pension and social security contributions for UAE nationals working in the private sector, paid to the General Pension and Social Security Authority (GPSSA).',
            'about' => 'Used only for employees of a company in the United Arab Emirates who are UAE nationals.',
            'acts' => [['Federal Decree-Law No. 57 of 2023', 'from 31 Oct 2023']],
            'covers' => 'UAE nationals employed in the private sector',
            'pays' => 'Employee and employer',
            'when' => 'Every month',
            'authority' => 'General Pension and Social Security Authority (GPSSA)',
        ],
    ];

    /** @return array<string, array<string, mixed>> code → law, in the order the page shows them */
    public static function all(): array
    {
        return self::LAWS;
    }

    /** A law by its rule code; a code PeopleOS does not describe yet still gets a plain entry. */
    public static function for(string $code): array
    {
        return self::LAWS[$code] ?? [
            'label' => RuleParameters::CODES[$code] ?? $code, 'short' => RuleParameters::CODES[$code] ?? $code, 'scope' => 'central',
            'icon' => 'heroicon-o-document-text', 'hue' => 'slate', 'summary' => null, 'about' => null, 'acts' => [], 'covers' => null, 'pays' => null, 'when' => null, 'authority' => null,
        ];
    }

    public static function isStateWise(string $code): bool
    {
        return self::for($code)['scope'] === 'state';
    }

    /** Where a version applies: its state, else its country. */
    public static function place(ComplianceRule $rule): string
    {
        if (filled($rule->state)) {
            return (string) config("peopleos.compliance.states.{$rule->state}", $rule->state);
        }
        $country = strtoupper((string) ($rule->country ?: $rule->jurisdiction));

        return $country === 'IN' ? 'All India' : (self::COUNTRIES[$country] ?? $country);
    }

    /**
     * The laws that have rule versions, each with its counts and what is in force today: total, inUse (active and not
     * withdrawn), proposed, states (state-wise laws: states with a version in force today) and current (a central law's
     * version in force today, if any).
     *
     * @param  Collection<int, ComplianceRule>  $rules
     * @param  array<int, array{key: string}>  $standings  RuleStandings::of($rules)
     * @return array<string, array<string, mixed>>
     */
    public static function overview(Collection $rules, array $standings): array
    {
        $byCode = $rules->groupBy('code');
        $codes = [...array_keys(self::LAWS), ...$byCode->keys()->diff(array_keys(self::LAWS))->sort()->all()];
        $laws = [];
        foreach ($codes as $code) {
            $versions = $byCode->get($code);
            if ($versions === null || $versions->isEmpty()) {
                continue;
            }
            $inForce = $versions->filter(fn (ComplianceRule $r) => ($standings[$r->id]['key'] ?? null) === 'in_force');
            $laws[$code] = self::for($code) + [
                'code' => $code,
                'total' => $versions->count(),
                'inUse' => $versions->filter(fn (ComplianceRule $r) => $r->status === ComplianceRule::ACTIVE && $r->isResolvable())->count(),
                'proposed' => $versions->filter(fn (ComplianceRule $r) => $r->status === ComplianceRule::PROPOSED && $r->isResolvable())->count(),
                'states' => $inForce->filter(fn (ComplianceRule $r) => filled($r->state))
                    ->mapWithKeys(fn (ComplianceRule $r) => [$r->state => self::place($r)])->sort()->all(),
                'current' => $inForce->first(fn (ComplianceRule $r) => blank($r->state)),
            ];
        }

        return $laws;
    }

    /** Today, in the application's time zone, as a date. */
    public static function today(): Carbon
    {
        return now()->startOfDay();
    }
}
