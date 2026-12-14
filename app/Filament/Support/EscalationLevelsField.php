<?php

namespace App\Filament\Support;

use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\PermissionRegistry;
use App\Domain\Notifications\Services\Notifier;
use App\Domain\ServiceDesk\Support\EscalationLadder;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Str;

/**
 * HCM programme K (2026-12-14): the escalation levels of a grievance category or an SLA policy (EscalationLadder). The
 * model checks them again when saved.
 */
final class EscalationLevelsField
{
    /** @param  list<string>  $permissionModules  the permission modules offered for "Permission holders" (e.g. grievance) */
    public static function make(array $permissionModules): Repeater
    {
        return Repeater::make('escalation_levels')->label('Escalation levels')->defaultItems(0)->maxItems(EscalationLadder::MAX_LEVELS)
            ->addActionLabel('Add a level')->reorderable(false)->collapsible()->columns(2)
            ->itemLabel(fn (array $state): string => (EscalationLadder::TRIGGERS[$state['trigger'] ?? ''] ?? 'Level').((int) ($state['after_hours'] ?? 0) > 0 ? ' + '.(int) $state['after_hours'].' h' : ''))
            ->schema([
                Select::make('trigger')->label('When')->options(EscalationLadder::TRIGGERS)->default('resolution')->required(),
                TextInput::make('after_hours')->label('Hours after')->numeric()->integer()->minValue(0)->maxValue(EscalationLadder::MAX_HOURS)->default(0)->suffix('h')->required(),
                CheckboxList::make('notify')->label('Tell')->options(EscalationLadder::NOTIFY)->columns(2)->columnSpanFull(),
                Select::make('user_ids')->label('People')->multiple()->searchable()
                    ->options(fn () => User::forCurrentTenant()->where('status', UserStatus::Active->value)->orderBy('name')->pluck('name', 'id')->all()),
                Select::make('role_ids')->label('Roles')->multiple()->options(fn () => Role::query()->orderBy('name')->pluck('name', 'id')->all()),
                Select::make('permission')->label('Permission holders')->searchable()
                    ->options(fn () => collect(app(PermissionRegistry::class)->catalogue())->filter(fn (string $label, string $key) => Str::startsWith($key, array_map(fn (string $m) => $m.'.', $permissionModules)))->all()),
                CheckboxList::make('channels')->label('Send by')->options(fn () => Notifier::channelOptions())->default(['in_app'])->columns(3)->columnSpanFull(),
            ]);
    }
}
