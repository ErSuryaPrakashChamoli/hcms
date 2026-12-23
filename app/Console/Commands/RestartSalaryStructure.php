<?php

namespace App\Console\Commands;

use App\Domain\Compensation\Exceptions\CompensationRuleViolation;
use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Compensation\Models\SalaryStructureVersion;
use App\Domain\Compensation\Services\CompensationStructures;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Platform\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Owner, 2026-12-23: put a salary structure's current version in force from an earlier date, while no payroll on those
 * months is finalised (CompensationStructures::restartFrom). The plan first; --apply makes the change, in the name of the
 * person given with --by (who needs approve on compensation). Audited.
 */
class RestartSalaryStructure extends Command
{
    protected $signature = 'humiq:structure:restart {tenant : The workspace (its slug)} {structure : The structure code, e.g. STANDARD} {from : The new start date, e.g. 2026-04-01}
        {--by= : E-mail of the person making the correction} {--reason= : Why the version starts earlier} {--apply : Make the change (without it only the plan is shown)}';

    protected $description = 'Put a salary structure\'s current version in force from an earlier date; the versions it replaces are archived (audited)';

    public function handle(CompensationStructures $structures, TenantContext $tenants): int
    {
        $tenant = Tenant::query()->where('slug', (string) $this->argument('tenant'))->first();
        if ($tenant === null) {
            $this->error('No workspace has that slug.');

            return self::FAILURE;
        }

        return $tenants->runAs($tenant, function () use ($structures, $tenant): int {
            $structure = SalaryStructure::query()->where('code', strtoupper((string) $this->argument('structure')))->first();
            $actor = User::query()->where('email', strtolower(trim((string) $this->option('by'))))->where('tenant_id', $tenant->id)->first();
            if ($structure === null) {
                $this->error('No salary structure has that code in '.$tenant->name.'.');

                return self::FAILURE;
            }
            if ($actor === null) {
                $this->error('Give --by: the e-mail of a person in '.$tenant->name.' who approves compensation.');

                return self::FAILURE;
            }
            $apply = (bool) $this->option('apply');
            try {
                $plan = $structures->restartFrom($structure, (string) $this->argument('from'), $actor, trim((string) $this->option('reason')), $apply);
            } catch (CompensationRuleViolation $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $day = fn (string $date) => Carbon::parse($date)->format('j M Y');
            $span = fn (SalaryStructureVersion $v) => 'v'.$v->version.' ('.$v->effective_from->format('j M Y').' – '.($v->effective_to?->format('j M Y') ?? 'open').')';
            $this->line($structure->name.' ('.$structure->code.'), '.$tenant->name.':');
            $this->line('  v'.$plan['current']->version.' '.($apply ? 'is' : 'will be').' in force from '.$day($plan['from']).' (it started on '.$day($plan['was_from']).').');
            $this->line('  Archived: '.(implode(', ', array_map($span, $plan['archive'])) ?: 'none'));
            if ($plan['close'] !== []) {
                $this->line('  Ending '.$day(Carbon::parse($plan['from'])->subDay()->toDateString()).': '.implode(', ', array_map($span, $plan['close'])));
            }
            $open = PayrollRun::query()->with('period')->whereNotIn('status', ['finalized', 'paid'])
                ->whereHas('period', fn ($q) => $q->whereDate('end_date', '>=', $plan['from']))->get();
            if ($open->isNotEmpty()) {
                $this->warn('  Recalculate: '.$open->map(fn (PayrollRun $run) => $run->period->start_date->format('M Y').' ('.$run->status.')')->implode(', '));
            }
            $apply ? $this->info('Done.') : $this->comment('Nothing changed: add --apply to make the change.');

            return self::SUCCESS;
        });
    }
}
