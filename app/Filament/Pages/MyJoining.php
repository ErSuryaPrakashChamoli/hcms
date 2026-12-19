<?php

namespace App\Filament\Pages;

use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Services\JoiningReadiness;
use App\Domain\Employment\Services\UpcomingJoiners;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\CurrentEmployee;
use App\Domain\Lifecycle\Enums\LifecycleState;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use UnitEnum;

/**
 * HCM programme (pre-boarding access): the joiner's own page before joining day — when and where they join, who they
 * report to, what the organisation still needs from them (JoiningReadiness), their documents and letters with upload,
 * and links to their profile and tasks. Own record only; nothing about colleagues beyond the manager's name.
 */
class MyJoining extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRocketLaunch;

    protected static string|UnitEnum|null $navigationGroup = 'Me';

    protected static ?string $navigationLabel = 'My joining';

    protected static ?string $title = 'My joining';

    protected static ?string $slug = 'my-joining';

    protected static ?int $navigationSort = -10;

    protected string $view = 'filament.pages.my-joining';

    public static function canAccess(): bool
    {
        $me = self::me();

        return $me !== null && in_array($me->lifecycle_state, [LifecycleState::PreEmployee, LifecycleState::Preboarding, LifecycleState::Onboarding], true);
    }

    public static function me(): ?Employee
    {
        return auth()->check() ? app(CurrentEmployee::class)->of(auth()->user()) : null;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    /** @return array{name: string, date: ?string, company: ?string, location: ?string, department: ?string, designation: ?string, manager: ?string} */
    public function joining(): array
    {
        $me = self::me();

        return AccessScope::withoutScoping(function () use ($me) {
            $me->loadMissing('person');
            $position = $me->positions()->with(['company:id,name', 'location:id,name', 'department:id,name', 'designation:id,name'])->first();
            $line = $me->reportingRelationships()->where('is_primary', true)->with('manager.person')->first();

            return [
                'name' => (string) ($me->person?->preferred_name ?: $me->person?->first_name ?: $me->employee_code),
                'date' => UpcomingJoiners::expectedDate($me)?->format('l, j F Y'),
                'company' => $position?->company?->name, 'location' => $position?->location?->name,
                'department' => $position?->department?->name, 'designation' => $position?->designation?->name,
                'manager' => $line?->manager?->person?->display_name,
            ];
        });
    }

    /**
     * What is still needed before joining, without HR's own steps (who approves, their notes, what HR still has to check).
     *
     * @return list<array{label: string, met: bool, detail: ?string}>
     */
    public function requirements(): array
    {
        return array_map(fn (array $r) => ['label' => $r['label'], 'met' => $r['met'], 'detail' => in_array($r['key'], ['approval', 'checked'], true) ? null : $r['detail']],
            app(JoiningReadiness::class)->requirements(self::me()));
    }

    public function getDocuments(): Collection
    {
        return app(MyHr::class)->getDocuments();
    }

    public function getMissingDocuments(): Collection
    {
        return app(MyHr::class)->getMissingDocuments();
    }

    public function getLetters(): Collection
    {
        return app(MyHr::class)->getLetters();
    }

    public function documentUrl(int $id): ?string
    {
        $document = $this->getDocuments()->firstWhere('id', $id);

        return $document ? app(MyHr::class)->documentUrl($document) : null;
    }

    public function uploadDocumentAction(): Action
    {
        return app(MyHr::class)->uploadDocumentAction();
    }

    public function openTasks(): int
    {
        return TaskInbox::canAccess() ? (int) TaskInbox::getNavigationBadge() : 0;
    }
}
