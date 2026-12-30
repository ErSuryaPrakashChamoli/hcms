<?php

namespace App\Filament\Resources\PayrollRuns\Widgets;

use App\Domain\Payroll\Services\PayrollRunCockpit;
use App\Domain\Payroll\Services\PayrollRunReview;
use App\Domain\Payroll\Services\PayrollRunStory;
use App\Filament\Pages\RunPayroll;
use App\Filament\Resources\PayrollRuns\PayrollRunResource;
use App\Filament\Support\PayrollActions;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Widgets\Widget;

/**
 * The top of the payroll run page, in the look of Run payroll (owner, 2026-12-30): the month with its net pay and the six
 * steps on one track, the figures of the step that is chosen, what the month's pay can be corrected with ("Add or correct",
 * or the Reopen that makes it possible), and where the money goes. Its records are in RunRecords, under the employees.
 * HROne parity PO-4 (matrix 25 §25.6.1 #2). Actions on the run stay in the page's header. payroll.view, as the run page.
 */
class RunCockpit extends Widget implements HasActions, HasSchemas
{
    use Concerns\ReadsPayrollRun;
    use InteractsWithActions, InteractsWithSchemas;

    /** Set by wire:init: the counters and the figures wait for the page to load; the header does not. */
    public bool $ready = false;

    protected static bool $isLazy = false;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.payroll.run-cockpit';

    public function load(): void
    {
        $this->ready = true;
    }

    public function addPayAction(): Action
    {
        return $this->runAction('addPay')->after(fn () => $this->refreshPage());
    }

    public function paySheetAction(): Action
    {
        return $this->runAction('paySheet');
    }

    public function reopenAction(): Action
    {
        return $this->runAction('reopen')->after(fn () => $this->refreshPage());
    }

    public function reopenMonthAction(): Action
    {
        return $this->runAction('reopenMonth')->after(fn () => $this->refreshPage());
    }

    private function runAction(string $name): Action
    {
        return collect(PayrollActions::forRun())->first(fn (Action $a) => $a->getName() === $name)->record(fn () => $this->run());
    }

    /** The run's status may have changed: the header's buttons and the figures follow. */
    private function refreshPage(): void
    {
        $this->redirect(PayrollRunResource::getUrl('view', ['record' => $this->runId]), navigate: true);
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $run = $this->run();
        if ($run === null) {
            return ['run' => null];
        }
        $calculated = $this->ready && $run->calculated_at !== null;

        return [
            'run' => $run,
            'states' => PayrollRunCockpit::states($run),
            'steps' => $this->ready ? app(PayrollRunCockpit::class)->steps($run) : null,
            'review' => $calculated ? app(PayrollRunReview::class)->summary($run) : null,
            'split' => $calculated ? app(PayrollRunStory::class)->money($run) : null,
            'guided' => RunPayroll::canAccess() ? RunPayroll::getUrl(['company' => $run->company_id, 'month' => sprintf('%04d-%02d', $run->period->year, $run->period->month)]) : null,
        ];
    }
}
