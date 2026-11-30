<?php

namespace App\Filament\Support\Compliance;

use App\Domain\Compliance\Models\ComplianceRule;
use App\Domain\Compliance\Services\ComplianceRules;
use App\Domain\Compliance\Services\RuleVerifications;
use App\Domain\Compliance\Support\RuleParameters;
use App\Domain\Compliance\Support\StateLevies;
use App\Domain\Identity\Models\User;
use App\Filament\Support\Review\Outcome;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Owner, 2026-11-29 ("what if the law changes — how can I modify it"): statutory rules changed on screen by a platform
 * administrator, in a normal form filled with today's values (RuleParameterFields), each as a step wizard ending in a
 * Review of every change:
 *
 * - Law change: a new version from the date the change takes effect (RuleVerifications::publishLawChange);
 * - Correct this version: the same version's figures were wrong (RuleVerifications::publishCorrection);
 * - Add rule for a state: the first PT / LWF rule for a state (RuleVerifications::publishStateRule).
 *
 * Every version starts as a draft that needs the official document, submitted evidence and a second platform
 * administrator's verification; nothing published is ever edited.
 */
final class RuleChangeActions
{
    public const TIMING = [
        'now' => 'Right away, from the date it takes effect',
        'verified' => 'Only after a second platform administrator verifies it',
    ];

    public static function lawChange(): Action
    {
        return Action::make('lawChange')->label('Law change')->icon(Heroicon::OutlinedScale)
            ->visible(fn (ComplianceRule $record) => self::platformAdmin() && $record->isResolvable())
            ->modalHeading(fn (ComplianceRule $record) => 'Law change: '.$record->name)
            ->modalDescription(fn (ComplianceRule $record) => "Publishes a new version from the date the change takes effect. {$record->label()} is not touched: months before that date keep using it.")
            ->modalWidth(Width::FourExtraLarge)->modalSubmitActionLabel('Publish the new version')
            ->fillForm(fn (ComplianceRule $record) => ['name' => $record->name, 'timing' => 'now', 'params' => RuleParameterFields::fill($record->code, $record->payload())])
            ->steps(fn (ComplianceRule $record) => [
                Step::make('What changed')->description('The date, the notification and the source')
                    ->schema(self::whatChanged($record->effective_from->copy()->addDay())),
                Step::make('New values')->description('Filled with the values in force: change what the law changed')
                    ->schema([Group::make(RuleParameters::inCurrencyOf($record->jurisdiction, fn () => RuleParameterFields::schema($record->code, $record->payload())))->statePath('params')->columns(2)]),
                Step::make('Review')->schema([
                    Text::make(fn (Get $get) => RuleParameters::inCurrencyOf($record->jurisdiction, fn () => self::review('law', $record->code, $record->payload(), $get, $record, self::nextVersion($record->code, $record->state))))->columnSpanFull(),
                ]),
            ])
            ->action(function (ComplianceRule $record, array $data, Action $action) {
                try {
                    $rule = app(RuleVerifications::class)->publishLawChange($record, RuleParameterFields::payload($record->code, (array) ($data['params'] ?? []), $record->payload()),
                        $data['effective_from'], (string) $data['reason'], self::user(), $data['source_url'] ?? null, $data['name'] ?? null, ($data['timing'] ?? 'now') === 'verified');
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title('Not published')->body($e->getMessage())->send();
                    $action->halt();

                    return;
                }
                Notification::make()->success()->title($rule->label().' published')
                    ->body('Takes effect from '.$rule->effective_from->format('j M Y').'. Next: attach the official document and submit the evidence; a second platform administrator verifies it.')->send();
            });
    }

    /** Replaces the JSON "Publish corrected version": the same version's figures were wrong (not a change in the law). */
    public static function correction(): Action
    {
        return Action::make('publishCorrection')->label('Correct this version')->icon(Heroicon::OutlinedDocumentDuplicate)->color('gray')
            ->visible(fn () => self::platformAdmin())
            ->modalHeading(fn (ComplianceRule $record) => 'Correct '.$record->label())
            ->modalDescription('For figures this version got wrong from the start. Publishes a corrected DRAFT version; the existing one is never edited. For a change in the law from a later date, use Law change.')
            ->modalWidth(Width::FourExtraLarge)->modalSubmitActionLabel('Publish the correction')
            ->fillForm(fn (ComplianceRule $record) => ['effective_from' => $record->effective_from?->toDateString(), 'effective_to' => $record->effective_to?->toDateString(),
                'params' => RuleParameterFields::fill($record->code, $record->payload())])
            ->steps(fn (ComplianceRule $record) => [
                Step::make('What was wrong')->schema([
                    DatePicker::make('effective_from')->label('Applies from')->required()->helperText('Normally the same date as the version it corrects.'),
                    DatePicker::make('effective_to')->label('Applies until (optional)')->afterOrEqual('effective_from'),
                    Textarea::make('reason')->label('What was wrong, and the correct source')->required()->rows(3)->maxLength(2000),
                ]),
                Step::make('Corrected values')->schema([Group::make(RuleParameters::inCurrencyOf($record->jurisdiction, fn () => RuleParameterFields::schema($record->code, $record->payload())))->statePath('params')->columns(2)]),
                Step::make('Review')->schema([
                    Text::make(fn (Get $get) => RuleParameters::inCurrencyOf($record->jurisdiction, fn () => self::review('correction', $record->code, $record->payload(), $get, $record, self::nextVersion($record->code, $record->state))))->columnSpanFull(),
                ]),
            ])
            ->action(function (ComplianceRule $record, array $data, Action $action) {
                try {
                    $rule = app(RuleVerifications::class)->publishCorrection($record, RuleParameterFields::payload($record->code, (array) ($data['params'] ?? []), $record->payload()),
                        $data['effective_from'], $data['effective_to'] ?? null, (string) $data['reason'], self::user());
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title('Not published')->body($e->getMessage())->send();
                    $action->halt();

                    return;
                }
                Notification::make()->success()->title($rule->label().' published as a draft')->body('It needs its own evidence and a second platform administrator’s verification.')->send();
            });
    }

    public static function addStateRule(): Action
    {
        return Action::make('addStateRule')->label('Add rule for a state')->icon(Heroicon::OutlinedPlusCircle)
            ->visible(fn () => self::platformAdmin())
            ->modalHeading('Add a professional tax or labour welfare fund rule for a state')
            ->modalDescription('For a state that brings in a levy, or one PeopleOS does not hold a rule for yet. The values start from another state’s rule of your choice: change every one to the state’s own.')
            ->modalWidth(Width::FourExtraLarge)->modalSubmitActionLabel('Publish the rule')
            ->fillForm(fn () => ['code' => 'PT', 'timing' => 'now', 'template' => self::defaultTemplate('PT'), 'params' => self::templateState(self::defaultTemplate('PT'))])
            ->steps([
                Step::make('State')->description('The levy and the state')->schema([
                    Select::make('code')->label('Levy')->options(['PT' => 'Professional tax', 'LWF' => 'Labour welfare fund'])->required()->selectablePlaceholder(false)->live()
                        ->afterStateUpdated(function (Set $set, ?string $state) {
                            $set('state', null);
                            $set('template', self::defaultTemplate((string) $state));
                            $set('params', self::templateState(self::defaultTemplate((string) $state)));
                        }),
                    Select::make('state')->label('State or union territory')->required()->searchable()->live()
                        ->options(fn (Get $get) => self::statesWithoutRule((string) $get('code')))
                        ->helperText('Only states without a rule for this levy. A state that has one changes through Law change.')
                        ->afterStateUpdated(fn (Set $set, Get $get, ?string $state) => $set('name', $state ? (($get('code') === 'LWF' ? 'Labour welfare fund' : 'Professional tax').' – '.config("peopleos.compliance.states.{$state}")) : null)),
                    Select::make('template')->label('Start from the values of')->required()->live()->searchable()
                        ->options(fn (Get $get) => self::templates((string) $get('code')))
                        ->helperText('Its layout (slabs, months, amounts) is copied into the next step for you to change.')
                        ->afterStateUpdated(fn (Set $set, $state) => $set('params', self::templateState((int) $state))),
                ]),
                Step::make('What and when')->schema(self::whatChanged(null, true)),
                Step::make('Values')->description('Copied from the rule you chose: change every value to the state’s own')->schema([
                    Group::make(fn (Get $get) => RuleParameterFields::schema((string) $get('code'), self::templatePayload((int) $get('template'))))->statePath('params')->columns(2),
                ]),
                Step::make('Review')->schema([
                    Text::make(fn (Get $get) => self::review('state', (string) $get('code'), self::templatePayload((int) $get('template')), $get, null, self::nextVersion((string) $get('code'), $get('state'))))->columnSpanFull(),
                ]),
            ])
            ->action(function (array $data, Action $action) {
                $template = self::templatePayload((int) ($data['template'] ?? 0));
                try {
                    $rule = app(RuleVerifications::class)->publishStateRule((string) $data['code'], (string) $data['state'], RuleParameterFields::payload((string) $data['code'], (array) ($data['params'] ?? []), $template),
                        $data['effective_from'], (string) ($data['name'] ?? ''), (string) $data['reason'], self::user(), $data['source_url'] ?? null, ($data['timing'] ?? 'now') === 'verified');
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title('Not published')->body($e->getMessage())->send();
                    $action->halt();

                    return;
                }
                Notification::make()->success()->title($rule->label().' published')
                    ->body('Takes effect from '.$rule->effective_from->format('j M Y').'. Next: attach the official document and submit the evidence; a second platform administrator verifies it.')->send();
            });
    }

    /** The rule's parameters as plain rows ("Employee contribution: 12%") for the Parameters view. */
    public static function describe(ComplianceRule $record): array
    {
        return array_map(fn (array $row) => $row['label'].': '.$row['text'], RuleParameters::inCurrencyOf($record->jurisdiction, fn () => RuleParameters::rows($record->code, $record->payload())));
    }

    /** @return list<Field> */
    private static function whatChanged(?Carbon $after, bool $newRule = false): array
    {
        return [
            DatePicker::make('effective_from')->label('Takes effect from')->required()
                ->minDate($after?->toDateString())
                ->helperText($after ? 'The first day the new figures apply, as the notification says. It must be after '.$after->copy()->subDay()->format('j M Y').', when the version in force began.' : 'The first day the rule applies, as the Act or notification says.'),
            Textarea::make('reason')->label($newRule ? 'Under which Act or notification' : 'What changed, and under which notification')->required()->rows(3)->maxLength(2000)
                ->placeholder($newRule ? 'e.g. Meghalaya Professions, Trades, Callings and Employments Taxation Act, 1947 as amended in 2026; slabs from 1 April 2027' : 'e.g. ESIC notification S.O. 1234(E) of 1 March 2027 raises the wage ceiling to ₹25,000 from 1 April 2027'),
            TextInput::make('source_url')->label('Official source (link)')->url()->maxLength(500)
                ->helperText('The gazette or the authority’s own page. You attach the document itself when you submit the evidence.'),
            TextInput::make('name')->label($newRule ? 'Name of the rule' : 'Name of the new version')->required()->maxLength(255)
                ->helperText($newRule ? 'Shown in payroll workings and reports.' : 'Update it if it quotes a figure that changes.'),
            Radio::make('timing')->label('When payroll starts using it')->options(self::TIMING)->required()
                ->descriptions([
                    'now' => 'Salary previews and payroll use the new figures from the date. Until it is verified, payroll using it can be calculated but not finalized'.(ComplianceRules::enforced() ? '' : ' (when verified rules are enforced, as in production)').'.',
                    'verified' => 'Nothing changes until the verification. Payroll for months after the date keeps the old figures until then.',
                ]),
        ];
    }

    /** The Review step: every value that changes (old → new), the date and the source, and what happens next. */
    private static function review(string $kind, string $code, array $before, Get $get, ?ComplianceRule $of, int $version): Outcome
    {
        $outcome = Outcome::make('What happens when you publish')->data('rule-change-review', $kind);
        if ($code === '' || $before === []) {
            return $outcome->headline('Choose the levy, the state and the rule to start from first.')->status('idle', 'Not ready');
        }
        $after = RuleParameterFields::payload($code, (array) ($get('params') ?? []), $before);
        $problems = RuleParameters::problems($code, $after);
        $changes = RuleParameters::diff($code, $before, $after);
        $from = filled($get('effective_from')) ? Carbon::parse($get('effective_from')) : null;
        $name = $kind === 'correction' ? $of?->name : (string) ($get('name') ?: $of?->name);
        $state = $kind === 'state' && filled($get('state')) ? (string) config('peopleos.compliance.states.'.$get('state')) : null;
        $waits = ($get('timing') ?? 'now') === 'verified' && $kind !== 'correction';

        $outcome->headline(
            $from ? "Publishes {$name} v{$version}, ".($waits ? 'used by payroll from '.$from->format('j M Y').' once it is verified.' : 'used by payroll from '.$from->format('j M Y').'.') : 'Give the date it takes effect first.',
            $kind === 'state' ? 'Values copied from '.(self::templateLabel((int) $get('template')) ?? 'another state').': check every one against '.($state ?? 'the state').'’s own notification.' : null,
        );
        match (true) {
            $problems !== [] => $outcome->status('blocked', 'Fix these first')->problems('blocked', 'These values cannot be published', $problems),
            $from === null || blank($get('reason')) => $outcome->status('idle', 'Fill in the first step'),
            $kind !== 'state' && $changes === [] => $outcome->status('warning', 'Nothing changes')->problems('warning', 'No value is different', ['Change at least one value on the values step.']),
            default => $outcome->status('clear', 'Ready to publish'),
        };

        if ($kind === 'state') {
            $outcome->facts(collect(RuleParameters::rows($code, $after))->mapWithKeys(fn (array $row) => [$row['label'] => $row['text']])->all());
        } else {
            foreach ($changes as $change) {
                $outcome->change($change['label'], $change['before'], $change['after']);
            }
        }
        $outcome->fact($kind === 'correction' ? 'Applies from' : 'Takes effect from', $from?->format('j M Y'))
            ->fact($kind === 'correction' ? 'What was wrong' : 'Act or notification', $get('reason'))
            ->fact('Official source', $get('source_url'), empty: 'Not given');
        if ($state !== null) {
            $outcome->fact('State', $state);
        }

        if ($kind === 'law' && $of !== null && $from !== null) {
            $outcome->note("Months before {$from->format('j M Y')} keep {$of->label()}: back-dated reruns and arrears use the figures that applied then.", 'keep', 'Earlier months:');
        }
        if ($kind === 'state' && $state !== null && $from !== null && app(StateLevies::class)->{strtolower($code)}((string) $get('state'), $from) === false) {
            $outcome->note("{$state} is marked as not charging it: it is switched on from {$from->format('j M Y')}".($waits ? ' when the rule is verified.' : '.'), 'run', 'State:');
        }
        $outcome->note('It starts as a draft: attach the official document, submit the evidence, and a second platform administrator verifies it.', 'check', 'Next:')
            ->note('Payroll, salary previews, the reports and the website calculator read it from its date. Nothing published is ever edited: a later change is another version.', 'info', 'Where it applies:');

        return $outcome;
    }

    private static function nextVersion(string $code, ?string $state): int
    {
        return (int) ComplianceRule::query()->where('jurisdiction', 'IN')->where('code', $code)
            ->when($state === null, fn ($q) => $q->whereNull('state'), fn ($q) => $q->where('state', $state))->max('version') + 1;
    }

    /** @return array<string, string> states and union territories with no usable rule of the levy, "Name — not charged now" */
    private static function statesWithoutRule(string $code): array
    {
        if ($code === '') {
            return [];
        }
        $taken = ComplianceRule::query()->where('jurisdiction', 'IN')->where('code', $code)->whereNotNull('state')
            ->whereNotIn('verification_status', [ComplianceRule::SUPERSEDED, ComplianceRule::REJECTED])->pluck('state')->unique()->all();
        $levies = app(StateLevies::class);
        $out = [];
        foreach ((array) config('peopleos.compliance.states') as $state => $name) {
            if (! in_array($state, $taken, true)) {
                $out[$state] = $name.' — '.($levies->{strtolower($code)}($state) ? 'charged, no rule held yet' : 'not charged now');
            }
        }
        asort($out);

        return $out;
    }

    /** @return array<int, string> the rules of the levy to copy values from, latest version per state */
    private static function templates(string $code): array
    {
        return ComplianceRule::query()->where('jurisdiction', 'IN')->where('code', $code)->whereNotNull('state')
            ->whereNotIn('verification_status', [ComplianceRule::SUPERSEDED, ComplianceRule::REJECTED])->where('status', ComplianceRule::ACTIVE)
            ->orderBy('state')->orderByDesc('effective_from')->orderByDesc('version')->get()->groupBy('state')->map->first()
            ->mapWithKeys(fn (ComplianceRule $r) => [$r->getKey() => config("peopleos.compliance.states.{$r->state}", $r->state).' — '.$r->label().' ('.Str::limit((string) (RuleParameters::rows($r->code, $r->payload())[0]['text'] ?? ''), 90).')'])
            ->sort()->all();
    }

    private static function defaultTemplate(string $code): ?int
    {
        $preferred = $code === 'LWF' ? 'MH' : 'KA';
        $templates = self::templates($code);
        $match = ComplianceRule::query()->whereKey(array_keys($templates))->where('state', $preferred)->value('id');

        return $match !== null ? (int) $match : (array_key_first($templates) ?? null);
    }

    private static function templatePayload(int $id): array
    {
        return $id > 0 ? (ComplianceRule::query()->find($id)?->payload() ?? []) : [];
    }

    private static function templateState(?int $id): array
    {
        $rule = $id ? ComplianceRule::query()->find($id) : null;

        return $rule ? RuleParameterFields::fill($rule->code, $rule->payload()) : [];
    }

    private static function templateLabel(int $id): ?string
    {
        $rule = $id > 0 ? ComplianceRule::query()->find($id) : null;

        return $rule ? config("peopleos.compliance.states.{$rule->state}", $rule->state).' ('.$rule->label().')' : null;
    }

    private static function platformAdmin(): bool
    {
        return (bool) auth()->user()?->isPlatformAdmin();
    }

    private static function user(): User
    {
        /** @var User */
        return auth()->user();
    }
}
