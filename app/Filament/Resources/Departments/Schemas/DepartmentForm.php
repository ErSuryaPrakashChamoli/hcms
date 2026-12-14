<?php

namespace App\Filament\Resources\Departments\Schemas;

use App\Domain\Employment\Models\Employee;
use App\Domain\Organisation\Enums\ActiveStatus;
use App\Domain\Organisation\Models\Department;
use App\Filament\Support\AuditReasonField;
use App\Filament\Support\CustomFieldsSchema;
use App\Filament\Support\PlacementField;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class DepartmentForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Details')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')->required()->maxLength(255),
                        TextInput::make('code')->required()->maxLength(32)->alphaDash(),
                        Textarea::make('description')->rows(2)->maxLength(1000)->columnSpanFull(),
                        Select::make('status')->options(ActiveStatus::class)->default(ActiveStatus::Active)->required(),
                    ]),
                // Master relationships R4: optional links, set now or later.
                Section::make('Links')
                    ->columns(2)
                    ->schema([
                        // HROne setup parity CA-2 (Sub department): the department this one sits under.
                        Select::make('parent_department_id')->label('Parent department')->placeholder('None (a top-level department)')->searchable()
                            ->options(fn (?Department $record) => Department::query()->when($record?->exists, fn ($q) => $q->whereKeyNot($record->getKey()))->orderBy('name')->pluck('name', 'id')->all()),
                        Select::make('cost_centre_id')->relationship('costCentre', 'name')->label('Cost centre')->searchable()->preload(),
                        // Decision D50: the "department head" workflow approver.
                        Select::make('head_employee_id')->label('Head')->searchable()
                            ->getSearchResultsUsing(fn (string $search) => Employee::query()->where(fn ($q) => $q->where('employee_code', 'like', "%{$search}%")
                                ->orWhereHas('person', fn ($p) => $p->where('display_name', 'like', "%{$search}%")))->limit(20)->get()->mapWithKeys(fn (Employee $e) => [$e->id => $e->person?->display_name.' ('.$e->employee_code.')'])->all())
                            ->getOptionLabelUsing(fn ($value) => ($e = Employee::query()->with('person')->find($value)) ? $e->person?->display_name.' ('.$e->employee_code.')' : null),
                        PlacementField::make('department'),
                    ]),
                Section::make('Effective dates')
                    ->columns(2)
                    ->schema([
                        DatePicker::make('effective_from')->native(false),
                        DatePicker::make('effective_to')->native(false)->afterOrEqual('effective_from'),
                    ]),
                CustomFieldsSchema::formSection(Department::class),
                AuditReasonField::make()->visibleOn('edit'),
            ]);
    }
}
