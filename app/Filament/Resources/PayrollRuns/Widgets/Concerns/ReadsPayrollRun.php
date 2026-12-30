<?php

namespace App\Filament\Resources\PayrollRuns\Widgets\Concerns;

use App\Domain\Payroll\Models\PayrollRun;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Reactive;

/** The run a widget of the payroll run page shows, read again whenever the page's own actions change it. payroll.view. */
trait ReadsPayrollRun
{
    #[Locked]
    public ?int $runId = null;

    /** The run's last change, from the page: a new value draws the widget again. */
    #[Reactive]
    public ?string $version = null;

    /** this request's run (one read per request) */
    private ?PayrollRun $resolved = null;

    private bool $looked = false;

    public static function canView(): bool
    {
        return auth()->user()?->can('payroll.view') ?? false;
    }

    /** A salary was ticked in the employees table: the counters are read again. */
    #[On('payroll-run-changed')]
    public function runChanged(): void
    {
        $this->looked = false;
    }

    public function run(): ?PayrollRun
    {
        if (! $this->looked) {
            $this->looked = true;
            $this->resolved = $this->runId !== null && static::canView() ? PayrollRun::query()->with(['period', 'company'])->find($this->runId) : null;
        }

        return $this->resolved;
    }
}
