<?php

namespace App\Filament\Support;

use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Services\RunAdjustments;
use App\Filament\Pages\AdvanceRecovery;
use App\Filament\Pages\AttendanceStatusChange;
use App\Filament\Pages\RunAttendance;
use App\Filament\Resources\AttendanceArrears\AttendanceArrearResource;
use App\Filament\Resources\CompensationChanges\CompensationChangeResource;
use App\Filament\Resources\Loans\LoanResource;
use App\Filament\Resources\PayrollAdjustments\PayrollAdjustmentResource;
use App\Filament\Resources\ReimbursementClaims\ReimbursementClaimResource;
use App\Filament\Resources\SalaryHolds\SalaryHoldResource;
use App\Filament\Resources\StatutoryOverrides\StatutoryOverrideResource;
use App\Filament\Resources\VariablePayRequests\VariablePayRequestResource;
use Filament\Resources\Resource;

/**
 * Owner, 2026-12-29: "reopening only recalculates, nowhere to correct". Everything a month's pay is worked out from, in one
 * place on the run and in Run payroll: the drawers of PayInputActions and the screens where the rest is corrected, each only
 * for people who may open it. `changed` says what was recorded after the last calculation, so a stale result is seen.
 */
final class PayrollCorrections
{
    /** The PayInputActions drawer opened on a type => [label, icon]. */
    public const DRAWERS = [
        'earning' => ['Pay or deduction', 'heroicon-o-plus-circle'],
        'arrear' => ['Arrear or recovery', 'heroicon-o-arrow-uturn-left'],
        'lop' => ['Loss of pay days', 'heroicon-o-calendar-days'],
    ];

    /** The columns of the panel: heading => the drawers and screens in it, in order. */
    public const GROUPS = [
        'Pay' => ['earning', 'arrear', 'salary', 'variable', 'claims', 'adjustments'],
        'Days' => ['lop', 'attendance', 'attendance_status', 'attendance_arrears'],
        'Deductions and holds' => ['statutory', 'loans', 'advances', 'hold'],
    ];

    /** The look of each column: heading => [colour (theme --pos-hue-*), icon]. */
    public const LOOKS = [
        'Pay' => ['teal', 'heroicon-o-banknotes'],
        'Days' => ['blue', 'heroicon-o-calendar'],
        'Deductions and holds' => ['coral', 'heroicon-o-receipt-refund'],
    ];

    /** @return list<array{key: string, label: string, icon: string, url: string}> */
    public static function links(PayrollRun $run): array
    {
        $run->loadMissing('period');
        $month = ['company' => $run->company_id, 'month' => sprintf('%04d-%02d', $run->period->year, $run->period->month)];
        $screens = [
            ['attendance', 'Attendance', 'heroicon-o-clock', RunAttendance::class, $month],
            ['attendance_status', 'Attendance status', 'heroicon-o-pencil-square', AttendanceStatusChange::class, []],
            ['attendance_arrears', 'Attendance arrears', 'heroicon-o-arrow-path', AttendanceArrearResource::class, []],
            ['salary', 'Salary', 'heroicon-o-banknotes', CompensationChangeResource::class, []],
            ['statutory', 'PF, ESI or TDS amount', 'heroicon-o-scale', StatutoryOverrideResource::class, ['action' => 'override']],
            ['loans', 'Loans', 'heroicon-o-credit-card', LoanResource::class, []],
            ['advances', 'Advances', 'heroicon-o-wallet', AdvanceRecovery::class, []],
            ['variable', 'Variable pay', 'heroicon-o-chart-bar', VariablePayRequestResource::class, []],
            ['claims', 'Claims', 'heroicon-o-receipt-percent', ReimbursementClaimResource::class, []],
            ['hold', 'Hold a salary', 'heroicon-o-pause-circle', SalaryHoldResource::class, ['action' => 'hold']],
            ['adjustments', 'All adjustments', 'heroicon-o-list-bullet', PayrollAdjustmentResource::class, []],
        ];
        $links = [];
        foreach ($screens as [$key, $label, $icon, $class, $parameters]) {
            if ((bool) rescue(fn () => $class::canAccess(), false, false)) {
                $links[] = ['key' => $key, 'label' => $label, 'icon' => $icon, 'url' => is_subclass_of($class, Resource::class) ? $class::getUrl('index', $parameters) : $class::getUrl($parameters)];
            }
        }

        return $links;
    }

    /** "2 pay items and 1 employee's attendance changed after the calculation", or null. */
    public static function changed(PayrollRun $run): ?string
    {
        $changed = app(RunAdjustments::class)->changedSince($run);
        $parts = array_filter([
            $changed['adjustments'] > 0 ? $changed['adjustments'].' pay '.str('item')->plural($changed['adjustments']) : null,
            $changed['attendance'] > 0 ? 'attendance of '.$changed['attendance'].' '.str('employee')->plural($changed['attendance']) : null,
        ]);

        return $parts === [] ? null : ucfirst(implode(' and ', $parts)).' changed since the calculation';
    }
}
