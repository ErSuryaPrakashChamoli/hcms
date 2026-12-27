{{-- Owner, 2026-12-27: attendance on every Home (organisation, team or oneself). Loads after the page. --}}
@php($prefer = ['employee' => 'me', 'manager' => 'team'][$h['experience']] ?? 'organisation')
@if (app(\App\Domain\Experience\Services\AvailabilityAnalysis::class)->views(auth()->user()) !== [])
    @livewire(\App\Livewire\Experience\TeamAvailability::class, ['prefer' => $prefer], key('availability-'.$prefer))
@endif
