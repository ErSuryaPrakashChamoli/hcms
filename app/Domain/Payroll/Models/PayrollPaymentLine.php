<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Concerns\ScopedByEmployee;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Support\Settlements\SettlementReversal;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * Salary payment reconciliation: one employee's payment of a finalized payroll run (PayrollPayments). The amount is the
 * entry's net pay and never changes; what changes is what the bank said (status, UTR, date, failure reason) and, when a
 * failed or returned payment is re-issued, the attempt (earlier outcomes kept in `history`). Payslips and accounting
 * read the payroll entries, never these lines.
 */
#[Fillable(['tenant_id', 'payroll_run_id', 'payroll_entry_id', 'employee_id', 'amount', 'pay_mode', 'account_reference', 'account_hash', 'status', 'attempt',
    'bank_reference', 'paid_on', 'failure_reason', 'recorded_by', 'recorded_at', 'history'])]
#[Hidden(['account_hash'])]
class PayrollPaymentLine extends Model
{
    use Auditable, BelongsToTenant;
    use ScopedByEmployee;

    public const STATUSES = ['pending' => 'Pending', 'paid' => 'Paid', 'failed' => 'Failed', 'returned' => 'Returned', 'on_hold' => 'On hold'];

    /** Where a line may go from each status (re-issuing is failed / returned → pending with attempt + 1). */
    public const MOVES = [
        'pending' => ['paid', 'failed', 'on_hold'],
        'paid' => ['returned'],
        'failed' => ['paid', 'pending', 'on_hold'],
        'returned' => ['paid', 'pending', 'on_hold'],
        'on_hold' => ['pending'],
    ];

    /** What identifies the payment: set once when the line is made. */
    private const FIXED = ['payroll_run_id', 'payroll_entry_id', 'employee_id', 'amount'];

    protected $attributes = ['status' => 'pending', 'attempt' => 1, 'pay_mode' => 'online_transfer'];

    protected static function booted(): void
    {
        static::updating(function (self $line): void {
            if (array_intersect(array_keys($line->getDirty()), self::FIXED) !== []) {
                throw new RuntimeException('A salary payment line keeps its employee, run and amount; record the outcome instead.');
            }
        });
        // Lines go with their run only when a closed month is reopened (PayrollMonthReopen, inside SettlementReversal).
        static::deleting(function (self $line): void {
            if (! SettlementReversal::active()) {
                throw new RuntimeException('Salary payment lines are kept as history.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'attempt' => 'integer',
            'paid_on' => 'date',
            'recorded_at' => 'datetime',
            'history' => 'array',
        ];
    }

    public function auditModule(): string
    {
        return 'payroll';
    }

    public function auditLabel(): string
    {
        $code = $this->employee()->withoutGlobalScope(AccessScope::class)->value('employee_code');

        return 'Salary payment '.($code ?? '#'.$this->employee_id).' (run #'.$this->payroll_run_id.')';
    }

    public function auditSensitiveAttributes(): array
    {
        return ['amount', 'account_reference'];
    }

    public function auditExcludedAttributes(): array
    {
        return [...config('humiq.audit.ignored_attributes', []), 'account_hash'];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(PayrollEntry::class, 'payroll_entry_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function canMoveTo(string $status): bool
    {
        return in_array($status, self::MOVES[$this->status] ?? [], true);
    }

    /** The keyed hash a bank account number is matched on (never the number itself). */
    public static function accountHash(?string $number): ?string
    {
        $number = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $number));

        return $number === '' ? null : hash_hmac('sha256', 'bank|'.$number, (string) config('app.key'));
    }
}
