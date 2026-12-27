<?php

namespace App\Domain\Experience\BulkOperations;

use App\Domain\Identity\Models\User;
use App\Domain\Letters\Models\Letter;
use App\Domain\Letters\Services\LetterSigning;
use Filament\Forms\Components\TextInput;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Sends the chosen letters, of any type, each to its own employee to read and sign (LetterSigning::send): approved letters
 * are issued on the way. Letters waiting for approval, already out or already signed are refused.
 */
final class SendLettersOperation extends BaseBulkOperation
{
    public function key(): string
    {
        return 'letters.send';
    }

    public function label(): string
    {
        return 'Send to employees';
    }

    public function description(): string
    {
        return 'Each employee gets their letter by e-mail to read and sign.';
    }

    public function model(): string
    {
        return Letter::class;
    }

    public function permission(): string
    {
        return 'letter.issue';
    }

    public function icon(): string
    {
        return 'heroicon-m-paper-airplane';
    }

    public function with(): array
    {
        return ['employee.person', 'latestSigningRequest'];
    }

    public function schema(): array
    {
        return [
            TextInput::make('expires_in_days')->label('Expires after')->numeric()->integer()->minValue(1)->maxValue((int) config('humiq.letters.esign.max_expiry_days', 90))
                ->default((int) config('humiq.letters.esign.default_expiry_days', 14))->suffix('days')->required(),
        ];
    }

    public function prepare(array $data, User $actor): array
    {
        $days = (int) ($data['expires_in_days'] ?? config('humiq.letters.esign.default_expiry_days', 14));
        if ($days < 1 || $days > (int) config('humiq.letters.esign.max_expiry_days', 90)) {
            throw new RuntimeException('Choose when the request expires.');
        }

        return ['expires_in_days' => $days];
    }

    public function refusal(Model $record, User $actor): ?string
    {
        /** @var Letter $record */
        $request = $record->latestSigningRequest;

        return match (true) {
            ! in_array($record->status, ['approved', 'issued'], true) => 'Only approved or issued letters are sent.',
            $request?->isOpen() === true => 'Already out for signing.',
            $request?->isCompleted() === true => 'Already signed.',
            $request?->accessIsWithdrawn() === true => 'Not accepted: give the access back from the letter.',
            default => null,
        };
    }

    public function handle(Model $record, array $input, User $actor): string
    {
        /** @var Letter $record */
        app(LetterSigning::class)->send($record, $actor, expiresInDays: $input['expires_in_days']);

        return $record->number.' sent';
    }
}
