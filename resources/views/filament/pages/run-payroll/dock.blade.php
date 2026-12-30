{{-- The bar at the bottom: back, what is waited for, and the one thing to do next (RunPayroll::nextUp). --}}
@php($next = $this->nextUp())
<div class="pos-run-dock" data-next="{{ $next['do'] }}" data-next-name="{{ $next['name'] }}" role="group" aria-label="Next">
    @if ($index > 0)
        <x-filament::button color="gray" icon="heroicon-m-arrow-left" wire:click="previous" type="button">Back</x-filament::button>
    @endif
    <p class="pos-run-dock-hint" role="status" x-show="busy || ! total">{{ $next['hint'] }}</p>
    <p class="pos-run-dock-hint" x-show="! busy && total" x-cloak x-text="`Calculating: ${done.toLocaleString('en-IN')} of ${total.toLocaleString('en-IN')} people`"></p>
    @switch($next['do'])
        @case('action')
            {{ $this->{$next['name'].'Action'}->color('primary') }}
            @break
        @case('calculate')
            <x-filament::button icon="heroicon-m-bolt" x-on:click="calculate()" x-bind:disabled="busy" type="button">{{ $next['label'] }}</x-filament::button>
            @break
        @case('check')
            <x-filament::button icon="heroicon-m-arrow-down" x-on:click="$dispatch('open-check', '{{ $next['name'] }}')" type="button">{{ $next['label'] }}</x-filament::button>
            @break
        @case('go')
            <x-filament::button icon="heroicon-m-arrow-right" icon-position="after" wire:click="goTo('{{ $next['name'] }}')" type="button">{{ $next['label'] }}</x-filament::button>
            @break
        @case('month')
            <x-filament::button icon="heroicon-m-arrow-right" icon-position="after" wire:click="openMonth('{{ $next['name'] }}')" type="button">{{ $next['label'] }}</x-filament::button>
            @break
    @endswitch
</div>
