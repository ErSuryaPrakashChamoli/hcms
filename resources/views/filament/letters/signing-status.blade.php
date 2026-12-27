@php
    /** @var \App\Domain\Letters\Models\LetterSigningRequest $request */
    $tone = match ($request->status) {
        'completed' => 'success', 'pending' => 'warning', 'declined', 'cancelled', 'expired' => 'danger', default => 'gray',
    };
@endphp
<div class="space-y-3 rounded-lg p-4 ring-1 ring-gray-950/10 dark:ring-white/10" data-esign-status="{{ $request->status }}">
    <div class="flex flex-wrap items-center gap-2 text-sm">
        <strong>E-signature</strong>
        <x-filament::badge :color="$tone">{{ $request->statusLabel() }}</x-filament::badge>
        @if ($method)
            <span class="text-gray-500 dark:text-gray-400">{{ $method }}</span>
        @endif
        @if ($request->isOpen())
            <span class="text-gray-500 dark:text-gray-400">· Expires {{ \App\Support\Tenancy\ViewerClock::at($request->expires_at)?->format('j M Y, H:i') }}</span>
        @elseif ($request->completed_at)
            <span class="text-gray-500 dark:text-gray-400">· {{ \App\Support\Tenancy\ViewerClock::at($request->completed_at)?->format('j M Y, H:i') }}</span>
        @elseif ($request->closed_at)
            <span class="text-gray-500 dark:text-gray-400">· {{ \App\Support\Tenancy\ViewerClock::at($request->closed_at)?->format('j M Y, H:i') }}@if ($request->close_reason) · {{ $request->close_reason }}@endif</span>
        @endif
    </div>
    @if ($request->signatory_name)
        <p class="text-sm">{{ $request->signatory_name }} <span class="text-gray-500 dark:text-gray-400">· {{ $request->signatory_designation ?: 'Signing authority' }}{{ $request->signatory_signature_path ? '' : ' · No signature' }}</span></p>
    @endif
    <ol class="space-y-1 text-sm">
        @foreach ($request->signers as $signer)
            <li>
                {{ $signer->position }}. {{ $signer->name }} <span class="text-gray-500 dark:text-gray-400">· {{ $signer->roleLabel() }} ·</span>
                @if ($signer->status === 'signed')
                    Signed {{ \App\Support\Tenancy\ViewerClock::at($signer->signed_at)?->format('j M Y, H:i') }}
                @elseif ($signer->status === 'declined')
                    Declined {{ \App\Support\Tenancy\ViewerClock::at($signer->declined_at)?->format('j M Y, H:i') }}@if ($signer->decline_reason): {{ $signer->decline_reason }}@endif
                @elseif ($request->isOpen() && $request->currentSigner()?->id === $signer->id)
                    Their turn
                @else
                    Waiting
                @endif
            </li>
        @endforeach
    </ol>
    <p class="break-all font-mono text-xs text-gray-500 dark:text-gray-400">Letter SHA-256 {{ $request->document_sha256 }}@if ($request->signed_sha256)<br>Signed copy SHA-256 {{ $request->signed_sha256 }}@endif</p>
</div>
