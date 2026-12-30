<?php

namespace App\Filament\Support\Compensation;

use App\Domain\Compensation\Contracts\CompensationOutput;
use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Compensation\Services\SalaryAssignments;
use App\Domain\Employment\Models\Employee;
use App\Domain\Experience\BulkOperations\AssignSalaryOperation;
use App\Domain\Experience\Services\BulkOperations;
use App\Domain\Experience\Services\BulkRuns;
use App\Filament\Pages\SalaryStructureRegister;
use App\Filament\Resources\BulkRuns\BulkRunResource;
use App\Filament\Support\Review\Outcome;
use App\Support\Money\IndianNumber;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard\Step;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use RuntimeException;

/**
 * "Assign salary" for several employees (HROne parity PO-2, a WO-1 bulk run): one proposal per employee, decided by other
 * people. Shared by the salary structure register's selection and the pre-payroll check of people without a structure.
 */
final class AssignSalaryMany
{
    /** Keys of the form that SalaryAssignments reads for many employees. */
    private const FORM_KEYS = ['change_type', 'effective_from', 'salary_structure_id', 'ctc_mode', 'ctc_annual', 'increase_percent', 'currency', 'reason', 'internal_notes', 'submit'];

    public static function allowed(): bool
    {
        $operation = app(BulkOperations::class)->find(AssignSalaryOperation::KEY);

        return $operation !== null && auth()->user() !== null && app(BulkOperations::class)->allows(auth()->user(), $operation);
    }

    /**
     * @param  Collection<int, Employee>  $records
     * @return list<Step>
     */
    public static function steps(Collection $records): array
    {
        $typed = BulkRuns::needsTypedCount($records->count());

        return [
            Step::make('Employee statutory')->schema([Text::make(fn () => self::statutoryHtml($records))]),
            Step::make('Salary details')->schema(AssignSalaryOperation::fields(many: true)),
            Step::make('Preview')->schema([Text::make(fn (Get $get) => self::previewHtml($records, self::formState($get)))]),
            Step::make('Review')->schema([
                Text::make(fn (Get $get) => self::review($records, (bool) ($get('submit') ?? true))),
                TextInput::make('confirm_count')->label('Type '.$records->count().' to confirm')->visible($typed)->required($typed)
                    ->in([(string) $records->count()])->validationMessages(['in' => 'Type exactly '.$records->count().'.']),
            ]),
        ];
    }

    /**
     * Start the bulk run and tell the person how it went; false when it did not start.
     *
     * @param  list<int>  $employeeIds
     * @param  array<string, mixed>  $data
     */
    public static function start(array $employeeIds, array $data): bool
    {
        $confirmed = isset($data['confirm_count']) && is_numeric($data['confirm_count']) ? (int) $data['confirm_count'] : null;
        unset($data['confirm_count']);
        try {
            $run = app(BulkRuns::class)->start(auth()->user(), SalaryStructureRegister::REGISTER, AssignSalaryOperation::KEY, $employeeIds, AssignSalaryOperation::input($data), 'selected', $confirmed);
        } catch (RuntimeException $e) {
            Notification::make()->danger()->title('Bulk run not started')->body($e->getMessage())->send();

            return false;
        }
        $run->refresh();
        Notification::make()->status($run->status === 'failed' ? 'danger' : ($run->refused + $run->failed > 0 ? 'warning' : 'success'))
            ->title('Assign salary: '.($run->isFinished() ? $run->summary() : 'queued for '.$run->total.' employee(s)'))
            ->body($run->isFinished() && $run->refused + $run->failed > 0 ? 'Some employees got no proposal.' : null)
            ->actions([Action::make('open')->label('See each employee')->url(BulkRunResource::getUrl('view', ['record' => $run]))])->send();

        return true;
    }

    /** @return array<string, mixed> the form's values the services read */
    private static function formState(Get $get): array
    {
        return collect(self::FORM_KEYS)->mapWithKeys(fn (string $key) => [$key => $get($key)])->all();
    }

    /** @param  Collection<int, Employee>  $records */
    private static function statutoryHtml(Collection $records): HtmlString
    {
        $missing = Employee::query()->whereKey($records->pluck('id')->all())->whereDoesntHave('statutoryDetail')->count();

        return new HtmlString('<p class="text-sm '.($missing > 0 ? 'text-warning-600' : 'text-gray-500').'" data-statutory-missing="'.$missing.'">'.$missing.' of the '.$records->count().' selected employee(s) have no statutory details, so PF and PT apply.</p>');
    }

    /**
     * The bulk wizard's Review: what starting does, as an outcome card (one change per employee, who, what is refused and
     * what comes next).
     *
     * @param  Collection<int, Employee>  $records
     */
    private static function review(Collection $records, bool $submit): Outcome
    {
        $count = $records->count();
        $employees = $records->take(10)->map(fn (Employee $e) => $e->auditLabel())->values()->all();

        return Outcome::make('What happens when you start')->data('assign-review')
            ->headline('Each of the '.$count.' selected '.str('employee')->plural($count).' gets one compensation change, '.($submit ? 'submitted for review.' : 'saved as a draft.'),
                $submit ? null : 'You chose a draft: each one waits for you to submit it.')
            ->people($count.' '.str('employee')->plural($count), $employees, $count - count($employees))
            ->note('A change already pending, your own record, or outside your access.', 'refuse', 'Refused:')
            ->note('Other people review, approve and execute each change.', 'next', 'Next:');
    }

    /**
     * Each selected employee (the first 25): the CTC in force and the CTC proposed, or why the employee will be refused —
     * the same checks the run makes — as an outcome card (the refused as a list to read first, the rest as a table).
     *
     * @param  Collection<int, Employee>  $records
     * @param  array<string, mixed>  $state
     */
    private static function previewHtml(Collection $records, array $state): Outcome
    {
        $user = auth()->user();
        $assignments = app(SalaryAssignments::class);
        $output = app(CompensationOutput::class);
        $input = AssignSalaryOperation::input($state);
        $rows = [];
        $refused = [];
        $from = null;
        foreach ($records->take(25) as $employee) {
            $who = $employee->auditLabel();
            try {
                if (($refusal = $assignments->refusal($employee, $user)) !== null) {
                    throw new RuntimeException($refusal);
                }
                $proposal = $assignments->check($employee, $input, $user);
            } catch (RuntimeException $e) {
                $refused[] = $who.': '.$e->getMessage();

                continue;
            }
            $current = $output->on($employee, $proposal['effective_from']);
            $from ??= Carbon::parse($proposal['effective_from'])->format('j M Y');
            $rows[] = [
                $who,
                ($current?->structureCode ?? '—').' → '.(SalaryStructure::query()->whereKey($proposal['salary_structure_id'])->value('code') ?? '—'),
                $current !== null ? $current->currency.' '.IndianNumber::format($current->ctcAnnual, 2, $current->currency) : '—',
                $proposal['currency'].' '.IndianNumber::format((float) $proposal['ctc_annual'], 2, $proposal['currency']),
            ];
        }
        $checked = min($records->count(), 25);
        $more = $records->count() - $checked;

        $outcome = Outcome::make('Each employee before and after')->data('assign-preview')
            ->data('preview-ok', (string) count($rows))->data('preview-refused', (string) count($refused))
            ->headline(match (true) {
                count($rows) === $checked && $checked === 1 => 'The employee',
                count($rows) === $checked => 'All '.$checked.' employees',
                default => count($rows).' of the '.$checked.' employees',
            }.($more > 0 ? ' checked here ' : ' ').(count($rows) === 1 ? 'gets' : 'get').' the proposal'.($from !== null ? ' from '.$from : '').'.',
                $more > 0 ? 'The first '.$checked.' of the '.$records->count().' selected are checked here.' : null);
        if ($refused !== []) {
            $outcome->status('warning', 'Some would be refused')
                ->problems('warning', count($refused).' '.str('employee')->plural(count($refused)).' would be refused', $refused, 'They get no proposal; the run lists each one with the reason.');
        } elseif ($more === 0 && $rows !== []) {
            $outcome->status('clear', 'Every check passed');
        }
        if ($rows !== []) {
            $outcome->table('Proposal per employee', ['Employee', 'Structure', 'Annual CTC in force', 'Annual CTC proposed'], $rows, numeric: [2, 3]);
        }
        if ($more > 0) {
            $outcome->note($more.' more '.str('employee')->plural($more).', each checked when the run starts.', 'check', 'Not shown here:');
        }

        return $outcome;
    }
}
