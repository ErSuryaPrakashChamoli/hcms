<?php

namespace App\Filament\Support;

use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Letters\Models\Letter;
use App\Domain\Letters\Models\LetterSignatory;
use App\Domain\Letters\Models\LetterSigner;
use App\Domain\Letters\Models\LetterSigningRequest;
use App\Domain\Letters\Services\AppointmentAcceptance;
use App\Domain\Letters\Services\LetterAcceptance;
use App\Domain\Letters\Services\LetterAuthority;
use App\Domain\Letters\Services\LetterEmails;
use App\Domain\Letters\Services\LetterSigning;
use App\Filament\Pages\SignLetter;
use App\Filament\Resources\LetterSignatories\LetterSignatoryResource;
use App\Filament\Resources\LetterTemplates\LetterTemplateResource;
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
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Livewire\Component;
use RuntimeException;

/**
 * Documents and letters — e-signature on the letter's page: "Send to employee" (a step wizard: the employee and their
 * address, people of the organisation who sign first, expiry, Review; an approved letter is issued on the way), Sign (opens
 * the signer's own step), E-mail the link again, Cancel, Check status (external providers), Download signed copy, Give
 * access back (an appointment letter not accepted), and the signing status panel. The rules are LetterSigning's and
 * AppointmentAcceptance's.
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
        return [self::restoreAccess(), self::start(), self::sign(), self::remind(), self::cancel(), self::refresh(), self::downloadSigned()];
    }

    public static function start(): Action
    {
        $maxSigners = (int) config('humiq.letters.esign.max_signers', 6);
        $maxDays = (int) config('humiq.letters.esign.max_expiry_days', 90);

        return Action::make('esign')->label('Send to employee')->icon(Heroicon::OutlinedPaperAirplane)->color('primary')
            ->visible(fn (Letter $record) => in_array($record->status, ['approved', 'issued'], true) && auth()->user()->can('letter.issue') && app(LetterSigning::class)->available()
                && self::latest($record)?->isOpen() !== true && self::latest($record)?->accessIsWithdrawn() !== true && self::latest($record)?->employeeHasSigned() !== true)
            ->modalHeading('Send to employee')
            ->modalSubmitActionLabel('Send')
            ->fillForm(fn (Letter $record) => ['letter_signatory_id' => LetterAuthority::suggested($record)?->id, 'signer_ids' => [], 'employee_signs' => true, 'send_to' => 'auto', 'expires_in_days' => (int) config('humiq.letters.esign.default_expiry_days', 14)])
            ->steps([
                Step::make('Signers')->schema([
                    LetterSignatoryResource::picker()->placeholder('None')->selectablePlaceholder(fn (Letter $record) => LetterAuthority::suggested($record) === null)
                        ->options(fn (Letter $record) => (($own = LetterAuthority::namedIn($record)) !== null ? [$own->id => trim("{$own->name} · {$own->designation}", ' ·')] : []) + LetterTemplateResource::signatories())
                        ->disabled(fn (Letter $record) => LetterAuthority::namedIn($record) !== null)
                        ->helperText(fn (Letter $record) => LetterAuthority::namedIn($record) !== null ? 'Named in the letter. Generate it again to change it.' : null),
                    Toggle::make('employee_signs')->label('Employee reads and signs')->live(),
                    Select::make('send_to')->label('Send to')->required()->selectablePlaceholder(false)->visible(fn (Get $get) => (bool) $get('employee_signs'))
                        ->options(fn () => auth()->user()?->hasPermission('employee.sensitive.view') ? LetterSigning::SEND_TO : Arr::except(LetterSigning::SEND_TO, 'personal')),
                    Select::make('signer_ids')->label('Sign first for the organisation, in order')->multiple()->searchable()->maxItems($maxSigners)
                        ->options(fn () => LetterEmails::people()),
                ]),
                Step::make('Expiry')->schema([
                    TextInput::make('expires_in_days')->label('Expires after')->numeric()->integer()->minValue(1)->maxValue($maxDays)->suffix('days')->required(),
                ]),
                Step::make('Review')->schema([
                    Text::make(fn (Get $get, Letter $record) => self::review($record, $get))->columnSpanFull(),
                ]),
            ])
            ->action(function (Letter $record, array $data) {
                ServiceDeskActions::run(fn () => app(LetterSigning::class)->send($record, auth()->user(), array_map('intval', array_values((array) ($data['signer_ids'] ?? []))),
                    (bool) ($data['employee_signs'] ?? false), (int) ($data['expires_in_days'] ?? 0), (string) ($data['send_to'] ?? 'auto'),
                    filled($data['letter_signatory_id'] ?? null) ? LetterSignatory::query()->findOrFail((int) $data['letter_signatory_id']) : null), 'Letter sent');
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

    /** E-mails the employee their link again, while it is their turn. */
    public static function remind(): Action
    {
        return Action::make('esignRemind')->label('E-mail the link again')->icon(Heroicon::OutlinedEnvelope)->color('gray')
            ->visible(fn (Letter $record) => auth()->user()->can('letter.issue') && ($request = self::latest($record))?->currentSigner()?->isEmployee() === true
                && ! $request->isPastExpiry() && app(LetterSigning::class)->driverOf($request)->signsInHumiq())
            ->requiresConfirmation()
            ->action(fn (Letter $record) => ServiceDeskActions::run(fn () => app(LetterSigning::class)->remind(self::latest($record), auth()->user()), 'Link e-mailed'));
    }

    /** An employee who did not accept their appointment letter gets their access back; the letter goes to them again. */
    public static function restoreAccess(): Action
    {
        return Action::make('restoreAccess')->label('Give access back')->icon(Heroicon::OutlinedLockOpen)->color('warning')
            ->visible(fn (Letter $record) => auth()->user()->can('letter.issue') && self::latest($record)?->accessIsWithdrawn() === true)
            ->modalDescription('They must accept the appointment letter before anything else opens.')
            ->schema([Textarea::make('reason')->label('Why')->required()->minLength(3)->maxLength(500)])
            ->action(function (Letter $record, array $data, Component $livewire) {
                ServiceDeskActions::run(fn () => app(AppointmentAcceptance::class)->restore(self::latest($record), auth()->user(), (string) $data['reason']), 'Access given back');
                $record->unsetRelation('latestSigningRequest');
                // The red alert at the top is outside this page's own content: load the page again without it.
                if (self::latest($record)?->accessIsWithdrawn() !== true) {
                    $livewire->redirect(url()->previous());
                }
            });
    }

    /** "Signed", "Waiting for signatures", "Not accepted"… for lists. */
    public static function statusText(Letter $letter): ?string
    {
        $request = self::latest($letter);

        return $request === null ? null : ($request->status === LetterSigningRequest::DECLINED && $request->acceptance_required ? 'Not accepted' : $request->statusLabel());
    }

    public static function statusColor(Letter $letter): string
    {
        return match (self::latest($letter)?->status) {
            LetterSigningRequest::COMPLETED => 'success', LetterSigningRequest::PENDING => 'warning', LetterSigningRequest::DECLINED => 'danger', default => 'gray'
        };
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

    private static function authorityLine(Letter $record, mixed $id): string
    {
        $authority = LetterAuthority::namedIn($record) ?? (filled($id) ? LetterSignatory::query()->find((int) $id) : LetterAuthority::suggested($record));

        return $authority === null ? 'None' : implode(' · ', array_filter([$authority->name, $authority->designation, $authority->signatureImage() === null ? 'No signature' : 'Signature on file']));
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
            $people[] = ['name' => (count($people) + 1).'. '.($employee?->person?->full_name ?? 'The employee'), 'detail' => 'Employee · '.(LetterSigning::SEND_TO[(string) $get('send_to')] ?? '')];
        }
        $days = (int) $get('expires_in_days');
        $ready = $people !== [];
        $outcome = Outcome::make('What happens when you send')
            ->headline($ready ? (count($people) === 1 ? 'The letter goes to '.Str::after($people[0]['name'], '. ').'.' : 'The letter goes to '.count($people).' signers, one after another.') : 'Choose who signs.')
            ->status($ready ? 'clear' : 'blocked', $ready ? 'Ready to send' : 'Cannot be sent yet')
            ->facts(['Letter' => "{$record->number} · {$record->subject}", 'Signing authority' => self::authorityLine($record, $get('letter_signatory_id')), 'Method' => app(LetterSigning::class)->driver()->label(), 'Expires' => $days > 0 ? now()->addDays($days)->format('j M Y') : null]);
        if ($ready) {
            $outcome->people('Signing order', $people);
        }

        if ((bool) $get('employee_signs') && LetterAcceptance::canBeDeclined($record)) {
            $outcome->note('Until it is accepted, nothing else in HumIQ opens for them.', 'warning', 'Held:');
        }

        return $outcome->note('A letter changed after sending cannot be signed.', 'check', 'Checked:')
            ->note('The signed copy is a new file; the issued letter stays as it is.', 'keep', 'Kept:');
    }
}
