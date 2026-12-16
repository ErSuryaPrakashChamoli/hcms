<?php

namespace App\Filament\Resources\AttendanceSheetImports\Pages;

use App\Domain\Attendance\Imports\AttendanceSheetImports;
use App\Domain\Employment\Enums\ImportMode;
use App\Filament\Resources\AttendanceSheetImports\AttendanceSheetImportResource;
use App\Filament\Support\ImportActions;
use App\Filament\Support\Pages\PeopleListRecords;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Support\Icons\Heroicon;

class ListAttendanceSheetImports extends PeopleListRecords
{
    protected static string $resource = AttendanceSheetImportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ImportActions::formatAction(AttendanceSheetImports::TYPE),
            Action::make('downloadTemplate')
                ->label('Download sample file')
                ->icon(Heroicon::OutlinedTableCells)
                ->color('gray')
                ->modalHeading('Download a monthly attendance sheet')
                ->modalSubmitActionLabel('Download')
                ->schema([ImportActions::monthField()])
                ->action(fn (array $data) => response()->streamDownload(fn () => print (app(AttendanceSheetImports::class)->template($data['month'])), "attendance-{$data['month']}.csv", ['Content-Type' => 'text/csv'])),
            CreateAction::make()
                // Owner, 2026-12-16: an approver of these uploads approves them; another person uploads.
                ->disabled(fn () => ImportActions::uploadRefusal(AttendanceSheetImports::TYPE) !== null)->tooltip(fn () => ImportActions::uploadRefusal(AttendanceSheetImports::TYPE))
                ->label('Upload attendance CSV')
                ->modalWidth('4xl')->modalSubmitActionLabel('Upload and continue')->createAnother(false)->modalContentFooter(null)
                ->modalHeading('Upload a month\'s attendance')
                ->schema([
                    ImportActions::fileField(),
                    ImportActions::monthField(),
                    ImportActions::modeField(AttendanceSheetImports::MODES),
                    ImportActions::blankDaysField(),
                    ImportActions::formatSection(AttendanceSheetImports::TYPE),
                ])
                ->using(fn (array $data, CreateAction $action) => ImportActions::keep($action, fn () => app(AttendanceSheetImports::class)->register($data['file'], ImportActions::originalName($data), auth()->user(), $data['month'], ImportMode::from($data['mode']), $data['blank_days'])))
                ->successRedirectUrl(fn ($record) => AttendanceSheetImportResource::getUrl('view', ['record' => $record])),
        ];
    }
}
