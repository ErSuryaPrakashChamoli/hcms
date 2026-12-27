{{-- Red alert for people who issue letters: appointment letters not accepted, until each is settled (AppointmentAcceptance). --}}
@php($refusals = auth()->user() !== null ? app(\App\Domain\Letters\Services\AppointmentAcceptance::class)->unresolved(auth()->user(), 3) : collect())
@foreach ($refusals as $refusal)
    <a href="{{ \App\Filament\Resources\Letters\LetterResource::getUrl('view', ['record' => $refusal->letter_id]) }}" role="alert" data-letter-refusal="{{ $refusal->letter_id }}"
        class="m-4 flex flex-wrap items-center gap-x-3 gap-y-1 rounded-lg px-4 py-3 text-sm font-semibold text-white" style="background:#b42318;color:#fff">
        <x-filament::icon icon="heroicon-m-exclamation-triangle" class="h-5 w-5" />
        <span>Appointment letter not accepted: {{ $refusal->signers->first(fn ($s) => $s->isEmployee())?->name }}</span>
        <span style="font-weight:400">{{ $refusal->close_reason }}</span>
    </a>
@endforeach
