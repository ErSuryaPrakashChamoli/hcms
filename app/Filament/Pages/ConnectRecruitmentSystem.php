<?php

namespace App\Filament\Pages;

use App\Domain\Integration\Exceptions\IntegrationRejected;
use App\Domain\Integration\Models\IntegrationSystem;
use App\Domain\Integration\Services\RecruitmentConnections;
use App\Domain\Integration\Support\RecruitmentConnectionKit;
use App\Domain\Organisation\Models\Company;
use App\Filament\Support\Review\Outcome;
use App\Support\Http\SafeHttp;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * RMS integration: "Connect a recruitment system" — the step wizard an organisation administrator uses to connect its own
 * recruitment system (RecruitmentConnections::connect). The API key and the two secrets are shown once, on this page, right
 * after connecting; then the page waits for the recruitment system's connection test.
 */
class ConnectRecruitmentSystem extends Page implements HasSchemas
{
    use InteractsWithSchemas;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLink;

    protected static string|UnitEnum|null $navigationGroup = 'Integrations';

    protected static ?string $title = 'Connect a recruitment system';

    protected static ?string $slug = 'connect-recruitment-system';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.connect-recruitment-system';

    /** @var array<string, mixed> */
    public ?array $data = [];

    #[Locked]
    public ?int $systemId = null;

    /** @var array<string, string|null> shown once, right after connecting */
    #[Locked]
    public array $credentials = [];

    #[Locked]
    public ?string $connectedAt = null;

    public static function canAccess(): bool
    {
        $user = auth()->user();
        if ($user === null || ! app(TenantContext::class)->has()) {
            return false;
        }
        foreach (RecruitmentConnections::PERMISSIONS as $permission) {
            if (! $user->hasPermission($permission)) {
                return false;
            }
        }

        return true;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $companies = Company::query()->orderBy('name')->pluck('id')->all();
        $this->form->fill(['name' => 'RecruitmentEdge', 'code' => IntegrationSystem::query()->where('code', 'rms')->exists() ? '' : 'rms',
            'company_ids' => count($companies) === 1 ? $companies : [], 'create_on' => 'handed_over', 'invite_preboarding' => false, 'assign_salary' => true]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Wizard::make([
                Step::make('Connection')->icon(Heroicon::OutlinedLink)->schema([
                    TextInput::make('name')->label('Name')->required()->maxLength(80),
                    TextInput::make('code')->label('Connection code')->required()->maxLength(40)->regex('/^[a-z0-9][a-z0-9_-]{1,39}$/')
                        ->validationMessages(['regex' => 'Use lower-case letters, digits, - or _.'])
                        ->rule(fn () => fn (string $attribute, $value, $fail) => IntegrationSystem::query()->where('code', strtolower(trim((string) $value)))->exists() ? $fail('That code is taken.') : null),
                ]),
                Step::make('Companies')->icon(Heroicon::OutlinedBuildingOffice2)->schema([
                    CheckboxList::make('company_ids')->label('Companies it may hire into')->required()->columns(2)
                        ->options(fn () => Company::query()->orderBy('name')->pluck('name', 'id')->all()),
                ]),
                Step::make('Joiners')->icon(Heroicon::OutlinedUserPlus)->schema([
                    Radio::make('create_on')->label('Create the upcoming joiner')->options(RecruitmentConnections::CREATE_ON)->required(),
                    Toggle::make('invite_preboarding')->label('Offer the profile-completion mail for new joiners'),
                    Toggle::make('assign_salary')->label('Assign the salary approved in recruitment by itself')->default(true)
                        ->helperText('When the person is marked as joined, without another approval here. Off: HR assigns it.'),
                ]),
                Step::make('Receiver')->icon(Heroicon::OutlinedArrowUturnLeft)->schema([
                    TextInput::make('webhook_url')->label('Webhook receiver URL')->url()->maxLength(2048)
                        ->placeholder('https://rms.example.com/api/v1/hooks/humiq/hq_…')
                        ->helperText('Leave blank if you do not have it yet.'),
                ]),
                Step::make('Review')->icon(Heroicon::OutlinedClipboardDocumentCheck)->schema([
                    Text::make(fn (Get $get) => $this->outcome($get)),
                ]),
            ])->contained(false)->extraAttributes(['class' => 'pos-wizard pos-wizard-page'])
                ->submitAction(view('filament.pages.connect-recruitment-system.submit')),
        ]);
    }

    public function connect(): void
    {
        abort_unless(static::canAccess(), 403);
        $data = $this->form->getState();
        try {
            $made = app(RecruitmentConnections::class)->connect([
                'code' => strtolower(trim((string) $data['code'])), 'name' => trim((string) $data['name']), 'company_ids' => (array) $data['company_ids'],
                'create_on' => (string) $data['create_on'], 'invite_preboarding' => (bool) ($data['invite_preboarding'] ?? false), 'assign_salary' => (bool) ($data['assign_salary'] ?? true), 'webhook_url' => (string) $data['webhook_url'],
            ], auth()->user());
        } catch (IntegrationRejected|RuntimeException $e) {
            Notification::make()->danger()->title('Not connected')->body($e->getMessage())->send();

            return;
        }
        $this->systemId = (int) $made['system']->id;
        $this->connectedAt = now()->toIso8601String();
        $this->credentials = [
            'base_url' => rtrim((string) config('app.url'), '/').'/api/v1',
            'events_url' => rtrim((string) config('app.url'), '/').'/api/v1/integrations/'.$made['system']->code.'/events',
            'code' => $made['system']->code,
            'api_key' => $made['api_key'],
            'signing_secret' => $made['signing_secret'],
            'webhook_secret' => $made['webhook_secret'],
        ];
        Notification::make()->success()->title('Connected')->send();
    }

    /** Polled on the done screen: the recruitment system's connection test arrived. */
    public function tested(): ?string
    {
        if ($this->systemId === null) {
            return null;
        }
        $at = IntegrationSystem::query()->whereKey($this->systemId)->value('last_tested_at');

        return $at !== null && $this->connectedAt !== null && Carbon::parse($at)->gte(Carbon::parse($this->connectedAt)->subSecond())
            ? Carbon::parse($at)->format('d M Y, H:i:s') : null;
    }

    public function connectionUrl(): ?string
    {
        return $this->systemId !== null ? RecruitmentConnection::getUrl(['system' => $this->systemId]) : null;
    }

    public function downloadKit(): ?StreamedResponse
    {
        $system = $this->systemId !== null ? IntegrationSystem::query()->find($this->systemId) : null;
        if ($system === null) {
            return null;
        }
        $kit = RecruitmentConnectionKit::markdown($system, app(RecruitmentConnections::class)->endpoint($system)?->url);

        return response()->streamDownload(fn () => print ($kit), 'humiq-connection-kit-'.$system->code.'.md', ['Content-Type' => 'text/markdown; charset=UTF-8']);
    }

    private function outcome(Get $get): Outcome
    {
        $companies = Company::query()->whereKey((array) $get('company_ids'))->orderBy('name')->pluck('name')->all();

        return Outcome::make('What happens when you connect')
            ->headline(($get('name') ?: 'The recruitment system').' can hand over offers to '.($companies === [] ? 'no company yet' : implode(', ', $companies)).'.')
            ->status($companies === [] ? 'blocked' : (blank($get('webhook_url')) ? 'warning' : 'clear'), $companies === [] ? 'Not ready' : (blank($get('webhook_url')) ? 'Receiver URL later' : 'Ready'))
            ->fact('Connection code', $get('code') ?: '—')
            ->fact('Upcoming joiner', RecruitmentConnections::CREATE_ON[$get('create_on')] ?? '—')
            ->fact('Webhooks to', filled($get('webhook_url')) ? SafeHttp::redact((string) $get('webhook_url')) : 'Held until the receiver URL is added', 'employee.created, joined, not joined, joining date changed')
            ->note('An API key, a signing secret and a webhook secret are made and shown once.', 'keep')
            ->note('HumIQ never marks anyone as joined on its own.', 'check');
    }
}
