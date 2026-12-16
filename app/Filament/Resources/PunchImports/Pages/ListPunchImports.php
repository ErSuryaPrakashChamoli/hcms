<?php

namespace App\Filament\Resources\PunchImports\Pages;

use App\Domain\Attendance\Imports\PunchImports;
use App\Filament\Resources\PunchImports\PunchImportResource;
use App\Filament\Support\ImportActions;
use App\Filament\Support\Pages\PeopleListRecords;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Support\Icons\Heroicon;

class ListPunchImports extends PeopleListRecords
{
    protected static string $resource = PunchImportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ImportActions::formatAction(PunchImports::TYPE),
            Action::make('downloadTemplate')
                ->label('Download sample file')
                ->icon(Heroicon::OutlinedTableCells)
                ->color('gray')
                ->action(fn () => response()->streamDownload(fn () => print (app(PunchImports::class)->template()), 'punch-import-template.csv', ['Content-Type' => 'text/csv'])),
            CreateAction::make()
                // Owner, 2026-12-16: an approver of these uploads approves them; another person uploads.
                ->disabled(fn () => ImportActions::uploadRefusal(PunchImports::TYPE) !== null)->tooltip(fn () => ImportActions::uploadRefusal(PunchImports::TYPE))
                ->label('Upload punches CSV')
                ->modalWidth('4xl')->modalSubmitActionLabel('Upload and continue')->createAnother(false)->modalContentFooter(null)
                ->modalHeading('Upload a raw punch file')
                ->schema([ImportActions::fileField(), ImportActions::formatSection(PunchImports::TYPE)])
                ->using(fn (array $data, CreateAction $action) => ImportActions::keep($action, fn () => app(PunchImports::class)->register($data['file'], ImportActions::originalName($data), auth()->user())))
                ->successRedirectUrl(fn ($record) => PunchImportResource::getUrl('view', ['record' => $record])),
        ];
    }
}
