<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Identity\Models\User;
use App\Domain\Organisation\Models\Company;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\PayrollRun;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

/**
 * Owner, 2026-12-27: the pay month of several companies at one go. One stage for one company per call — run (open,
 * calculate, validate), approve, close, publish — so a screen works through the companies chosen and one company's
 * refusal never stops the next. Every rule is the single run's own: the pre-payroll checks, the independent approver,
 * verified statutory rules, and the permission of each stage.
 */
final class PayrollRunBatch
{
    /** stage => [button, what a company says when it is done, permission] */
    public const STAGES = [
        'run' => ['Run payroll', 'Calculated and validated', 'payroll.calculate'],
        'approve' => ['Approve', 'Approved', 'payroll.approve'],
        'close' => ['Close payroll', 'Closed', 'payroll.finalize'],
        'publish' => ['Publish payslips', 'Payslips published', 'payroll.publish'],
    ];

    public function __construct(
        private readonly PayrollRuns $runs,
        private readonly PayrollRunChecklist $checklist,
        private readonly PayslipPublishing $publishing,
    ) {}

    public function runOf(int $companyId, int $year, int $month): ?PayrollRun
    {
        return PayrollPeriod::query()->where('company_id', $companyId)->where('year', $year)->where('month', $month)->first()?->runs()->with('period')->latest('id')->first();
    }

    /** The stage the month waits for, or null once its payslips are published. */
    public static function stageOf(?PayrollRun $run): ?string
    {
        return match (true) {
            $run === null, in_array($run->status, ['draft', 'calculated'], true) => 'run',
            $run->status === 'validated' => 'approve',
            $run->status === 'approved' => 'close',
            $run->payslips_published_at === null => 'publish',
            default => null,
        };
    }

    /**
     * Where one company's month stands, with what is still open before its run.
     *
     * @return array{status: ?string, stage: ?string, people: int, employees: ?int, net: ?float, exceptions: int, left_out: int, open: list<string>, blocked: int, skipped: int, attendance: bool}
     */
    public function standing(int $companyId, int $year, int $month): array
    {
        $run = $this->runOf($companyId, $year, $month);
        $stage = self::stageOf($run);
        $out = [
            'status' => $run?->status, 'stage' => $stage, 'people' => $this->people($companyId, $year, $month),
            'employees' => $run?->calculated_at !== null ? (int) $run->total('employees') : null, 'net' => $run?->calculated_at !== null ? $run->total('net') : null,
            'exceptions' => $run === null ? 0 : $run->entries()->where('status', 'exception')->count(), 'left_out' => count($run?->left_out ?? []),
            'open' => [], 'blocked' => 0, 'skipped' => count($this->checklist->skips($companyId, $year, $month)), 'attendance' => true,
        ];
        if ($stage !== 'run' || $out['people'] === 0) {
            return $out;
        }
        $items = $this->checklist->items($companyId, $year, $month);
        $attendance = $this->checklist->attendanceFirst() ? $this->checklist->attendance($companyId, $year, $month) : null;
        $out['attendance'] = $attendance === null || $attendance['done'] || $attendance['skipped'];
        $open = array_filter($items, fn (array $i) => PayrollRunChecklist::isOpen($i) && ($i['status'] === PayrollRunChecklist::BLOCKED || $this->checklist->checklistRequired()));
        $out['open'] = array_values(array_map(fn (array $i) => $i['label'].' ('.$i['count'].')', $open));
        $out['blocked'] = count(array_filter($open, fn (array $i) => $i['status'] === PayrollRunChecklist::BLOCKED));

        return $out;
    }

    /**
     * Take one company's month through one stage. With `$skip` (run only) whatever is still open in the pre-payroll
     * checks is skipped with that reason, and people payroll cannot pay are left out.
     *
     * @return string what happened, for the person
     *
     * @throws RuntimeException with why the company stays where it was
     */
    public function advance(string $stage, int $companyId, int $year, int $month, User $actor, ?string $skip = null): string
    {
        [, $done, $permission] = self::STAGES[$stage] ?? throw new RuntimeException('Unknown payroll stage.');
        if (! $actor->hasPermission($permission)) {
            throw new RuntimeException('You do not have permission for this step.');
        }
        $run = $this->runOf($companyId, $year, $month);
        if (self::stageOf($run) !== $stage && ! ($stage === 'run' && $run?->isEditable())) {
            throw new RuntimeException(match (true) {
                $run === null => 'Not run yet.',
                default => 'The month is '.(['finalized' => 'closed'][$run->status] ?? $run->status).'.',
            });
        }
        if ($stage === 'run') {
            return $this->run($run, $companyId, $year, $month, $actor, $skip, $done);
        }
        if ($stage !== 'publish' && Gate::forUser($actor)->denies(['approve' => 'approve', 'close' => 'finalize'][$stage], $run)) {
            throw new RuntimeException('You do not have permission for this step.');
        }
        $run = match ($stage) {
            'approve' => $this->runs->approve($run, $actor),
            'close' => $this->runs->finalize($run, $actor),
            'publish' => $this->publishing->publish($run, $actor),
        };

        return $stage === 'close' && $run->payslips_published_at !== null ? 'Closed, payslips published' : $done;
    }

    private function people(int $companyId, int $year, int $month): int
    {
        return $this->runs->populationIn($companyId, ...$this->checklist->bounds($companyId, $year, $month))->count();
    }

    private function run(?PayrollRun $run, int $companyId, int $year, int $month, User $actor, ?string $skip, string $done): string
    {
        if ($this->people($companyId, $year, $month) === 0) {
            throw new RuntimeException('Nobody to pay this month.');
        }
        if (filled($skip)) {
            $this->checklist->skip($companyId, $year, $month, null, $actor, $skip);
        }
        $blockers = $this->checklist->blockers($companyId, $year, $month);
        if ($blockers !== []) {
            throw new RuntimeException(implode(' ', array_slice($blockers, 0, 3)).(count($blockers) > 3 ? ' And '.(count($blockers) - 3).' more.' : ''));
        }
        $run ??= $this->runs->open(Company::query()->findOrFail($companyId), $year, $month, $actor);
        $run = $this->runs->calculate($run, $actor);
        if (filled($skip) && PayrollRuns::canBeLeftOut($run)->isNotEmpty()) {
            $run = $this->runs->leaveOut($run, $skip, $actor);
        }
        $run = $this->runs->validate($run);
        $left = count($run->left_out ?? []);

        return $done.': '.(int) $run->total('employees').' '.str('employee')->plural((int) $run->total('employees')).($left > 0 ? ', '.$left.' left out' : '');
    }
}
