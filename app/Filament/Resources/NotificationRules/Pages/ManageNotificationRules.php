<?php

namespace App\Filament\Resources\NotificationRules\Pages;

use App\Domain\Notifications\Models\NotificationRule;
use App\Filament\Resources\NotificationRules\NotificationRuleResource;
use App\Filament\Support\NotificationSetupActions;
use App\Filament\Support\Pages\PeopleManageRecords;

class ManageNotificationRules extends PeopleManageRecords
{
    protected static string $resource = NotificationRuleResource::class;

    protected function getHeaderActions(): array
    {
        return [NotificationSetupActions::create(NotificationRule::class)->modalWidth('4xl')];
    }
}
