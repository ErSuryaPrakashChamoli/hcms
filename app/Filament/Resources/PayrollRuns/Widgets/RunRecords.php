<?php

namespace App\Filament\Resources\PayrollRuns\Widgets;

use App\Domain\Payroll\Services\PayrollRunCockpit;
use App\Domain\Payroll\Services\PayrollRunStory;
use App\Filament\Support\PayrollReminders;
use Filament\Widgets\Widget;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The records of a payroll run, under its employees: why net pay moved and what each department costs, the step tables (open
 * one, download it as an audited CSV), the reminders and the run's activity (HROne parity PO-4; the page redesigned
 * 2026-12-30). Loads after the page (lazy). payroll.view, as the run page.
 */
class RunRecords extends Widget
{
    use Concerns\ReadsPayrollRun;

    /** The step table that is open (one of PayrollRunCockpit::TABLES), or none. */
    public ?string $openTable = null;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.payroll.run-records';

    public function toggleTable(string $table): void
    {
        $this->openTable = array_key_exists($table, PayrollRunCockpit::TABLES) && $this->openTable !== $table ? $table : null;
    }

    /** A step table as CSV (payroll.view, audited as an export of the run). */
    public function download(string $table): StreamedResponse
    {
        $run = $this->run();
        abort_unless($run !== null && array_key_exists($table, PayrollRunCockpit::TABLES), 403);
        $cockpit = app(PayrollRunCockpit::class);
        $csv = $cockpit->csv($run, $table, auth()->user());

        return response()->streamDownload(fn () => print ($csv), $cockpit->fileName($run, $table), ['Content-Type' => 'text/csv']);
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $run = $this->run();
        if ($run === null) {
            return ['run' => null];
        }
        $cockpit = app(PayrollRunCockpit::class);

        return [
            'run' => $run,
            'story' => $run->calculated_at !== null ? app(PayrollRunStory::class)->of($run) : null,
            'counters' => $cockpit->counters($run),
            'sources' => $cockpit->sources($run),
            'tables' => PayrollRunCockpit::TABLES,
            'open' => $this->openTable !== null ? $cockpit->table($run, $this->openTable) : null,
            'screenRows' => PayrollRunCockpit::SCREEN_ROWS,
            'reminders' => PayrollReminders::forViewer(),
            'activity' => $cockpit->activity($run, 15),
        ];
    }
}
