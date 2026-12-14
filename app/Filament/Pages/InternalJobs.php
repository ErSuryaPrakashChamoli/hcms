<?php

namespace App\Filament\Pages;

use App\Domain\Career\Models\InternalApplication;
use App\Domain\Career\Models\InternalOpening;
use App\Domain\Career\Services\InternalApplications;
use App\Domain\Career\Services\InternalMobilityAccess;
use App\Domain\Career\Services\InternalOpeningEligibility;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Scopes\AccessScope;
use App\Filament\Support\TalentActions;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use UnitEnum;

/**
 * Capability matrix row J, self-service: the internal openings an employee may apply for today (visible to them and
 * whose rules they meet — nothing else is listed) and their own applications. Applying, withdrawing and every check go
 * through InternalApplications.
 */
class InternalJobs extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBriefcase;

    protected static string|UnitEnum|null $navigationGroup = 'Me';

    protected static ?string $navigationLabel = 'Internal jobs';

    protected static ?string $title = 'Internal jobs';

    protected static ?int $navigationSort = 8;

    protected string $view = 'filament.pages.internal-jobs';

    public static function canAccess(): bool
    {
        return auth()->check() && TalentActions::me() !== null && auth()->user()->can('career.self');
    }

    public function me(): Employee
    {
        return TalentActions::me();
    }

    /** @return Collection<int, InternalOpening> open today, visible to me and whose rules I meet */
    public function openings(): Collection
    {
        $me = $this->me();
        $eligibility = app(InternalOpeningEligibility::class);
        $facts = $eligibility->facts($me);
        $today = now()->toDateString();

        return InternalOpening::query()->withoutGlobalScope(AccessScope::class)->where('status', 'open')
            ->whereDate('opens_on', '<=', $today)->whereDate('closes_on', '>=', $today)
            ->with(['designation', 'location', 'department', 'company'])->orderBy('closes_on')->limit(200)->get()
            ->filter(fn (InternalOpening $o) => $eligibility->eligible($o, $me, $facts))->values();
    }

    /** @return Collection<int, InternalApplication> */
    public function applications(): Collection
    {
        return InternalApplication::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $this->me()->id)
            ->with(['opening' => fn ($q) => $q->withoutGlobalScope(AccessScope::class)])->orderByDesc('id')->limit(100)->get();
    }

    /** @return list<int> openings I have a live application for */
    public function appliedOpeningIds(Collection $applications): array
    {
        return $applications->filter(fn (InternalApplication $a) => $a->isLive())->pluck('internal_opening_id')->map(fn ($id) => (int) $id)->all();
    }

    public function applyForAction(): Action
    {
        return Action::make('applyFor')->label('Apply')->size('sm')
            ->modalHeading(fn (array $arguments) => $this->opening($arguments)?->title ?? 'Apply')
            ->modalDescription(fn () => app(InternalMobilityAccess::class)->managerInformed() ? 'Your manager will be told.' : null)
            ->schema([Textarea::make('note')->label('Note')->rows(4)->maxLength(2000)])
            ->action(fn (array $data, array $arguments) => TalentActions::run(
                fn () => app(InternalApplications::class)->apply($this->opening($arguments) ?? throw new \RuntimeException('This opening is not taking applications.'), $data['note'] ?? null, auth()->user()),
                'Application sent'));
    }

    public function withdrawApplicationAction(): Action
    {
        return Action::make('withdrawApplication')->label('Withdraw')->size('sm')->color('gray')->requiresConfirmation()
            ->schema([Textarea::make('note')->label('Reason')->maxLength(1000)])
            ->action(fn (array $data, array $arguments) => TalentActions::run(function () use ($data, $arguments) {
                $application = InternalApplication::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $this->me()->id)->findOrFail((int) ($arguments['application'] ?? 0));

                return app(InternalApplications::class)->withdraw($application, $data['note'] ?? null, auth()->user());
            }, 'Application withdrawn'));
    }

    private function opening(array $arguments): ?InternalOpening
    {
        return InternalOpening::query()->withoutGlobalScope(AccessScope::class)->where('status', 'open')->find((int) ($arguments['opening'] ?? 0));
    }
}
