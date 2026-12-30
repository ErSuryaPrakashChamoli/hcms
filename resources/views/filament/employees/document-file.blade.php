{{--
    One document shown on the page: a PDF in the browser's own reader, a picture that can be enlarged and turned (ID photos
    are often sideways), a Word file as a download. wire:ignore keeps it loaded, and on its page, while the rest changes.
    $document, $height (CSS)
--}}
@php
    $shownAs = \App\Domain\Documents\Services\Documents::shownAs($document);
    $src = $shownAs === null ? null : app(\App\Domain\Documents\Services\Documents::class)->previewUrl($document);
@endphp
<div class="pos-doc" style="--pos-doc-h: {{ $height ?? '70vh' }}" wire:ignore wire:key="document-file-{{ $document->id }}">
    @if ($shownAs === null)
        <div class="pos-doc-none">
            <p>A Word file cannot be shown here. Download it to read it.</p>
            <x-filament::button tag="a" size="sm" color="gray" icon="heroicon-m-arrow-down-tray" :href="app(\App\Domain\Documents\Services\Documents::class)->downloadUrl($document, 60)">Download</x-filament::button>
        </div>
    @elseif ($shownAs === 'application/pdf')
        <iframe class="pos-doc-pdf" src="{{ $src }}#navpanes=0&view=FitH" title="{{ $document->title }}"></iframe>
    @else
        <div x-data="{ zoom: 1, turn: 0, failed: false }" class="pos-doc-picture">
            <div class="pos-doc-tools" role="group" aria-label="Picture">
                <x-filament::icon-button icon="heroicon-m-magnifying-glass-minus" color="gray" label="Smaller" x-on:click="zoom = Math.max(0.5, zoom - 0.25)" />
                <x-filament::icon-button icon="heroicon-m-magnifying-glass-plus" color="gray" label="Larger" x-on:click="zoom = Math.min(4, zoom + 0.25)" />
                <x-filament::icon-button icon="heroicon-m-arrow-path" color="gray" label="Turn" x-on:click="turn = (turn + 90) % 360" />
            </div>
            <div class="pos-doc-scroll">
                <div class="pos-doc-sheet" :class="{ 'is-turned': turn % 180 !== 0 }" :style="{ width: (zoom * 100) + '%' }">
                    <img src="{{ $src }}" alt="{{ $document->title }}" x-show="! failed" x-on:error="failed = true" :style="{ transform: 'rotate(' + turn + 'deg)' }">
                    <p x-cloak x-show="failed">This picture could not be shown. Download it instead.</p>
                </div>
            </div>
        </div>
    @endif
</div>
