<?php

namespace App\Filament\Pages;

use App\Domain\Compliance\Models\ComplianceRule;
use App\Domain\Compliance\Models\StateLevyChange;
use App\Domain\Compliance\Services\ComplianceRules;
use App\Domain\Compliance\Services\StateLevyChanges;
use App\Domain\Compliance\Support\StateLevies;
use App\Domain\ComplianceReports\Support\ReportCatalogue;
use App\Domain\Identity\Models\User;
use App\Filament\Resources\ComplianceRules\ComplianceRuleResource;
use App\Filament\Support\Compliance\RuleChangeActions;
use App\Filament\Support\Review\Outcome;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use UnitEnum;

/**
 * Owner, 2026-11-29 ("what if the law changes"): which states and union territories charge professional tax and have a
 * labour welfare fund contribution, and the rule version in force for each. Filled from the India compliance catalogue
 * shipped with the release; a platform administrator changes a state from a date (StateLevyChanges) — payroll, the
 * salary wizard's state picker, the reports and the website calculator follow from that date, earlier months keep what
 * applied then. Everyone who may see the statutory rules sees the page; only platform administrators change it.
 */
class StatePtLwf extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static string|UnitEnum|null $navigationGroup = 'Compliance';

    protected static ?string $navigationLabel = 'State PT & LWF';

    protected static ?string $title = 'State PT & LWF';

    protected static ?string $slug = 'state-pt-lwf';

    protected static ?int $navigationSort = 21;

    protected string $view = 'filament.pages.state-pt-lwf';

    public function getSubheading(): ?string
    {
        return 'Which states charge professional tax and the labour welfare fund, and the rule in force for each. A state without a levy is “not applicable” there: payroll deducts nothing. When a state brings one in or ends it, choose Change.';
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->can('viewAny', ComplianceRule::class);
    }

    protected function getHeaderActions(): array
    {
        return [
            RuleChangeActions::addStateRule(),
            Action::make('rules')->label('Compliance rules')->icon(Heroicon::OutlinedScale)->color('gray')->url(fn () => ComplianceRuleResource::getUrl()),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $search, array $filters = []) => $this->rows($search, $filters))
            ->columns([
                TextColumn::make('name')->label('State or union territory')->description(fn (array $record) => $record['code'])->searchable()->weight('medium'),
                TextColumn::make('pt_text')->label('Professional tax')->badge()->color(fn (array $record) => $record['pt'] ? 'success' : 'gray')
                    ->description(fn (array $record) => $record['pt_note']),
                TextColumn::make('pt_rule')->label('PT rule in force')->wrap()->color(fn (array $record) => $record['pt'] && $record['pt_rule_missing'] ? 'warning' : null)
                    ->url(fn (array $record) => $record['pt_rule_url']),
                TextColumn::make('lwf_text')->label('Labour welfare fund')->badge()->color(fn (array $record) => $record['lwf'] ? 'success' : 'gray')
                    ->description(fn (array $record) => $record['lwf_note']),
                TextColumn::make('lwf_rule')->label('LWF rule in force')->wrap()->color(fn (array $record) => $record['lwf'] && $record['lwf_rule_missing'] ? 'warning' : null)
                    ->url(fn (array $record) => $record['lwf_rule_url']),
            ])
            ->filters([
                SelectFilter::make('levies')->label('Shows')->options([
                    'pt' => 'Charges professional tax', 'lwf' => 'Has a labour welfare fund', 'none' => 'Neither', 'missing' => 'Charged but no rule held yet', 'changed' => 'Changed on this screen', 'pending' => 'Waiting for verification',
                ]),
            ])
            ->recordActions([$this->changeAction(), $this->decideAction(true), $this->decideAction(false), $this->historyAction()])
            ->paginated([50, 'all'])->defaultPaginationPageOption('all')
            ->emptyStateHeading('No state matches');
    }

    /** @return array<string, array<string, mixed>> */
    private function rows(?string $search, array $filters): array
    {
        $levies = app(StateLevies::class);
        $rules = app(ComplianceRules::class);
        $today = today();
        $out = [];
        foreach ((array) config('peopleos.compliance.states') as $code => $name) {
            if (filled($search) && ! str_contains(mb_strtolower($name.' '.$code), mb_strtolower((string) $search))) {
                continue;
            }
            $row = ['code' => $code, 'name' => (string) $name];
            foreach (['pt' => 'PT', 'lwf' => 'LWF'] as $key => $levy) {
                $on = (bool) $levies->{$key}($code, $today);
                $rule = $rules->resolve($levy, $today, $code);
                $change = $levies->change($code, $levy, $today);
                $row[$key] = $on;
                $row[$key.'_text'] = $on ? 'Charged' : 'Not charged';
                $pending = $levies->pending($code, $levy);
                $row[$key.'_note'] = $pending !== null
                    ? 'Waiting for verification: '.($pending->levied ? 'charged' : 'not charged').' from '.$pending->effective_from->format('j M Y')
                    : ($change !== null ? 'Since '.$change->effective_from->format('j M Y').' (changed here)' : $this->shippedNote($code, $key, $on));
                $row[$key.'_pending'] = $pending?->getKey();
                $row[$key.'_pending_by'] = $pending?->created_by;
                $row[$key.'_rule'] = $rule !== null
                    ? $rule->label().' · from '.$rule->effective_from->format('j M Y').' · '.ucfirst((string) $rule->verification_status)
                    : ($on ? 'No rule held yet: add one' : '—');
                $row[$key.'_rule_missing'] = $rule === null;
                $row[$key.'_rule_url'] = $rule !== null ? ComplianceRuleResource::getUrl().'?'.http_build_query(['tableFilters' => ['code' => ['value' => $levy], 'state' => ['value' => $code]]]) : null;
                $row[$key.'_changed'] = $levies->history($code)->contains(fn (StateLevyChange $c) => $c->levy === $levy);
            }
            $show = match ($filters['levies']['value'] ?? null) {
                'pt' => $row['pt'],
                'lwf' => $row['lwf'],
                'none' => ! $row['pt'] && ! $row['lwf'],
                'missing' => ($row['pt'] && $row['pt_rule_missing']) || ($row['lwf'] && $row['lwf_rule_missing']),
                'changed' => $row['pt_changed'] || $row['lwf_changed'],
                'pending' => $row['pt_pending'] !== null || $row['lwf_pending'] !== null,
                default => true,
            };
            if ($show) {
                $out[$code] = $row;
            }
        }
        uasort($out, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return $out;
    }

    /** The catalogue's own story for a levy: repealed from a date, or brought in from one. */
    private function shippedNote(string $code, string $key, bool $on): ?string
    {
        $entry = (array) (app(ReportCatalogue::class)->state($code)[$key] ?? []);
        if (filled($entry['repealed_from'] ?? null)) {
            return 'Ended '.Carbon::parse($entry['repealed_from'])->format('j M Y');
        }
        if (filled($entry['levied_from'] ?? null)) {
            return 'From '.Carbon::parse($entry['levied_from'])->format('j M Y');
        }

        return null;
    }

    private function changeAction(): Action
    {
        return Action::make('change')->label('Change')->icon(Heroicon::OutlinedPencilSquare)
            ->visible(fn () => (bool) auth()->user()?->isPlatformAdmin())
            ->modalHeading(fn (array $record) => 'Change PT & LWF for '.$record['name'])
            ->modalDescription('From the date you give. Months before it keep what applied then.')
            ->modalWidth(Width::TwoExtraLarge)->modalSubmitActionLabel('Record the change')
            ->fillForm(fn (array $record) => ['pt' => $record['pt'], 'lwf' => $record['lwf'], 'effective_from' => today()->toDateString()])
            ->steps(fn (array $record) => [
                Step::make('Change')->schema([
                    Toggle::make('pt')->label('Charges professional tax on salaries')->live(),
                    Toggle::make('lwf')->label('Has a labour welfare fund contribution')->live(),
                    DatePicker::make('effective_from')->label('From')->required()->live()
                        ->helperText('The date the Act, amendment or repeal takes effect.'),
                    Textarea::make('reason')->label('Under which Act, amendment or notification')->required()->rows(3)->maxLength(2000)
                        ->placeholder('e.g. Odisha Repeal Act, 2026 (Ex. Gazette No. 4793 of 23 Oct 2026): professional tax repealed from 1 April 2026'),
                    TextInput::make('source_url')->label('Official source (link)')->url()->maxLength(500),
                ]),
                Step::make('Review')->schema([Text::make(fn (Get $get) => $this->review($record, $get))->columnSpanFull()]),
            ])
            ->action(function (array $record, array $data, Action $action) {
                try {
                    $changed = $this->apply($record['code'], $data);
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title('Not changed')->body($e->getMessage())->send();
                    $action->halt();

                    return;
                }
                Notification::make()->success()->title($record['name'].': change recorded')
                    ->body(implode(' ', $changed).' It applies once a second platform administrator verifies it (Verify change on this row).')->send();
            });
    }

    private function historyAction(): Action
    {
        return Action::make('history')->label('History')->icon(Heroicon::OutlinedClock)->color('gray')
            ->visible(fn (array $record) => $record['pt_changed'] || $record['lwf_changed'])
            ->modalHeading(fn (array $record) => $record['name'].': changes')->modalSubmitAction(false)->modalCancelActionLabel('Close')
            ->schema([
                TextEntry::make('history')->hiddenLabel()->listWithLineBreaks()
                    ->state(fn (array $record) => app(StateLevies::class)->history($record['code'])->map(fn (StateLevyChange $c) => sprintf('%s — %s from %s, by %s on %s: %s [%s%s]',
                        StateLevyChange::LEVIES[$c->levy] ?? $c->levy, $c->levied ? 'charged' : 'not charged', $c->effective_from->format('j M Y'),
                        $c->created_by_label ?? 'a platform administrator', $c->created_at?->format('j M Y'), $c->reason,
                        $c->status, $c->isPending() ? '' : ' by '.($c->verified_by_label ?? '—').($c->verification_notes ? ': '.$c->verification_notes : '')))->all()),
            ]);
    }

    /**
     * Verify / Reject a pending change (AUD-01, R2): a platform administrator other than the one who recorded it, after
     * checking the source. Only then does payroll apply it.
     */
    private function decideAction(bool $verify): Action
    {
        $pendingIds = fn (array $record): array => array_values(array_filter([$record['pt_pending'] ?? null, $record['lwf_pending'] ?? null]));

        return Action::make($verify ? 'verifyChange' : 'rejectChange')->label($verify ? 'Verify change' : 'Reject change')
            ->icon($verify ? Heroicon::OutlinedCheckBadge : Heroicon::OutlinedXCircle)->color($verify ? 'success' : 'danger')
            ->visible(function (array $record) use ($pendingIds) {
                $user = auth()->user();

                return $user instanceof User && $user->isPlatformAdmin() && $pendingIds($record) !== []
                    && StateLevyChange::query()->whereKey($pendingIds($record))->where('created_by', '!=', $user->getKey())->exists();
            })
            ->modalHeading(fn (array $record) => ($verify ? 'Verify' : 'Reject').' the PT & LWF change for '.$record['name'])
            ->modalDescription(fn (array $record) => StateLevyChange::query()->whereKey($pendingIds($record))->get()
                ->map(fn (StateLevyChange $c) => (StateLevyChange::LEVIES[$c->levy] ?? $c->levy).' '.($c->levied ? 'charged' : 'not charged').' from '.$c->effective_from->format('j M Y')
                    .' — recorded by '.($c->created_by_label ?? 'a platform administrator').': '.$c->reason.($c->source_url ? ' ('.$c->source_url.')' : ''))->implode(' · '))
            ->schema([Textarea::make('notes')->label($verify ? 'What you checked it against' : 'Why it is rejected')->required()->rows(3)->maxLength(2000)])
            ->modalSubmitActionLabel($verify ? 'Verify' : 'Reject')
            ->action(function (array $record, array $data, Action $action) use ($verify, $pendingIds) {
                /** @var User $user */
                $user = auth()->user();
                try {
                    foreach (StateLevyChange::query()->whereKey($pendingIds($record))->where('created_by', '!=', $user->getKey())->get() as $change) {
                        $verify ? app(StateLevyChanges::class)->verify($change, $user, (string) $data['notes']) : app(StateLevyChanges::class)->reject($change, $user, (string) $data['notes']);
                    }
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title('Not '.($verify ? 'verified' : 'rejected'))->body($e->getMessage())->send();
                    $action->halt();

                    return;
                }
                Notification::make()->success()->title($record['name'].': change '.($verify ? 'verified — payroll applies it from its date' : 'rejected'))->send();
            });
    }

    /**
     * Record the levies that differ on the date, both or neither in one go.
     *
     * @return list<string> what changed, one sentence each
     */
    private function apply(string $state, array $data): array
    {
        $levies = app(StateLevies::class);
        $from = Carbon::parse($data['effective_from'])->toDateString();
        $wanted = array_filter(['PT' => (bool) ($data['pt'] ?? false), 'LWF' => (bool) ($data['lwf'] ?? false)], fn (bool $on, string $levy) => $on !== $levies->{strtolower($levy)}($state, $from), ARRAY_FILTER_USE_BOTH);
        if ($wanted === []) {
            throw new RuntimeException('Nothing changes on '.Carbon::parse($from)->format('j M Y').': both levies are already as you set them on that date.');
        }
        /** @var User $user */
        $user = auth()->user();

        return DB::transaction(function () use ($wanted, $state, $from, $data, $user) {
            $out = [];
            foreach ($wanted as $levy => $on) {
                app(StateLevyChanges::class)->record($state, $levy, $on, $from, (string) $data['reason'], $data['source_url'] ?? null, $user);
                $out[] = StateLevyChange::LEVIES[$levy].' '.($on ? 'charged' : 'not charged').' from '.Carbon::parse($from)->format('j M Y').'.';
            }

            return $out;
        });
    }

    private function review(array $record, Get $get): Outcome
    {
        $outcome = Outcome::make('What happens when you record it')->data('state-levy-review', $record['code']);
        $from = filled($get('effective_from')) ? Carbon::parse($get('effective_from')) : null;
        if ($from === null) {
            return $outcome->headline('Give the date first.')->status('idle', 'Not ready');
        }
        $levies = app(StateLevies::class);
        $rules = app(ComplianceRules::class);
        $changes = 0;
        foreach (['PT' => 'pt', 'LWF' => 'lwf'] as $levy => $key) {
            $before = (bool) $levies->{$key}($record['code'], $from);
            $after = (bool) $get($key);
            $label = StateLevyChange::LEVIES[$levy];
            if ($before === $after) {
                $outcome->fact($label, $after ? 'Charged (no change)' : 'Not charged (no change)');

                continue;
            }
            $changes++;
            $outcome->change($label, $before ? 'Charged' : 'Not charged', $after ? 'Charged' : 'Not charged');
            if ($after && $rules->resolve($levy, $from, $record['code']) === null) {
                $outcome->problems('warning', 'No '.lcfirst($label)." rule is held for {$record['name']} on that date", ['Payroll reports a missing rule there until one is added: use Add rule for a state (top of the page).']);
            }
        }
        $outcome->fact('From', $from->format('j M Y'))->fact('Under', $get('reason'))->fact('Official source', $get('source_url'), empty: 'Not given');
        if ($changes === 0) {
            return $outcome->headline('Nothing changes on that date.')->status('warning', 'Nothing to record');
        }

        return $outcome->headline("Changes {$record['name']} from {$from->format('j M Y')}.")->status('clear', 'Ready to record')
            ->note('Months before '.$from->format('j M Y').' keep what applied then: back-dated reruns are not affected.', 'keep', 'Earlier months:')
            ->note('It waits until a second platform administrator verifies it (Verify change on this row); then payroll, the salary wizard’s state list, the reports and the website calculator follow it from that date.', 'check', 'Second check:')
            ->note('Recorded in the audit trail with your reason. Nothing is ever deleted: to undo it, record another change.', 'check', 'Trail:');
    }
}
