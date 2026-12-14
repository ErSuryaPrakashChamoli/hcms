<?php

namespace App\Filament\Support;

use App\Domain\Assets\Models\Asset;
use App\Domain\Assets\Models\AssetAssignment;
use App\Domain\Assets\Models\AssetLiability;
use App\Domain\Assets\Services\AssetLiabilities;
use App\Domain\Employment\Models\Employee;
use App\Http\Controllers\ParityFileController;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;

/**
 * Matrix row L: asset loss and damage charges — "Record charge" on the asset page, and on each charge (the asset's and the
 * exit case's lists) assess, recovered directly, waive, evidence. Each forwards to AssetLiabilities, which checks again.
 */
final class AssetLiabilityActions
{
    /** Header action of the asset page: a charge for someone who held the asset (lost, or returned damaged). */
    public static function record(): Action
    {
        return Action::make('recordCharge')->label('Record charge')->icon(Heroicon::OutlinedReceiptPercent)->color('warning')
            ->visible(fn (Asset $record) => auth()->user()->can('asset.liability') && $record->assignments()->exists())
            ->schema([
                Section::make('Charge')->schema([
                    Select::make('employee_id')->label('Employee')->required()->native(false)
                        ->options(fn (Asset $record) => self::holders($record))->default(fn (Asset $record) => array_key_first(self::holders($record))),
                    Radio::make('kind')->label('Asset was')->required()->options(AssetLiability::KINDS)->default(fn (Asset $record) => $record->status === 'lost' ? 'lost' : 'damaged'),
                    TextInput::make('amount')->label('Amount charged')->required()->numeric()->minValue(0.01)->maxValue(AssetLiabilities::MAX_AMOUNT)->step(0.01),
                    Textarea::make('reason')->label('Reason')->required()->rows(2)->maxLength(2000),
                ]),
                Section::make('Evidence')->schema([self::evidenceUpload(false)]),
            ])
            ->action(fn (Asset $record, array $data) => ServiceDeskActions::run(
                fn () => app(AssetLiabilities::class)->record($record, Employee::query()->findOrFail($data['employee_id']), (string) $data['kind'], $data['amount'] ?? null, $data['reason'] ?? null,
                    auth()->user(), filled($data['file'] ?? null) ? (string) $data['file'] : null, $data['file_name'] ?? null),
                fn (AssetLiability $l) => 'Charge '.$l->reference().' recorded'));
    }

    /** @return list<Action> row actions of a charge */
    public static function forLiability(): array
    {
        $acts = fn (AssetLiability $record) => app(AssetLiabilities::class)->mayAct(auth()->user(), (int) $record->employee_id);

        return [
            Action::make('assessCharge')->label(fn (AssetLiability $record) => $record->status === 'pending' ? 'Assess' : 'Change amount')->icon(Heroicon::OutlinedCalculator)->color('primary')
                ->visible(fn (AssetLiability $record) => $record->isUnresolved() && $acts($record))
                ->schema([
                    TextInput::make('amount')->label('Amount charged')->required()->numeric()->minValue(0.01)->maxValue(AssetLiabilities::MAX_AMOUNT)->step(0.01)
                        ->default(fn (AssetLiability $record) => $record->amount),
                    Textarea::make('reason')->label('Reason')->required()->rows(2)->maxLength(2000)->default(fn (AssetLiability $record) => $record->reason),
                    self::evidenceUpload(false),
                ])
                ->action(fn (AssetLiability $record, array $data) => ServiceDeskActions::run(
                    fn () => app(AssetLiabilities::class)->assess($record, $data['amount'] ?? null, $data['reason'] ?? null, auth()->user(), filled($data['file'] ?? null) ? (string) $data['file'] : null, $data['file_name'] ?? null),
                    'Charge assessed')),
            Action::make('recoveredCharge')->label('Recovered directly')->icon(Heroicon::OutlinedBanknotes)->color('success')
                ->visible(fn (AssetLiability $record) => $record->status === 'open' && $acts($record))
                ->requiresConfirmation()
                ->schema([TextInput::make('reference')->label('Payment reference')->required()->maxLength(1000)])
                ->action(fn (AssetLiability $record, array $data) => ServiceDeskActions::run(fn () => app(AssetLiabilities::class)->markRecovered($record, $data['reference'] ?? null, auth()->user()), 'Charge recovered')),
            Action::make('waiveCharge')->label('Waive')->icon(Heroicon::OutlinedNoSymbol)->color('danger')
                ->visible(fn (AssetLiability $record) => $record->isUnresolved() && $acts($record))
                ->requiresConfirmation()
                ->schema([Textarea::make('reason')->label('Reason')->required()->rows(2)->maxLength(1000)])
                ->action(fn (AssetLiability $record, array $data) => ServiceDeskActions::run(fn () => app(AssetLiabilities::class)->waive($record, $data['reason'] ?? null, auth()->user()), 'Charge waived')),
            Action::make('chargeEvidence')->label(fn (AssetLiability $record) => $record->evidence_path ? 'Replace evidence' : 'Attach evidence')->icon(Heroicon::OutlinedPaperClip)->color('gray')
                ->visible(fn (AssetLiability $record) => $record->isUnresolved() && $acts($record))
                ->schema([self::evidenceUpload(true)])
                ->action(fn (AssetLiability $record, array $data) => ServiceDeskActions::run(fn () => app(AssetLiabilities::class)->attachEvidence($record, (string) $data['file'], $data['file_name'] ?? null, auth()->user()), 'Evidence attached')),
            Action::make('downloadChargeEvidence')->label('Evidence')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
                ->visible(fn (AssetLiability $record) => filled($record->evidence_path) && auth()->user()->can('view', $record))
                ->url(fn (AssetLiability $record) => ParityFileController::url('asset-liability', $record, 0))->openUrlInNewTab(),
        ];
    }

    /** @return array<int, string> employees who held the asset, the current or latest custodian first */
    public static function holders(Asset $asset): array
    {
        return AssetAssignment::query()->with('employee.person')->where('asset_id', $asset->id)->orderByDesc('assigned_on')->orderByDesc('id')->get()
            ->filter(fn (AssetAssignment $a) => $a->employee !== null)
            ->mapWithKeys(fn (AssetAssignment $a) => [$a->employee_id => trim($a->employee->employee_code.' · '.$a->employee->person?->full_name, ' ·')])->all();
    }

    private static function evidenceUpload(bool $required): FileUpload
    {
        return FileUpload::make('file')->label('Evidence file')->required($required)->disk(config('humiq.documents.disk', 'local'))->directory(AssetLiabilities::UPLOAD_DIRECTORY)
            ->visibility('private')->acceptedFileTypes(['image/jpeg', 'image/png', 'application/pdf'])->maxSize((int) config('humiq.documents.max_kb', 10240))->storeFileNamesIn('file_name');
    }
}
