<?php

namespace App\Filament\Resources\ComplianceRules;

use App\Domain\Compliance\Models\ComplianceRule;
use App\Domain\Compliance\Models\ComplianceRuleParameter;
use App\Domain\Compliance\Services\ComplianceRules;
use App\Domain\Compliance\Services\RuleVerifications;
use App\Domain\Compliance\Support\ComplianceLaws;
use App\Domain\Compliance\Support\RuleParameters;
use App\Domain\Compliance\Support\RuleStandings;
use App\Domain\Identity\Models\User;
use App\Filament\Resources\ComplianceRules\Pages\ListComplianceRules;
use App\Filament\Resources\StatutoryRegistrations\StatutoryRegistrationResource;
use App\Filament\Support\Compliance\RuleChangeActions;
use App\Support\Storage\StagedUpload;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * The versioned statutory rule library (§32, Phase 5 Parts E–G). Read-only inside tenants. Platform
 * administrators submit official evidence, verify (never their own submission) or reject. Rule
 * payloads are never edited: a change is a new version.
 *
 * Owner, 2026-11-29 ("what if the law changes"): platform administrators publish those versions here in a normal form
 * filled with the values in force — Law change (a new version from a date), Correct this version, and Add rule for a
 * state (header) — besides the packs (RuleChangeActions). State PT & LWF switches whether a state charges them.
 */
class ComplianceRuleResource extends Resource
{
    protected static ?string $model = ComplianceRule::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static string|UnitEnum|null $navigationGroup = 'Compliance';

    protected static ?string $navigationLabel = 'Compliance rules';

    protected static ?int $navigationSort = 20;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Rule')->searchable()->wrap()->weight(FontWeight::Medium)
                    ->extraHeaderAttributes(['class' => 'pos-compliance-rule-col'])
                    ->description(fn (ComplianceRule $record) => implode(' · ', array_filter(['Version '.$record->version, self::authorityShort($record->authority)]))),
                TextColumn::make('code')->label('Law')->badge()->color('gray')->formatStateUsing(fn (string $state) => ComplianceLaws::for($state)['short'])
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('state')->label('Applies in')->state(fn (ComplianceRule $record) => ComplianceLaws::place($record))
                    ->sortable(query: fn (Builder $query, string $direction) => $query->orderBy('state_key', $direction)),
                TextColumn::make('effective_from')->label('Dates')->sortable()
                    ->formatStateUsing(fn (ComplianceRule $record) => $record->effective_to
                        ? $record->effective_from->format('j M Y').' – '.$record->effective_to->format('j M Y')
                        : 'From '.$record->effective_from->format('j M Y')),
                TextColumn::make('standing')->label('Today')->badge()
                    ->state(fn (ComplianceRule $record, $livewire) => self::standing($record, $livewire)['label'] ?? null)
                    ->color(fn (ComplianceRule $record, $livewire) => self::standing($record, $livewire)['tone'] ?? 'gray')
                    ->tooltip(fn (ComplianceRule $record, $livewire) => self::standing($record, $livewire)['note'] ?? null),
                TextColumn::make('verification_status')->label('Verification')->badge()
                    ->formatStateUsing(fn (string $state) => config("peopleos.compliance.verification_statuses.{$state}", $state))
                    ->icon(fn (string $state) => match ($state) {
                        'verified' => 'heroicon-m-check-badge', 'review' => 'heroicon-m-clock', 'draft' => 'heroicon-m-pencil-square', default => null,
                    })
                    ->color(fn (string $state) => match ($state) {
                        'verified' => 'success', 'review' => 'warning', 'draft' => 'danger', default => 'gray'
                    })
                    ->tooltip(fn (string $state) => RuleStandings::VERIFICATION[$state] ?? null),
                TextColumn::make('source_url')->label('Official source')->placeholder('—')->toggleable()
                    ->formatStateUsing(fn (?string $state) => filled($state) ? (parse_url($state, PHP_URL_HOST) ?: 'Open') : null)
                    ->url(fn (ComplianceRule $record) => $record->source_url ?: null, shouldOpenInNewTab: true)
                    ->icon('heroicon-m-arrow-top-right-on-square')->iconPosition('after')->color('primary'),
                TextColumn::make('authority')->placeholder('—')->wrap()->formatStateUsing(fn (?string $state) => self::authority($state))->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('source')->limit(50)->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('checksum')->limit(12)->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('verified_at')->dateTime()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('state')->label('State')->options(fn () => (array) config('peopleos.compliance.states'))->searchable(),
                SelectFilter::make('verification_status')->label('Verification')->options(config('peopleos.compliance.verification_statuses')),
            ])
            ->recordActions([
                // Owner, 2026-11-29: one sheet for everything about a version (its law, figures, source, verification and
                // evidence) in place of three view buttons; the changes and the verification steps under one menu.
                Action::make('view')->label('Open')->icon('heroicon-m-eye')->color('gray')
                    ->slideOver()->modalWidth(Width::ThreeExtraLarge)
                    ->modalHeading(fn (ComplianceRule $record) => $record->name)
                    ->modalDescription(fn (ComplianceRule $record) => ComplianceLaws::for($record->code)['label'].' · '.ComplianceLaws::place($record).' · version '.$record->version)
                    ->modalSubmitAction(false)->modalCancelActionLabel('Close')
                    ->modalContent(fn (ComplianceRule $record, $livewire) => view('filament.compliance.rule-sheet', self::sheet($record, $livewire))),
                ActionGroup::make([
                    ActionGroup::make([
                        // Owner, 2026-11-29: law changes and corrections in a normal form filled with the version's values.
                        RuleChangeActions::lawChange(),
                        RuleChangeActions::correction(),
                        // Owner, 2026-11-29: a proposed version (e.g. a Labour Code version) used by payroll from its date.
                        Action::make('putInForce')->label('Put in force')->icon('heroicon-m-play-circle')->color('success')
                            ->visible(fn (ComplianceRule $record) => self::platformAdmin() && $record->isProposed() && $record->isResolvable())
                            ->modalHeading(fn (ComplianceRule $record) => 'Put '.$record->label().' in force')
                            ->modalDescription(fn (ComplianceRule $record) => self::putInForceNote($record))
                            ->modalSubmitActionLabel('Put in force')
                            ->schema([Textarea::make('reason')->label('Why now, before its verification')->required()->rows(3)->maxLength(2000)
                                ->placeholder('e.g. The Code on Social Security, 2020 is in force from 21 Nov 2025 and replaced the Payment of Gratuity Act')])
                            ->action(fn (ComplianceRule $record, array $data) => StatutoryRegistrationResource::attempt(fn () => app(RuleVerifications::class)->putInForce($record, self::user(), (string) $data['reason']), 'Put in force')),
                    ])->dropdown(false),
                    ActionGroup::make([
                        Action::make('attachEvidence')->label('Attach evidence document')->icon('heroicon-m-paper-clip')
                            ->visible(fn (ComplianceRule $record) => in_array($record->verification_status, [ComplianceRule::DRAFT, ComplianceRule::REVIEW], true) && self::platformAdmin())
                            ->schema([
                                FileUpload::make('file')->label('Official document (PDF / saved page)')->disk(StagedUpload::disk())->directory('compliance-evidence/uploads')->required()->maxSize(20480),
                                DatePicker::make('retrieved_at')->label('Retrieved on')->required()->default(now())->maxDate(now()),
                                TextInput::make('source_url')->label('Retrieved from (URL)')->url(),
                            ])
                            ->action(function (ComplianceRule $record, array $data) {
                                StatutoryRegistrationResource::attempt(function () use ($record, $data) {
                                    $contents = (string) StagedUpload::storage()->get($data['file']);
                                    app(RuleVerifications::class)->attachEvidence($record, $contents, basename($data['file']), $data['retrieved_at'], $data['source_url'] ?? null, self::user());
                                    StagedUpload::storage()->delete($data['file']);
                                }, 'Evidence attached');
                            }),
                        Action::make('submit')->label('Submit evidence')->icon('heroicon-m-document-magnifying-glass')
                            ->visible(fn (ComplianceRule $record) => in_array($record->verification_status, [ComplianceRule::DRAFT, ComplianceRule::REVIEW], true) && self::platformAdmin())
                            ->schema(fn (ComplianceRule $record) => [
                                Select::make('authority')->options(config('peopleos.compliance.authorities'))->default($record->authority),
                                TextInput::make('source_url')->label('Official source URL')->url()->required()->helperText('Government or gazette site only.'),
                                TextInput::make('source_title')->required(),
                                DatePicker::make('source_published_date')->label('Published on (if stated)'),
                                DatePicker::make('effective_date')->required(),
                                DatePicker::make('retrieved_at')->label('Retrieved on')->required()->default(now())->maxDate(now()),
                                Textarea::make('requirement_text')->label('Requirement text (quoted)')->required()->rows(4),
                                KeyValue::make('mapping')->label('Payload parameter → requirement')->helperText('Quote the requirement for each parameter. Start with "NOT CONFIRMED" if the source does not establish it, or "NOT APPLICABLE: <why>".')->default(array_fill_keys(array_keys($record->payload()), ''))->required(),
                                TextInput::make('evidence_reference')->label('Evidence reference (file / retrieval note)'),
                                Textarea::make('notes')->rows(2),
                            ])
                            ->action(fn (ComplianceRule $record, array $data) => StatutoryRegistrationResource::attempt(fn () => app(RuleVerifications::class)->submit($record, $data, self::user()), 'Submitted for review')),
                        Action::make('verify')->icon('heroicon-m-check-badge')->color('success')->requiresConfirmation()
                            ->modalDescription('Confirm that the official evidence supports every payload parameter. Verified versions can be used for production payroll and can never be edited.')
                            ->visible(fn (ComplianceRule $record) => $record->verification_status === ComplianceRule::REVIEW && self::platformAdmin())
                            ->schema([Textarea::make('notes')->label('Verification notes')->required()->rows(3)])
                            ->action(fn (ComplianceRule $record, array $data) => StatutoryRegistrationResource::attempt(fn () => app(RuleVerifications::class)->verify($record, self::user(), $data['notes']), 'Rule verified')),
                        Action::make('reject')->icon('heroicon-m-x-circle')->color('danger')->requiresConfirmation()
                            ->visible(fn (ComplianceRule $record) => in_array($record->verification_status, [ComplianceRule::DRAFT, ComplianceRule::REVIEW], true) && self::platformAdmin())
                            ->schema([Textarea::make('reason')->required()->rows(2)])
                            ->action(fn (ComplianceRule $record, array $data) => StatutoryRegistrationResource::attempt(fn () => app(RuleVerifications::class)->reject($record, self::user(), $data['reason']), 'Rule rejected')),
                    ])->dropdown(false),
                ])->label('Manage')->tooltip('Change or verify this rule')->color('gray'),
            ])
            ->emptyStateHeading('No statutory rules loaded')
            ->emptyStateDescription('Run peopleos:compliance:sync on the platform to load the compliance packs.');
    }

    /** An authority's name (the packs use codes such as EPFO; versions published on screen may name it in full). */
    public static function authority(?string $authority): ?string
    {
        return filled($authority) ? (string) config("peopleos.compliance.authorities.{$authority}", $authority) : null;
    }

    /**
     * The authority under a rule's name: short where the packs use a code (EPFO, ESIC), left out where the code only says
     * "the state's authority" (the law's brief names it), as published otherwise (e.g. Haryana Labour Welfare Board).
     */
    public static function authorityShort(?string $authority): ?string
    {
        return match ($authority) {
            null, '', 'STATE_PT', 'STATE_LWF', 'STATE_LABOUR' => null,
            'MOLE' => 'Ministry of Labour', 'INCOME_TAX' => 'Income Tax Department', 'GST' => 'GSTN',
            default => $authority,
        };
    }

    /** What putting a proposed version in force does, in words (the confirmation's description). */
    public static function putInForceNote(ComplianceRule $record): string
    {
        $resolver = app(ComplianceRules::class);
        $today = $resolver->resolve($record->code, now(), $record->state, $record->jurisdiction);
        $from = $record->effective_from->format('j M Y');

        return "Payroll, salary previews, exits and the compliance reports use it for every date from {$from}"
            .($today ? ' — today in place of '.$today->label() : '').'; earlier months keep the version that applied then. '
            .'Its figures do not change, and it still needs a second platform administrator’s verification: while verified rules are enforced (always in production), payroll that uses it can be calculated but not finalized until then.';
    }

    /** Where a version stands today; the list page works it out for every version at once. */
    public static function standing(ComplianceRule $record, mixed $livewire = null): ?array
    {
        if (is_object($livewire) && method_exists($livewire, 'ruleStanding')) {
            return $livewire->ruleStanding($record);
        }
        $versions = ComplianceRule::query()->where('jurisdiction', $record->jurisdiction)->where('code', $record->code)->where('state_key', (string) ($record->state ?? ''))->get();

        return RuleStandings::of($versions)[$record->id] ?? null;
    }

    /**
     * Everything the rule sheet shows about a version: its law, where it stands, its figures, the source, the
     * verification trail and the evidence.
     *
     * @return array<string, mixed>
     */
    public static function sheet(ComplianceRule $record, mixed $livewire = null): array
    {
        $record->loadMissing(['verifications', 'evidenceDocuments', 'corrects']);
        $verifications = app(RuleVerifications::class);
        $submission = $record->verifications->where('action', 'submitted')->sortByDesc('id')->first();
        $open = in_array($record->verification_status, [ComplianceRule::DRAFT, ComplianceRule::REVIEW], true);

        return [
            'rule' => $record,
            'law' => ComplianceLaws::for($record->code),
            'place' => ComplianceLaws::place($record),
            'standing' => self::standing($record, $livewire),
            'verificationLabel' => config("peopleos.compliance.verification_statuses.{$record->verification_status}", $record->verification_status),
            'verificationNote' => RuleStandings::VERIFICATION[$record->verification_status] ?? null,
            'rows' => RuleParameters::inCurrencyOf($record->jurisdiction, fn () => RuleParameters::rows($record->code, $record->payload())),
            'authority' => self::authority($record->authority),
            'history' => $record->verifications->sortByDesc('id')->values(),
            'documents' => $record->evidenceDocuments,
            'coverage' => $submission ? ComplianceRuleParameter::query()->where('compliance_rule_verification_id', $submission->id)->orderBy('parameter')->get() : collect(),
            'gaps' => $open ? [...$verifications->coverageGaps($record, $submission), ...($record->evidenceDocuments->isNotEmpty() ? [] : ['No evidence document attached yet']),
                ...(($notice = $verifications->openNoticeFor($record)) ? ['Open regulatory notice: '.$notice->title] : [])] : [],
        ];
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

    public static function getPages(): array
    {
        return ['index' => ListComplianceRules::route('/')];
    }
}
