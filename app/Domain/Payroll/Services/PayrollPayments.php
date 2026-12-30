<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Employment\Imports\Workbooks\WorkbookReader;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Payroll\Events\PayrollEvent;
use App\Domain\Payroll\Models\PayrollEntry;
use App\Domain\Payroll\Models\PayrollPaymentLine;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Platform\Services\SettingsRepository;
use App\Support\Money\IndianNumber;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;
use Throwable;

/**
 * Salary payment reconciliation (decisions D41–D47 in docs/hcm-programme/decision-log.md): a payment line per employee
 * of a finalized run, made as the run is finalized (or on first open for runs finalized before), and what the bank said
 * about each — recorded one by one, in bulk, or from the bank's response file (checked first, applied only on
 * confirmation; HumIQ's amount is never replaced by the file's). Failed and returned payments are re-issued in a bank
 * file of their own. The run becomes "paid" when every line is paid. Nothing is sent to a bank: files are downloaded.
 *
 * Who may record: `payroll.payments`; with `payroll.payments.separate_duties` on, never the person who closed the run.
 */
final class PayrollPayments
{
    public const SEPARATE_DUTIES = 'payroll.payments.separate_duties';

    public const MAX_ROWS = 20000;

    /** What the check says about each row of a bank response file. */
    public const OUTCOMES = [
        'apply' => 'Will be recorded', 'no_change' => 'Already recorded', 'mismatch' => 'Amount differs', 'unknown' => 'Not in this run',
        'refused' => 'Cannot change', 'conflict' => 'Conflicting rows', 'pending' => 'No outcome yet', 'invalid' => 'Unreadable',
    ];

    /** Bank words for each outcome (lower case). */
    private const WORDS = [
        'paid' => ['paid', 'success', 'successful', 'succeeded', 'processed', 'completed', 'complete', 'credited', 'settled', 'executed', 'done', 's'],
        'failed' => ['failed', 'fail', 'failure', 'rejected', 'reject', 'error', 'unsuccessful', 'declined', 'f'],
        'returned' => ['returned', 'return', 'reversed', 'reversal', 'bounced', 'refunded', 'r'],
        'pending' => ['pending', 'in process', 'in progress', 'processing', 'initiated', 'submitted', 'queued', 'p'],
    ];

    /** Column headings each field is read from (letters and digits only, lower case). */
    private const COLUMNS = [
        'code' => ['employeecode', 'empcode', 'employeeno', 'empno', 'employeeid', 'empid', 'code', 'beneficiarycode', 'beneficiaryid', 'customerreference', 'customerref'],
        'account' => ['accountnumber', 'accountno', 'account', 'beneficiaryaccount', 'beneficiaryaccountnumber', 'beneficiaryaccountno', 'creditaccount', 'creditaccountnumber', 'creditaccountno', 'accno', 'acno', 'acnumber'],
        'amount' => ['amount', 'amt', 'transactionamount', 'txnamount', 'creditamount', 'netamount', 'paidamount', 'amountinr', 'amountrs'],
        'status' => ['status', 'transactionstatus', 'txnstatus', 'paymentstatus', 'result', 'outcome'],
        'reference' => ['utr', 'utrno', 'utrnumber', 'bankreference', 'bankref', 'reference', 'referenceno', 'referencenumber', 'refno', 'transactionreference', 'txnreference', 'txnref', 'transactionid', 'txnid'],
        'date' => ['date', 'paymentdate', 'valuedate', 'transactiondate', 'txndate', 'paidon', 'processeddate', 'creditdate'],
        'reason' => ['reason', 'failurereason', 'returnreason', 'rejectionreason', 'remarks', 'remark', 'errordescription', 'description', 'message'],
    ];

    public function __construct(private readonly AuditRecorder $audit, private readonly PaymentModes $modes, private readonly SettingsRepository $settings) {}

    // --- Lines ----------------------------------------------------------------------------------------------------------

    /** Make the run's payment lines when it has none yet (runs finalized before reconciliation existed); returns how many it has. */
    public function ensureLines(PayrollRun $run): int
    {
        if (! $run->isLocked()) {
            return 0;
        }
        if (($count = $this->lines($run)->count()) > 0) {
            return $count;
        }

        return DB::transaction(function () use ($run) {
            $locked = PayrollRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();
            if (($count = $this->lines($locked)->count()) > 0 || ! $locked->isLocked()) {
                return $count;
            }

            return $this->createLines($locked);
        });
    }

    /**
     * One line per employee with something to pay (net pay above zero), for every employee whatever the reader's scope.
     * Called by PayrollRuns::finalize inside its transaction, and by ensureLines. A run already marked paid gets its lines
     * as paid on that date; otherwise a salary on hold for the month starts on hold.
     */
    public function createLines(PayrollRun $run, ?User $actor = null): int
    {
        $run->loadMissing('period');
        $on = $run->period->end_date;

        [$count, $total] = AccessScope::withoutScoping(function () use ($run, $on) {
            $held = array_flip(app(SalaryHolds::class)->heldEmployeeIds($run));
            $entries = PayrollEntry::query()->where('payroll_run_id', $run->id)->where('status', '!=', 'exception')->where('net_pay', '>', 0)
                ->with('employee.bankAccounts')->orderBy('id')->get(['id', 'employee_id', 'net_pay', 'status']);
            $modes = $this->modes->forMany($entries->pluck('employee_id'), $on);
            $paid = $run->status === 'paid';
            $count = 0;
            $total = 0.0;
            foreach ($entries as $entry) {
                $mode = (string) ($modes[$entry->employee_id]->salary_mode ?? 'online_transfer');
                $bank = $mode === 'online_transfer' ? $entry->employee?->bankAccounts->firstWhere('is_primary', true) : null;
                $line = new PayrollPaymentLine([
                    'tenant_id' => $run->tenant_id, 'payroll_run_id' => $run->id, 'payroll_entry_id' => $entry->id, 'employee_id' => $entry->employee_id,
                    'amount' => $entry->net_pay, 'pay_mode' => $mode,
                    'account_reference' => $bank?->maskedAccountNumber(), 'account_hash' => $bank !== null ? PayrollPaymentLine::accountHash($bank->account_number) : null,
                    'status' => $paid ? 'paid' : (isset($held[(int) $entry->employee_id]) ? 'on_hold' : 'pending'),
                    'paid_on' => $paid ? $run->paid_at?->toDateString() : null,
                ]);
                // One event for the run below, not one per employee: the lines are derived from the entries.
                $line->withoutAuditing()->save();
                $count++;
                $total += (float) $entry->net_pay;
            }

            return [$count, round($total, 2)];
        });

        if ($count > 0) {
            $this->audit->record(AuditAction::Create, 'payroll', $run, [], null, actor: $actor, metadata: ['payment_lines' => $count, 'amount' => $total, 'paid' => $run->status === 'paid']);
        }

        return $count;
    }

    /**
     * The run's payments as counts (all lines, like the run's totals): total, paid, pending, failed, returned, on_hold.
     *
     * @return array{total: int, paid: int, pending: int, failed: int, returned: int, on_hold: int}
     */
    public function summary(PayrollRun $run): array
    {
        $this->ensureLines($run);
        $counts = $this->lines($run)->toBase()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n);
        $out = ['total' => (int) $counts->sum()];
        foreach (array_keys(PayrollPaymentLine::STATUSES) as $status) {
            $out[$status] = (int) ($counts[$status] ?? 0);
        }

        return $out;
    }

    /** "3 of 5 paid · 1 failed · 1 on hold" (null when the run has no payment lines). */
    public function label(PayrollRun $run): ?string
    {
        $s = $this->summary($run);
        if ($s['total'] === 0) {
            return null;
        }

        return implode(' · ', array_filter([
            "{$s['paid']} of {$s['total']} paid",
            $s['failed'] > 0 ? "{$s['failed']} failed" : null,
            $s['returned'] > 0 ? "{$s['returned']} returned" : null,
            $s['on_hold'] > 0 ? "{$s['on_hold']} on hold" : null,
        ]));
    }

    // --- Who may record -------------------------------------------------------------------------------------------------

    public function separated(): bool
    {
        return (bool) $this->settings->get(self::SEPARATE_DUTIES, false);
    }

    /** Why this person may not record the run's payments (null: they may). */
    public function refusal(PayrollRun $run, ?User $user): ?string
    {
        return match (true) {
            $user === null || ! $user->hasPermission('payroll.payments') => 'Only payroll can record salary payments.',
            ! $run->isLocked() => 'Payments are recorded once payroll is closed.',
            default => $this->separationRefusal($run, $user),
        };
    }

    /** Separation of duties alone (also applied to marking the whole run paid). */
    public function separationRefusal(PayrollRun $run, ?User $user): ?string
    {
        return $user !== null && $this->separated() && $run->finalized_by !== null && (int) $run->finalized_by === (int) $user->id
            ? 'The person who closed this payroll cannot record its payments.' : null;
    }

    // --- Outcomes -------------------------------------------------------------------------------------------------------

    /**
     * Record one outcome on lines of the run (in the recorder's scope): paid (date, UTR), failed / returned (reason),
     * on_hold (reason) or pending (a hold released). Lines that cannot take it are skipped with the reason.
     *
     * @param  list<int|string>  $lineIds
     * @return array{done: int, skipped: list<string>}
     */
    public function record(PayrollRun $run, array $lineIds, string $status, User $actor, CarbonInterface|string|null $paidOn = null, ?string $reference = null, ?string $reason = null): array
    {
        if (! in_array($status, ['paid', 'failed', 'returned', 'on_hold', 'pending'], true)) {
            throw new RuntimeException('Unknown payment status.');
        }
        if (($refusal = $this->refusal($run, $actor)) !== null) {
            throw new RuntimeException($refusal);
        }
        $reason = trim((string) $reason);
        if (in_array($status, ['failed', 'returned', 'on_hold'], true) && $reason === '') {
            throw new RuntimeException('Give the reason.');
        }
        $date = $status === 'paid' ? $this->date($paidOn) : null;
        $reference = $this->reference($reference);
        $ids = array_values(array_unique(array_map('intval', $lineIds)));
        if ($ids === []) {
            return ['done' => 0, 'skipped' => []];
        }

        $result = ['done' => 0, 'skipped' => []];
        $work = function () use ($run, $ids, $status, $actor, $date, $reference, $reason, &$result) {
            DB::transaction(function () use ($run, $ids, $status, $actor, $date, $reference, $reason, &$result) {
                $lines = PayrollPaymentLine::query()->where('payroll_run_id', $run->id)->whereKey($ids)->lockForUpdate()->orderBy('id')->get();
                $codes = $this->codes($lines);
                foreach ($lines as $line) {
                    if (($why = $this->blocked($line, $status)) !== null) {
                        $result['skipped'][] = ($codes[$line->employee_id] ?? '#'.$line->employee_id).': '.$why;

                        continue;
                    }
                    $this->move($line, $status, $actor, $date, $reference, $reason);
                    $result['done']++;
                }
                $this->settle($run, $actor);
            });

            return ['succeeded' => $result['done'], 'failed' => count($result['skipped'])];
        };
        count($ids) > 1
            ? $this->audit->operation('payroll', 'Salary payments: '.strtolower(PayrollPaymentLine::STATUSES[$status]), $work, $reason !== '' ? $reason : null, PayrollPaymentLine::class)
            : $work();

        return $result;
    }

    /**
     * PayrollRuns::markPaid: every pending line of the run (whatever the actor's scope) is paid on the date. Returns how
     * many were; lines on hold, failed or returned keep their status.
     */
    public function payPending(PayrollRun $run, CarbonInterface $paidOn, ?User $actor = null): int
    {
        $this->ensureLines($run);
        $lines = $this->lines($run)->where('status', 'pending')->orderBy('id')->get();
        $work = function () use ($lines, $paidOn, $actor) {
            foreach ($lines as $line) {
                $this->move($line, 'paid', $actor, Carbon::parse($paidOn)->startOfDay(), null, '');
            }

            return $lines->count();
        };
        $lines->count() > 1 ? $this->audit->operation('payroll', 'Salary payments: paid', $work, 'Run marked as paid', PayrollPaymentLine::class) : $work();

        return $lines->count();
    }

    /** Lines of the run not paid (pending, failed, returned or on hold). */
    public function unpaid(PayrollRun $run): int
    {
        return $this->lines($run)->where('status', '!=', 'paid')->count();
    }

    /**
     * When every line is paid, the finalized run becomes paid (on the latest payment date), audited and announced as
     * PayrollRuns::markPaid does. A paid run stays paid (a later return shows on its line and is re-issued).
     */
    public function settle(PayrollRun $run, ?User $actor = null): PayrollRun
    {
        return DB::transaction(function () use ($run, $actor) {
            $locked = PayrollRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail()->loadMissing('period');
            if ($locked->status !== 'finalized' || ! $this->lines($locked)->exists() || $this->unpaid($locked) > 0) {
                return $locked;
            }
            $paidAt = Carbon::parse((string) $this->lines($locked)->max('paid_on'));
            $locked->update(['status' => 'paid', 'paid_at' => $paidAt]);
            $this->audit->record(AuditAction::Update, 'payroll', $locked, [['field' => 'status', 'before' => 'finalized', 'after' => 'paid']], null, actor: $actor, metadata: ['payments' => 'every salary paid']);
            PayrollEvent::dispatch('payroll.paid', $locked, ['period' => $locked->period->label(), 'net' => $locked->total('net')]);

            return $locked;
        });
    }

    /**
     * Re-issue failed and returned payments (all, or the ones chosen): a bank file of only those transfers is returned to
     * download, and each payment in it goes back to pending with its attempt raised. With paying accounts the file is one
     * account's; payments not in it are left for that account's file.
     *
     * @param  list<int|string>|null  $lineIds
     * @return array{csv: string, name: string, count: int}
     */
    public function reissue(PayrollRun $run, User $actor, ?array $lineIds = null, ?int $accountId = null): array
    {
        if (($refusal = $this->refusal($run, $actor)) !== null) {
            throw new RuntimeException($refusal);
        }

        return DB::transaction(function () use ($run, $actor, $lineIds, $accountId) {
            $lines = PayrollPaymentLine::query()->where('payroll_run_id', $run->id)->whereIn('status', ['failed', 'returned'])
                ->when($lineIds !== null, fn ($q) => $q->whereKey(array_map('intval', $lineIds)))->lockForUpdate()->orderBy('id')->get();
            $bankFile = app(BankFile::class);
            $inFile = $lines->isEmpty() ? [] : $bankFile->employeesIn($run, $accountId, $lines->pluck('employee_id')->map(fn ($id) => (int) $id)->all());
            $lines = $lines->filter(fn (PayrollPaymentLine $l) => in_array((int) $l->employee_id, $inFile, true))->values();
            if ($lines->isEmpty()) {
                throw new RuntimeException('No failed or returned bank transfer to re-issue.');
            }
            $banks = AccessScope::withoutScoping(fn () => PayrollEntry::query()->whereKey($lines->pluck('payroll_entry_id'))->with('employee.bankAccounts')->get()
                ->mapWithKeys(fn (PayrollEntry $e) => [(int) $e->employee_id => $e->employee?->bankAccounts->firstWhere('is_primary', true)]));
            $work = function () use ($lines, $banks, $actor) {
                foreach ($lines as $line) {
                    $bank = $banks[(int) $line->employee_id] ?? null;
                    $line->fill([
                        'history' => [...($line->history ?? []), $this->outcome($line)],
                        'status' => 'pending', 'attempt' => (int) $line->attempt + 1, 'bank_reference' => null, 'paid_on' => null, 'failure_reason' => null,
                        'account_reference' => $bank?->maskedAccountNumber() ?? $line->account_reference,
                        'account_hash' => $bank !== null ? PayrollPaymentLine::accountHash($bank->account_number) : $line->account_hash,
                        'recorded_by' => $actor->id, 'recorded_at' => now(),
                    ]);
                    $line->withAuditReason('Re-issued (attempt '.$line->attempt.')')->save();
                }

                return $lines->count();
            };
            $lines->count() > 1 ? $this->audit->operation('payroll', 'Salary payments: re-issued', $work, null, PayrollPaymentLine::class) : $work();
            $csv = $bankFile->csv($run, $accountId, $lines->pluck('employee_id')->map(fn ($id) => (int) $id)->all());

            return ['csv' => $csv, 'name' => $bankFile->fileName($run, $accountId, true), 'count' => $lines->count()];
        });
    }

    /**
     * A salary hold placed or released (SalaryHolds): the employee's pending payment of that month goes on hold, or the
     * held one back to pending — and is recorded paid when the release names a payment made outside the file and the
     * releaser may record payments.
     */
    public function holdChanged(int $employeeId, string $payMonth, bool $held, string $note, ?string $reference = null, ?User $actor = null): void
    {
        [$year, $month] = array_map('intval', explode('-', $payMonth));
        $lines = AccessScope::withoutScoping(fn () => PayrollPaymentLine::query()->where('employee_id', $employeeId)
            ->whereHas('run', fn ($q) => $q->whereHas('period', fn ($p) => $p->where('year', $year)->where('month', $month)))->with('run')->get());
        foreach ($lines as $line) {
            if ($held && $line->status === 'pending') {
                $this->move($line, 'on_hold', $actor, null, null, 'Salary hold: '.$note);
            } elseif (! $held && $line->status === 'on_hold') {
                $this->move($line, 'pending', $actor, null, null, 'Salary hold released: '.$note);
                if (filled($reference) && $this->refusal($line->run, $actor) === null) {
                    $this->move($line, 'paid', $actor, today(), $this->reference($reference), 'Paid outside the bank file');
                }
                $this->settle($line->run, $actor);
            }
        }
    }

    /** Whether the employee's salary of the month is recorded as paid (a hold then makes no sense). */
    public function paidFor(int $employeeId, string $payMonth): bool
    {
        [$year, $month] = array_map('intval', explode('-', $payMonth));

        return PayrollPaymentLine::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employeeId)->where('status', 'paid')
            ->whereHas('run', fn ($q) => $q->whereHas('period', fn ($p) => $p->where('year', $year)->where('month', $month)))->exists();
    }

    /** Lines that have been to the bank (paid, failed or returned): a closed month with any of them is not reopened. */
    public function withBankOutcome(PayrollRun $run): int
    {
        return $this->lines($run)->whereIn('status', ['paid', 'failed', 'returned'])->count();
    }

    /** PayrollMonthReopen (inside SettlementReversal): the reopened month's lines go; closing it again makes new ones. */
    public function withdraw(PayrollRun $run): int
    {
        $lines = $this->lines($run)->get();
        $lines->each(fn (PayrollPaymentLine $l) => $l->withoutAuditing()->delete());

        return $lines->count();
    }

    // --- Bank response file ---------------------------------------------------------------------------------------------

    /**
     * Read a bank's response file (CSV or XLSX, first worksheet): the first non-empty row names the columns. Account
     * numbers are kept only as a keyed hash and the last four characters.
     *
     * @return list<array{row: int, code: ?string, account_hash: ?string, account: ?string, amount: ?float, status: ?string, status_text: string, reference: ?string, date: ?string, reason: ?string, problem: ?string}>
     */
    public function readResponse(string $path, ?string $name = null): array
    {
        $extension = strtolower(pathinfo((string) ($name ?: $path), PATHINFO_EXTENSION));
        $table = $extension === 'xlsx' ? $this->xlsx($path) : $this->csv($path);
        $headers = array_shift($table);
        if ($headers === null) {
            throw new RuntimeException('The file is empty.');
        }
        $columns = $this->columns($headers);
        $missing = array_keys(array_filter(['amount' => ! isset($columns['amount']), 'status' => ! isset($columns['status']), 'employee code or account number' => ! isset($columns['code']) && ! isset($columns['account'])]));
        if ($missing !== []) {
            throw new RuntimeException('Columns not found: '.implode(', ', $missing).'.');
        }
        if (count($table) > self::MAX_ROWS) {
            throw new RuntimeException('The file has more than '.self::MAX_ROWS.' rows.');
        }

        $rows = [];
        foreach ($table as [$number, $cells]) {
            $get = fn (string $field) => isset($columns[$field]) ? trim((string) ($cells[$columns[$field]] ?? '')) : '';
            $statusText = $get('status');
            $status = $this->status($statusText);
            $amountText = str_replace([',', '₹', 'INR', 'Rs.', 'Rs', ' '], '', $get('amount'));
            $amount = is_numeric($amountText) ? round((float) $amountText, 2) : null;
            $account = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $get('account')));
            [$date, $dateProblem] = $this->parseDate($get('date'));
            $problem = match (true) {
                $get('code') === '' && $account === '' => 'No employee code or account number.',
                $amount === null => 'The amount is not a number.',
                $status === false => "Status '{$statusText}' is not known.",
                $dateProblem !== null => $dateProblem,
                default => null,
            };
            $rows[] = [
                'row' => $number, 'code' => $get('code') !== '' ? $get('code') : null,
                'account_hash' => PayrollPaymentLine::accountHash($account), 'account' => $account !== '' ? '••••'.substr($account, -4) : null,
                'amount' => $amount, 'status' => is_string($status) ? $status : null, 'status_text' => $statusText,
                'reference' => $this->reference($get('reference')), 'date' => $date, 'reason' => $get('reason') !== '' ? mb_substr($get('reason'), 0, 255) : null, 'problem' => $problem,
            ];
        }
        if ($rows === []) {
            throw new RuntimeException('The file has no rows under its headings.');
        }

        return $rows;
    }

    /**
     * Match a response file's rows to the run's lines (in the reader's scope) and say what each would do. Rows naming the
     * same payment with the same status are taken together (their amounts added up). Nothing is changed.
     *
     * @param  list<array<string, mixed>>  $rows  from readResponse
     * @return array{rows: list<array<string, mixed>>, counts: array<string, int>, apply: array<int, array{status: string, date: ?string, reference: ?string, reason: ?string}>}
     */
    public function check(PayrollRun $run, array $rows): array
    {
        $lines = PayrollPaymentLine::query()->where('payroll_run_id', $run->id)->get();
        $codes = $this->codes($lines);
        $byCode = [];
        $byAccount = [];
        foreach ($lines as $line) {
            if (isset($codes[$line->employee_id])) {
                $byCode[mb_strtoupper($codes[$line->employee_id])] = $line;
            }
            if ($line->account_hash !== null) {
                $byAccount[$line->account_hash][] = $line;
            }
        }

        $groups = [];
        foreach ($rows as $i => $row) {
            $line = null;
            if ($row['problem'] === null) {
                $line = $row['code'] !== null ? ($byCode[mb_strtoupper((string) $row['code'])] ?? null) : null;
                if ($line === null && $row['account_hash'] !== null && count($byAccount[$row['account_hash']] ?? []) === 1) {
                    $line = $byAccount[$row['account_hash']][0];
                }
            }
            $rows[$i] += ['line_id' => $line?->id, 'employee' => $line !== null ? ($codes[$line->employee_id] ?? null) : null, 'expected' => $line !== null ? (float) $line->amount : null, 'note' => null];
            $rows[$i]['outcome'] = match (true) {
                $row['problem'] !== null => 'invalid',
                $line === null => 'unknown',
                default => null,
            };
            $rows[$i]['note'] = $row['problem'];
            if ($line !== null && $rows[$i]['outcome'] === null) {
                $groups[$line->id][] = $i;
            }
        }

        $apply = [];
        $byId = $lines->keyBy('id');
        foreach ($groups as $lineId => $indexes) {
            $line = $byId[$lineId];
            $statuses = array_values(array_unique(array_map(fn (int $i) => $rows[$i]['status'] ?? 'pending', $indexes)));
            $sum = round(array_sum(array_map(fn (int $i) => (float) $rows[$i]['amount'], $indexes)), 2);
            [$outcome, $note] = match (true) {
                count($statuses) > 1 => ['conflict', 'Rows for this payment say different things.'],
                $statuses[0] === 'pending' => ['pending', null],
                abs($sum - (float) $line->amount) >= 0.005 => ['mismatch', 'File '.IndianNumber::format($sum, 2).', HumIQ '.IndianNumber::format((float) $line->amount, 2).'.'],
                $line->status === $statuses[0] => ['no_change', null],
                ($why = $this->blocked($line, $statuses[0])) !== null => ['refused', $why],
                default => ['apply', null],
            };
            foreach ($indexes as $i) {
                $rows[$i]['outcome'] = $outcome;
                $rows[$i]['note'] = $note;
            }
            if ($outcome === 'apply') {
                $references = array_values(array_unique(array_filter(array_map(fn (int $i) => $rows[$i]['reference'], $indexes))));
                $dates = array_filter(array_map(fn (int $i) => $rows[$i]['date'], $indexes));
                $reasons = array_filter(array_map(fn (int $i) => $rows[$i]['reason'], $indexes));
                $apply[$lineId] = ['status' => $statuses[0], 'date' => $dates === [] ? null : max($dates), 'reference' => $this->reference(implode(' / ', $references)),
                    'reason' => $reasons === [] ? null : reset($reasons)];
            }
        }

        $counts = array_fill_keys(array_keys(self::OUTCOMES), 0);
        foreach ($rows as $row) {
            $counts[$row['outcome']]++;
        }

        return ['rows' => array_values($rows), 'counts' => $counts, 'apply' => $apply];
    }

    /**
     * Apply a checked response file: the check is made again on the locked lines and only rows it still says "will be
     * recorded" are applied. The upload is audited on the run with its counts.
     *
     * @param  list<array<string, mixed>>  $rows  from readResponse
     * @return array{applied: int, counts: array<string, int>}
     */
    public function applyResponse(PayrollRun $run, array $rows, User $actor, ?string $fileName = null): array
    {
        if (($refusal = $this->refusal($run, $actor)) !== null) {
            throw new RuntimeException($refusal);
        }
        $result = ['applied' => 0, 'counts' => []];
        $work = function () use ($run, $rows, $actor, $fileName, &$result) {
            DB::transaction(function () use ($run, $rows, $actor, $fileName, &$result) {
                $locked = PayrollPaymentLine::query()->where('payroll_run_id', $run->id)->lockForUpdate()->get()->keyBy('id');
                $checked = $this->check($run, $rows);
                foreach ($checked['apply'] as $lineId => $outcome) {
                    $line = $locked[$lineId];
                    $reason = $outcome['status'] === 'paid' ? 'Bank response file' : ($outcome['reason'] ?? 'Bank response file');
                    $this->move($line, $outcome['status'], $actor, $outcome['status'] === 'paid' ? $this->date($outcome['date']) : null, $outcome['reference'], $reason);
                    $result['applied']++;
                }
                $result['counts'] = $checked['counts'];
                $this->audit->record(AuditAction::Import, 'payroll', $run, [], null, actor: $actor, metadata: ['import' => 'bank_response', 'file' => $fileName !== null ? mb_substr(basename($fileName), 0, 120) : null,
                    'rows' => count($rows), 'applied' => $result['applied']] + array_filter($checked['counts']));
                $this->settle($run, $actor);
            });

            return ['succeeded' => $result['applied'], 'failed' => 0];
        };
        count($rows) > 1 ? $this->audit->operation('payroll', 'Salary payments: bank response file', $work, null, PayrollPaymentLine::class) : $work();

        return $result;
    }

    // --- Internals ------------------------------------------------------------------------------------------------------

    /** The run's lines, whatever the reader's scope (counts and run-wide steps). */
    private function lines(PayrollRun $run)
    {
        return PayrollPaymentLine::query()->withoutGlobalScope(AccessScope::class)->where('payroll_run_id', $run->getKey());
    }

    /** Why a line cannot take a status (null: it can). */
    private function blocked(PayrollPaymentLine $line, string $status): ?string
    {
        return match (true) {
            $line->status === $status => 'already '.strtolower(PayrollPaymentLine::STATUSES[$status]).'.',
            $status === 'pending' && $line->status !== 'on_hold' => 'only a payment on hold is released; re-issue a failed one.',
            ! $line->canMoveTo($status) => strtolower(PayrollPaymentLine::STATUSES[$line->status]).', so it cannot be marked '.strtolower(PayrollPaymentLine::STATUSES[$status]).'.',
            default => null,
        };
    }

    private function move(PayrollPaymentLine $line, string $status, ?User $actor, ?CarbonInterface $date, ?string $reference, ?string $reason): void
    {
        $reason = trim((string) $reason);
        $fill = ['status' => $status, 'recorded_by' => $actor?->id ?? auth()->id(), 'recorded_at' => now()];
        if (in_array($line->status, ['paid', 'failed', 'returned'], true)) {
            $fill['history'] = [...($line->history ?? []), $this->outcome($line)];
        }
        $fill += match ($status) {
            'paid' => ['paid_on' => ($date ?? today())->toDateString(), 'bank_reference' => $reference, 'failure_reason' => null],
            'failed', 'returned' => ['paid_on' => null, 'bank_reference' => $reference ?? ($status === 'returned' ? $line->bank_reference : null), 'failure_reason' => $reason !== '' ? mb_substr($reason, 0, 255) : null],
            'on_hold' => ['failure_reason' => $reason !== '' ? mb_substr($reason, 0, 255) : null],
            default => ['failure_reason' => null],
        };
        $line->fill($fill)->withAuditReason($reason !== '' ? $reason : null)->save();
    }

    /** @return array<string, mixed> a line's outcome as kept in its history */
    private function outcome(PayrollPaymentLine $line): array
    {
        return ['attempt' => (int) $line->attempt, 'status' => $line->status, 'reference' => $line->bank_reference, 'paid_on' => $line->paid_on?->toDateString(),
            'reason' => $line->failure_reason, 'recorded_at' => $line->recorded_at?->toIso8601String(), 'recorded_by' => $line->recorded_by];
    }

    /** @return array<int, string> employee id => code, for the lines given (whatever the scope: the lines already are) */
    private function codes(Collection $lines): array
    {
        return Employee::query()->withoutGlobalScope(AccessScope::class)->whereKey($lines->pluck('employee_id')->unique()->all())->pluck('employee_code', 'id')->all();
    }

    private function date(CarbonInterface|string|null $value): CarbonInterface
    {
        $date = Carbon::parse($value ?? today())->startOfDay();
        if ($date->greaterThan(today())) {
            throw new RuntimeException('The payment date cannot be in the future.');
        }

        return $date;
    }

    private function reference(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, 100);
    }

    /** @return string|false|null the outcome a bank's word means; null = no outcome yet; false = not known */
    private function status(string $text): string|false|null
    {
        $word = strtolower(trim((string) preg_replace('/\s+/', ' ', $text)));
        foreach (self::WORDS as $status => $words) {
            if (in_array($word, $words, true)) {
                return $status === 'pending' ? null : $status;
            }
        }

        return false;
    }

    /** @return array{0: ?string, 1: ?string} the date (Y-m-d) and the problem with it */
    private function parseDate(string $text): array
    {
        if ($text === '') {
            return [null, null];
        }
        foreach (['Y-m-d', 'd/m/Y', 'j/n/Y', 'd-m-Y', 'j-n-Y', 'd.m.Y', 'd-M-Y', 'j-M-Y', 'd M Y', 'j M Y', 'd/m/y', 'Y-m-d H:i:s', 'd/m/Y H:i:s', 'd-m-Y H:i:s', 'Ymd'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $text);
            if ($date !== false && $date->format($format) === $text) {
                return $date->format('Y-m-d') > today()->toDateString() ? [null, 'The date is in the future.'] : [$date->format('Y-m-d'), null];
            }
        }

        return [null, "Date '{$text}' is not read (use DD/MM/YYYY)."];
    }

    /**
     * @param  list<string>  $headers
     * @return array<string, int> field => column index
     */
    private function columns(array $headers): array
    {
        $normalised = array_map(fn ($h) => strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $h)), $headers);
        $columns = [];
        foreach (self::COLUMNS as $field => $names) {
            foreach ($names as $name) {
                $index = array_search($name, $normalised, true);
                if ($index !== false && ! in_array($index, $columns, true)) {
                    $columns[$field] = $index;

                    break;
                }
            }
        }

        return $columns;
    }

    /** @return list<mixed> the header row (list<string>), then [row number, cells] per non-empty row */
    private function csv(string $path): array
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('The uploaded file is no longer available.');
        }
        $first = (string) fgets($handle);
        rewind($handle);
        $delimiter = collect([',', ';', "\t", '|'])->sortByDesc(fn (string $d) => substr_count($first, $d))->first();
        $table = [];
        $number = 0;
        try {
            while (($cells = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
                $number++;
                $cells = array_map(fn ($c) => trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $c)), $cells);
                if (implode('', $cells) === '') {
                    continue;
                }
                $table[] = $table === [] ? $cells : [$number, $cells];
            }
        } finally {
            fclose($handle);
        }

        return $table;
    }

    /** @return list<mixed> as csv() */
    private function xlsx(string $path): array
    {
        $options = new Options;
        $options->SHOULD_FORMAT_DATES = false;
        $reader = new Reader($options);
        try {
            $reader->open($path);
        } catch (Throwable) {
            throw new RuntimeException('The file is not an Excel workbook (.xlsx) or a CSV file.');
        }
        $table = [];
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $number => $row) {
                    $cells = array_map(fn ($cell) => trim(WorkbookReader::text($cell instanceof FormulaCell ? $cell->getComputedValue() : $cell->getValue())), $row->getCells());
                    if (implode('', $cells) === '') {
                        continue;
                    }
                    $table[] = $table === [] ? $cells : [(int) $number, $cells];
                    if (count($table) > self::MAX_ROWS + 1) {
                        break;
                    }
                }

                break; // the first worksheet only
            }
        } finally {
            $reader->close();
        }

        return $table;
    }
}
