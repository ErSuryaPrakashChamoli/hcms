{{-- Every total of a run. Needs $r (PayrollRunReview::summary). --}}
@php
    $t = $r['totals'];
    $money = fn ($v) => \App\Support\Money\IndianNumber::format((float) $v, 2);
@endphp
<details class="pos-run-more">
    <summary>All totals<x-filament::icon icon="heroicon-m-chevron-down" class="pos-pay-chevron" /></summary>
    <dl class="pos-step-ledger">
        @foreach ([
            ['Gross earnings', $money($t['gross'])], ['Net payable', $money($t['net'])],
            ['Total deductions', $money($t['deductions'])], ['Loss of pay (days)', \App\Support\Money\IndianNumber::format($t['lop_days'], 1)],
            ['PF (employees)', $money($t['pf_employee'])], ['PF (employer, with admin)', $money($t['pf_employer'])],
            ['ESI (employee and employer)', $money($t['esi'])], ['Professional tax', $money($t['pt'])],
            ['TDS', $money($t['tds'])], ['Reimbursements paid', $money($t['reimbursements'])],
            ['Loan and advance recoveries', $money($t['recoveries'])], ['Joiners / leavers in the month', $r['joiners'].' / '.$r['leavers']],
        ] as [$label, $value])
            <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
        @endforeach
    </dl>
</details>
