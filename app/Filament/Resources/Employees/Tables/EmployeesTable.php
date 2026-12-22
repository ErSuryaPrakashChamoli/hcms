<?php

namespace App\Filament\Resources\Employees\Tables;

use App\Domain\Bgv\Models\BgvCase;
use App\Domain\Employment\Models\Employee;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Filament\Resources\Employees\Pages\ListEmployees;
use App\Filament\Support\BulkRecordActions;
use App\Filament\Support\EmployeeFilters;
use App\Filament\Support\SeparationActions;
use App\Support\Tenancy\ViewerClock;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class EmployeesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('employee_code')->label('ID')->searchable()->sortable(),
                TextColumn::make('person.display_name')
                    ->label('Name')
                    // HROne parity WO-2: one employee search — code, names, work e-mail and designation.
                    ->searchable(query: EmployeeFilters::search())
                    ->sortable(query: fn (Builder $query, string $direction) => $query
                        ->join('people', 'people.id', '=', 'employees.person_id')
                        ->orderBy('people.first_name', $direction)
                        ->select('employees.*'))
                    ->weight('medium'),
                TextColumn::make('currentPosition.designation.name')->label('Designation')->placeholder('—'),
                TextColumn::make('currentPosition.department.name')->label('Department')->placeholder('—'),
                TextColumn::make('currentPosition.company.name')->label('Company')->placeholder('—')->toggleable(),
                TextColumn::make('currentPosition.location.name')->label('Location')->placeholder('—')->toggleable(),
                TextColumn::make('currentManager.manager.person.display_name')->label('Manager')->placeholder('—')->toggleable(),
                TextColumn::make('currentPosition.employmentType.name')->label('Type')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('lifecycle_state')->badge()->label('Status'),
                TextColumn::make('joining_date')->date()->sortable()->toggleable(),
                TextColumn::make('work_email')->searchable()->toggleable(isToggledHiddenByDefault: true),
                // HROne parity WO-2: the latest background check, for people who may see checks.
                TextColumn::make('latestBgvCase.status')->label('Background check')->badge()->color('gray')->placeholder('—')
                    ->formatStateUsing(fn (?string $state, Employee $record) => (BgvCase::STATUSES[$state] ?? $state).(($result = $record->latestBgvCase?->overall_result) && $result !== 'pending' ? ' · '.(BgvCase::RESULTS[$result] ?? $result) : ''))
                    ->visible(fn () => auth()->user()?->hasPermission('bgv.view') ?? false)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Added on')->date(timezone: fn () => ViewerClock::zone())->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('lifecycle_state')->label('Status')->options(LifecycleState::class)->multiple(),
                SelectFilter::make('company')
                    ->relationship('currentPosition.company', 'name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('department')
                    ->relationship('currentPosition.department', 'name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('location')->relationship('currentPosition.location', 'name')->searchable()->preload(),
                SelectFilter::make('designation')->relationship('currentPosition.designation', 'name')->searchable()->preload(),
                SelectFilter::make('grade')->relationship('currentPosition.grade', 'name')->preload(),
                SelectFilter::make('employment_type')->label('Employment type')->relationship('currentPosition.employmentType', 'name')->preload(),
                SelectFilter::make('employee_category')->label('Category')->relationship('currentPosition.employeeCategory', 'name')->preload(),
                SelectFilter::make('work_mode')->label('Work mode')->relationship('currentPosition.workMode', 'name')->preload(),
                SelectFilter::make('manager')
                    ->label('Manager')
                    ->options(fn () => Employee::query()->whereHas('directReports')->with('person')->get()->mapWithKeys(fn (Employee $e) => [$e->id => $e->person?->display_name ?? $e->employee_code])->all())
                    ->searchable()
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn (Builder $q, $id) => $q->whereHas('currentManager', fn (Builder $r) => $r->where('manager_id', $id)))),
                // HROne parity WO-2: pasted codes, the rest of the organisation, date ranges, leavers, background checks.
                EmployeeFilters::codes(),
                EmployeeFilters::organisation(null, ['business_unit_id', 'division_id', 'department_id', 'level_id'], 'more_organisation'),
                EmployeeFilters::dateRange('joined', 'Joining date', 'joining_date'),
                EmployeeFilters::dateRange('created', 'Added on', 'created_at'),
                EmployeeFilters::excludePendingResignation(),
                EmployeeFilters::backgroundCheck()->visible(fn () => auth()->user()?->hasPermission('bgv.view') ?? false),
            ])
            ->filtersLayout(FiltersLayout::AboveContentCollapsible)
            ->persistFiltersInSession()
            ->defaultSort('employee_code')
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                // HROne parity WO-11 (§23.2.2 #20, "Blacklist"): an exited employee marked not eligible for rehire (exit.manage).
                SeparationActions::notEligibleForRehire(),
            ])
            // HROne parity WO-1: bulk actions on the rows selected (each record still authorised by its own service).
            ->toolbarActions([BulkRecordActions::selected('employees', ListEmployees::BULK_OPERATIONS)]);
    }
}
