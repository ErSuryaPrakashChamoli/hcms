<?php

namespace App\Filament\Resources\SalaryImports\Pages;

use App\Domain\Compensation\Imports\SalaryImports;
use App\Domain\Employment\Enums\ImportMode;
use App\Filament\Resources\SalaryImports\SalaryImportResource;
use App\Filament\Support\ImportActions;
use App\Filament\Support\Pages\PeopleListRecords;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Support\Icons\Heroicon;

class ListSalaryImports extends PeopleListRecords
{
    protected static string $resource = SalaryImportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ImportActions::formatAction(SalaryImports::TYPE),
            Action::make('downloadTemplate')
                ->label('Download sample file')
                ->icon(Heroicon::OutlinedTableCells)
                ->color('gray')
                ->action(fn () => response()->streamDownload(fn () => print (app(SalaryImports::class)->template()), 'salary-upload-template.csv', ['Content-Type' => 'text/csv'])),
            CreateAction::make()
                // Owner, 2026-12-16: an approver of these uploads approves them; another person uploads.
                ->disabled(fn () => ImportActions::uploadRefusal(SalaryImports::TYPE) !== null)->tooltip(fn () => ImportActions::uploadRefusal(SalaryImports::TYPE))
                ->label('Upload salaries CSV')
                ->modalWidth('4xl')->modalSubmitActionLabel('Upload and continue')->createAnother(false)->modalContentFooter(null)
                ->modalHeading('Upload a salary file')
                ->modalDescription('Pay changes only after others review, approve and execute it.')
                ->schema([
                    ImportActions::fileField(),
                    ImportActions::modeField(SalaryImports::MODES),
                    ImportActions::formatSection(SalaryImports::TYPE),
                ])
                ->using(fn (array $data, CreateAction $action) => ImportActions::keep($action, fn () => app(SalaryImports::class)->register($data['file'], ImportActions::originalName($data), auth()->user(), mode: ImportMode::from($data['mode']))))
                ->successRedirectUrl(fn ($record) => SalaryImportResource::getUrl('view', ['record' => $record])),
        ];
    }
}
