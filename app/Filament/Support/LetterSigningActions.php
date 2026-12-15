<?php

namespace App\Filament\Support;

use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Letters\Models\Letter;
use App\Domain\Letters\Models\LetterSigner;
use App\Domain\Letters\Models\LetterSigningRequest;
use App\Domain\Letters\Services\LetterEmails;
use App\Domain\Letters\Services\LetterSigning;
use App\Filament\Pages\SignLetter;
use App\Filament\Support\Review\Outcome;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\ViewEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Documents and letters — e-signature on the letter's page: "Send for e-signature" (a step wizard: signers in order, the
 * employee too or not, expiry, Review), Sign (opens the signer's own step), Cancel, Check status (external providers),
 * Download signed copy, and the signing status panel. The rules are LetterSigning's.
 */
final class LetterSigningActions
{
    /** The letter's newest signing request with its signers (loaded once per record instance). */
    public static function latest(Letter $letter): ?LetterSigningRequest
    {
        return $letter->loadMissing(['latestSigningRequest.signers'])->latestSigningRequest;
    }

    /** @return list<Action> */
    public static function forLetter(): array
    {
        return [self::start(), self::sign(), self::cancel(), self::refresh(), self::downloadSigned()];
    }

    public static function start(): Action
    {
        $maxSigners = (int) config('humiq.letters.esign.max_signers', 6);
        $maxDays = (int) config('humiq.letters.esign.max_expiry_days', 90);

        return Action::make('esign')->label('Send for e-signature')->icon(Heroicon::OutlinedPencilSquare)->color('gray')
            ->visible(fn (Letter $record) => $record->status === 'issued' && auth()->user()->can('letter.issue') && app(LetterSigning::class)->available()
                && self::latest($record)?->isOpen() !== true)
            ->modalHeading('Send for e-signature')
            ->modalSubmitActionLabel('Send')
            ->fillForm(fn () => ['signer_ids' => [], 'employee_signs' => true, 'expires_in_days' => (int) config('humiq.letters.esign.default_expiry_days', 14)])
            ->steps([
                Step::make('Signers')->schema([
                    Select::make('signer_ids')->label('Sign for the organisation, in order')->multiple()->searchable()->maxItems($maxSigners)
                        ->options(fn () => LetterEmails::people()),
                    Toggle::make('employee_signs')->label('Employee signs their own letter'),
                ]),
                Step::make('Expiry')->schema([
                    TextInput::make('expires_in_days')->label('Expires after')->numeric()->integer()->minValue(1)->maxValue($maxDays)->suffix('days')->required(),
                ]),
                Step::make('Review')->schema([
                    Text::make(fn (Get $get, Letter $record) => self::review($record, $get))->columnSpanFull(),
                ]),
            ])
            ->action(function (Letter $record, array $data) {
                ServiceDeskActions::run(fn () => app(LetterSigning::class)->start($record, auth()->user(), array_map('intval', array_values((array) ($data['signer_ids'] ?? []))),
                    (bool) ($data['employee_signs'] ?? false), (int) ($data['expires_in_days'] ?? 0)), 'Sent for e-signature');
                $record->unsetRelation('latestSigningRequest');
            });
    }

    /** Opens the signer's own step, when it is the signed-in person's turn. */
    public static function sign(): Action
    {
        return Action::make('esignSign')->label('Sign')->icon(Heroicon::OutlinedPencilSquare)->color('success')
            ->visible(fn (Letter $record) => self::myTurn($record) !== null)
            ->url(fn (Letter $record) => ($step = self::myTurn($record)) !== null ? SignLetter::getUrl(['signer' => $step->id]) : null);
    }

    public static function cancel(): Action
    {
        return Action::make('esignCancel')->label('Cancel e-signature')->icon(Heroicon::OutlinedXCircle)->color('danger')
            ->visible(fn (Letter $record) => auth()->user()->can('letter.issue') && self::latest($record)?->isOpen() === true)
            ->modalDescription('The signers can no longer sign.')
            ->schema([Textarea::make('reason')->label('Why')->required()->minLength(3)->maxLength(500)])
            ->action(function (Letter $record, array $data) {
                ServiceDeskActions::run(fn () => app(LetterSigning::class)->cancel(self::latest($record), auth()->user(), (string) $data['reason']), 'E-signature cancelled');
                $record->unsetRelation('latestSigningRequest');
            });
    }

    /** External providers only: read the request's state from the provider now. */
    public static function refresh(): Action
    {
        return Action::make('esignRefresh')->label('Check signing status')->icon(Heroicon::OutlinedArrowPath)->color('gray')
            ->visible(fn (Letter $record) => auth()->user()->can('letter.issue') && ($request = self::latest($record))?->isOpen() === true
                && ! app(LetterSigning::class)->driverOf($request)->signsInHumiq())
            ->action(function (Letter $record) {
                ServiceDeskActions::run(fn () => app(LetterSigning::class)->refresh(self::latest($record), auth()->user()), fn (LetterSigningRequest $r) => 'Signing: '.mb_strtolower($r->statusLabel()));
                $record->unsetRelation('latestSigningRequest');
            });
    }

    public static function downloadSigned(): Action
    {
        return Action::make('esignDownload')->label('Download signed copy')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
            ->visible(fn (Letter $record) => self::latest($record)?->isCompleted() === true && ($record->status === 'issued' || auth()->user()->can('letter.view') || auth()->user()->can('letter.issue')))
            ->action(function (Letter $record) {
                try {
                    $file = app(LetterSigning::class)->downloadSigned(self::latest($record), auth()->user());
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title('Not downloaded')->body($e->getMessage())->send();

                    return null;
                }

                return response()->streamDownload(fn () => print ($file['content']), $file['name'], ['Content-Type' => $file['mime']]);
            });
    }

    /** The signing status panel on the letter's page. */
    public static function statusEntry(): ViewEntry
    {
        return ViewEntry::make('esign_status')->hiddenLabel()->columnSpanFull()->view('filament.letters.signing-status')
            ->visible(fn (Letter $record) => self::latest($record) !== null)
            ->viewData(fn (Letter $record) => ['request' => self::latest($record), 'method' => ($r = self::latest($record)) ? app(LetterSigning::class)->driverOf($r)->label() : null]);
    }

    /** The signed-in person's step when it is their turn on this letter's open request. */
    public static function myTurn(Letter $letter): ?LetterSigner
    {
        $request = self::latest($letter);
        $current = $request?->currentSigner();

        return $current !== null && (int) $current->user_id === (int) auth()->id() && ! $request->isPastExpiry() && app(LetterSigning::class)->driverOf($request)->signsInHumiq() ? $current : null;
    }

    private static function review(Letter $record, Get $get): Outcome
    {
        $ids = array_values(array_map('intval', (array) ($get('signer_ids') ?? [])));
        $names = User::forCurrentTenant()->whereIn('id', $ids)->pluck('name', 'id');
        $people = [];
        foreach ($ids as $id) {
            $people[] = ['name' => (count($people) + 1).'. '.($names[$id] ?? '—'), 'detail' => 'For the organisation'];
        }
        if ((bool) $get('employee_signs')) {
            $employee = Employee::query()->with('person')->find($record->employee_id);
            $people[] = ['name' => (count($people) + 1).'. '.($employee?->person?->full_name ?? 'The employee'), 'detail' => 'Employee'];
        }
        $days = (int) $get('expires_in_days');
        $ready = $people !== [];
        $outcome = Outcome::make('What happens when you send')
            ->headline($ready ? 'The letter goes to '.count($people).' '.Str::plural('signer', count($people)).', one after another.' : 'Choose who signs.')
            ->status($ready ? 'clear' : 'blocked', $ready ? 'Ready to send' : 'Cannot be sent yet')
            ->facts(['Letter' => "{$record->number} · {$record->subject}", 'Method' => app(LetterSigning::class)->driver()->label(), 'Expires' => $days > 0 ? now()->addDays($days)->format('j M Y') : null]);
        if ($ready) {
            $outcome->people('Signing order', $people);
        }

        return $outcome->note('A letter changed after sending cannot be signed.', 'check', 'Checked:')
            ->note('The signed copy is a new file; the issued letter stays as it is.', 'keep', 'Kept:');
    }
}
