<?php

namespace App\Filament\Resources\NotificationTemplates\Pages;

use App\Domain\Notifications\Models\NotificationTemplate;
use App\Filament\Resources\NotificationTemplates\NotificationTemplateResource;
use App\Filament\Support\NotificationSetupActions;
use App\Filament\Support\Pages\PeopleManageRecords;

class ManageNotificationTemplates extends PeopleManageRecords
{
    protected static string $resource = NotificationTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [NotificationSetupActions::create(NotificationTemplate::class)->modalWidth('3xl')];
    }
}
