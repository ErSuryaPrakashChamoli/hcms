<?php

namespace App\Filament\Pages;

use App\Domain\Experience\Services\RoleLens;
use App\Domain\Notifications\Mail\NotificationMail;
use App\Domain\People\Services\Birthdays as BirthdayService;
use App\Domain\People\Services\Occasions;
use App\Domain\Platform\Services\SettingsRepository;
use App\Support\Mail\MailFailures;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Wish templates: what the organisation sends someone on each special occasion (Occasions), whether it is e-mailed, and
 * which colleagues are told. Every occasion starts with a default text, so nothing here has to be filled in. For
 * celebration managers (celebration.manage); opened from Celebrations and Setup → Engage.
 */
class WishTemplates extends Page implements HasSchemas
{
    use InteractsWithSchemas;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelopeOpen;

    protected static ?string $title = 'Wish templates';

    protected static ?string $slug = 'wish-templates';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.wish-templates';

    public string $kind = 'birthday';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function canAccess(): bool
    {
        return app(TenantContext::class)->has() && (auth()->user()?->hasPermission('celebration.manage') ?? false);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->load();
    }

    public function choose(string $kind): void
    {
        if (isset(Occasions::KINDS[$kind])) {
            $this->kind = $kind;
            $this->load();
        }
    }

    public function form(Schema $schema): Schema
    {
        $colleagues = fn () => ! in_array($this->kind, Occasions::PRIVATE, true);

        return $schema->statePath('data')->components([
            Section::make(fn () => Occasions::KINDS[$this->kind]['label'])->schema([
                Grid::make(2)->schema([
                    Toggle::make('on')->label('Send this wish'),
                    Toggle::make('mail')->label('E-mail it too'),
                ]),
                TextInput::make('subject')->label('Subject')->required()->maxLength(Occasions::SUBJECT_MAX)->live(debounce: 400),
                Textarea::make('message')->label('Message')->required()->rows(9)->maxLength(Occasions::MESSAGE_MAX)->live(debounce: 400)
                    ->helperText(fn () => 'You can use '.implode(', ', array_keys(Occasions::placeholders($this->kind)))),
                Grid::make(2)->visible($colleagues)->schema([
                    Select::make('announce_to')->label('Tell colleagues in HumIQ')->options(BirthdayService::ANNOUNCE_TO)->required(),
                    Select::make('visible_to')->label('Who may see it')->options(BirthdayService::VISIBLE_TO)->required(),
                ]),
            ]),
        ]);
    }

    /** The text being edited, filled in with the viewer's name and sample values. @return array{subject: string, message: string} */
    public function preview(): array
    {
        $occasions = app(Occasions::class);
        $person = app(RoleLens::class)->employee(auth()->user())?->person;
        $name = (string) auth()->user()->name;

        return $occasions->compose($this->kind, (string) ($person?->first_name ?? strtok($name, ' ')), (string) ($person?->display_name ?? $name), $occasions->sample($this->kind),
            (string) ($this->data['subject'] ?? ''), (string) ($this->data['message'] ?? ''));
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);
        $data = $this->form->getState();
        $values = [
            $this->kind === 'birthday' ? 'greeting_enabled' : 'enabled' => (bool) $data['on'], 'mail' => (bool) $data['mail'],
            'mail_subject' => trim((string) $data['subject']), 'greeting_message' => trim((string) $data['message']),
        ];
        if (! in_array($this->kind, Occasions::PRIVATE, true)) {
            $values += ['announce_to' => (string) $data['announce_to'], 'visible_to' => (string) $data['visible_to']];
        }
        $occasions = app(Occasions::class);
        foreach ($values as $key => $value) {
            // Only what was changed is kept as the organisation's own; the rest follows HumIQ's defaults.
            if ($occasions->setting($this->kind, $key) !== $value) {
                app(SettingsRepository::class)->set(Occasions::settingKey($this->kind, $key), $value, 'Wish templates');
            }
        }
        Notification::make()->success()->title(Occasions::KINDS[$this->kind]['label'].' wish saved')->send();
    }

    /** Puts HumIQ's own text back in the form (kept once saved). */
    public function restoreDefault(): void
    {
        $this->form->fill(['subject' => config('humiq.settings')[Occasions::settingKey($this->kind, 'mail_subject')],
            'message' => config('humiq.settings')[Occasions::settingKey($this->kind, 'greeting_message')]] + $this->data);
    }

    /** The e-mail as it stands in the form, to the viewer only. */
    public function sendTest(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->form->validate();
        if (! RateLimiter::attempt('wish-test:'.auth()->id(), 5, fn () => true)) {
            Notification::make()->warning()->title('Wait a minute before sending another test')->send();

            return;
        }
        $wish = $this->preview();
        try {
            app(MailFailures::class)->handled(fn () => Mail::to(auth()->user()->email)->send(new NotificationMail($wish['subject'], $wish['message'],
                look: ['view' => 'mail.occasion', 'data' => ['emoji' => Occasions::KINDS[$this->kind]['emoji'], 'heading' => $wish['subject']]])));
            Notification::make()->success()->title('Test sent to '.auth()->user()->email)->send();
        } catch (Throwable $e) {
            report($e);
            Notification::make()->danger()->title(MailFailures::NOTICE)->send();
        }
    }

    private function load(): void
    {
        $occasions = app(Occasions::class);
        $this->resetErrorBag();
        $this->form->fill([
            'on' => $occasions->greets($this->kind), 'mail' => $occasions->mails($this->kind),
            'subject' => $occasions->setting($this->kind, 'mail_subject'), 'message' => $occasions->setting($this->kind, 'greeting_message'),
            'announce_to' => $occasions->setting($this->kind, 'announce_to'), 'visible_to' => $occasions->setting($this->kind, 'visible_to'),
        ]);
    }
}
