{{-- The records one name of the review can mean (ReferenceReview): type to narrow, click (or Enter) to answer. Open for one
     name at a time; the answer counts for every row of the name. --}}
@php
    $options = $this->options($entry);
    $total = $this->optionCount($entry);
@endphp
<div class="pos-match-panel" x-data="posMatchList()" x-on:keydown="keys($event)" wire:key="list-{{ $key }}">
    <label class="pos-match-search">
        <x-filament::icon icon="heroicon-m-magnifying-glass" />
        <span class="sr-only">Find the {{ $what }}</span>
        <input type="search" x-ref="find" wire:model.live.debounce.200ms="search" autocomplete="off" spellcheck="false" placeholder="{{ $person ? 'Type a name or code' : 'Type to find a '.$what }}">
        <span class="pos-match-search-busy" wire:loading wire:target="search" aria-hidden="true"></span>
    </label>
    @if ($options === [])
        <p class="pos-match-meta">{{ $person && $search === '' ? 'Type a name or an employee code.' : 'Nothing found. Try fewer letters.' }}</p>
    @else
        <div class="pos-match-options">
            @foreach ($options as $option)
                <button type="button" class="pos-match-option" data-option wire:key="option-{{ $key }}-{{ $option['id'] }}" wire:click="decide('{{ $key }}', {{ $option['id'] }})" wire:loading.attr="data-busy" wire:target="decide('{{ $key }}', {{ $option['id'] }})">
                    <span>{{ $option['name'] }}{{ $option['note'] }}</span>@if ($option['code'])<small>{{ $option['code'] }}</small>@endif
                </button>
            @endforeach
        </div>
        @if (! $person && $search === '' && $total > count($options))<p class="pos-match-meta">The first {{ count($options) }} of {{ \App\Support\Money\IndianNumber::format($total) }}. Type to find the rest.</p>@endif
    @endif
</div>
