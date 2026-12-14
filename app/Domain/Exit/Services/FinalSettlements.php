<?php

namespace App\Domain\Exit\Services;

use App\Domain\Assets\Models\AssetLiability;
use App\Domain\Assets\Services\AssetLiabilities;
use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Compensation\Contracts\CompensationOutput;
use App\Domain\Compliance\Services\GratuityEntitlements;
use App\Domain\Exit\Events\ExitEvent;
use App\Domain\Exit\Models\ExitCase;
use App\Domain\Exit\Models\FinalSettlement;
use App\Domain\Exit\Models\FinalSettlementLine;
use App\Domain\Exit\Support\NoticeShortfall;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveBalances;
use App\Domain\Leave\Services\LeaveEntitlements;
use App\Domain\Leave\Services\LeaveYear;
use App\Domain\Payroll\Models\PayrollEntry;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Services\PayrollCalculator;
use App\Domain\Payroll\Support\CodeWages;
use App\Domain\Payroll\Support\WholeRupees;
use App\Domain\Platform\Services\SettingsRepository;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Full & final (§60). Earnings: unpaid salary for the last month (through the payroll calculator, so
 * LOP and statutory deductions are identical to a normal run), leave encashment, gratuity, manual items.
 * Deductions: statutory on that salary, notice shortfall recovery, asset recovery, manual items.
 * Every auto line carries its basis; manual lines survive recalculation. Gratuity is determined every time
 * (inputs.gratuity) but becomes a line only when the determination is decisive and eligible; otherwise the
 * provisional amount and what blocks it are shown for a person to act on with a manual line.
 */
final class FinalSettlements
{
    public function __construct(
        private readonly PayrollCalculator $calculator,
        private readonly CompensationOutput $compensation,
        private readonly LeaveEntitlements $entitlements,
        private readonly LeaveBalances $balances,
        private readonly LeaveYear $leaveYear,
        private readonly SettingsRepository $settings,
        private readonly AuditRecorder $audit,
        private readonly GratuityEntitlements $gratuity,
    ) {}

    public function ensure(ExitCase $case): FinalSettlement
    {
        return FinalSettlement::query()->firstOrCreate(['exit_case_id' => $case->id], ['employee_id' => $case->employee_id, 'status' => 'draft']);
    }

    public function calculate(ExitCase $case, ?User $actor = null): FinalSettlement
    {
        $settlement = $this->ensure($case);
        if (! $settlement->isEditable()) {
            throw new RuntimeException('An approved settlement cannot be recalculated.');
        }

        $employee = $case->employee()->with(['person', 'currentPosition', 'statutoryDetail', 'bankAccounts'])->firstOrFail();
        $lwd = $case->last_working_day;
        $inputs = ['last_working_day' => $lwd->toDateString(), 'exit_type' => $case->type];

        return DB::transaction(function () use ($settlement, $case, $employee, $lwd, &$inputs, $actor) {
            $settlement->lines()->where('source', 'auto')->delete();
            $order = 0;
            $add = function (string $type, string $code, string $name, float $amount, array $basis = []) use ($settlement, &$order) {
                if (round($amount, 2) == 0.0) {
                    return;
                }
                FinalSettlementLine::create(['final_settlement_id' => $settlement->id, 'type' => $type, 'code' => $code, 'name' => $name, 'amount' => round($amount, 2), 'basis' => $basis, 'source' => 'auto', 'sort_order' => ++$order * 10]);
            };

            $companyId = $employee->currentPosition?->company_id;
            $assignment = $this->compensation->on($employee, $lwd);
            $monthlyBasic = 0.0;
            $monthlyBasicDa = 0.0;
            $monthlyGross = 0.0;

            if ($companyId && $assignment) {
                $period = PayrollPeriod::containing($employee->currentPosition->company, $lwd);
                $alreadyPaid = PayrollEntry::query()->where('employee_id', $employee->id)->whereHas('run', fn ($q) => $q->where('payroll_period_id', $period->id)->whereIn('status', ['finalized', 'paid']))->exists();
                $inputs['salary_period'] = $period->label();
                $inputs['salary_already_paid'] = $alreadyPaid;

                $c = $this->calculator->calculate($employee, $period);
                foreach ($c->lines as $line) {
                    $full = (float) ($line['basis']['full_month'] ?? $line['amount']);
                    if ($line['type'] === 'earning' && $line['classification'] === 'basic') {
                        $monthlyBasic += $full;
                    }
                    // AUD-05 (R4): the core of wages under the Labour Codes (basic, DA, retaining allowance) for gratuity.
                    if ($line['type'] === 'earning' && (in_array($line['classification'], ['basic', 'da'], true) || CodeWages::isCore($line['classification'], $lwd))) {
                        $monthlyBasicDa += $full;
                    }
                    if ($line['type'] === 'earning' && $line['include_in_gross']) {
                        $monthlyGross += $full;
                    }
                }

                if (! $alreadyPaid) {
                    foreach ($c->lines as $line) {
                        if (in_array($line['type'], ['earning', 'reimbursement'], true)) {
                            $add('earning', 'SAL_'.$line['code'], $line['name'].' ('.$period->label().')', (float) $line['amount'], ['paid_days' => $c->paidDays, 'days_in_period' => $c->daysInPeriod] + $line['basis']);
                        } elseif ($line['type'] === 'deduction') {
                            $add('deduction', 'SAL_'.$line['code'], $line['name'].' ('.$period->label().')', (float) $line['amount'], $line['basis']);
                        }
                    }
                    $inputs['paid_days'] = $c->paidDays;
                    $inputs['lop_days'] = $c->lopDays;
                }
            } else {
                $inputs['salary_skipped'] = 'no salary assignment or company';
            }

            $basis = $this->settings->get('exit.encashment_basis', 'basic') === 'gross' ? $monthlyGross : $monthlyBasic;
            $perDay = round($basis / 30, 2);
            $inputs['encashment_per_day'] = $perDay;

            $period = $this->leaveYear->periodFor($lwd);
            foreach (array_keys($this->entitlements->for($employee, $lwd)) as $code) {
                $type = LeaveType::query()->where('code', $code)->first();
                if (! $type || ! $type->is_encashable || ! $type->is_paid) {
                    continue;
                }
                $days = $this->balances->balance($employee, $type, $period)->available();
                if ($days > 0 && $perDay > 0) {
                    $add('earning', 'ENCASH_'.$type->code, "{$type->name} encashment", $days * $perDay, ['days' => $days, 'per_day' => $perDay, 'basis' => $this->settings->get('exit.encashment_basis', 'basic'), 'leave_type_id' => $type->id, 'period' => $period]);
                }
            }

            // Gratuity on the last drawn wages: basic + DA, and under the Code wages as s.2(88) defines them (GratuityEntitlements,
            // AUD-05 / R4); never twice when a person has already added it by hand.
            $gratuity = $this->gratuity->onExit($employee, $lwd, (string) $case->type, $monthlyBasicDa > 0 ? $monthlyBasicDa : null, $monthlyGross > 0 ? $monthlyGross : null);
            $inputs['gratuity'] = $gratuity->toArray();
            $manualGratuity = $settlement->lines()->where('source', 'manual')->where('name', 'like', '%ratuity%')->exists();
            if ($gratuity->payable() && ! $manualGratuity) {
                $add('earning', 'GRATUITY', 'Gratuity', (float) $gratuity->amount, ['rule' => $gratuity->ruleLabel(), 'rule_id' => $gratuity->rule?->getKey(), 'service' => $gratuity->serviceText,
                    'years_counted' => $gratuity->yearsCounted, 'wages' => $gratuity->wages, 'capped' => $gratuity->capped, 'coverage' => $gratuity->coverage['reason'] ?? null]);
            } elseif ($gratuity->payable()) {
                $inputs['gratuity']['manual_line'] = 'A gratuity line was added by hand, so none was added automatically.';
            }

            // HROne parity WO-11: the exit policy may set its own notice recovery rule (`none`, or `policy`: a line from
            // NoticeRecoverySettlementSource); blank keeps this built-in line. Relaxation days HR granted (0 by default)
            // reduce the shortfall; the month chosen for the settlement is recorded with the inputs.
            $noticeRule = NoticeShortfall::rule($case)['rule'];
            if ($noticeRule !== null) {
                $inputs['notice_recovery_rule'] = $noticeRule;
            }
            if (($case->getAttributes()['settlement_month'] ?? null) !== null) {
                $inputs['settlement_month'] = $case->settlement_month->format('Y-m');
            }
            // Audit finding C7: HR's notice decision. A waiver recovers nothing; a buy-out recovers the shortfall on the policy's
            // own rule (NoticeRecoverySettlementSource) or else on gross ÷ 30 below — also where it would not be recovered
            // otherwise — as NOTICE_BUYOUT, a whole rupee where payroll.whole_amounts is on. No decision: as before.
            $decision = app(NoticeDecisions::class)->inForce($case);
            if ($decision !== null) {
                $inputs['notice_decision'] = ['id' => $decision->id, 'kind' => $decision->kind, 'reference' => $decision->reference()];
            }
            $builtIn = match ($decision?->kind) {
                'waiver' => false,
                'buyout' => $noticeRule !== 'policy',
                default => $noticeRule === null && (bool) $this->settings->get('exit.notice_recovery', true),
            };
            if ($builtIn && $case->type === 'resignation' && $case->resignation_date) {
                $notice = NoticeShortfall::for($case);
                $served = $notice['served_days'];
                $shortfall = $notice['shortfall_days'];
                if ($shortfall > 0 && $monthlyGross > 0) {
                    $buyout = $decision?->kind === 'buyout';
                    $amount = $shortfall * round($monthlyGross / 30, 2);
                    $add('deduction', $buyout ? 'NOTICE_BUYOUT' : 'NOTICE_RECOVERY', ($buyout ? 'Notice buy-out' : 'Notice shortfall')." ({$shortfall} days)", $buyout ? WholeRupees::line($amount) : $amount,
                        ['notice_days' => $case->notice_days, 'served_days' => $served, 'per_day_gross' => round($monthlyGross / 30, 2)]
                        + ($notice['relaxation_days'] > 0 ? ['relaxation_days' => $notice['relaxation_days']] : [])
                        + ($buyout ? ['decision' => $decision->reference()] : []));
                }
            }

            $recoverable = (float) $case->clearances()->sum('recoverable_amount');
            $add('deduction', 'ASSET_RECOVERY', 'Asset recovery', $recoverable, ['from_clearances' => true]);

            // Capability matrix row L: asset loss and damage charges still to recover, one line each (recovered when the
            // settlement is approved); a charge still to assess is named in the inputs and stops the approval.
            $charges = app(AssetLiabilities::class)->unresolvedFor((int) $case->employee_id);
            foreach ($charges->where('status', 'open') as $charge) {
                $add('deduction', 'ASSET_LIABILITY', 'Asset '.($charge->kind === 'lost' ? 'loss' : 'damage').': '.$charge->asset?->name.' ['.$charge->asset?->asset_tag.']', (float) $charge->amount,
                    ['liability_id' => $charge->id, 'reference' => $charge->reference(), 'asset' => $charge->asset?->asset_tag, 'kind' => $charge->kind]);
            }
            if (($toAssess = $charges->where('status', 'pending'))->isNotEmpty()) {
                $inputs['asset_charges_to_assess'] = $toAssess->map(fn (AssetLiability $c) => $c->reference().' '.$c->asset?->asset_tag)->values()->all();
            }

            // HROne parity: money other modules settle at exit (outstanding loans …), from tagged settlement sources.
            foreach (app()->tagged('humiq.settlement_sources') as $source) {
                foreach ($source->linesFor($case, $settlement) as $line) {
                    $add($line['type'], $line['code'], $line['name'], (float) $line['amount'], $line['basis'] ?? []);
                }
            }

            $this->total($settlement);
            $settlement->update(['status' => 'calculated', 'inputs' => $inputs, 'calculated_at' => now()]);
            $this->audit->record(AuditAction::PayrollCalculated, 'exit', $settlement, [], null, actor: $actor, metadata: ['net' => (float) $settlement->net_amount, 'exit_case' => $case->number]);
            ExitEvent::dispatch('exit.settlement.calculated', $employee, $settlement, ['number' => $case->number, 'net' => (float) $settlement->net_amount]);

            return $settlement->refresh();
        });
    }

    public function addLine(FinalSettlement $settlement, string $type, string $name, float $amount, ?string $note = null): FinalSettlementLine
    {
        if (! $settlement->isEditable()) {
            throw new RuntimeException('An approved settlement cannot be changed.');
        }
        if (! in_array($type, ['earning', 'deduction'], true)) {
            throw new RuntimeException('A line is an earning or a deduction.');
        }
        $line = FinalSettlementLine::create(['final_settlement_id' => $settlement->id, 'type' => $type, 'code' => 'MANUAL', 'name' => $name, 'amount' => round($amount, 2), 'basis' => ['note' => $note, 'by' => auth()->user()?->name], 'source' => 'manual', 'sort_order' => 1000 + $settlement->lines()->count()]);
        $this->total($settlement);

        return $line;
    }

    public function removeLine(FinalSettlementLine $line): void
    {
        $settlement = $line->settlement()->firstOrFail();
        if (! $settlement->isEditable() || $line->source !== 'manual') {
            throw new RuntimeException('Only manual lines of an unapproved settlement can be removed.');
        }
        $line->delete();
        $this->total($settlement);
    }

    private function total(FinalSettlement $settlement): void
    {
        $earnings = (float) $settlement->lines()->where('type', 'earning')->sum('amount');
        $deductions = (float) $settlement->lines()->where('type', 'deduction')->sum('amount');
        $settlement->update(['total_earnings' => round($earnings, 2), 'total_deductions' => round($deductions, 2), 'net_amount' => round($earnings - $deductions, 2)]);
    }

    /** Approval freezes the lines and posts the leave encashment to the ledger. */
    public function approve(FinalSettlement $settlement, User $approver, ?string $note = null): FinalSettlement
    {
        if ($settlement->status !== 'calculated') {
            throw new RuntimeException('Calculate the settlement before approving it.');
        }

        return DB::transaction(function () use ($settlement, $approver, $note) {
            $employee = $settlement->employee()->firstOrFail();
            // Streamline S2: the final month's salary is paid once. A payroll run that closed after this settlement was
            // calculated already paid it, so the settlement's salary lines would pay it again.
            if (($settlement->inputs['salary_already_paid'] ?? true) === false && $settlement->lines()->where('code', 'like', 'SAL_%')->exists()
                && PayrollEntry::query()->where('employee_id', $employee->id)->whereHas('run', fn ($q) => $q->whereIn('status', ['finalized', 'paid'])->whereHas('period', fn ($p) => $p->whereDate('start_date', '<=', $settlement->inputs['last_working_day'] ?? now()->toDateString())->whereDate('end_date', '>=', $settlement->inputs['last_working_day'] ?? now()->toDateString())))->exists()) {
                throw new RuntimeException('Payroll for '.($settlement->inputs['salary_period'] ?? 'the final month').' was closed after this settlement was calculated and already paid that month: recalculate the settlement before approving it.');
            }
            // Audit finding C7 and matrix row L: never approved on an outdated notice decision or without an asset charge.
            $carried = $this->assertDecisionsCarried($settlement);
            foreach ($settlement->lines()->where('code', 'like', 'ENCASH_%')->get() as $line) {
                $type = LeaveType::query()->find($line->basis['leave_type_id'] ?? 0);
                if ($type) {
                    $this->balances->post($employee, $type, (int) $line->basis['period'], 'encashment', -(float) $line->basis['days'], $settlement, 'Full & final encashment');
                }
            }
            $settlement->update(['status' => 'approved', 'approved_by' => $approver->id, 'approved_at' => now(), 'notes' => $note ?? $settlement->notes]);
            app(AssetLiabilities::class)->recoverThroughSettlement($settlement, $carried, $approver);
            $this->audit->record(AuditAction::PayrollApproved, 'exit', $settlement, [['field' => 'status', 'before' => 'calculated', 'after' => 'approved']], $note, actor: $approver, metadata: ['net' => (float) $settlement->net_amount]);
            ExitEvent::dispatch('exit.settlement.approved', $employee, $settlement, ['net' => (float) $settlement->net_amount], array_filter([$employee->user_id]));

            return $settlement->refresh();
        });
    }

    /**
     * The settlement was calculated on the notice decision in force now (none waiting for approval), and carries every asset
     * charge still to recover at its amount (none still to assess). Otherwise: recalculate (or decide) first.
     *
     * @return list<int> the asset charges its lines recover
     */
    private function assertDecisionsCarried(FinalSettlement $settlement): array
    {
        $case = ExitCase::query()->withoutGlobalScope(AccessScope::class)->findOrFail($settlement->exit_case_id);
        $decisions = app(NoticeDecisions::class);
        if ($decisions->waiting($case) !== null) {
            throw new RuntimeException('A notice buy-out or waiver is waiting for approval: decide it before approving the settlement.');
        }
        if (($settlement->inputs['notice_decision']['id'] ?? null) !== $decisions->inForce($case)?->id) {
            throw new RuntimeException('The notice decision changed after this settlement was calculated: recalculate it before approving it.');
        }
        $charges = app(AssetLiabilities::class)->unresolvedFor((int) $case->employee_id);
        if (($toAssess = $charges->where('status', 'pending'))->isNotEmpty()) {
            throw new RuntimeException('Asset charges still to assess: '.$toAssess->map(fn (AssetLiability $c) => $c->describe())->implode('; ').'. Assess or waive them first.');
        }
        $lines = $settlement->lines()->where('code', 'ASSET_LIABILITY')->get()->mapWithKeys(fn (FinalSettlementLine $l) => [(int) ($l->basis['liability_id'] ?? 0) => round((float) $l->amount, 2)]);
        // Every charge to recover has its line at its amount, and no line recovers a charge closed since (recovered directly, waived).
        $expected = $charges->mapWithKeys(fn (AssetLiability $c) => [(int) $c->id => round((float) $c->amount, 2)]);
        if ($lines->sortKeys()->all() !== $expected->sortKeys()->all()) {
            throw new RuntimeException('Asset charges changed after this settlement was calculated: recalculate it before approving it.');
        }

        return $charges->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function markPaid(FinalSettlement $settlement, string $reference, ?User $actor = null): FinalSettlement
    {
        if ($settlement->status !== 'approved') {
            throw new RuntimeException('Only an approved settlement can be paid.');
        }
        $settlement->update(['status' => 'paid', 'paid_at' => now(), 'payment_reference' => $reference]);
        $this->audit->record(AuditAction::PayrollFinalized, 'exit', $settlement, [['field' => 'status', 'before' => 'approved', 'after' => 'paid']], $reference, actor: $actor);
        $settlement->loadMissing('exitCase');
        foreach (app()->tagged('humiq.settlement_sources') as $source) {
            $source->settled($settlement->exitCase, $settlement);
        }
        ExitEvent::dispatch('exit.settlement.paid', $settlement->employee()->first(), $settlement, ['net' => (float) $settlement->net_amount, 'reference' => $reference], array_filter([$settlement->employee()->value('user_id')]));

        return $settlement;
    }
}
