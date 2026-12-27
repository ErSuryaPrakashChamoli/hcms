<?php

namespace App\Filament\Support\Pages\Concerns;

use App\Domain\Payroll\Services\PayrollRunBatch;
use App\Domain\Payroll\Services\PayrollRunChecklist;
use App\Filament\Pages\RunPayroll;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use RuntimeException;
use Throwable;

/**
 * Owner, 2026-12-27: payroll of one, some or all companies at one go, on the Run payroll page. The companies chosen are
 * worked through one per request (pump(), called by the page until the queue is empty), so a long list never runs into a
 * time limit, needs no queue worker, and shows each company's result as it comes. The work itself is PayrollRunBatch.
 *
 * @mixin RunPayroll
 */
trait RunsSeveralCompanies
{
    /** one | many */
    #[Url(except: 'one')]
    public string $scope = 'one';

    /** @var list<string> the companies ticked */
    public array $picked = [];

    /** @var array<int, array<string, mixed>> company id => PayrollRunBatch::standing(), with the last result */
    #[Locked]
    public array $board = [];

    /** @var list<array{0: string, 1: int}> what is still to do: [load or a stage, company id] */
    #[Locked]
    public array $queue = [];

    #[Locked]
    public ?string $skipReason = null;

    /** @var array{stage: string, done: int, stopped: int, total: int}|null the batch being worked through */
    #[Locked]
    public ?array $batch = null;

    /** Grows with every item worked: the page asks for the next one each time it changes. */
    #[Locked]
    public int $pumped = 0;

    public function isMany(): bool
    {
        return $this->scope === 'many' && count($this->companies()) > 1;
    }

    public function setScope(string $scope): void
    {
        $this->scope = $scope === 'many' && count($this->companies()) > 1 ? 'many' : 'one';
        $this->isMany() ? $this->loadBoard() : $this->afterChange();
    }

    /** One company's own guided run, on its pre-payroll checks or where it stands. */
    public function openCompany(int $id, ?string $step = null): void
    {
        abort_unless(array_key_exists($id, $this->companies()), 404);
        $this->scope = 'one';
        $this->company = (string) $id;
        if (! array_key_exists((string) $this->month, $this->monthOptions())) {
            $this->month = $this->defaultMonth();
        }
        $this->queue = [];
        $this->batch = null;
        $this->afterChange();
        if ($step !== null) {
            $this->goTo($step);
        }
    }

    public function loadBoard(): void
    {
        $this->board = [];
        $this->picked = [];
        $this->batch = null;
        $this->queue = array_map(fn (int $id) => ['load', $id], array_keys($this->companies()));
        $this->pumped++;
    }

    public function pickAll(): void
    {
        $all = array_map('strval', array_keys(array_filter($this->board, fn (array $s) => $s['people'] > 0)));
        $this->picked = count(array_intersect($all, $this->picked)) === count($all) ? [] : $all;
    }

    /** Do the next thing in the queue: one company, one stage. */
    public function pump(): void
    {
        $next = array_shift($this->queue);
        if ($next === null) {
            return;
        }
        [$what, $id] = $next;
        [$year, $month] = $this->period();
        $service = app(PayrollRunBatch::class);
        $result = null;
        if (array_key_exists($id, $this->companies())) {
            if ($what !== 'load') {
                try {
                    $result = ['ok' => true, 'message' => $service->advance($what, $id, $year, $month, auth()->user(), $what === 'run' ? $this->skipReason : null)];
                } catch (RuntimeException $e) {
                    $result = ['ok' => false, 'message' => $e->getMessage()];
                } catch (Throwable $e) {
                    report($e);
                    $result = ['ok' => false, 'message' => 'Something went wrong. The error has been logged.'];
                }
            }
            try {
                $this->board[$id] = $service->standing($id, $year, $month) + ['result' => $result];
            } catch (RuntimeException $e) {
                $this->board[$id] = ['status' => null, 'stage' => null, 'people' => 0, 'employees' => null, 'net' => null, 'exceptions' => 0, 'left_out' => 0, 'open' => [], 'blocked' => 0, 'skipped' => 0, 'attendance' => true,
                    'result' => ['ok' => false, 'message' => $e->getMessage()]];
            }
        }
        $this->pumped++;
        if ($what !== 'load' && $this->batch !== null) {
            $this->batch[($result['ok'] ?? false) ? 'done' : 'stopped']++;
            if ($this->queue === []) {
                $this->finishBatch();
            }
        }
    }

    /** @return list<int> the companies ticked that wait for this stage */
    public function eligible(string $stage): array
    {
        return array_values(array_filter(array_map('intval', $this->picked), fn (int $id) => ($this->board[$id]['stage'] ?? null) === $stage && $this->board[$id]['people'] > 0));
    }

    /** Whether the company still has something open before its run. */
    public function isReady(int $id): bool
    {
        return ($this->board[$id]['open'] ?? []) === [] && ($this->board[$id]['attendance'] ?? false);
    }

    public function runManyAction(): Action
    {
        return $this->stageAction('run')->icon(Heroicon::OutlinedPlayCircle)
            ->modalDescription(fn () => ($open = $this->notReady()) === [] ? null : 'Checks still open: '.implode(', ', array_map(fn (int $id) => $this->companies()[$id], $open)).'.')
            ->schema([
                Toggle::make('skip')->label('Skip what is still open and run')->live()
                    ->helperText('People without a salary structure are left out and not paid this month.')
                    ->visible(fn () => $this->notReady() !== [] && app(PayrollRunChecklist::class)->skippingAllowed()),
                Textarea::make('reason')->label('Why')->maxLength(255)->visible(fn (Get $get) => (bool) $get('skip'))->required(fn (Get $get) => (bool) $get('skip')),
            ]);
    }

    public function approveManyAction(): Action
    {
        return $this->stageAction('approve')->icon(Heroicon::OutlinedCheckBadge)->color('success')
            ->modalDescription(fn () => $this->skippedLine($this->eligible('approve')));
    }

    public function closeManyAction(): Action
    {
        return $this->stageAction('close')->icon(Heroicon::OutlinedLockClosed)->color('success')->modalDescription('Locks each month\'s attendance and prepares the payslips.');
    }

    public function publishManyAction(): Action
    {
        return $this->stageAction('publish')->icon(Heroicon::OutlinedPaperAirplane)->color('success')->modalDescription('Each employee is told and can see their payslip.');
    }

    // --- Internals ----------------------------------------------------------------------------------------------------

    private function stageAction(string $stage): Action
    {
        [$label, , $permission] = PayrollRunBatch::STAGES[$stage];

        return Action::make($stage.'Many')->label(fn () => $label.' ('.count($this->eligible($stage)).')')
            ->authorize(fn () => auth()->user()->hasPermission($permission))
            ->visible(fn () => $this->eligible($stage) !== [])->disabled(fn () => $this->batch !== null)
            ->requiresConfirmation()->modalHeading(fn () => $label.' · '.$this->monthLabel().' · '.count($this->eligible($stage)).' '.str('company')->plural(count($this->eligible($stage))))
            ->modalSubmitActionLabel($label)
            ->action(function (array $data) use ($stage) {
                $ids = $this->eligible($stage);
                $this->skipReason = ($data['skip'] ?? false) ? (string) $data['reason'] : null;
                $this->batch = ['stage' => $stage, 'done' => 0, 'stopped' => 0, 'total' => count($ids)];
                $this->queue = array_map(fn (int $id) => [$stage, $id], $ids);
                $this->pumped++;
            });
    }

    /** @return list<int> */
    private function notReady(): array
    {
        return array_values(array_filter($this->eligible('run'), fn (int $id) => ! $this->isReady($id)));
    }

    /** @param  list<int>  $ids */
    private function skippedLine(array $ids): ?string
    {
        $with = array_filter($ids, fn (int $id) => $this->board[$id]['skipped'] > 0 || $this->board[$id]['left_out'] > 0);

        return $with === [] ? null : implode(' ', array_map(fn (int $id) => $this->companies()[$id].': '.$this->board[$id]['skipped'].' checks skipped, '.$this->board[$id]['left_out'].' people left out.', $with));
    }

    private function finishBatch(): void
    {
        ['stage' => $stage, 'done' => $done, 'stopped' => $stopped] = $this->batch;
        $this->batch = null;
        $this->skipReason = null;
        Notification::make()->status($stopped === 0 ? 'success' : 'warning')->title(PayrollRunBatch::STAGES[$stage][0].': '.$done.' done'.($stopped > 0 ? ', '.$stopped.' stopped' : ''))->send();
    }
}
