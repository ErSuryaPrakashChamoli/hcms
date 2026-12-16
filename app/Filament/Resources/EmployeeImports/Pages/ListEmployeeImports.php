<?php

namespace App\Filament\Resources\EmployeeImports\Pages;

use App\Domain\Employment\Enums\ImportMode;
use App\Domain\Employment\Imports\EmployeeImport;
use App\Domain\Employment\Imports\EmployeeImports;
use App\Filament\Resources\EmployeeImports\EmployeeImportResource;
use App\Filament\Support\ImportActions;
use App\Filament\Support\Pages\PeopleListRecords;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Support\Icons\Heroicon;

class ListEmployeeImports extends PeopleListRecords
{
    protected static string $resource = EmployeeImportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ImportActions::formatAction('employees'),
            Action::make('downloadTemplate')
                ->label('Download sample file')
                ->icon(Heroicon::OutlinedTableCells)
                ->color('gray')
                ->visible(fn () => auth()->user()->can('create', EmployeeImport::class))
                ->action(function () {
                    $csv = app(EmployeeImports::class)->template();

                    return response()->streamDownload(fn () => print ($csv), 'employee-import-template.csv', ['Content-Type' => 'text/csv']);
                }),
            CreateAction::make()
                // Owner, 2026-12-16: an approver of these uploads approves them; another person uploads.
                ->disabled(fn () => ImportActions::uploadRefusal('employees') !== null)->tooltip(fn () => ImportActions::uploadRefusal('employees'))
                ->label('Upload CSV')
                ->modalWidth('4xl')->modalSubmitActionLabel('Upload and continue')->createAnother(false)->modalContentFooter(null)
                ->modalHeading('Upload an employee file')
                ->schema([
                    ImportActions::fileField(),
                    ImportActions::modeField(EmployeeImports::MODES),
                    ImportActions::formatSection('employees'),
                ])
                ->using(fn (array $data, CreateAction $action) => ImportActions::keep($action, fn () => app(EmployeeImports::class)->register($data['file'], ImportActions::originalName($data), auth()->user(), mode: ImportMode::from($data['mode']))))
                ->successRedirectUrl(fn ($record) => EmployeeImportResource::getUrl('view', ['record' => $record])),
        ];
    }
}
