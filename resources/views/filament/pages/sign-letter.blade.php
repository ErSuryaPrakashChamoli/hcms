<x-filament-panels::page>
    @php($d = $this->details())
    <x-filament::section>
        <x-slot name="heading">{{ $d['letter']->number }} · {{ $d['letter']->subject }}</x-slot>
        @if ($d['mayAct'])
            <p class="mb-3 text-sm font-medium" data-esign-turn>Your turn to sign.</p>
        @endif
        @include('filament.letters.letter-body', ['page' => $d['page'], 'text' => $d['text']])
    </x-filament::section>

    @include('filament.letters.signing-status', ['request' => $d['request'], 'method' => $d['method']])
</x-filament-panels::page>
