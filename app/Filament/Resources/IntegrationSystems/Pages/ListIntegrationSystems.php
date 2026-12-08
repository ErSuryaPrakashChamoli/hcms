<?php

namespace App\Filament\Resources\IntegrationSystems\Pages;

use App\Filament\Pages\ConnectRecruitmentSystem;
use App\Filament\Resources\IntegrationSystems\IntegrationSystemResource;
use App\Filament\Support\Pages\PeopleListRecords;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;

class ListIntegrationSystems extends PeopleListRecords
{
    protected static string $resource = IntegrationSystemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // RMS integration: the guided connection for a recruitment system (API key, secrets and receiver in one go).
            Action::make('connectRecruitment')->label('Connect a recruitment system')->icon('heroicon-m-user-plus')
                ->visible(fn () => ConnectRecruitmentSystem::canAccess())->url(fn () => ConnectRecruitmentSystem::getUrl()),
            CreateAction::make(),
        ];
    }
}
