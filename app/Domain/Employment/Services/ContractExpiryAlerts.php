<?php

namespace App\Domain\Employment\Services;

use App\Domain\Employment\Events\EmploymentEvent;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeeContract;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Notifications\Services\Notifier;
use App\Domain\Platform\Services\SettingsRepository;
use App\Support\Tenancy\TenantRunner;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Fixed-term contracts: the daily expiry alert (humiq:contracts:expiry-alerts) for the bound tenant. A contract of someone
 * still employed whose end date falls within employee.contract.expiry_alert_days (0 = off) is announced once per end
 * date (a scheduler claim; an extension gives a new end date and so a new alert) — unless a later contract of the
 * employee already starts after it. It goes, in-app and by e-mail, to the employee's line manager and to everyone holding
 * employee.contract_extend with the employee in scope (never the employee), and raises `employee.contract_expiring` for
 * notification rules and workflows. Nothing ends automatically: HR decides.
 */
final class ContractExpiryAlerts
{
    public function __construct(private readonly SettingsRepository $settings, private readonly Notifier $notifier, private readonly AccessScopes $scopes) {}

    public function days(): int
    {
        return max(0, (int) $this->settings->get('employee.contract.expiry_alert_days', 30));
    }

    /** @return int contracts announced */
    public function run(CarbonInterface $today): int
    {
        $window = $this->days();
        if ($window === 0) {
            return 0;
        }
        $today = $today->copy()->startOfDay();
        $holders = null;
        $sent = 0;
        EmployeeContract::query()->withoutGlobalScope(AccessScope::class)
            ->with(['employee' => fn ($q) => $q->withoutGlobalScope(AccessScope::class)->with(['person', 'currentManager.manager'])])
            ->whereNotNull('end_date')
            ->whereDate('end_date', '>=', $today->toDateString())->whereDate('end_date', '<=', $today->copy()->addDays($window)->toDateString())
            ->orderBy('end_date')->orderBy('id')
            ->each(function (EmployeeContract $contract) use ($today, &$holders, &$sent): void {
                $employee = $contract->employee;
                if ($employee === null || ! ($employee->lifecycle_state?->isEmployed() ?? false) || $this->renewed($contract)) {
                    return;
                }
                if (! TenantRunner::claim('contract_expiring:'.$contract->id, $contract->end_date->toDateString())) {
                    return;
                }
                $holders ??= $this->holders();
                $recipients = $this->recipients($employee, $holders);
                $days = (int) $today->diffInDays($contract->end_date);
                $name = $employee->person?->display_name ?? $employee->employee_code;
                $date = $contract->end_date->format('d M Y');
                if ($recipients->isNotEmpty()) {
                    $this->notifier->send($recipients, ['in_app', 'email'], "Contract ending: {$name}",
                        "{$name} ({$employee->employee_code}): contract {$contract->contract_number} ends on {$date}".($days === 0 ? ' (today).' : " (in {$days} day(s))."),
                        'employee.contract_expiring', $contract);
                }
                EmploymentEvent::dispatch('employee.contract_expiring', $employee, $contract, [
                    'contract_number' => $contract->contract_number, 'end_date' => $contract->end_date->toDateString(), 'days_left' => $days,
                ]);
                $sent++;
            });

        return $sent;
    }

    /** A later contract of the same employee already starts after this one ends (a renewal recorded as a new contract). */
    private function renewed(EmployeeContract $contract): bool
    {
        return EmployeeContract::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $contract->employee_id)->whereKeyNot($contract->id)
            ->whereDate('start_date', '>', $contract->end_date->toDateString())->exists();
    }

    /** @return Collection<int, User> active users of the tenant holding employee.contract_extend */
    private function holders(): Collection
    {
        return User::query()->forCurrentTenant()->orderBy('id')->get()
            ->filter(fn (User $u) => $u->isActive() && $u->hasPermission(ContractExtensions::PERMISSION))->values();
    }

    /**
     * @param  Collection<int, User>  $holders
     * @return Collection<int, User>
     */
    private function recipients(Employee $employee, Collection $holders): Collection
    {
        $managerUserId = $employee->currentManager?->manager?->user_id;
        $manager = $managerUserId !== null ? User::query()->find($managerUserId) : null;

        return $holders->filter(fn (User $u) => (int) $u->id !== (int) $employee->user_id && $this->scopes->allows($u, $employee))
            ->when($manager !== null && $manager->isActive() && (int) $manager->id !== (int) $employee->user_id, fn (Collection $c) => $c->push($manager))
            ->unique('id')->values();
    }
}
