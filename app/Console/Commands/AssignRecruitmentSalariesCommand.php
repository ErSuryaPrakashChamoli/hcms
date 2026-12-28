<?php

namespace App\Console\Commands;

use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Services\RecruitmentOfferedPay;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Platform\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantRunner;
use Illuminate\Console\Command;
use Throwable;

/** Owner, 2026-12-28: joined employees whose salary was approved in recruitment and is not assigned yet get it. */
class AssignRecruitmentSalariesCommand extends Command
{
    protected $signature = 'humiq:recruitment:assign-salaries {--tenant=} {--dry-run : Only say what would be assigned}';

    protected $description = 'Assign the salaries approved in the recruitment system to joined employees who have none';

    public function handle(TenantContext $tenants, RecruitmentOfferedPay $offers): int
    {
        $runner = TenantRunner::for($this);
        Tenant::query()
            ->when($this->option('tenant'), fn ($q, $t) => $q->where('slug', $t)->orWhere('id', $t))
            ->orderBy('id')
            ->each($runner->isolate(fn (Tenant $tenant) => $tenants->runAs($tenant, fn () => AccessScope::withoutScoping(function () use ($tenant, $offers) {
                RecruitmentHandOver::query()->where('status', 'joined')->whereNotNull('employee_id')->whereNotNull('handed_over_at')
                    ->whereNotExists(fn ($q) => $q->from('employee_salary_assignments')->whereColumn('employee_salary_assignments.employee_id', 'recruitment_hand_overs.employee_id'))
                    ->orderBy('id')->each(function (RecruitmentHandOver $handOver) use ($tenant, $offers) {
                        $employee = Employee::query()->find($handOver->employee_id);
                        if ($employee === null || $offers->handOver($employee)?->is($handOver) !== true || ! $offers->assignsItself($handOver)) {
                            return;
                        }
                        try {
                            $problem = $offers->problem($handOver, $employee);
                            $done = $problem === null && ! $this->option('dry-run') ? $offers->assign($employee) !== null : false;
                            $this->line("{$tenant->slug}: {$employee->employee_code} ".match (true) {
                                $problem !== null => 'not assigned: '.$problem,
                                (bool) $this->option('dry-run') => 'would be assigned',
                                $done => 'assigned',
                                default => 'not assigned: see their timeline',
                            });
                        } catch (Throwable $e) {
                            report($e);
                            $this->warn("{$tenant->slug}: {$employee->employee_code} not assigned: an error was logged");
                        }
                    });
            }))));

        return $runner->exitCode();
    }
}
