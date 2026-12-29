<?php

namespace App\Filament\Support;

use App\Domain\Employment\Imports\RowImportTypes;
use App\Domain\Employment\Models\Employee;
use App\Domain\Payroll\Imports\PayAdjustmentImports;
use App\Domain\Payroll\Models\PayrollEntry;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Services\PayrollRuns;
use App\Domain\Payroll\Services\RunAdjustments;
use App\Filament\Resources\PayrollUploads\PayrollUploadResource;
use App\Filament\Support\Actions\PeopleAction;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Owner, 2026-12-29: pay, deductions and loss of pay added while a payroll is being run: for the person of an entry, for
 * one or several people of the run, or for many by upload (PayAdjustmentImports, with the month's own sheet to fill in).
 * Everything is recorded by RunAdjustments.
 */
final class PayInputActions
{
    /** What the drawer offers => its label. */
    public const TYPES = ['earning' => 'Pay', 'deduction' => 'Deduction', 'reimbursement' => 'Reimbursement', 'arrear' => 'Arrear', 'recovery' => 'Recovery', 'lop' => 'Loss of pay'];

    /** The record is the run, or an entry of it (then the item is for that person). `type` may be given as an argument. */
    public static function add(string $name = 'addPay'): Action
    {
        return PeopleAction::make($name)->oneScreen()->label('Add pay or deduction')->icon(Heroicon::OutlinedPlusCircle)->color('gray')
            ->visible(fn (?Model $record) => ($run = self::run($record)) !== null && self::open($run))
            ->modalHeading(fn (Model $record) => 'Add pay or deduction · '.($record instanceof PayrollEntry ? $record->employee?->auditLabel() : self::run($record)->period->label()))
            ->modalWidth(Width::ThreeExtraLarge)->modalSubmitActionLabel('Add')
            ->fillForm(fn (array $arguments) => ['type' => array_key_exists($arguments['type'] ?? '', self::TYPES) ? $arguments['type'] : 'earning', 'taxable' => true, 'people' => [['employees' => [], 'amount' => null]]])
            ->schema(fn (Model $record) => [Grid::make(2)->schema(self::schema($record))])
            ->action(function (Model $record, array $data, Action $action) {
                $run = self::run($record);
                try {
                    $result = app(RunAdjustments::class)->add($run, $data, self::amounts($record, $data), auth()->user());
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title('Not added')->body($e->getMessage())->persistent()->send();
                    $action->halt();

                    return;
                }
                $added = $result['added'] === 1 ? 'Added' : "Added for {$result['added']} employees";
                Notification::make()->success()->title($added.($result['pending'] > 0 ? '; waiting for approval' : ''))
                    ->body($result['pending'] > 0 ? 'Recalculate once it is approved.' : 'Recalculate to include it.')->send();
            });
    }

    /** The month's sheet for the upload, everybody in the run already listed. */
    public static function sheet(string $name = 'paySheet'): Action
    {
        return Action::make($name)->label('Download sheet')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
            ->visible(fn (?Model $record) => ($run = self::run($record)) !== null && self::open($run) && self::uploadUrl() !== null)
            ->action(function (Model $record) {
                $run = self::run($record);
                $csv = app(PayAdjustmentImports::class)->sheet($run);

                return response()->streamDownload(fn () => print ($csv), "pay-and-deductions-{$run->period->key()}.csv", ['Content-Type' => 'text/csv']);
            });
    }

    /** Where the filled sheet goes, for people who may upload it. */
    public static function uploadUrl(): ?string
    {
        return RowImportTypes::allowed(auth()->user(), PayAdjustmentImports::TYPE) && (bool) rescue(fn () => PayrollUploadResource::canAccess(), false, false)
            ? PayrollUploadResource::getUrl('index', ['action' => 'create', 'actionArguments' => ['type' => PayAdjustmentImports::TYPE]]) : null;
    }

    private static function open(PayrollRun $run): bool
    {
        return $run->isEditable() && (auth()->user()?->hasPermission('payroll.manage') ?? false);
    }

    private static function run(?Model $record): ?PayrollRun
    {
        return $record instanceof PayrollEntry ? $record->loadMissing('run.period')->run : ($record instanceof PayrollRun ? $record->loadMissing('period') : null);
    }

    /** @return list<Component> */
    private static function schema(Model $record): array
    {
        $run = self::run($record);
        $type = fn (Get $get) => (string) $get('type');
        $unit = fn (Get $get, string $path = 'type') => $get($path) === 'lop' ? 'Days' : 'Amount';

        return [
            ToggleButtons::make('type')->hiddenLabel()->options(self::TYPES)->inline()->required()->live()
                ->afterStateUpdated(function ($set) {
                    $set('salary_component_id', null);
                    $set('reference_period_id', null);
                })->columnSpanFull(),
            Select::make('salary_component_id')->label('Pay item')->placeholder('None')->searchable()->live()
                ->options(fn (Get $get) => RunAdjustments::components($type($get))->pluck('name', 'id')->all())
                ->visible(fn (Get $get) => $type($get) !== 'lop'),
            TextInput::make('name')->label('Name on the payslip')->maxLength(255)
                ->required(fn (Get $get) => $type($get) !== 'lop' && blank($get('salary_component_id')))
                ->visible(fn (Get $get) => $type($get) !== 'lop'),
            Select::make('reference_period_id')->label('For month')->placeholder('None')
                ->options(fn () => PayrollPeriod::query()->where('company_id', $run->company_id)->where('start_date', '<', $run->period->start_date->toDateString())
                    ->orderByDesc('year')->orderByDesc('month')->limit(24)->get()->mapWithKeys(fn (PayrollPeriod $p) => [$p->id => $p->label()])->all())
                ->visible(fn (Get $get) => in_array($type($get), ['arrear', 'recovery'], true)),
            Toggle::make('taxable')->label('Taxable')->inline(false)
                ->visible(fn (Get $get) => in_array($type($get), ['earning', 'arrear'], true) && blank($get('salary_component_id'))),
            $record instanceof PayrollEntry
                ? TextInput::make('amount')->label(fn (Get $get) => $unit($get))->numeric()->minValue(0.01)->required()
                : Repeater::make('people')->hiddenLabel()->columnSpanFull()->minItems(1)->reorderable(false)->addActionLabel('Another amount')
                    ->table([TableColumn::make('Employees')->width('68%'), TableColumn::make('Amount or days')])
                    ->schema([
                        Select::make('employees')->hiddenLabel()->multiple()->required()->searchable()
                            ->getSearchResultsUsing(fn (string $search) => self::people($run, $search))
                            ->getOptionLabelsUsing(fn (array $values) => self::labels(self::population($run)->whereKey($values))),
                        TextInput::make('amount')->hiddenLabel()->numeric()->minValue(0.01)->required(),
                    ]),
            TextInput::make('note')->maxLength(255)->columnSpanFull(),
        ];
    }

    /** @return array<int, float> employee id => amount */
    private static function amounts(Model $record, array $data): array
    {
        if ($record instanceof PayrollEntry) {
            return [(int) $record->employee_id => (float) $data['amount']];
        }
        $amounts = [];
        foreach ($data['people'] ?? [] as $row) {
            foreach ($row['employees'] ?? [] as $id) {
                if (isset($amounts[(int) $id])) {
                    throw new RuntimeException('The same employee is listed twice.');
                }
                $amounts[(int) $id] = (float) $row['amount'];
            }
        }

        return $amounts;
    }

    private static function population(PayrollRun $run): Builder
    {
        return app(PayrollRuns::class)->populationIn((int) $run->company_id, $run->period->start_date, $run->period->end_date);
    }

    /** @return array<int, string> */
    private static function people(PayrollRun $run, string $search): array
    {
        $like = '%'.trim($search).'%';

        return self::labels(self::population($run)->where(fn (Builder $q) => $q->where('employee_code', 'like', $like)
            ->orWhereHas('person', fn (Builder $p) => $p->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like)))->limit(50));
    }

    /** @return array<int, string> */
    private static function labels(Builder $people): array
    {
        return $people->with('person')->orderBy('employee_code')->get()->mapWithKeys(fn (Employee $e) => [$e->id => $e->auditLabel()])->all();
    }
}
