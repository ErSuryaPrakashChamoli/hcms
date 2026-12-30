<?php

namespace App\Filament\Support;

use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Employment\Models\EmploymentChangeRequest;
use App\Domain\Employment\Models\WorkforceReason;
use App\Domain\Employment\Services\EmploymentChanges;
use App\Filament\Support\Review\Outcome;
use App\Support\Money\IndianNumber;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * HCM programme (capability row B): "Request change" on My team (a line manager, for a direct report) and on the Employee
 * 360 (HR): a promotion, a transfer or a reporting-manager change, asked for from a date and applied only once approved.
 * Shown only to those EmploymentChanges lets ask; the service checks again on saving.
 */
final class EmploymentChangeActions
{
    /** What a transfer asked for here may change (the transfer policy may allow fewer). */
    private const TRANSFER_DIMENSIONS = ['location_id', 'business_unit_id', 'division_id', 'department_id', 'team_id', 'cost_centre_id'];

    private const KINDS = ['promotion' => 'Promotion', 'transfer' => 'Transfer', 'manager_change' => 'Manager change'];

    public static function request(): Action
    {
        $is = fn (string $kind) => fn (Get $get) => $get('kind') === $kind;

        return Action::make('requestEmploymentChange')
            ->label('Request change')
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->visible(fn (Employee $record) => auth()->user() !== null && app(EmploymentChanges::class)->initiator(auth()->user(), $record) !== null)
            ->modalHeading(fn (Employee $record) => 'Request a change for '.$record->loadMissing('person')->display_name)
            ->modalSubmitActionLabel('Send request')
            ->fillForm(fn () => ['kind' => 'promotion', 'effective_date' => now()->addDay()->toDateString(), 'pay_mode' => 'none'])
            ->steps([
                Step::make('Change')->schema([
                    Radio::make('kind')->label('Change')->options(self::KINDS)->required()->live(),
                    DatePicker::make('effective_date')->label('Effective from')->native(false)->required()->live(),
                ]),
                Step::make('Details')->schema([
                    Grid::make(3)->schema(self::dimensionFields('promotion', EmploymentChanges::MANAGER_DIMENSIONS))->visible($is('promotion')),
                    Grid::make(3)->schema(self::dimensionFields('transfer', self::TRANSFER_DIMENSIONS))->visible($is('transfer')),
                    Select::make('new_manager_id')->label('New reporting manager')->searchable()->live()
                        ->options(fn (Employee $record) => self::managerOptions($record))
                        ->placeholder(fn (Get $get) => $get('kind') === 'manager_change' ? null : 'Unchanged')
                        ->required(fn (Get $get) => $get('kind') === 'manager_change'),
                    Select::make('workforce_reason_id')->label('Transfer reason')->native(false)->visible($is('transfer'))
                        ->options(fn () => WorkforceReason::query()->ofKind('transfer')->orderBy('name')->pluck('name', 'id')->all()),
                ]),
                Step::make('Pay')->visible($is('promotion'))->schema([
                    Radio::make('pay_mode')->label('Pay')->options(['none' => 'No change', 'percent' => 'Increase by a percentage', 'amount' => 'New annual CTC'])->required()->live(),
                    TextInput::make('increase_percent')->label('Increase (%)')->numeric()->minValue(0.01)->maxValue(1000)
                        ->visible(fn (Get $get) => $get('pay_mode') === 'percent')->required(fn (Get $get) => $get('pay_mode') === 'percent'),
                    TextInput::make('ctc_annual')->label('New annual CTC')->numeric()->minValue(1)
                        ->visible(fn (Get $get) => $get('pay_mode') === 'amount')->required(fn (Get $get) => $get('pay_mode') === 'amount'),
                ]),
                Step::make('Review')->schema([
                    Text::make(fn (Get $get, Employee $record) => self::review($get, $record))->columnSpanFull(),
                    Textarea::make('reason')->label('Reason')->required()->maxLength(1000)->rows(2),
                ]),
            ])
            ->action(function (Employee $record, array $data) {
                $service = app(EmploymentChanges::class);
                $common = ['effective_date' => $data['effective_date'] ?? null, 'new_manager_id' => $data['new_manager_id'] ?? null, 'reason' => $data['reason'] ?? null];
                ServiceDeskActions::run(
                    fn () => match ($data['kind'] ?? null) {
                        'promotion' => $service->requestPromotion($record, $common + ['changes' => (array) ($data['promotion'] ?? []), 'pay' => self::pay($data)], auth()->user()),
                        'manager_change' => $service->requestManagerChange($record, $common, auth()->user()),
                        'transfer' => $service->requestTransfer($record, $common + ['changes' => (array) ($data['transfer'] ?? []), 'workforce_reason_id' => $data['workforce_reason_id'] ?? null], auth()->user()),
                        default => throw new RuntimeException('Choose the change.'),
                    },
                    function (Model $request) {
                        if ($request instanceof EmploymentChangeRequest) {
                            PlacementActions::requirementWarnings($request->requirementWarnings);

                            return $request->kindLabel().($request->status === 'approved' ? ' applied' : ' sent for approval').' · '.$request->reference();
                        }

                        return 'Transfer sent for approval';
                    },
                );
            });
    }

    /** @return list<Select> */
    private static function dimensionFields(string $prefix, array $columns): array
    {
        return array_map(function (string $column) use ($prefix) {
            [$relation, $label] = EmployeePosition::DIMENSIONS[$column];
            $model = (new EmployeePosition)->{$relation}()->getRelated();

            return Select::make("{$prefix}.{$column}")->label($label)->searchable()->placeholder('Unchanged')->live()
                ->options(fn () => $model->newQuery()->orderBy('name')->limit(500)->pluck('name', 'id')->all());
        }, $columns);
    }

    /** @return array<int, string> current employees the requester reaches, but the employee */
    private static function managerOptions(Employee $record): array
    {
        return Employee::query()->with('person')->employed()->whereKeyNot($record->id)->limit(1000)->get()
            ->sortBy(fn (Employee $e) => $e->person?->display_name)
            ->mapWithKeys(fn (Employee $e) => [$e->id => $e->auditLabel()])->all();
    }

    /** @return array{ctc_mode: string, increase_percent?: mixed, ctc_annual?: mixed}|null */
    private static function pay(array $data): ?array
    {
        return match ($data['pay_mode'] ?? 'none') {
            'percent' => ['ctc_mode' => 'percent', 'increase_percent' => $data['increase_percent'] ?? null],
            'amount' => ['ctc_mode' => 'amount', 'ctc_annual' => $data['ctc_annual'] ?? null],
            default => null,
        };
    }

    /** Every detail entered, then what sending it does. */
    private static function review(Get $get, Employee $record): Outcome
    {
        $kind = (string) $get('kind');
        $record->loadMissing(['person', 'currentPosition', 'currentManager.manager.person']);
        $current = $record->currentPosition;
        $service = app(EmploymentChanges::class);
        // As EmploymentChanges routes it when no workflow takes it: HR's own promotion or manager change may apply at once.
        $direct = $kind !== 'transfer' && $service->withoutWorkflow() === 'direct_for_hr' && $service->initiator(auth()->user(), $record) === 'hr';
        $outcome = Outcome::make('What happens when you send it')
            ->headline((self::KINDS[$kind] ?? 'Change').' for '.$record->display_name, filled($get('effective_date')) ? 'From '.Carbon::parse($get('effective_date'))->format('d M Y') : null)
            ->status($direct ? 'clear' : 'pending', $direct ? 'Applied at once' : 'Waits for approval');

        $columns = match ($kind) {
            'promotion' => EmploymentChanges::MANAGER_DIMENSIONS,
            'transfer' => self::TRANSFER_DIMENSIONS,
            default => [],
        };
        foreach ($columns as $column) {
            $to = $get("{$kind}.{$column}");
            if (blank($to)) {
                continue;
            }
            [$relation, $label] = EmployeePosition::DIMENSIONS[$column];
            $related = (new EmployeePosition)->{$relation}()->getRelated();
            $outcome->change($label, $current?->getAttribute($column) ? $related->newQuery()->whereKey($current->getAttribute($column))->value('name') : null, $related->newQuery()->whereKey($to)->value('name'));
        }
        if (filled($get('new_manager_id'))) {
            $outcome->change('Reporting manager', $record->currentManager?->manager?->display_name, Employee::query()->with('person')->find($get('new_manager_id'))?->display_name);
        }
        if ($kind === 'transfer' && filled($get('workforce_reason_id'))) {
            $outcome->fact('Transfer reason', WorkforceReason::query()->whereKey($get('workforce_reason_id'))->value('name'));
        }
        if ($kind === 'promotion') {
            $outcome->fact('Pay', match ($get('pay_mode')) {
                'percent' => filled($get('increase_percent')) ? '+'.$get('increase_percent').'%' : null,
                'amount' => filled($get('ctc_annual')) ? IndianNumber::format((float) $get('ctc_annual'), 2).' a year' : null,
                default => 'No change',
            });
        }

        return $outcome
            ->note($direct ? null : 'Nothing changes until it is approved.', 'keep')
            ->note($kind === 'promotion' && in_array($get('pay_mode'), ['percent', 'amount'], true) ? 'The pay change then goes through compensation review.' : null, 'money');
    }
}
