<?php

namespace App\Filament\Support;

use App\Domain\Employment\Models\ContractExtension;
use App\Domain\Employment\Models\EmployeeContract;
use App\Domain\Employment\Services\ContractExtensions;
use App\Domain\Letters\Models\LetterTemplate;
use App\Domain\Workflow\Support\RequestWorkflows;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Support\Icons\Heroicon;

/** Fixed-term contracts: "Extend" on a contract, and deciding or calling off an extension. Every action goes through ContractExtensions. */
final class ContractExtensionActions
{
    public static function extend(): Action
    {
        return Action::make('extend')->label('Extend')->icon(Heroicon::OutlinedCalendarDays)
            ->visible(fn (EmployeeContract $record) => app(ContractExtensions::class)->mayExtend(auth()->user(), $record))
            ->modalHeading(fn (EmployeeContract $record) => 'Extend contract '.$record->contract_number)
            ->modalSubmitActionLabel(fn () => app(ContractExtensions::class)->requiresApproval() ? 'Send for approval' : 'Extend')
            ->schema(fn (EmployeeContract $record) => array_filter([
                DatePicker::make('new_end_date')->label('New end date')->native(false)->required()
                    ->minDate($record->end_date?->copy()->addDay()),
                Textarea::make('reason')->label('Reason')->required()->maxLength(500)->rows(2),
                self::letterTemplates() !== [] ? Select::make('letter_template_id')->label('Contract letter')->options(self::letterTemplates())->placeholder('No letter') : null,
            ]))
            ->action(fn (EmployeeContract $record, array $data) => ServiceDeskActions::run(
                fn () => app(ContractExtensions::class)->extend($record, $data['new_end_date'], (string) $data['reason'], auth()->user(),
                    filled($data['letter_template_id'] ?? null) ? (int) $data['letter_template_id'] : null),
                fn (ContractExtension $e) => $e->isPending() ? "Extension {$e->reference()} sent for approval" : 'Contract extended to '.$e->new_end_date->format('d M Y'),
            ));
    }

    /** @return list<Action> */
    public static function decisions(): array
    {
        $decidable = fn (ContractExtension $record) => $record->isPending() && app(ContractExtensions::class)->mayDecide(auth()->user(), $record)
            && RequestWorkflows::inFlight(new ContractExtension, [$record->id]) === [];

        return [
            Action::make('approve')->label('Approve')->icon(Heroicon::OutlinedCheck)->color('success')->visible($decidable)
                ->requiresConfirmation()->modalHeading(fn (ContractExtension $record) => 'Approve '.$record->reference())
                ->action(fn (ContractExtension $record) => ServiceDeskActions::run(fn () => app(ContractExtensions::class)->approve($record, auth()->user()),
                    fn (ContractExtension $e) => 'Contract extended to '.$e->new_end_date->format('d M Y'))),
            Action::make('reject')->label('Reject')->icon(Heroicon::OutlinedXMark)->color('danger')->visible($decidable)
                ->schema([Textarea::make('note')->label('Reason')->required()->maxLength(1000)->rows(2)])
                ->action(fn (ContractExtension $record, array $data) => ServiceDeskActions::run(fn () => app(ContractExtensions::class)->reject($record, auth()->user(), $data['note']),
                    'Extension rejected')),
            Action::make('cancel')->label('Call off')->icon(Heroicon::OutlinedArrowUturnLeft)->color('gray')
                ->visible(fn (ContractExtension $record) => $record->isPending() && (int) $record->requested_by === (int) auth()->id())
                ->requiresConfirmation()
                ->action(fn (ContractExtension $record) => ServiceDeskActions::run(fn () => app(ContractExtensions::class)->cancel($record, auth()->user()), 'Extension called off')),
        ];
    }

    /** @return array<int, string> active contract letter templates */
    private static function letterTemplates(): array
    {
        return LetterTemplate::query()->where('status', 'active')->where('type', 'contract')->orderBy('name')->pluck('name', 'id')->all();
    }
}
