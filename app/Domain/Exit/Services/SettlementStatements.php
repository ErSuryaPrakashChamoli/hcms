<?php

namespace App\Domain\Exit\Services;

use App\Domain\Employment\Models\Employee;
use App\Domain\Exit\Models\ExitCase;
use App\Domain\Exit\Models\FinalSettlement;
use App\Domain\Exit\Models\FinalSettlementLine;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Letters\Models\Letter;
use App\Domain\Letters\Models\LetterTemplate;
use App\Domain\Letters\Services\LetterDefaults;
use App\Domain\Letters\Services\Letters;
use App\Domain\Letters\Support\SalaryAnnexure;
use App\Domain\Payroll\Services\Payslips;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use NumberFormatter;
use RuntimeException;

/**
 * The printable full & final statement: an "F&F statement" letter generated from an approved settlement through the
 * letter factory, so the template, approval, numbering, issue to the employee's documents and notifications are the
 * letters' own. The settlement's lines and totals reach the template as settlement.* variables (the statement table is
 * {{ settlement.statement }}); Letters::generate fills them whenever a letter's source is a settlement, so a letter
 * generated again prints the same figures.
 */
final class SettlementStatements
{
    public const TYPE = 'fnf_statement';

    /** People who issue letters, for leavers inside their exit scope. */
    public function mayGenerate(User $user, FinalSettlement $settlement): bool
    {
        return $user->isActive() && $user->hasPermission('letter.issue')
            && app(AccessScopes::class)->allowsEmployeeId($user, (int) $settlement->employee_id, 'exit');
    }

    /** The active F&F statement template; the starter one is made on first use when the tenant has none of the type. */
    public function template(): ?LetterTemplate
    {
        app(LetterDefaults::class)->ensure(self::TYPE);

        return LetterTemplate::query()->where('type', self::TYPE)->where('status', 'active')->orderBy('id')->first();
    }

    /** The statement letter not yet issued (draft, waiting for approval or approved), if any. */
    public function waiting(FinalSettlement $settlement): ?Letter
    {
        return $this->letters($settlement)->whereIn('status', ['draft', 'pending_approval', 'approved'])->latest('id')->first();
    }

    public function generate(FinalSettlement $settlement, User $actor): Letter
    {
        if (! $this->mayGenerate($actor, $settlement)) {
            throw new RuntimeException('You cannot generate this F&F statement.');
        }
        if (! in_array($settlement->status, ['approved', 'paid'], true)) {
            throw new RuntimeException('Approve the settlement first.');
        }
        if (($waiting = $this->waiting($settlement)) !== null) {
            throw new RuntimeException("F&F statement {$waiting->number} is not issued yet.");
        }
        $template = $this->template() ?? throw new RuntimeException('No active F&F statement template.');
        $employee = Employee::query()->withoutGlobalScope(AccessScope::class)->findOrFail($settlement->employee_id);
        // A statement issued before (say, before the payment reference was recorded) is replaced when the new one is issued.
        $issued = $this->letters($settlement)->where('status', 'issued')->latest('id')->first();

        return app(Letters::class)->generate($template, $employee, [], $actor, $settlement, process: 'exit.fnf_statement', supersedes: $issued);
    }

    /**
     * The settlement.* letter variables: the statement table (earnings and deductions side by side, totals, net) and
     * the figures on their own.
     *
     * @return array{settlement: array<string, mixed>}
     */
    public function variables(FinalSettlement $settlement): array
    {
        $settlement->loadMissing('lines');
        $currency = strtoupper((string) (data_get($settlement->inputs, 'currency') ?: 'INR'));
        $net = (float) $settlement->net_amount;
        $netLabel = $net < 0 ? 'Net recoverable' : 'Net payable';

        $rows = [];
        foreach (['earning' => 'Earnings', 'deduction' => 'Deductions'] as $type => $heading) {
            $lines = $settlement->lines->where('type', $type);
            if ($lines->isEmpty()) {
                continue;
            }
            $rows[] = ['kind' => 'heading', 'label' => $heading, 'monthly' => null, 'annual' => null];
            foreach ($lines as $line) {
                /** @var FinalSettlementLine $line */
                $amount = round((float) $line->amount, 2);
                $rows[] = ['kind' => 'line', 'label' => (string) $line->name, 'monthly' => $type === 'earning' ? $amount : null, 'annual' => $type === 'deduction' ? $amount : null];
            }
        }
        $rows[] = ['kind' => 'total', 'label' => 'Total', 'monthly' => round((float) $settlement->total_earnings, 2), 'annual' => round((float) $settlement->total_deductions, 2)];
        $rows[] = ['kind' => 'total', 'label' => $netLabel, 'monthly' => $net >= 0 ? round($net, 2) : null, 'annual' => $net < 0 ? round(abs($net), 2) : null];

        $case = $settlement->exit_case_id ? ExitCase::query()->withoutGlobalScope(AccessScope::class)->find($settlement->exit_case_id) : null;
        $lastDay = $case?->last_working_day ?? (filled($settlement->inputs['last_working_day'] ?? null) ? Carbon::parse($settlement->inputs['last_working_day']) : null);

        return ['settlement' => [
            'statement' => new SalaryAnnexure($currency, $rows, ['Item', "Earnings ({$currency})", "Deductions ({$currency})"]),
            'total_earnings' => number_format((float) $settlement->total_earnings, 2),
            'total_deductions' => number_format((float) $settlement->total_deductions, 2),
            'net_label' => $netLabel,
            'net_amount' => number_format(abs($net), 2),
            'net_words' => self::words(abs($net), $currency),
            'currency' => $currency,
            'last_working_day' => $lastDay,
            'status' => config("humiq.exit.settlement_statuses.{$settlement->status}", $settlement->status),
            'approved_on' => $settlement->approved_at,
            'paid_on' => $settlement->paid_at,
            'payment_reference' => $settlement->payment_reference,
        ]];
    }

    /** @return Builder<Letter> */
    private function letters(FinalSettlement $settlement)
    {
        return Letter::query()->withoutGlobalScope(AccessScope::class)->where('type', self::TYPE)
            ->where('source_type', $settlement->getMorphClass())->where('source_id', $settlement->id);
    }

    private static function words(float $amount, string $currency): string
    {
        $whole = (int) round($amount);

        return $currency === 'INR'
            ? ucfirst(Payslips::inWords($whole)).' rupees only'
            : ucfirst((string) (new NumberFormatter('en', NumberFormatter::SPELLOUT))->format($whole)).' '.$currency.' only';
    }
}
