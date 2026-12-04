<?php

namespace App\Filament\Resources\PublishedDocuments\Pages;

use App\Filament\Resources\PublishedDocuments\PublishedDocumentResource;
use App\Filament\Support\DocumentShareActions;
use App\Filament\Support\Pages\PeopleListRecords;

class ListPublishedDocuments extends PeopleListRecords
{
    protected static string $resource = PublishedDocumentResource::class;

    protected function getHeaderActions(): array
    {
        return [DocumentShareActions::share()];
    }
}
