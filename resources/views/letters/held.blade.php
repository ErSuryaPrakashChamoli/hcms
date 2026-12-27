<x-letters.layout title="Appointment letter">
    <div class="card" data-letter-held>
        <h1>{{ $link ? 'Accept your appointment letter to continue' : 'Your appointment letter is not accepted' }}</h1>
        <p class="muted">{{ match (true) { $link !== null => $number, $elsewhere => 'Sign '.$number.' from the link the e-sign provider sent you.', default => 'Ask HR to send '.$number.' again.' } }}</p>
        <div class="row">
            @if ($link)
                <a class="button primary" href="{{ $link }}">Read and sign</a>
            @endif
            <form method="post" action="{{ route('filament.admin.auth.logout') }}">@csrf<button type="submit">Sign out</button></form>
        </div>
    </div>
</x-letters.layout>
