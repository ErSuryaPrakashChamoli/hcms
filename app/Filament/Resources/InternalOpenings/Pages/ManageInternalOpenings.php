<?php

namespace App\Filament\Resources\InternalOpenings\Pages;

use App\Filament\Resources\InternalOpenings\InternalOpeningResource;
use App\Filament\Support\Pages\PeopleManageRecords;

class ManageInternalOpenings extends PeopleManageRecords
{
    protected static string $resource = InternalOpeningResource::class;

    protected function getHeaderActions(): array
    {
        return InternalOpeningResource::headerActions();
    }
}
