<?php

namespace App\Domain\Compliance\Support;

/**
 * What an employee can declare under each tax-saving section (old regime), written for someone filing for the first
 * time: every option with what counts and the proof payroll will ask for. Section keys are the keys TaxComputer reads
 * from employee_tax_declarations.declarations; the employer's NPS share (80CCD(2)) is payroll's own and not declared.
 * Item keys ("80C.ppf") are stored on tds_employee_investments.item_key. Labels may change; keys must not.
 */
final class InvestmentCatalogue
{
    public const SECTIONS = [
        'HRA_RENT' => [
            'title' => 'Rent you pay (HRA)',
            'step' => 'Rent',
            'code' => 'HRA',
            'intro' => 'Skip this step if you do not pay rent.',
            'items' => [
                'rent' => ['label' => 'Rent paid for the home you live in', 'help' => '', 'proof' => 'Rent receipts or the rental agreement. The landlord’s PAN when the rent is more than ₹1,00,000 a year.'],
            ],
        ],
        '80C' => [
            'title' => 'Savings and investments (Section 80C)',
            'step' => '80C savings',
            'code' => '80C',
            'intro' => 'PF from your salary already counts, so do not enter it here.',
            'items' => [
                'ppf' => ['label' => 'Public Provident Fund (PPF)', 'help' => 'Your own, your spouse’s or your children’s account.', 'proof' => 'PPF passbook or deposit receipts'],
                'life_insurance' => ['label' => 'Life insurance premium', 'help' => 'Life cover only, for you, your spouse or your children.', 'proof' => 'Premium receipts'],
                'elss' => ['label' => 'Tax-saving mutual funds (ELSS)', 'help' => 'Funds marked “ELSS” or “tax saver”.', 'proof' => 'Mutual fund account statement'],
                'tuition_fees' => ['label' => 'Children’s tuition fees', 'help' => 'Tuition only, in India, for up to two children.', 'proof' => 'Fee receipts showing the tuition fee'],
                'home_loan_principal' => ['label' => 'Home loan principal repayment', 'help' => 'The principal only, not the interest.', 'proof' => 'Home loan certificate from the lender'],
                'tax_saver_fd' => ['label' => '5-year tax-saver fixed deposit', 'help' => 'Marked “tax saving” and locked in for 5 years.', 'proof' => 'Fixed deposit receipt'],
                'nsc' => ['label' => 'National Savings Certificate (NSC)', 'help' => 'NSC bought at the post office this year.', 'proof' => 'NSC certificate'],
                'sukanya' => ['label' => 'Sukanya Samriddhi Yojana', 'help' => 'Deposits for your daughter.', 'proof' => 'Passbook or deposit receipts'],
                'scss' => ['label' => 'Senior Citizens’ Savings Scheme', 'help' => 'Only if you are 60 or older.', 'proof' => 'Deposit receipt'],
                'stamp_duty' => ['label' => 'Stamp duty and registration of a new home', 'help' => 'For a residential house, paid this year.', 'proof' => 'Registration and stamp duty receipt'],
                'ulip' => ['label' => 'Unit Linked Insurance Plan (ULIP)', 'help' => 'Premium paid for a ULIP.', 'proof' => 'Premium receipt'],
                'pension_plan' => ['label' => 'Pension plan from an insurer (80CCC)', 'help' => 'From LIC or another insurer.', 'proof' => 'Premium receipt'],
                'other' => ['label' => 'Something else under 80C', 'help' => 'Describe the investment.', 'proof' => 'Receipt or statement', 'other' => true],
            ],
        ],
        '80CCD1B' => [
            'title' => 'National Pension System (Section 80CCD(1B))',
            'step' => 'NPS',
            'code' => '80CCD(1B)',
            'intro' => 'Enter only what you paid yourself, not your employer’s share.',
            'items' => [
                'nps_tier1' => ['label' => 'Your NPS Tier I contribution', 'help' => 'Tier II does not count.', 'proof' => 'NPS transaction statement'],
            ],
        ],
        '80D' => [
            'title' => 'Health insurance (Section 80D)',
            'step' => 'Health insurance',
            'code' => '80D',
            'intro' => 'Leave out insurance your employer pays for.',
            'items' => [
                'self_family' => ['label' => 'Health insurance for you, your spouse and children', 'help' => 'Paid by you, not in cash.', 'proof' => 'Premium receipt'],
                'parents' => ['label' => 'Health insurance for your parents', 'help' => 'Paid by you for your father or mother.', 'proof' => 'Premium receipt'],
                'checkup' => ['label' => 'Preventive health check-up', 'help' => 'Up to ₹5,000 in total, cash allowed.', 'proof' => 'Bill from the hospital or lab'],
                'senior_parents_medical' => ['label' => 'Medical bills of senior-citizen parents without insurance', 'help' => 'For parents aged 60 or more.', 'proof' => 'Medical bills'],
            ],
        ],
        '80E' => [
            'title' => 'Education loan interest (Section 80E)',
            'step' => 'Education loan',
            'code' => '80E',
            'intro' => 'Interest only, on an approved higher-studies loan, for 8 years from first repayment.',
            'items' => [
                'education_loan_interest' => ['label' => 'Interest paid on an education loan', 'help' => 'The interest part of this year’s repayments.', 'proof' => 'Interest certificate from the bank'],
            ],
        ],
        '80G' => [
            'title' => 'Donations (Section 80G)',
            'step' => 'Donations',
            'code' => '80G',
            'intro' => 'Cash donations above ₹2,000 do not qualify.',
            'items' => [
                'relief_funds' => ['label' => 'PM National Relief Fund, PM CARES and other government funds', 'help' => 'These usually count in full.', 'proof' => 'Donation receipt'],
                'charities' => ['label' => 'Registered charities and trusts', 'help' => 'Enter the qualifying amount, usually 50%.', 'proof' => 'Donation receipt with the charity’s registration number'],
            ],
        ],
        '80TTA' => [
            'title' => 'Savings account interest (Section 80TTA)',
            'step' => 'Savings interest',
            'code' => '80TTA',
            'intro' => 'Fixed and recurring deposit interest does not count.',
            'items' => [
                'savings_interest' => ['label' => 'Interest on your savings accounts', 'help' => 'Across all your accounts, this year.', 'proof' => 'Bank statement or interest certificate'],
            ],
        ],
        // HROne parity PY-13: the other heads an employee may report to the employer (s.192(2B)).
        '24B' => [
            'title' => 'Home loan interest (Section 24(b))',
            'step' => 'Home loan',
            'code' => '24(b)',
            'kind' => 'house_property',
            'intro' => 'Counts only in the old regime, up to the limit in the tax rule.',
            'items' => [
                'self_occupied' => ['label' => 'Interest on the home loan for the home you live in', 'help' => 'The interest only, the principal goes under 80C.', 'proof' => 'Interest certificate from the lender, with the lender’s name, address and PAN'],
            ],
        ],
        'OTHER_INCOME' => [
            'title' => 'Other income you want taxed through salary',
            'step' => 'Other income',
            'code' => 'Other income',
            'kind' => 'income',
            'intro' => 'This increases the tax deducted each month.',
            'items' => [
                'deposit_interest' => ['label' => 'Interest on fixed and recurring deposits', 'help' => 'What you expect for the whole year.', 'proof' => 'Interest certificate or statement'],
                'other' => ['label' => 'Other income', 'help' => 'Describe the income.', 'proof' => 'Statement or certificate', 'other' => true],
            ],
        ],
    ];

    /**
     * A section as people read it in a tax year: from tax year 2026-27 its code, title, step and texts name the
     * Income-tax Act, 2025's provisions ("Section 123" for 80C; TaxSections, from the TDS rule in force). Null: this year.
     *
     * @return array<string, mixed>
     */
    public static function meta(string $section, ?string $financialYear = null): array
    {
        $meta = self::SECTIONS[$section];
        if (! TaxSections::newAct($financialYear)) {
            return $meta;
        }
        $t = fn (string $text): string => TaxSections::translate($text, $financialYear);
        foreach (['title', 'step', 'intro'] as $field) {
            $meta[$field] = $t((string) $meta[$field]);
        }
        $meta['code'] = $section === 'HRA_RENT' || ($meta['kind'] ?? null) === 'income' ? $meta['code'] : TaxSections::code($section, $financialYear);
        foreach ($meta['items'] as $key => $item) {
            $meta['items'][$key] = array_map(fn ($v) => is_string($v) ? $t($v) : $v, $item);
        }

        return $meta;
    }

    /** The code shown for a stored section key in a tax year ("80C" before 2026-27, "Section 123" from it). */
    public static function code(string $section, ?string $financialYear = null): string
    {
        return isset(self::SECTIONS[$section]) ? (string) self::meta($section, $financialYear)['code'] : TaxSections::code($section, $financialYear);
    }

    /** The form-safe key of a section ("80C" → "s_80C"): state paths must not start with a digit. */
    public static function formKey(string $section): string
    {
        return 's_'.$section;
    }

    /** @return array{label: string, help: string, proof: string, other?: bool}|null */
    public static function item(string $itemKey, ?string $financialYear = null): ?array
    {
        [$section, $item] = array_pad(explode('.', $itemKey, 2), 2, null);
        if (! isset(self::SECTIONS[$section]['items'][$item])) {
            return null;
        }

        return func_num_args() > 1 ? self::meta($section, $financialYear)['items'][$item] : self::SECTIONS[$section]['items'][$item];
    }

    /** deduction (default), house_property or income: how a section changes taxable income. */
    public static function kind(string $section): string
    {
        return self::SECTIONS[$section]['kind'] ?? 'deduction';
    }

    public static function isOther(string $itemKey): bool
    {
        return (bool) (self::item($itemKey)['other'] ?? false);
    }

    /** The item that carries a section total declared before items existed (or entered as a lump sum). */
    public static function fallbackItem(string $section): string
    {
        $items = self::SECTIONS[$section]['items'];

        return $section.'.'.(isset($items['other']) ? 'other' : array_key_first($items));
    }
}
