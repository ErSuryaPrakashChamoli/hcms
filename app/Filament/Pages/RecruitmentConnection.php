<?php

namespace App\Filament\Pages;

use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Compensation\Services\SalaryAssignments;
use App\Domain\Compensation\Services\StructureMatches;
use App\Domain\Compensation\Support\StructureMatch;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Services\RecruitmentDocuments;
use App\Domain\Employment\Services\RecruitmentReviews;
use App\Domain\Enterprise\Models\WebhookDelivery;
use App\Domain\Enterprise\Services\Webhooks;
use App\Domain\Integration\Models\InboundEvent;
use App\Domain\Integration\Models\IntegrationSystem;
use App\Domain\Integration\Services\InboundEvents;
use App\Domain\Integration\Services\IntegrationMappings;
use App\Domain\Integration\Services\IntegrationSystems;
use App\Domain\Integration\Services\RecruitmentConnections;
use App\Domain\Integration\Support\LinkableEntities;
use App\Domain\Integration\Support\RecruitmentConnectionKit;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Organisation\Models\Company;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Resources\IntegrationSystems\IntegrationSystemResource;
use App\Filament\Support\ServiceDeskActions;
use App\Filament\Support\UpcomingJoinerActions;
use App\Support\Http\SafeHttp;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use UnitEnum;

/**
 * RMS integration: one recruitment connection — its health (connected, disabled, authentication or delivery failures, last
 * communication), the counts, the events it sent (event id, type, RMS application, HumIQ employee, received, status, error
 * code and message) with the needs-review answers (map a value, link or confirm a returning employee or duplicate, give a
 * missing joining date, reprocess, close), the hand-overs (offered pay drafted by HR, documents), the webhook deliveries
 * (retry) and the connection's settings and rotations. No secret and no personal detail beyond the joiner's code is shown.
 * Each organisation sees only its own connections. Opens for integration.view; every change needs integration.manage.
 */
class RecruitmentConnection extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserPlus;

    protected static string|UnitEnum|null $navigationGroup = 'Integrations';

    protected static ?string $title = 'Recruitment connection';

    protected static ?string $slug = 'recruitment-connection';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.recruitment-connection';

    #[Url]
    public ?int $system = null;

    private ?IntegrationSystem $record = null;

    /** @var array<int, string> */
    private array $employeeCodes = [];

    /** @var array<int, ?InboundEvent> */
    private array $toAnswer = [];

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user !== null && app(TenantContext::class)->has() && $user->hasPermission('integration.view');
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->system ??= (int) request()->integer('system');
        abort_if($this->connection() === null, 404);
    }

    /** Opens the connection with the question to answer: the event's own, or that of the earlier event it waits for. */
    public static function reviewUrl(InboundEvent $event): string
    {
        $ask = app(RecruitmentReviews::class)->toAnswer($event);

        return static::getUrl(['system' => $event->integration_system_id]
            + ($ask !== null && RecruitmentReviews::answerable($ask) ? ['tableAction' => 'answer', 'tableActionRecord' => $ask->id] : []));
    }

    /** The parked event this row's answer goes to (null when there is nothing to answer in the form). Memoised per request. */
    private function toAnswer(InboundEvent $event): ?InboundEvent
    {
        if (! $event->needsReview()) {
            return null;
        }
        if (! array_key_exists($event->id, $this->toAnswer)) {
            $ask = app(RecruitmentReviews::class)->toAnswer($event);
            $this->toAnswer[$event->id] = $ask !== null && RecruitmentReviews::answerable($ask) ? $ask : null;
        }

        return $this->toAnswer[$event->id];
    }

    public function getTitle(): string
    {
        return $this->connection()?->name ?? 'Recruitment connection';
    }

    public function connection(): ?IntegrationSystem
    {
        if ($this->record === null && $this->system) {
            $this->record = IntegrationSystem::query()->whereKey($this->system)->where('kind', RecruitmentConnections::KIND)->first();
        }

        return $this->record;
    }

    /** @return array<string, mixed> */
    public function health(): array
    {
        return app(RecruitmentConnections::class)->health($this->connection());
    }

    /** @return Collection<int, RecruitmentHandOver> */
    public function handOvers(): Collection
    {
        return RecruitmentHandOver::query()->where('integration_system_id', $this->system)->with('employee')
            ->latest('updated_at')->limit(20)->get();
    }

    /** @return Collection<int, WebhookDelivery> */
    public function deliveries(): Collection
    {
        $endpoint = app(RecruitmentConnections::class)->endpoint($this->connection());

        return $endpoint === null ? collect() : WebhookDelivery::query()->where('webhook_endpoint_id', $endpoint->id)->latest('id')->limit(20)
            ->get(['id', 'event', 'event_id', 'status', 'attempts', 'response_code', 'response_excerpt', 'created_at', 'delivered_at', 'subject_key', 'acknowledged_at', 'webhook_endpoint_id']);
    }

    public function waitsBehind(WebhookDelivery $delivery): bool
    {
        return $delivery->status === 'pending' && app(Webhooks::class)->waitsBehind($delivery);
    }

    public function receiver(): ?string
    {
        $url = app(RecruitmentConnections::class)->endpoint($this->connection())?->url;

        return filled($url) ? SafeHttp::redact($url) : null;
    }

    /** The joiner's code, read in the reader's own access scope (null outside it). Memoised per request. */
    public function employeeCode(int $employeeId): ?string
    {
        $code = $this->employeeCodes[$employeeId] ??= (string) Employee::query()->whereKey($employeeId)->value('employee_code');

        return $code !== '' ? $code : null;
    }

    public function employeeUrl(?int $employeeId): ?string
    {
        return $employeeId !== null && auth()->user()->can('view', Employee::query()->find($employeeId) ?? new Employee) ? EmployeeResource::getUrl('view', ['record' => $employeeId]) : null;
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => InboundEvent::query()->where('integration_system_id', $this->system))
            ->heading('Events')
            ->columns([
                TextColumn::make('external_event_id')->label('Event id')->searchable()->limit(28)->copyable(),
                TextColumn::make('event_type')->label('Event')->badge()->color('gray'),
                TextColumn::make('subject_reference')->label('Application')->searchable()->placeholder('—'),
                TextColumn::make('employee')->label('Employee')->placeholder('—')
                    ->state(fn (InboundEvent $record) => $record->employee_id !== null ? $this->employeeCode((int) $record->employee_id) : null),
                TextColumn::make('received_at')->label('Received')->dateTime('d M Y, H:i')->sortable(),
                TextColumn::make('status')->badge()->formatStateUsing(fn (string $state) => InboundEvent::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        'succeeded' => 'success', 'failed', 'dead_letter' => 'danger', 'needs_review' => 'warning', 'retrying', 'processing' => 'info', default => 'gray'
                    }),
                TextColumn::make('error_code')->label('Error code')->placeholder('—')
                    ->state(fn (InboundEvent $record) => $record->status === 'needs_review' ? 'needs_review' : (in_array($record->status, ['failed', 'dead_letter'], true) ? ($record->result['rejected'] ?? $record->status) : null)),
                TextColumn::make('last_error')->label('Message')->limit(70)->placeholder('—')->wrap(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([SelectFilter::make('status')->options(InboundEvent::STATUSES)])
            ->recordActions([
                $this->answerAction(),
                Action::make('reprocess')->label('Reprocess')->icon('heroicon-m-arrow-path')->color('warning')
                    ->visible(fn (InboundEvent $record) => in_array($record->status, ['failed', 'dead_letter', 'needs_review'], true) && $this->canManage())
                    ->schema([Textarea::make('reason')->label('Reason')->required()->maxLength(500)])
                    ->action(fn (InboundEvent $record, array $data) => ServiceDeskActions::run(fn () => app(InboundEvents::class)->reprocess($record, auth()->user(), $data['reason']), 'Queued again')),
                Action::make('close')->label('Close')->icon('heroicon-m-x-circle')->color('gray')
                    ->visible(fn (InboundEvent $record) => $record->status === 'needs_review' && $this->canManage())
                    ->schema([Textarea::make('reason')->label('Reason')->required()->maxLength(500)])
                    ->action(fn (InboundEvent $record, array $data) => ServiceDeskActions::run(fn () => app(InboundEvents::class)->dismiss($record, auth()->user(), $data['reason']), 'Closed')),
                Action::make('details')->label('Details')->icon('heroicon-m-eye')->color('gray')->modalSubmitAction(false)
                    ->schema(fn (InboundEvent $record) => [
                        TextEntry::make('i')->label('Idempotency key')->state($record->idempotency_key),
                        TextEntry::make('c')->label('Correlation id')->state($record->correlation_id),
                        TextEntry::make('o')->label('Occurred')->state($record->payload_metadata['occurred_at'] ?? '—'),
                        TextEntry::make('a')->label('Attempts')->state((string) $record->attempts),
                        TextEntry::make('k')->label('Payload keys')->state(implode(', ', $record->payload_metadata['keys'] ?? []) ?: '—'),
                        TextEntry::make('r')->label('Result')->state(json_encode($record->result ?? []) ?: '—'),
                    ]),
            ]);
    }

    /** Whether the receiver was made before its URL was known (webhooks are held until it is entered). */
    public function awaitingReceiver(): bool
    {
        return (bool) app(RecruitmentConnections::class)->endpoint($this->connection())?->awaitingUrl();
    }

    private function receiverAction(string $name, string $label): Action
    {
        return Action::make($name)->label($label)->icon('heroicon-m-arrow-uturn-left')
            ->schema([TextInput::make('url')->label('Webhook receiver URL')->required()->url()->maxLength(2048)])
            ->action(function (array $data) {
                try {
                    $made = app(RecruitmentConnections::class)->setWebhook($this->connection(), $data['url'], auth()->user());
                    $this->secretShown('Receiver saved', $made['secret'], 'Webhook secret');
                } catch (Throwable $e) {
                    ServiceDeskActions::refuse($e->getMessage());
                }
            });
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('settings')->label('Settings')->icon('heroicon-m-cog-6-tooth')->color('gray')->visible(fn () => $this->canManage())
                ->fillForm(fn () => ['company_ids' => $this->connection()->permittedCompanyIds(), 'create_on' => $this->connection()->setting('create_on', 'offer_released'),
                    'invite_preboarding' => (bool) $this->connection()->setting('invite_preboarding', false)])
                ->schema([
                    CheckboxList::make('company_ids')->label('Companies it may hire into')->required()->columns(2)->options(fn () => Company::query()->orderBy('name')->pluck('name', 'id')->all()),
                    Radio::make('create_on')->label('Create the upcoming joiner')->options(RecruitmentConnections::CREATE_ON)->required(),
                    Toggle::make('invite_preboarding')->label('Offer the profile-completion mail for new joiners'),
                ])
                ->action(fn (array $data) => ServiceDeskActions::run(fn () => app(RecruitmentConnections::class)->updateSettings($this->connection(), $data, auth()->user()), 'Saved')),
            $this->receiverAction('addReceiver', 'Add receiver URL')->color('warning')->visible(fn () => $this->canManage() && $this->awaitingReceiver()),
            Action::make('test')->label('Send a test')->icon('heroicon-m-signal')->color('gray')
                ->visible(fn () => $this->canManage() && app(RecruitmentConnections::class)->endpoint($this->connection()) !== null && ! $this->awaitingReceiver())
                ->action(function () {
                    $delivery = app(Webhooks::class)->sendTest(app(RecruitmentConnections::class)->endpoint($this->connection()));
                    $ok = $delivery->status === 'delivered';
                    Notification::make()->{$ok ? 'success' : 'danger'}()->title($ok ? 'The receiver answered '.$delivery->response_code : 'The receiver did not answer')
                        ->body($ok ? null : 'HTTP '.($delivery->response_code ?? '—'))->send();
                }),
            Action::make('kit')->label('Connection kit')->icon('heroicon-m-arrow-down-tray')->color('gray')
                ->action(fn (): StreamedResponse => response()->streamDownload(
                    fn () => print (RecruitmentConnectionKit::markdown($this->connection(), $this->awaitingReceiver() ? null : app(RecruitmentConnections::class)->endpoint($this->connection())?->url)),
                    'humiq-connection-kit-'.$this->connection()->code.'.md', ['Content-Type' => 'text/markdown; charset=UTF-8'])),
            ActionGroup::make([
                $this->receiverAction('receiver', 'Webhook receiver URL'),
                Action::make('rotateKey')->label('New API key')->icon('heroicon-m-key')->requiresConfirmation()
                    ->modalDescription('The current key stops working at once.')
                    ->schema([Textarea::make('reason')->label('Reason')->required()->maxLength(500)])
                    ->action(function (array $data) {
                        try {
                            $this->secretShown('New API key', app(RecruitmentConnections::class)->rotateApiKey($this->connection(), auth()->user(), $data['reason']), 'API key');
                        } catch (Throwable $e) {
                            ServiceDeskActions::refuse($e->getMessage());
                        }
                    }),
                Action::make('rotateSigning')->label('New signing secret')->icon('heroicon-m-finger-print')->requiresConfirmation()
                    ->modalDescription('The current secret stops working at once.')
                    ->action(function () {
                        try {
                            $this->secretShown('New signing secret', app(IntegrationSystems::class)->rotateSecret($this->connection(), auth()->user()), 'Signing secret');
                        } catch (Throwable $e) {
                            ServiceDeskActions::refuse($e->getMessage());
                        }
                    }),
                Action::make('rotateWebhook')->label('New webhook secret')->icon('heroicon-m-shield-check')
                    ->visible(fn () => app(RecruitmentConnections::class)->endpoint($this->connection()) !== null)
                    ->schema([
                        TextInput::make('grace')->label('Old secret still signs for (hours)')->numeric()->minValue(Webhooks::GRACE_HOURS_MIN)->maxValue(Webhooks::GRACE_HOURS_MAX)->default(24)->required(),
                        Textarea::make('reason')->label('Reason')->required()->maxLength(500),
                    ])
                    ->action(function (array $data) {
                        try {
                            $secret = app(Webhooks::class)->rotateSecret(app(RecruitmentConnections::class)->endpoint($this->connection()), auth()->user(), (int) $data['grace'], $data['reason']);
                            $this->secretShown('New webhook secret', $secret, 'Webhook secret');
                        } catch (Throwable $e) {
                            ServiceDeskActions::refuse($e->getMessage());
                        }
                    }),
                Action::make('pause')->label(fn () => $this->connection()->isActive() ? 'Pause' : 'Resume')
                    ->icon(fn () => $this->connection()->isActive() ? 'heroicon-m-pause' : 'heroicon-m-play')->requiresConfirmation()
                    ->action(fn () => ServiceDeskActions::run(fn () => app(RecruitmentConnections::class)->setActive($this->connection(), ! $this->connection()->isActive(), auth()->user()),
                        $this->connection()->isActive() ? 'Paused' : 'Resumed')),
                Action::make('hub')->label('Mappings and references')->icon('heroicon-m-arrows-right-left')
                    ->url(fn () => IntegrationSystemResource::getUrl('edit', ['record' => $this->system])),
            ])->label('Manage')->icon('heroicon-m-ellipsis-vertical')->button()->color('gray')->visible(fn () => $this->canManage()),
        ];
    }

    /** Offered pay → a salary draft HR owns (never approved automatically). */
    public function draftSalaryAction(): Action
    {
        return Action::make('draftSalary')->label('Draft salary')->icon('heroicon-m-banknotes')->size('sm')->link()
            ->visible(fn () => auth()->user()->hasPermission('compensation.propose'))
            ->fillForm(function (array $arguments) {
                $handOver = $this->handOver($arguments);

                return ['effective_from' => $handOver?->expected_joining_date?->toDateString(), 'salary_structure_id' => $this->draftStructure($handOver),
                    'ctc_annual' => $handOver?->offered_ctc, 'variable_target_annual' => $handOver?->offered_variable_pay, 'submit' => false];
            })
            ->schema(fn (array $arguments) => [
                Text::make(fn () => $this->offeredPayNote($this->handOver($arguments))),
                DatePicker::make('effective_from')->label('From')->required(),
                Select::make('salary_structure_id')->label('Salary structure')->required()->searchable()
                    ->options(fn () => SalaryStructure::query()->orderBy('name')->limit(500)->get()->mapWithKeys(fn ($s) => [$s->id => $s->name.' ('.$s->code.')'])->all()),
                TextInput::make('ctc_annual')->label('Annual CTC')->numeric()->minValue(0)->required(),
                TextInput::make('variable_target_annual')->label('Variable pay (part of the CTC)')->numeric()->minValue(0)
                    ->rule(fn (Get $get) => fn (string $attribute, mixed $value, Closure $fail) => filled($value) && (float) $value > (float) $get('ctc_annual')
                        ? $fail('The variable pay is part of the CTC and cannot be more than it.') : null),
                Toggle::make('submit')->label('Submit for approval now'),
            ])
            ->action(function (array $arguments, array $data) {
                $handOver = $this->handOver($arguments) ?? throw new RuntimeException('Not found.');
                $employee = Employee::query()->findOrFail($handOver->employee_id);
                ServiceDeskActions::run(fn () => app(SalaryAssignments::class)->propose($employee, ['effective_from' => $data['effective_from'],
                    'salary_structure_id' => $data['salary_structure_id'], 'ctc_mode' => 'amount', 'ctc_annual' => $data['ctc_annual'],
                    'variable_target_annual' => filled($data['variable_target_annual'] ?? null) ? $data['variable_target_annual'] : null, 'currency' => $handOver->offer_currency,
                    'reason' => 'Offered pay from '.$this->connection()->name.' (offer '.($handOver->offer_reference ?? $handOver->application_reference).')'], auth()->user(), (bool) $data['submit']),
                    $data['submit'] ? 'Salary proposed' : 'Salary draft saved');
            });
    }

    /** The structure the recruitment system chose, else the one HumIQ's own rules give this joiner (none when two apply equally). */
    private function draftStructure(?RecruitmentHandOver $handOver): ?int
    {
        return match (true) {
            $handOver?->employee_id === null => null,
            $handOver->salary_structure_id !== null => $handOver->salary_structure_id,
            default => app(StructureMatches::class)->best($handOver->employee_id, $handOver->expected_joining_date)?->structure->id,
        };
    }

    /** What the form cannot show in a field: the currency, the one-time joining bonus, and a chosen structure that does not apply. */
    private function offeredPayNote(?RecruitmentHandOver $handOver): string
    {
        if ($handOver === null) {
            return '';
        }
        $notes = $handOver->offer_currency ? ["Offered in {$handOver->offer_currency}, for one year."] : [];
        if ((float) $handOver->offered_joining_bonus > 0) {
            $notes[] = 'A joining bonus of '.number_format((float) $handOver->offered_joining_bonus, 2).' was also offered. It is paid once and is not part of the CTC.';
        }
        if ($handOver->employee_id !== null && $handOver->salary_structure_id !== null
            && ! collect(app(StructureMatches::class)->for($handOver->employee_id, $handOver->expected_joining_date))->contains(fn (StructureMatch $m) => $m->structure->id === $handOver->salary_structure_id)) {
            $notes[] = 'The salary structure chosen in '.$this->connection()->name.' does not apply to this joiner here: check their grade and company, or choose another.';
        }

        return implode(' ', $notes);
    }

    /** Everything handed over about one joiner (the same as on the upcoming joiners register). */
    public function handOverDetailsAction(): Action
    {
        return Action::make('handOverDetails')->label('Details')->icon('heroicon-m-identification')->size('sm')->link()
            ->visible(fn (array $arguments) => $this->seesDetails($this->handOver($arguments)))
            ->modalHeading(fn (array $arguments) => 'Details from recruitment: '.$this->handOver($arguments)?->employee?->person?->display_name)
            ->modalWidth('5xl')->modalSubmitAction(false)->modalCancelActionLabel('Close')
            ->modalContent(fn (array $arguments) => UpcomingJoinerActions::recruitmentDetails($this->handOver($arguments)));
    }

    public function seesDetails(?RecruitmentHandOver $handOver): bool
    {
        return $handOver?->employee !== null && UpcomingJoinerActions::seesRecruitmentDetails($handOver->employee);
    }

    public function retryDocumentsAction(): Action
    {
        return Action::make('retryDocuments')->label('Fetch again')->icon('heroicon-m-arrow-path')->size('sm')->link()
            ->visible(fn () => $this->canManage())
            ->action(function (array $arguments) {
                $handOver = $this->handOver($arguments);
                $count = $handOver !== null ? app(RecruitmentDocuments::class)->retry($handOver) : 0;
                Notification::make()->success()->title($count === 0 ? 'Nothing to fetch' : "{$count} queued")->send();
            });
    }

    public function retryDeliveryAction(): Action
    {
        return Action::make('retryDelivery')->label('Retry')->icon('heroicon-m-arrow-path')->size('sm')->link()
            ->visible(fn () => auth()->user()->hasPermission('webhook.manage'))
            ->action(function (array $arguments) {
                $endpoint = app(RecruitmentConnections::class)->endpoint($this->connection());
                $delivery = WebhookDelivery::query()->where('webhook_endpoint_id', $endpoint?->id)->find((int) ($arguments['delivery'] ?? 0));
                if ($delivery === null) {
                    return;
                }
                ServiceDeskActions::run(function () use ($delivery) {
                    if ($delivery->isFailed()) {
                        return app(Webhooks::class)->replay($delivery, auth()->user());
                    }

                    return app(Webhooks::class)->deliver($delivery->id, force: true);
                }, 'Sent again');
            });
    }

    /** needs review: the questions HumIQ asked, answered in one form; then the event runs again. */
    private function answerAction(): Action
    {
        return Action::make('answer')->label('Answer')->icon('heroicon-m-chat-bubble-left-right')->color('primary')
            ->visible(fn (InboundEvent $record) => $this->canManage() && $this->toAnswer($record) !== null)
            ->modalHeading(fn (InboundEvent $record) => 'Needs review: '.$record->subject_reference)
            ->schema(fn (InboundEvent $record) => ($ask = $this->toAnswer($record)) !== null ? $this->answerFields($ask) : [])
            ->action(function (InboundEvent $record, array $data) {
                try {
                    // A waiting event is applied by itself once the earlier one is answered.
                    $record = $this->toAnswer($record) ?? throw new RuntimeException('This was already answered.');
                    $answers = $this->applyAnswers($record, $data);
                    app(InboundEvents::class)->answer($record, $answers, auth()->user());
                    app(InboundEvents::class)->reprocess($record->refresh(), auth()->user(), 'Answered on the connection page');
                    $this->toAnswer = [];
                    Notification::make()->success()->title('Answered')->send();
                } catch (Throwable $e) {
                    ServiceDeskActions::refuse($e->getMessage());
                }
            });
    }

    /** @return list<Component> */
    private function answerFields(InboundEvent $event): array
    {
        $fields = [];
        foreach (array_values((array) $event->review) as $i => $q) {
            $kind = $q['kind'] ?? '';
            $message = (string) ($q['message'] ?? '');
            if ($kind === 'mapping') {
                $dimension = (string) ($q['dimension'] ?? '');
                $fields[] = Select::make("map_{$i}")->label($message)->searchable()->placeholder('Choose the record it means')
                    ->options(fn () => $this->recordsFor($dimension, $q))
                    ->required(fn ($get) => ! ($q['optional'] ?? false) || ! $get("skip_{$i}"));
                if ($q['optional'] ?? false) {
                    $fields[] = Toggle::make("skip_{$i}")->label('Leave it blank for this joiner')->live();
                }
            } elseif (in_array($kind, ['returning_employee', 'possible_duplicate'], true)) {
                $visible = Employee::query()->with('person')->whereKey(collect($q['matches'] ?? [])->pluck('employee_id')->all())->get();
                $options = $kind === 'returning_employee' ? ['new' => 'Hire as a new person'] : ['new' => 'A different person: create the joiner'];
                if ($kind === 'returning_employee') {
                    foreach ($visible as $e) {
                        $options['link:'.$e->id] = "Link {$e->employee_code} · {$e->person?->display_name} (".$e->lifecycle_state?->getLabel().')';
                    }
                }
                $hidden = count($q['matches'] ?? []) - $visible->count();
                $fields[] = Radio::make("choice_{$i}")->label($message.($hidden > 0 ? " ({$hidden} on record you may not see.)" : ''))->options($options)->required();
            } elseif ($kind === 'missing') {
                $fields[] = DatePicker::make("date_{$i}")->label($message)->required();
            } else {
                $fields[] = Text::make($message);
            }
        }

        return $fields;
    }

    /** Saves mappings (for every later event) and returns the event's own answers. @return array<string, scalar> */
    private function applyAnswers(InboundEvent $event, array $data): array
    {
        $answers = [];
        foreach (array_values((array) $event->review) as $i => $q) {
            $kind = $q['kind'] ?? '';
            if ($kind === 'mapping') {
                $dimension = (string) ($q['dimension'] ?? '');
                if (($data["skip_{$i}"] ?? false) === true) {
                    $answers[$dimension === 'employee' ? 'manager' : 'skip.'.$dimension] = $dimension === 'employee' ? 'none' : 1;

                    continue;
                }
                $target = $dimension === 'employee'
                    ? Employee::query()->find((int) ($data["map_{$i}"] ?? 0))
                    : app(LinkableEntities::class)->find($dimension, (int) ($data["map_{$i}"] ?? 0));
                if (! $target instanceof Model) {
                    throw new RuntimeException('Choose the record for '.str_replace('_', ' ', $dimension).'.');
                }
                if ((string) ($q['value'] ?? '') !== '' && ($q['value'] ?? '') !== '(blank)') {
                    app(IntegrationMappings::class)->remember($this->connection(), $dimension, (string) $q['value'], $target);
                } elseif ($dimension === 'company') {
                    $answers['company'] = (int) $target->getKey();
                }
            } elseif ($kind === 'returning_employee') {
                $answers['returning'] = (string) $data["choice_{$i}"];
            } elseif ($kind === 'possible_duplicate') {
                $answers['duplicate'] = 'new';
            } elseif ($kind === 'missing') {
                $answers[(string) ($q['field'] ?? 'expected_joining_date')] = (string) $data["date_{$i}"];
            }
        }

        return $answers;
    }

    /** @return array<int, string> */
    private function recordsFor(string $dimension, array $q): array
    {
        if ($dimension === 'company') {
            return Company::query()->whereKey($this->connection()->permittedCompanyIds())->orderBy('name')->pluck('name', 'id')->all();
        }
        if ($dimension === 'employee') {
            return Employee::query()->with('person')->whereNotIn('lifecycle_state', [LifecycleState::Exited->value, LifecycleState::Alumni->value, LifecycleState::NotJoined->value,
                LifecycleState::PreEmployee->value, LifecycleState::Preboarding->value])->orderBy('employee_code')->limit(1000)->get()
                ->mapWithKeys(fn (Employee $e) => [$e->id => $e->employee_code.' · '.$e->person?->display_name])->all();
        }
        $class = LinkableEntities::TYPES[$dimension][0] ?? null;
        if ($class === null) {
            return [];
        }

        return $class::query()->orderBy('name')->limit(1000)->get()->mapWithKeys(fn (Model $m) => [$m->getKey() => $m->getAttribute('name').($m->getAttribute('code') ? ' ('.$m->getAttribute('code').')' : '')])->all();
    }

    private function handOver(array $arguments): ?RecruitmentHandOver
    {
        return RecruitmentHandOver::query()->where('integration_system_id', $this->system)->find((int) ($arguments['handOver'] ?? 0));
    }

    private function canManage(): bool
    {
        return auth()->user()->hasPermission('integration.manage');
    }

    private function secretShown(string $title, ?string $secret, string $label): void
    {
        $note = Notification::make()->success()->title($title);
        if ($secret !== null) {
            $note->body("{$label} (copy it now; it is not shown again): {$secret}")->persistent();
        }
        $note->send();
    }
}
