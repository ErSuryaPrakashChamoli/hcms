<?php

namespace App\Filament\Support;

use App\Domain\Employment\Models\Employee;
use App\Domain\People\Services\Anniversaries;
use App\Domain\People\Services\Birthdays;
use App\Domain\People\Services\Occasions;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use RuntimeException;

/**
 * "Send wishes" on someone's birthday, mounted with ['employee' => id] (Birthdays page and Home); HP-9a: on someone's
 * work or wedding anniversary, mounted with ['employee' => id, 'kind' => work_anniversary|wedding_anniversary].
 */
final class BirthdayActions
{
    public static function wish(?Closure $after = null): Action
    {
        return Action::make('wish')->label('Send wishes')->icon(Heroicon::OutlinedGift)
            ->modalHeading(fn (array $arguments) => 'Wish '.(self::celebrant($arguments)?->person?->display_name ?? 'them').' a happy birthday')
            ->modalSubmitActionLabel('Send')
            ->fillForm(fn (array $arguments) => ['message' => 'Happy birthday, '.(self::celebrant($arguments)?->person?->first_name ?? '').'! Have a wonderful year ahead.'])
            ->schema([Textarea::make('message')->label('Your message')->required()->rows(3)->maxLength(Birthdays::MESSAGE_MAX)])
            ->action(function (array $data, array $arguments) use ($after) {
                $employee = self::celebrant($arguments);
                try {
                    if ($employee === null) {
                        throw new RuntimeException('This birthday is not shared with you.');
                    }
                    app(Birthdays::class)->wish(auth()->user(), $employee, $data['message']);
                    Notification::make()->success()->title('Wishes sent to '.$employee->person->first_name)->send();
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title('Could not send')->body($e->getMessage())->send();
                }
                if ($after !== null) {
                    $after();
                }
            });
    }

    public static function wishAnniversary(?Closure $after = null): Action
    {
        return Action::make('wishAnniversary')->label('Send wishes')->icon(Heroicon::OutlinedGift)
            ->modalHeading(fn (array $arguments) => 'Wish '.(self::anniversary($arguments)?->person?->display_name ?? 'them').' a happy '.strtolower(Anniversaries::KINDS[$arguments['kind'] ?? ''] ?? 'anniversary'))
            ->modalSubmitActionLabel('Send')
            ->fillForm(fn (array $arguments) => ['message' => 'Happy '.strtolower(Anniversaries::KINDS[$arguments['kind'] ?? ''] ?? 'anniversary').', '.(self::anniversary($arguments)?->person?->first_name ?? '').'!'])
            ->schema([Textarea::make('message')->label('Your message')->required()->rows(3)->maxLength(Birthdays::MESSAGE_MAX)])
            ->action(function (array $data, array $arguments) use ($after) {
                $employee = self::anniversary($arguments);
                try {
                    if ($employee === null) {
                        throw new RuntimeException('This anniversary is not shared with you.');
                    }
                    app(Anniversaries::class)->wish((string) $arguments['kind'], auth()->user(), $employee, $data['message']);
                    Notification::make()->success()->title('Wishes sent to '.$employee->person->first_name)->send();
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title('Could not send')->body($e->getMessage())->send();
                }
                if ($after !== null) {
                    $after();
                }
            });
    }

    /** Congratulations on a promotion or confirmation, or a welcome, mounted with ['employee' => id, 'kind' => …]. */
    public static function wishOccasion(?Closure $after = null): Action
    {
        $kind = fn (array $arguments) => (string) ($arguments['kind'] ?? '');

        return Action::make('wishOccasion')->label('Send wishes')->icon(Heroicon::OutlinedGift)
            ->modalHeading(fn (array $arguments) => ($kind($arguments) === 'new_joiner' ? 'Welcome ' : 'Congratulate ').(self::occasion($arguments)?->person?->display_name ?? 'them'))
            ->modalSubmitActionLabel('Send')
            ->fillForm(fn (array $arguments) => ['message' => match ($kind($arguments)) {
                'promotion' => 'Congratulations on your promotion, ',
                'confirmation' => 'Congratulations on your confirmation, ',
                default => 'Welcome to the team, ',
            }.(self::occasion($arguments)?->person?->first_name ?? '').'!'])
            ->schema([Textarea::make('message')->label('Your message')->required()->rows(3)->maxLength(Birthdays::MESSAGE_MAX)])
            ->action(function (array $data, array $arguments) use ($after, $kind) {
                try {
                    $employee = self::occasion($arguments) ?? throw new RuntimeException('This occasion is not shared with you.');
                    app(Occasions::class)->wish(auth()->user(), $employee, $kind($arguments), $data['message']);
                    Notification::make()->success()->title('Wishes sent to '.$employee->person->first_name)->send();
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title('Could not send')->body($e->getMessage())->send();
                }
                if ($after !== null) {
                    $after();
                }
            });
    }

    /** @param  array<string, mixed>  $arguments  The person, only when the viewer can see their occasion of that kind. */
    private static function occasion(array $arguments): ?Employee
    {
        $kind = (string) ($arguments['kind'] ?? '');

        return isset($arguments['employee']) && in_array($kind, Occasions::EVENTS, true) ? app(Occasions::class)->query($kind, auth()->user())->whereKey((int) $arguments['employee'])->first() : null;
    }

    /** @param  array<string, mixed>  $arguments  The celebrant, only when the viewer can see their anniversary of that kind. */
    private static function anniversary(array $arguments): ?Employee
    {
        $kind = (string) ($arguments['kind'] ?? '');

        return isset($arguments['employee'], Anniversaries::KINDS[$kind]) ? app(Anniversaries::class)->query($kind, auth()->user())->whereKey((int) $arguments['employee'])->first() : null;
    }

    /** @param  array<string, mixed>  $arguments  The celebrant, only when the viewer can see their birthday. */
    private static function celebrant(array $arguments): ?Employee
    {
        return isset($arguments['employee']) ? app(Birthdays::class)->query(auth()->user())->whereKey((int) $arguments['employee'])->first() : null;
    }
}
