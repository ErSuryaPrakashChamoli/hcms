<?php

namespace App\Filament\Resources\PayrollRuns;

use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Services\PayrollPayments;
use App\Filament\RelationManagers\AuditHistoryRelationManager;
use App\Filament\Resources\PayrollRuns\Pages\ListPayrollRuns;
use App\Filament\Resources\PayrollRuns\Pages\ViewPayrollRun;
use App\Filament\Resources\PayrollRuns\RelationManagers\EntriesRelationManager;
use App\Filament\Resources\PayrollRuns\RelationManagers\PaymentsRelationManager;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/** Payroll runs (§31). */
class PayrollRunResource extends Resource
{
    protected static ?string $model = PayrollRun::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    protected static string|UnitEnum|null $navigationGroup = 'Payroll';

    protected static ?string $navigationLabel = 'Payroll runs';

    protected static ?int $navigationSort = 10;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['period', 'company', 'creator', 'approver']);
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            'draft' => 'gray', 'calculated' => 'info', 'validated' => 'warning', 'approved' => 'primary', 'finalized', 'paid' => 'success', default => 'gray',
        };
    }

    /** @return array{0: string, 1: string} where the run stands, for the header of its page and of Run payroll: words, tone */
    public static function standing(?PayrollRun $run): array
    {
        return match ($run?->status) {
            null => ['Not started', 'idle'],
            'draft' => ['Draft', 'idle'],
            'calculated' => ['Calculated', 'now'],
            'validated' => ['Waiting for approval', 'warn'],
            'approved' => ['Approved', 'ok'],
            'paid' => ['Paid', 'ok'],
            default => ['Closed', 'ok'],
        };
    }

    /** Who did what and when; the month, its status and its money are in the header (RunCockpit). */
    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Run details')->columnSpanFull()->columns(['default' => 1, 'sm' => 2, 'lg' => 4])->schema([
                TextEntry::make('period.dates')->label('Covers')->state(fn (PayrollRun $record) => $record->period->rangeLabel()),
                TextEntry::make('creator.name')->label('Prepared by')->placeholder('—'),
                TextEntry::make('calculated_at')->label('Calculated')->dateTime()->placeholder('—'),
                TextEntry::make('exception_count')->label('Employees with exceptions')->badge()->color(fn ($state) => $state > 0 ? 'warning' : 'success'),
                TextEntry::make('approver.name')->label('Approved by')->placeholder('—'),
                TextEntry::make('finalized_at')->label('Closed')->dateTime()->placeholder('—'),
                TextEntry::make('paid_at')->label('Paid')->dateTime()->placeholder('—'),
                // Salary payment reconciliation: "3 of 5 paid · 1 failed".
                TextEntry::make('payments')->label('Payments')->state(fn (PayrollRun $record) => app(PayrollPayments::class)->label($record))
                    ->badge()->color(fn (PayrollRun $record) => ($s = app(PayrollPayments::class)->summary($record))['failed'] + $s['returned'] > 0 ? 'danger' : ($s['paid'] === $s['total'] ? 'success' : 'warning'))
                    ->visible(fn (PayrollRun $record) => $record->isLocked())->placeholder('—'),
                TextEntry::make('notes')->placeholder('—')->columnSpanFull(),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('period.start_date')->label('Period')->formatStateUsing(fn ($state, PayrollRun $record) => $record->period->label())->sortable(),
                TextColumn::make('company.name')->label('Company')->sortable(),
                TextColumn::make('status')->badge()->color(fn (string $state) => self::statusColor($state))->formatStateUsing(fn (string $state) => config("humiq.payroll.run_statuses.{$state}", $state)),
                TextColumn::make('totals.employees')->label('Employees')->placeholder('—'),
                TextColumn::make('totals.net')->label('Net pay')->numeric(2)->placeholder('—'),
                TextColumn::make('exception_count')->label('Exceptions')->badge()->color(fn ($state) => $state > 0 ? 'warning' : 'gray'),
                TextColumn::make('creator.name')->label('Prepared by')->placeholder('—')->toggleable(),
                TextColumn::make('finalized_at')->dateTime()->placeholder('—')->toggleable(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([SelectFilter::make('status')->options(config('humiq.payroll.run_statuses'))])
            ->recordActions([ViewAction::make()]);
    }

    public static function getRelations(): array
    {
        return [EntriesRelationManager::class, PaymentsRelationManager::class, AuditHistoryRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPayrollRuns::route('/'),
            'view' => ViewPayrollRun::route('/{record}'),
        ];
    }
}
