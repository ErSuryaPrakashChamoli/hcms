{{--
    Review step of the investment declaration, under the full list of every item entered: what payroll counts, as one
    outcome card (App\Filament\Support\Review\Outcome) — anything to read first, the tax regime, each section declared
    against what payroll counts, the rough tax estimate (the chosen regime as the key tile), the previous employer, and the
    proofs to keep ready.
--}}
@php
    $outcome = \App\Filament\Support\Review\Outcome::make('What payroll counts when you submit')->data('investment-review');

    if ($rows === []) {
        $outcome->headline('You have not declared anything.', 'Payroll will deduct tax on your full salary.');
    } else {
        $outcome->headline('You declared amounts in '.count($rows).' '.\Illuminate\Support\Str::plural('section', count($rows)).'.');
    }

    $newRegimeNote = $isNew && $rows !== [];
    if ($newRegimeNote || $warnings !== []) {
        $outcome->status('warning', 'Read before submitting');
    }
    if ($newRegimeNote) {
        $outcome->problems('warning', 'You chose the new regime', ['These amounts do not reduce your tax under the new regime.']);
    }
    if ($warnings !== []) {
        $outcome->problems('warning', 'Read before submitting', $warnings);
    }

    $outcome->fact('Tax regime', $regime);

    if ($rows !== []) {
        $outcome->table('What payroll counts', ['Section', 'You declared', 'What payroll counts'],
            array_map(fn (array $row) => [$row['title'], $row['declared'], $row['counts'].($row['over'] ? ' · above the limit' : '')], $rows),
            numeric: [1]);
    }

    if (! empty($estimate)) {
        $outcome->figures(collect($estimate)->mapWithKeys(fn (array $e) => ['Estimated tax for the year · '.$e['regime'] => $e['tax']])->all(),
            'Estimated tax for the year · '.$regime)
            ->note('A rough guide, payroll works out the tax each month.', 'info', 'Estimated tax:');
    }

    if ($previous) {
        $outcome->fact('Previous employer this year', 'Salary '.$previous['income'].', tax deducted '.$previous['tds']);
        if (($previous['gratuity_exempt'] ?? null) || ($previous['leave_encashment_exempt'] ?? null)) {
            $outcome->fact('Exemptions used there', implode(' · ', array_filter([
                ($previous['gratuity_exempt'] ?? null) ? 'gratuity '.$previous['gratuity_exempt'] : null,
                ($previous['leave_encashment_exempt'] ?? null) ? 'leave encashment '.$previous['leave_encashment_exempt'] : null,
            ])), ($previous['exemptions_counted'] ?? false)
                ? 'Counted within the verified limits, your monthly tax does not change.'
                : \App\Domain\Compliance\Support\TaxSections::translate('Kept for Form 12BB, no tax effect until a verified rule sets the limits.'));
        }
    }

    if ($proofs !== []) {
        $outcome->problems('pending', 'Proofs to keep ready', $proofs,
            'An item without a proof may mean more tax from your salary.');
    }
@endphp
{{ $outcome }}
