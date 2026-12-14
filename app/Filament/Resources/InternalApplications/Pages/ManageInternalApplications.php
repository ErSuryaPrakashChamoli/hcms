<?php

namespace App\Filament\Resources\InternalApplications\Pages;

use App\Domain\Career\Models\InternalApplication;
use App\Domain\Career\Services\InternalMobilityAccess;
use App\Filament\Resources\InternalApplications\InternalApplicationResource;
use App\Filament\Support\Pages\PeopleManageRecords;
use Livewire\Attributes\Url;

class ManageInternalApplications extends PeopleManageRecords
{
    protected static string $resource = InternalApplicationResource::class;

    /** Narrows the list to one opening (from Internal openings → Applications). */
    #[Url]
    public ?int $opening = null;

    /** @var list<int>|null openings the user runs, read once per request */
    protected ?array $runs = null;

    protected ?int $me = null;

    protected bool $meResolved = false;

    protected function getHeaderActions(): array
    {
        return [];
    }

    public function myEmployeeId(): ?int
    {
        if (! $this->meResolved) {
            $this->me = app(InternalMobilityAccess::class)->me(auth()->user())?->id;
            $this->meResolved = true;
        }

        return $this->me;
    }

    /** Whether the user may move this application on (runs its opening, not their own); the service checks again. */
    public function decides(InternalApplication $application): bool
    {
        $this->runs ??= app(InternalMobilityAccess::class)->managedOpenings(auth()->user())->pluck('internal_openings.id')->map(fn ($id) => (int) $id)->all();

        return (int) $application->employee_id !== (int) $this->myEmployeeId() && in_array((int) $application->internal_opening_id, $this->runs, true);
    }
}
