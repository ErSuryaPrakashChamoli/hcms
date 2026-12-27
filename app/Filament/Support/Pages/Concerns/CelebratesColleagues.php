<?php

namespace App\Filament\Support\Pages\Concerns;

use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\People\Services\Occasions;
use App\Filament\Support\BirthdayActions;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use RuntimeException;

/** The celebration cards (Home, Celebrations): send an emoji, or write to someone on any occasion. Occasions decides both. */
trait CelebratesColleagues
{
    /** Forget what the page has loaded about today's celebrations. */
    abstract protected function refreshCelebrations(): void;

    /** The emoji already sent takes it back. */
    public function cheer(int $employee, string $kind, string $reaction): void
    {
        try {
            // Whether the viewer may see this person's occasion is checked by the service, whatever id the browser sends.
            $person = Employee::query()->withoutGlobalScope(AccessScope::class)->with(['person', 'user'])->find($employee) ?? throw new RuntimeException('This occasion is not shared with you.');
            app(Occasions::class)->react(auth()->user(), $person, $kind, $reaction);
        } catch (RuntimeException $e) {
            Notification::make()->danger()->title('Could not send')->body($e->getMessage())->send();
        }
        $this->refreshCelebrations();
    }

    public function wishOccasionAction(): Action
    {
        return BirthdayActions::wishOccasion(fn () => $this->refreshCelebrations());
    }
}
