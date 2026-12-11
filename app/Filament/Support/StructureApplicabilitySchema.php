<?php

namespace App\Filament\Support;

use App\Domain\Compensation\Models\SalaryStructureVersion;
use App\Domain\Compensation\Services\CompensationStructures;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Organisation\Models\Company;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Who a salary structure version applies to: a company (or every company) and, if the administrator
 * chooses, particular grades, designations, levels, departments, divisions or any other position
 * dimension. CompensationStructures validates the ids again; CompensationChanges enforces the match.
 *
 * Owner, 2026-12-10: "Particular employees" names people outright. A named employee is covered whatever their
 * position, and the structure comes before any other that covers them by company or position (StructureMatches).
 */
final class StructureApplicabilitySchema
{
    /** The narrow_by pill for named employees (stored in employee_ids, not in a position column). */
    public const EMPLOYEES = SalaryStructureVersion::EMPLOYEES;

    /** Names shown in a description before "and N more". */
    private const NAMES_SHOWN = 5;

    /** Icons for the dimension pills, by position column. */
    private const ICONS = [
        'location_id' => 'heroicon-m-map-pin',
        'business_unit_id' => 'heroicon-m-building-office-2',
        'division_id' => 'heroicon-m-squares-2x2',
        'department_id' => 'heroicon-m-building-office',
        'team_id' => 'heroicon-m-user-group',
        'designation_id' => 'heroicon-m-identification',
        'level_id' => 'heroicon-m-bars-arrow-up',
        'grade_id' => 'heroicon-m-star',
        'employment_type_id' => 'heroicon-m-briefcase',
        'employee_category_id' => 'heroicon-m-tag',
        'work_mode_id' => 'heroicon-m-computer-desktop',
        'cost_centre_id' => 'heroicon-m-banknotes',
        'dimension_value_id' => 'heroicon-m-adjustments-horizontal',
        self::EMPLOYEES => 'heroicon-m-user',
    ];

    /** The fields as one titled section, so a wizard shows the dimension pills and their pickers on one step. */
    public static function section(): Section
    {
        return Section::make('Who it applies to')
            ->columns(2)
            ->schema(self::fields());
    }

    /** @return list<Component> */
    public static function fields(): array
    {
        return [
            Select::make('company_id')->label('Company')->placeholder('All companies')
                ->options(fn () => Company::query()->orderBy('name')->pluck('name', 'id')->all()),
            ToggleButtons::make('narrow_by')->label('Only for some people? (optional)')->multiple()->inline()->live()->columnSpanFull()
                ->options(self::narrowOptions())
                ->icons(array_intersect_key(self::ICONS, self::narrowOptions())),
            ...collect(SalaryStructureVersion::dimensions())->map(fn (string $label, string $column) => Select::make(self::path($column))->label(str($label)->plural()->toString())->placeholder('Choose '.str($label)->plural()->lower()->toString())
                ->multiple()->searchable()->options(fn () => self::catalogue($column)->newQuery()->orderBy('name')->pluck('name', 'id')->all())
                ->visible(fn (Get $get) => in_array($column, (array) $get('narrow_by'), true))->required())->values()->all(),
            Select::make('employee_ids')->label('Employees')->placeholder('Search by name or code')->columnSpanFull()
                ->multiple()->searchable()
                ->options(fn (Get $get) => self::employeeOptions($get('company_id')))
                ->getSearchResultsUsing(fn (string $search, Get $get) => self::employeeOptions($get('company_id'), $search))
                ->getOptionLabelsUsing(fn (array $values) => self::employeeLabels($values))
                ->helperText('They get this structure ahead of any other that fits them.')
                ->visible(fn (Get $get) => in_array(self::EMPLOYEES, (array) $get('narrow_by'), true))->required(),
            // Owner, 2026-12-10: a column of employee codes copied from Excel (or one code) adds everyone at once; each shows
            // as "code · name" in Employees above to cross-check. Codes that cannot be added stay here, with the reason.
            Textarea::make('employee_codes')->label('Paste employee codes')->placeholder("E001\nE002\nE003")->rows(3)->columnSpanFull()
                ->dehydrated(false)->live(onBlur: true)
                ->afterStateUpdated(fn (?string $state, Get $get, Set $set) => self::addPasted($state, $get, $set))
                ->hintAction(Action::make('addPastedEmployees')->label('Add')->icon('heroicon-m-plus')
                    ->action(fn (Get $get, Set $set) => self::addPasted($get('employee_codes'), $get, $set)))
                ->visible(fn (Get $get) => in_array(self::EMPLOYEES, (array) $get('narrow_by'), true)),
        ];
    }

    /** The pasted codes added to Employees; what could not be added stays in the box and is said in one line. */
    private static function addPasted(?string $pasted, Get $get, Set $set): void
    {
        if (blank($pasted)) {
            return;
        }
        $found = self::pastedEmployees($pasted, $get('company_id'));
        $chosen = array_values(array_unique([...array_map('intval', (array) $get('employee_ids')), ...array_keys($found['added'])]));
        $set('employee_ids', $chosen);
        $left = [...$found['missing'], ...$found['elsewhere'], ...$found['left']];
        $set('employee_codes', implode("\n", $left));

        $added = count($found['added']);
        $problems = array_filter([
            $found['missing'] !== [] ? 'not found: '.implode(', ', $found['missing']) : null,
            $found['elsewhere'] !== [] ? 'in another company: '.implode(', ', $found['elsewhere']) : null,
            $found['left'] !== [] ? 'left the organisation: '.implode(', ', $found['left']) : null,
        ]);
        Notification::make()->status($problems === [] ? 'success' : ($added > 0 ? 'warning' : 'danger'))
            ->title($added === 1 ? 'Added '.reset($found['added']) : 'Added '.$added.' '.str('employee')->plural($added))
            ->body($problems === [] ? null : ucfirst(implode('; ', $problems)).'.')
            ->send();
    }

    /**
     * Employee codes pasted from a spreadsheet column (new lines, tabs, commas, semicolons or spaces between them), matched
     * without regard to case within the reader's access scope: those that can be named (id => "code · name", in paste
     * order), and the codes that cannot — not found, in another company than the structure's, or left.
     *
     * @return array{added: array<int, string>, missing: list<string>, elsewhere: list<string>, left: list<string>}
     */
    public static function pastedEmployees(string $pasted, mixed $company): array
    {
        $codes = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;]+/u', $pasted) ?: []), fn (string $c) => $c !== '' && mb_strlen($c) <= 64)));
        $codes = array_slice($codes, 0, CompensationStructures::MAX_NAMED);
        $out = ['added' => [], 'missing' => [], 'elsewhere' => [], 'left' => []];
        if ($codes === []) {
            return $out;
        }
        $employees = Employee::query()->with(['person', 'currentPosition'])
            ->whereIn(DB::raw('LOWER(employee_code)'), array_map('mb_strtolower', $codes))->get()
            ->keyBy(fn (Employee $e) => mb_strtolower((string) $e->employee_code));
        $gone = [LifecycleState::Exited->value, LifecycleState::Alumni->value, LifecycleState::NotJoined->value];
        foreach ($codes as $code) {
            $employee = $employees->get(mb_strtolower($code));
            $state = $employee?->lifecycle_state instanceof LifecycleState ? $employee->lifecycle_state->value : $employee?->lifecycle_state;
            match (true) {
                $employee === null => $out['missing'][] = $code,
                in_array($state, $gone, true) => $out['left'][] = $code,
                filled($company) && (int) $employee->currentPosition?->company_id !== (int) $company => $out['elsewhere'][] = $code,
                default => $out['added'][(int) $employee->getKey()] = $employee->auditLabel(),
            };
        }

        return $out;
    }

    /** The narrow_by pills: every position dimension, then "Particular employees". @return array<string, string> */
    public static function narrowOptions(): array
    {
        return SalaryStructureVersion::dimensions() + [self::EMPLOYEES => 'Particular employees'];
    }

    /**
     * Employees to name (the first 50, or those matching $search), in the chosen company when there is one; leavers left
     * out. The reader's access scope narrows the list.
     *
     * @return array<int, string>
     */
    public static function employeeOptions(mixed $company, ?string $search = null): array
    {
        return Employee::query()->with('person')
            ->whereNotIn('lifecycle_state', [LifecycleState::Exited->value, LifecycleState::Alumni->value, LifecycleState::NotJoined->value])
            ->when(filled($company), fn (Builder $q) => $q->whereHas('currentPosition', fn (Builder $p) => $p->where('company_id', (int) $company)))
            ->when(filled($search), fn (Builder $q) => EmployeeFilters::search()($q, (string) $search)
                // A code typed in full comes first, ahead of longer codes that contain it.
                ->orderByRaw('CASE WHEN LOWER(employee_code) = ? THEN 0 ELSE 1 END', [mb_strtolower(trim((string) $search))]))
            ->orderBy('employee_code')->limit(50)->get()
            ->mapWithKeys(fn (Employee $e) => [$e->getKey() => $e->auditLabel()])->all();
    }

    /** @return array<int, string> id => "E001 · Rahul Sharma" for ids already chosen (those within the reader's access scope) */
    public static function employeeLabels(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));

        return $ids === [] ? [] : Employee::query()->with('person')->whereIn('id', $ids)->get()
            ->sortBy(fn (Employee $e) => array_search((int) $e->getKey(), $ids, true))
            ->mapWithKeys(fn (Employee $e) => [$e->getKey() => $e->auditLabel()])->all();
    }

    /** Form state for a version. @return array<string, mixed> */
    public static function fill(SalaryStructureVersion $version): array
    {
        $restrictions = $version->restrictions();

        $named = $version->employeeIds();

        return ['company_id' => $version->company_id, 'narrow_by' => [...array_keys($restrictions), ...($named !== [] ? [self::EMPLOYEES] : [])], 'grade_ids' => $restrictions['grade_id'] ?? [],
            'applicability' => array_diff_key($restrictions, ['grade_id' => true]), 'employee_ids' => $named];
    }

    /**
     * Form state → CompensationStructures data. Fields of unticked dimensions are hidden, so they are
     * not dehydrated; they are sent empty here so unticking a dimension clears it.
     *
     * @return array<string, mixed>
     */
    public static function toServiceData(array $data): array
    {
        $ticked = (array) ($data['narrow_by'] ?? []);
        $narrowing = (array) ($data['applicability'] ?? []);
        unset($data['narrow_by']);
        $data['grade_ids'] = in_array('grade_id', $ticked, true) ? (array) ($data['grade_ids'] ?? []) : [];
        $data['applicability'] = collect(SalaryStructureVersion::dimensions())->except('grade_id')
            ->map(fn (string $label, string $column) => in_array($column, $ticked, true) ? (array) ($narrowing[$column] ?? []) : [])->all();
        $data['employee_ids'] = in_array(self::EMPLOYEES, $ticked, true) ? array_values((array) ($data['employee_ids'] ?? [])) : [];

        return $data;
    }

    /** "Demo Technologies · Grade: G1, G2 · Department: Sales" */
    public static function describe(SalaryStructureVersion $version): string
    {
        $labels = SalaryStructureVersion::dimensions();

        return collect($version->restrictions())
            ->map(fn (array $ids, string $column) => $labels[$column].': '.self::catalogue($column)->newQuery()->whereIn('id', $ids)->orderBy('name')->pluck('name')->implode(', '))
            ->prepend($version->company?->name ?? 'Every company')
            ->when($version->employeeIds() !== [], fn ($parts) => $parts->push(self::describeEmployees($version->employeeIds())))
            ->implode(' · ');
    }

    /** "Employees: E001 · Rahul Sharma, E002 · Asha Rao and 3 more" (anyone outside the reader's access scope counted in "more") */
    public static function describeEmployees(array $ids): string
    {
        $names = array_values(self::employeeLabels(array_slice($ids, 0, self::NAMES_SHOWN)));
        $more = count($ids) - count($names);

        return 'Employees: '.implode(', ', $names).($more > 0 ? ' and '.$more.' more' : '');
    }

    /** "Demo Technologies · Grade: G1, G2" for builder form state (company_id, narrow_by, grade_ids, applicability, employee_ids). */
    public static function describeState(array $state): string
    {
        $labels = SalaryStructureVersion::dimensions();
        $company = filled($state['company_id'] ?? null) ? Company::query()->whereKey($state['company_id'])->value('name') : null;
        $parts = [$company ?? 'All companies'];
        foreach ((array) ($state['narrow_by'] ?? []) as $column) {
            $ids = array_filter((array) ($column === 'grade_id' ? ($state['grade_ids'] ?? []) : ($state['applicability'][$column] ?? [])));
            if (isset($labels[$column]) && $ids !== []) {
                $parts[] = $labels[$column].': '.self::catalogue($column)->newQuery()->whereIn('id', $ids)->orderBy('name')->pluck('name')->implode(', ');
            }
        }
        $named = array_values(array_filter((array) ($state['employee_ids'] ?? [])));
        if ($named !== [] && in_array(self::EMPLOYEES, (array) ($state['narrow_by'] ?? []), true)) {
            $parts[] = self::describeEmployees($named);
        }

        return implode(' · ', $parts);
    }

    private static function path(string $column): string
    {
        return $column === 'grade_id' ? 'grade_ids' : "applicability.{$column}";
    }

    private static function catalogue(string $column): Model
    {
        return (new EmployeePosition)->{EmployeePosition::DIMENSIONS[$column][0]}()->getRelated();
    }
}
