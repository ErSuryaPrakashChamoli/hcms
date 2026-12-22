<?php

namespace App\Filament\Resources\InternalApplications;

use App\Domain\Career\Models\InternalApplication;
use App\Domain\Career\Services\InternalApplications;
use App\Domain\Career\Services\InternalMobilityAccess;
use App\Domain\Employment\Models\WorkforceReason;
use App\Domain\Identity\Scopes\AccessScope;
use App\Filament\Resources\InternalApplications\Pages\ManageInternalApplications;
use App\Filament\Support\TalentActions;
use App\Support\Tenancy\ViewerClock;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Capability matrix row J: applications to internal openings, for the people who run the opening (HR in scope, the hiring
 * manager) and, while the organisation setting allows it, the employee's own manager (read only). Confidential: the query
 * is InternalMobilityAccess::visibleApplications, never the tenant's applications. Moves go through InternalApplications.
 */
class InternalApplicationResource extends Resource
{
    protected static ?string $model = InternalApplication::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxStack;

    protected static string|UnitEnum|null $navigationGroup = 'Talent';

    protected static ?string $navigationLabel = 'Internal applications';

    protected static ?string $modelLabel = 'internal application';

    protected static ?int $navigationSort = 71;

    public static function canViewAny(): bool
    {
        $user = auth()->user();
        if ($user === null) {
            return false;
        }

        return $user->hasPermission('career.openings') || $user->hasPermission('career.openings_hire')
            || ($user->hasPermission('career.team') && app(InternalMobilityAccess::class)->managerInformed());
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        $user = auth()->user();

        return $user === null ? InternalApplication::query()->whereRaw('1 = 0') : app(InternalMobilityAccess::class)->visibleApplications($user);
    }

    public static function table(Table $table): Table
    {
        $decides = fn (InternalApplication $record, ManageInternalApplications $livewire) => $livewire->decides($record);

        return $table
            ->modifyQueryUsing(fn (Builder $query, ManageInternalApplications $livewire) => $query
                ->with(['opening' => fn ($q) => $q->withoutGlobalScope(AccessScope::class), 'employee' => fn ($q) => $q->withoutGlobalScope(AccessScope::class)->with('person')])
                ->when($livewire->opening, fn (Builder $q, $opening) => $q->where('internal_applications.internal_opening_id', (int) $opening))
                ->when($livewire->myEmployeeId(), fn (Builder $q, int $me) => $q->where('internal_applications.employee_id', '!=', $me)))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('opening.title')->label('Opening')->wrap(),
                TextColumn::make('employee_label')->label('Employee')
                    ->state(fn (InternalApplication $record) => $record->employee ? $record->employee->employee_code.' · '.$record->employee->person?->full_name : '—'),
                TextColumn::make('applied_at')->label('Applied')->date(timezone: fn () => ViewerClock::zone()),
                TextColumn::make('status')->badge()->formatStateUsing(fn (string $state) => InternalApplication::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        'selected' => 'success', 'shortlisted', 'interview' => 'info', 'rejected' => 'danger', default => 'gray'
                    }),
                TextColumn::make('transfer_request_id')->label('Transfer')->formatStateUsing(fn ($state) => $state ? 'Requested' : null)->placeholder('—'),
            ])
            ->filters([SelectFilter::make('status')->options(InternalApplication::STATUSES)])
            ->recordActions([
                Action::make('details')->label('Details')->icon(Heroicon::OutlinedEye)->color('gray')->modalSubmitAction(false)
                    ->schema(fn (InternalApplication $record) => [
                        TextEntry::make('note')->label('Note')->state($record->note ?: '—'),
                        TextEntry::make('status_note')->label('Last decision note')->state($record->status_note ?: '—'),
                        TextEntry::make('status_changed_at')->label('Last change')->state($record->status_changed_at?->toDateTimeString() ?? '—'),
                    ]),
                Action::make('move')->label('Move')->icon(Heroicon::OutlinedArrowRight)
                    ->visible(fn (InternalApplication $record, ManageInternalApplications $livewire) => array_intersect(InternalApplication::TRANSITIONS[$record->status] ?? [], InternalApplication::DECISIONS) !== [] && $decides($record, $livewire))
                    ->schema(fn (InternalApplication $record) => [
                        Select::make('to')->label('Move to')->live()->required()
                            ->options(collect(InternalApplication::TRANSITIONS[$record->status] ?? [])->intersect(InternalApplication::DECISIONS)->mapWithKeys(fn ($s) => [$s => InternalApplication::STATUSES[$s]])->all()),
                        Textarea::make('note')->label('Note')->maxLength(1000)->required(fn (Get $get) => $get('to') === 'rejected'),
                    ])
                    ->action(fn (InternalApplication $record, array $data) => TalentActions::run(fn () => app(InternalApplications::class)->move($record, (string) $data['to'], $data['note'] ?? null, auth()->user()),
                        fn (InternalApplication $a) => 'Moved to '.strtolower(InternalApplication::STATUSES[$a->status]))),
                Action::make('transfer')->label('Start transfer')->icon(Heroicon::OutlinedArrowsRightLeft)->color('success')
                    ->visible(fn (InternalApplication $record, ManageInternalApplications $livewire) => $record->status === 'selected' && $record->transfer_request_id === null && $decides($record, $livewire))
                    ->schema(fn (InternalApplication $record) => [
                        DatePicker::make('effective_date')->label('Effective from')->default(fn () => now()->toDateString())->required(),
                        Select::make('workforce_reason_id')->label('Reason')->options(fn () => WorkforceReason::query()->ofKind('transfer')->pluck('name', 'id')->all()),
                        Toggle::make('report_to_hiring_manager')->label('Reports to the hiring manager')->default(true)->visible($record->opening?->hiring_manager_id !== null),
                        Textarea::make('note')->maxLength(1000),
                    ])
                    ->action(fn (InternalApplication $record, array $data) => TalentActions::run(fn () => app(InternalApplications::class)->startTransfer($record, (string) $data['effective_date'],
                        filled($data['workforce_reason_id'] ?? null) ? (int) $data['workforce_reason_id'] : null, $data['note'] ?? null, auth()->user(), (bool) ($data['report_to_hiring_manager'] ?? false)), 'Transfer requested')),
            ])
            ->emptyStateHeading('No applications');
    }

    public static function getPages(): array
    {
        return ['index' => ManageInternalApplications::route('/')];
    }
}
