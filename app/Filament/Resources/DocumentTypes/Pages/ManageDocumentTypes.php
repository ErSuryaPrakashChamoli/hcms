<?php

namespace App\Filament\Resources\DocumentTypes\Pages;

use App\Domain\Documents\Services\DocumentRetention;
use App\Filament\Resources\DocumentTypes\DocumentTypeResource;
use App\Filament\Support\Pages\PeopleManageRecords;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Support\Icons\Heroicon;

class ManageDocumentTypes extends PeopleManageRecords
{
    protected static string $resource = DocumentTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Documents governance: what the retention rules reach today, per type (counts only).
            Action::make('retentionPreview')->label('Retention')->icon(Heroicon::OutlinedArchiveBox)->color('gray')
                ->visible(fn () => auth()->user()?->can('document.types') ?? false)
                ->modalHeading('Retention today')->modalSubmitAction(false)->modalCancelActionLabel('Close')
                ->modalContent(fn () => view('filament.documents.retention-preview', [
                    'enabled' => app(DocumentRetention::class)->enabled(),
                    'rows' => app(DocumentRetention::class)->preview(),
                ])),
            CreateAction::make(),
        ];
    }
}
