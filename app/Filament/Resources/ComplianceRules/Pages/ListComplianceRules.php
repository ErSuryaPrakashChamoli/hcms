<?php

namespace App\Filament\Resources\ComplianceRules\Pages;

use App\Domain\Compliance\Models\ComplianceRule;
use App\Domain\Compliance\Support\ComplianceLaws;
use App\Domain\Compliance\Support\RuleParameters;
use App\Domain\Compliance\Support\RuleStandings;
use App\Filament\Pages\StatePtLwf;
use App\Filament\Resources\ComplianceRules\ComplianceRuleResource;
use App\Filament\Support\Compliance\RuleChangeActions;
use App\Filament\Support\Pages\PeopleListRecords;
use Filament\Actions\Action;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Owner, 2026-11-29 ("rules are hard to find — segregate them by compliance, with a clear definition of what is for
 * what"): the rule library by law. The laws run down the left (central, state-wise, other countries, with counts); the
 * chosen law is explained beside them — what it is, the Act behind it, who it covers, who pays, how often, who runs it
 * and what is in force today — above its rule versions (all rules: grouped by law; one law: in state order).
 * The law is the page's tab (`?tab=pt`), so a law can be linked to.
 */
class ListComplianceRules extends PeopleListRecords
{
    protected static string $resource = ComplianceRuleResource::class;

    /** Every version, where each stands today and the laws' overview: worked out once per request. */
    protected ?array $library = null;

    public function getSubheading(): ?string
    {
        // Context first, as on every module list (UX.15: "N compliance rules you can see · …"), then what the page is.
        return trim($this->moduleContext()['sentence'].' Every statutory rule version payroll uses, by law — PF, ESI, gratuity, bonus, the Labour Code wage definition, income tax, professional tax and LWF — with what each law is and the date each version applies from. When a law changes, open the rule and choose Manage → Law change.');
    }

    protected function getHeaderActions(): array
    {
        return [
            // Owner, 2026-11-29: law changes on screen.
            RuleChangeActions::addStateRule(),
            Action::make('statePtLwf')->label('State PT & LWF')->icon(Heroicon::OutlinedMapPin)->color('gray')
                ->url(fn () => StatePtLwf::getUrl())->visible(fn () => StatePtLwf::canAccess()),
        ];
    }

    /** @return array{rules: Collection<int, ComplianceRule>, standings: array<int, array<string, mixed>>, laws: array<string, array<string, mixed>>} */
    public function library(): array
    {
        if ($this->library !== null) {
            return $this->library;
        }
        $rules = ComplianceRuleResource::getEloquentQuery()->orderBy('code')->orderBy('state_key')->orderBy('effective_from')->orderBy('version')->get();
        $standings = RuleStandings::of($rules);

        return $this->library = ['rules' => $rules, 'standings' => $standings, 'laws' => ComplianceLaws::overview($rules, $standings)];
    }

    /** Where a version stands today (in force, replaced, proposed, …). */
    public function ruleStanding(ComplianceRule $rule): ?array
    {
        return $this->library()['standings'][$rule->id] ?? null;
    }

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $tabs = ['all' => Tab::make('All rules')];
        foreach (array_keys($this->library()['laws']) as $code) {
            $tabs[strtolower($code)] = Tab::make(ComplianceLaws::for($code)['label'])
                ->modifyQueryUsing(fn (Builder $query) => $query->where('code', $code));
        }

        return $tabs;
    }

    /** The law chosen on the left (its rule code), or null for all rules. */
    public function activeLaw(): ?string
    {
        $code = strtoupper((string) $this->activeTab);

        return $code !== '' && $code !== 'ALL' && isset($this->library()['laws'][$code]) ? $code : null;
    }

    public function updatedActiveTab(): void
    {
        // A state picked for one law means nothing for the next.
        if (filled($this->tableFilters['state']['value'] ?? null)) {
            $this->tableFilters['state']['value'] = null;
            $this->updatedTableFilters();
        }
        // Each view opens in its own arrangement (Filament keeps the first view's default grouping in this property).
        $this->tableGrouping = $this->activeLaw() === null ? 'code:asc' : null;
        parent::updatedActiveTab();
    }

    /** A state chip in a state-wise law's brief: show that state's versions (again: all states). */
    public function focusState(?string $state = null): void
    {
        $current = $this->tableFilters['state']['value'] ?? null;
        $this->tableFilters['state']['value'] = $state !== null && $state !== $current && array_key_exists($state, (array) config('peopleos.compliance.states')) ? $state : null;
        $this->updatedTableFilters();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.compliance.rule-library')
                ->viewData(fn () => $this->libraryView())
                ->schema([
                    RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
                    EmbeddedTable::make(),
                    RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
                ]),
        ]);
    }

    /** The brief carries the Active / Proposed choice itself (per law), so the generic lens row is not drawn. */
    public function moduleContextView(): ViewContract
    {
        return view('filament.shell.empty');
    }

    public function table(Table $table): Table
    {
        $table = parent::table($table);
        $law = $this->activeLaw();

        return $table
            ->groups([
                Group::make('code')->label('Law')->collapsible()
                    ->getTitleFromRecordUsing(fn (ComplianceRule $record) => ComplianceLaws::for($record->code)['label'])
                    ->getDescriptionFromRecordUsing(fn (ComplianceRule $record) => ComplianceLaws::for($record->code)['summary'])
                    ->orderQueryUsing(fn (Builder $query, string $direction) => self::orderBy($query, 'code', array_keys(ComplianceLaws::all()), $direction)),
                Group::make('state_key')->label('State')->collapsible()
                    ->getTitleFromRecordUsing(fn (ComplianceRule $record) => ComplianceLaws::place($record))
                    ->orderQueryUsing(fn (Builder $query, string $direction) => self::orderBy($query, 'state_key', ['', ...array_keys(self::statesByName())], $direction)),
            ])
            // All rules: grouped by law. One law: its versions in state order (the Applies in column names the state;
            // grouping by state stays one click away).
            ->defaultGroup($law === null ? 'code' : null)
            ->defaultSort(fn (Builder $query) => self::orderBy($query, 'state_key', ['', ...array_keys(self::statesByName())])->orderBy('effective_from')->orderBy('version'))
            ->defaultPaginationPageOption(25);
    }

    /** @return array<string, mixed> */
    protected function libraryView(): array
    {
        $library = $this->library();
        $code = $this->activeLaw();
        $versions = $code === null ? $library['rules'] : $library['rules']->where('code', $code);
        $law = $code === null ? null : $library['laws'][$code];
        $current = $law['current'] ?? null;

        return [
            'laws' => $library['laws'],
            'scopes' => ComplianceLaws::SCOPES,
            'code' => $code,
            'law' => $law,
            'total' => $library['rules']->count(),
            'counts' => ['all' => $versions->count(), ComplianceRule::ACTIVE => $versions->where('status', ComplianceRule::ACTIVE)->count(), ComplianceRule::PROPOSED => $versions->where('status', ComplianceRule::PROPOSED)->count()],
            'lens' => $this->posLens,
            'figures' => $current ? array_slice(RuleParameters::inCurrencyOf($current->jurisdiction, fn () => RuleParameters::rows($current->code, $current->payload())), 0, 6) : [],
            'current' => $current,
            'state' => $this->tableFilters['state']['value'] ?? null,
            'stateLevies' => $law !== null && in_array($code, ['PT', 'LWF'], true) && StatePtLwf::canAccess() ? StatePtLwf::getUrl() : null,
            'standings' => RuleStandings::MEANING,
            'verification' => RuleStandings::VERIFICATION,
        ];
    }

    /** States by name (config holds them by code). @return array<string, string> */
    private static function statesByName(): array
    {
        $states = (array) config('peopleos.compliance.states');
        asort($states);

        return $states;
    }

    /** Orders by a column in a given order of its values (others last, as they come). @param  list<string>  $values */
    private static function orderBy(Builder $query, string $column, array $values, string $direction = 'asc'): Builder
    {
        $column = $query->getModel()->qualifyColumn($column);
        $cases = implode(' ', array_fill(0, count($values), 'WHEN ? THEN ?'));
        $bindings = [];
        foreach (array_values($values) as $i => $value) {
            array_push($bindings, $value, $i);
        }
        $direction = strtolower($direction) === 'desc' ? 'desc' : 'asc';

        return $query->orderByRaw("CASE {$column} {$cases} ELSE ".count($values)." END {$direction}", $bindings)->orderBy($column, $direction);
    }
}
