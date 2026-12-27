<?php

namespace App\Filament\Pages;

use App\Domain\Letters\Models\LetterSigner;
use App\Domain\Letters\Models\LetterSigningRequest;
use App\Domain\Letters\Services\LetterAcceptance;
use App\Domain\Letters\Services\Letters;
use App\Domain\Letters\Services\LetterSigning;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use RuntimeException;

/**
 * Documents and letters — e-signature: one signer's own step (?signer=), for people who sign for the organisation and for
 * employees signing their own letter alike, reached from My work / Task inbox, My HR or the letter's page. Only that signer
 * opens it (anyone else gets "not found", also from another tenant). The letter as issued, the signing order, and — when
 * it is their turn — Sign (full name typed + consent) or Decline (with a reason). Download the letter, and the signed copy
 * once complete. An employee signing their own letter is taken to the page their e-mail opens (LetterAcceptance).
 */
class SignLetter extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPencilSquare;

    protected static ?string $title = 'Sign letter';

    protected static ?string $slug = 'sign-letter';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.sign-letter';

    /** Locked: the step is fixed when the page opens (and checked on every call); the browser cannot point it elsewhere. */
    #[Locked, Url]
    public ?int $signer = null;

    public static function canAccess(): bool
    {
        return auth()->user() !== null;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $step = $this->step();
        abort_if($step === null, 404);
        // An employee signs on the page their e-mail opens: consent, signature and one-time code.
        if ($step->isEmployee() && app(LetterSigning::class)->driverOf($step->request)->signsInHumiq()) {
            $this->redirect(LetterAcceptance::link($step));

            return;
        }
        app(LetterSigning::class)->viewed($step, auth()->user());
    }

    /** Read once per request (reset after Sign / Decline); never kept between requests. */
    private ?LetterSigner $step = null;

    private bool $stepRead = false;

    /** The signed-in person's own step (null for anyone else). */
    public function step(): ?LetterSigner
    {
        if (! $this->stepRead) {
            $this->step = $this->signer !== null && auth()->user() !== null ? app(LetterSigning::class)->stepFor($this->signer, auth()->user()) : null;
            $this->stepRead = true;
        }

        return $this->step;
    }

    public function getTitle(): string
    {
        $number = $this->step()?->request?->letter?->number;

        return $number !== null ? "Sign letter {$number}" : 'Sign letter';
    }

    /** @return array<string, mixed> what the view shows */
    public function details(): array
    {
        $step = $this->step();
        abort_if($step === null, 404);
        $letter = $step->request->letter;
        $signing = app(LetterSigning::class);

        return [
            'step' => $step,
            'request' => $step->request,
            'letter' => $letter,
            'method' => $signing->driverOf($step->request)->label(),
            'mayAct' => $signing->mayAct($step),
            'page' => $letter->isDocx() ? null : app(Letters::class)->html($letter),
            'text' => $letter->isDocx() ? $letter->body : null,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('sign')->label('Sign')->icon(Heroicon::OutlinedPencilSquare)->color('success')
                ->visible(fn () => ($step = $this->step()) !== null && app(LetterSigning::class)->mayAct($step))
                ->modalHeading('Sign this letter')
                ->modalSubmitActionLabel('Sign')
                ->schema([
                    TextInput::make('typed_name')->label('Your full name')->required()->maxLength(255)->placeholder(fn () => $this->step()?->name),
                    Checkbox::make('consent')->label(fn () => LetterSigning::consent()['text'])->accepted(),
                ])
                ->action(fn (array $data) => $this->attempt(fn (LetterSigner $step) => app(LetterSigning::class)->sign($step, auth()->user(), (string) ($data['typed_name'] ?? ''),
                    (bool) ($data['consent'] ?? false), request()->ip(), request()->userAgent()), fn (LetterSigningRequest $r) => $r->isCompleted() ? 'Signed. The signed copy is ready.' : 'Signed', 'Not signed')),
            Action::make('decline')->label('Decline')->icon(Heroicon::OutlinedXMark)->color('danger')
                ->visible(fn () => ($step = $this->step()) !== null && app(LetterSigning::class)->mayAct($step))
                ->modalHeading('Decline to sign')
                ->schema([Textarea::make('reason')->label('Why')->required()->minLength(3)->maxLength(500)])
                ->action(fn (array $data) => $this->attempt(fn (LetterSigner $step) => app(LetterSigning::class)->decline($step, auth()->user(), (string) ($data['reason'] ?? ''),
                    request()->ip(), request()->userAgent()), fn () => 'Declined', 'Not declined')),
            Action::make('downloadLetter')->label('Download letter')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
                ->visible(fn () => $this->step() !== null)
                ->action(function () {
                    $file = app(LetterSigning::class)->letterFor($this->step() ?? abort(404), auth()->user());

                    return response()->streamDownload(fn () => print ($file['content']), $file['name'], ['Content-Type' => $file['mime']]);
                }),
            Action::make('downloadSigned')->label('Download signed copy')->icon(Heroicon::OutlinedDocumentCheck)->color('gray')
                ->visible(fn () => $this->step()?->request?->isCompleted() === true)
                ->action(function () {
                    try {
                        $file = app(LetterSigning::class)->downloadSigned(($this->step() ?? abort(404))->request, auth()->user());
                    } catch (RuntimeException $e) {
                        Notification::make()->danger()->title('Not downloaded')->body($e->getMessage())->send();

                        return null;
                    }

                    return response()->streamDownload(fn () => print ($file['content']), $file['name'], ['Content-Type' => $file['mime']]);
                }),
        ];
    }

    /**
     * @param  callable(LetterSigner): LetterSigningRequest  $callback
     * @param  callable(LetterSigningRequest): string  $success
     */
    private function attempt(callable $callback, callable $success, string $failure): void
    {
        $step = $this->step();
        abort_if($step === null, 404);
        try {
            $request = $callback($step);
            Notification::make()->success()->title($success($request))->send();
        } catch (RuntimeException $e) {
            Notification::make()->danger()->title($failure)->body($e->getMessage())->persistent()->send();
        } finally {
            $this->stepRead = false;
        }
    }
}
