{{-- One name of the name review (ReferenceReview): the file's name, an arrow, and its answers (one click) or the answer
     chosen. Records found by typing open under it (match-list). Also used for empty cells a person may fill. --}}
@php
    $key = $entry['key'];
    $label = $this->choiceLabel($entry);
    $failure = $this->failure($entry);
    $blank = $this->blank($entry);
    $optional = $this->empty($entry);
    $split = ($entry['companies'] ?? 1) > 1;
    $first = $entry['at'][0] ?? null;
    $choice = $label !== null ? ($decision[$key] ?? null) : null;
@endphp
<li class="pos-match-card" id="match-{{ $key }}" wire:key="match-{{ $key }}" data-state="{{ $failure !== null ? 'failed' : ($label !== null ? 'done' : 'open') }}">
    <div class="pos-match-file">
        <span class="sr-only">In your file:</span>
        <span class="pos-match-cell" id="match-name-{{ $key }}" @if ($blank) data-blank @endif>{{ $blank ? 'Empty '.mb_strtolower($this->column($entry)) : $entry['supplied'] }}</span>
        <span class="pos-match-meta" title="{{ collect([$entry['company'] ?? null, $first ? 'first in '.trim(($first['sheet'] ?? '').' row '.($first['row'] ?? '')) : null])->filter()->implode(' · ') }}">{{ $this->rowsOf($entry) }}</span>
        {{-- The company only where the name is asked once per company. --}}
        @if (($entry['is_split'] ?? false) && filled($entry['company'] ?? null))<span class="pos-match-meta">{{ $entry['company'] }}</span>@endif
    </div>

    <span class="pos-match-arrow" aria-hidden="true"><span>@if ($label !== null)<x-filament::icon icon="heroicon-m-check" />@else<x-filament::icon icon="heroicon-m-arrow-right" />@endif</span></span>

    <div class="pos-match-answer">
        <span class="sr-only">In HumIQ:</span>
        @if ($label !== null)
            <div class="pos-match-chosen">
                <span class="pos-match-chosen-name">
                    @if ($choice === \App\Livewire\Resolution\ReferenceReview::NEW)<x-filament::icon icon="heroicon-m-plus-circle" />@elseif ($choice === \App\Livewire\Resolution\ReferenceReview::SHARE)<x-filament::icon icon="heroicon-m-link" />@endif{{ $label }}
                </span>
                @if (($note = $this->choiceNote($entry)) !== null)<span class="pos-match-meta">{{ $note }}</span>@endif
                <button type="button" class="pos-match-change" wire:click="undecide('{{ $key }}')" aria-label="Change the answer for {{ $blank ? 'empty '.mb_strtolower($this->column($entry)) : $entry['supplied'] }}">Change</button>
            </div>
        @else
            @php
                $quick = $this->quick($entry);
                $setUp = $this->setUp($entry);
                $share = $entry['status'] === 'not_applicable' ? $this->sharable($entry) : null;
                $person = $entry['master'] === \App\Domain\Organisation\Resolution\MasterCatalogue::EMPLOYEE;
                $what = mb_strtolower($entry['master_label']);
            @endphp
            @if (! $optional && ($prompt = $this->prompt($entry)) !== null)<p class="pos-match-prompt">{{ $prompt }}</p>@endif
            <div class="pos-match-picks">
                @if ($share !== null)
                    <button type="button" class="pos-match-pick" data-pick data-best wire:click="decide('{{ $key }}', 'share')" wire:loading.attr="data-busy" wire:target="decide('{{ $key }}', 'share')">
                        <x-filament::icon icon="heroicon-m-link" />Use it in {{ $split ? 'these companies' : $entry['company'] }} too
                    </button>
                @endif
                @if (! $optional || $quick['whole'])
                    @foreach ($quick['picks'] as $pick)
                        <button type="button" class="pos-match-pick" data-pick wire:key="pick-{{ $key }}-{{ $pick['id'] }}" @if ($pick['best']) data-best @endif wire:click="decide('{{ $key }}', {{ $pick['id'] }})"
                            wire:loading.attr="data-busy" wire:target="decide('{{ $key }}', {{ $pick['id'] }})" @if ($pick['code']) title="Code {{ $pick['code'] }}" @endif>
                            @if ($pick['best'])<x-filament::icon icon="heroicon-m-sparkles" />@endif{{ $pick['name'] }}@if ($pick['best'])<small>Best match</small>@endif
                        </button>
                    @endforeach
                @endif
                @if (! $quick['whole'])
                    <button type="button" class="pos-match-find" data-pick wire:click="pick('{{ $key }}')" aria-expanded="{{ $picking === $key ? 'true' : 'false' }}">
                        <x-filament::icon icon="heroicon-m-magnifying-glass" />{{ $picking === $key ? 'Close the list' : ($person ? 'Find a person' : 'Pick from '.\App\Support\Money\IndianNumber::format($quick['total']).' '.\Illuminate\Support\Str::plural($what)) }}
                    </button>
                @endif
                @if ($this->mayLeaveBlank($entry))
                    <button type="button" class="pos-match-alt" data-pick wire:click="decide('{{ $key }}', 'none')"><x-filament::icon icon="heroicon-m-minus" />Leave empty</button>
                @endif
                @if ($this->canCreate($entry))
                    <button type="button" class="pos-match-alt" data-pick wire:click="decide('{{ $key }}', 'new')"><x-filament::icon icon="heroicon-m-plus" />Add “{{ $entry['supplied'] }}” as new</button>
                @elseif ($setUp !== null)
                    <a class="pos-match-alt" data-pick href="{{ $setUp['url'] }}" target="_blank" rel="noopener"><x-filament::icon icon="heroicon-m-arrow-top-right-on-square" />Set up a new {{ $what }}</a>
                @endif
            </div>
            @if ($quick['whole'] && $quick['picks'] === [] && ! $this->canCreate($entry) && $setUp === null && $share === null)
                <p class="pos-match-meta">None yet. Correct it in your file.</p>
            @endif
            @if ($picking === $key && ! $quick['whole'])
                @include('livewire.resolution.match-list')
            @endif
        @endif
        @if ($failure !== null)
            <p class="pos-match-failed" role="alert"><x-filament::icon icon="heroicon-m-exclamation-circle" />{{ $failure }}</p>
        @endif
        @if ($label === null && ! $optional && $split)
            <button type="button" class="pos-match-split" wire:click="splitUp('{{ $key }}')">Answer per company</button>
        @elseif ($entry['is_split'] ?? false)
            <button type="button" class="pos-match-split" wire:click="joinUp('{{ $key }}')">One answer for all companies</button>
        @endif
    </div>
</li>
