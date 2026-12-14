<?php

namespace App\Filament\Resources\Grievances\RelationManagers;

use App\Domain\Grievance\Models\Grievance;
use App\Domain\Grievance\Models\GrievanceTransition;
use App\Domain\Grievance\Services\Grievances;
use App\Domain\Identity\Models\User;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * HCM programme K (2026-12-14): the case history (status, handler, access, escalation). What a viewer reads is decided
 * by Grievances::historyView(): handlers everything; the employee who raised a non-confidential case the status changes
 * and their times; nobody else (and not the employee on a confidential case).
 */
class HistoryRelationManager extends RelationManager
{
    protected static string $relationship = 'transitions';

    protected static ?string $title = 'Case history';

    /** @var array<int, string>|null user id => name, for the people escalations went to */
    private ?array $told = null;

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $user = auth()->user();

        return $user instanceof User && $ownerRecord instanceof Grievance && app(Grievances::class)->historyView($user, $ownerRecord) !== null;
    }

    public function table(Table $table): Table
    {
        /** @var Grievance $case */
        $case = $this->getOwnerRecord();
        $user = auth()->user();
        $full = app(Grievances::class)->historyView($user, $case) === 'full';

        return $table
            ->modifyQueryUsing(fn (Builder $query) => app(Grievances::class)->constrainHistory($query, $user, $case)->with(['actor', 'fromUser', 'toUser']))
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime(),
                TextColumn::make('kind')->label('Change')->badge()->color(fn (string $state) => $state === 'escalation' ? 'danger' : 'gray')
                    ->formatStateUsing(fn (string $state) => GrievanceTransition::KINDS[$state] ?? $state)->visible($full),
                TextColumn::make('from')->label('From')->state(fn (GrievanceTransition $record) => self::value($record, $record->from_value, $record->fromUser))->placeholder('—'),
                TextColumn::make('to')->label('To')->state(fn (GrievanceTransition $record) => self::value($record, $record->to_value, $record->toUser))->placeholder('—'),
                TextColumn::make('actor.name')->label('By')->visible($full)
                    ->placeholder(fn (GrievanceTransition $record) => match ($record->via) {
                        'system' => 'System', 'anonymous' => 'Anonymous', default => '—'
                    }),
                TextColumn::make('note')->wrap()->placeholder('—')->visible($full),
                TextColumn::make('told')->label('Told')->wrap()->placeholder('—')->visible($full)
                    ->state(fn (GrievanceTransition $record) => $record->kind === 'escalation' ? $this->told($case, $record) : null),
            ])
            ->defaultSort('id')
            ->paginated(false);
    }

    private static function value(GrievanceTransition $record, ?string $value, ?User $user): ?string
    {
        return match ($record->kind) {
            'status' => $value === null ? null : (string) config("humiq.grievance.statuses.{$value}", $value),
            'escalation' => $value === null || $value === '0' ? null : 'Level '.$value,
            default => $user?->name,
        };
    }

    private function told(Grievance $case, GrievanceTransition $record): string
    {
        // Names of everyone the case's escalations went to, read once for the table.
        $this->told ??= User::forCurrentTenant()->whereIn('id', GrievanceTransition::query()->where('grievance_id', $case->id)->where('kind', 'escalation')
            ->pluck('recipient_user_ids')->flatten()->filter()->unique()->all())->pluck('name', 'id')->all();
        $names = array_values(array_filter(array_map(fn ($id) => $this->told[(int) $id] ?? null, (array) $record->recipient_user_ids)));

        return $names === [] ? 'No one' : implode(', ', $names);
    }
}
