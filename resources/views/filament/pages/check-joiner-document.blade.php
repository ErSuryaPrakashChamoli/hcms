{{-- The document open beside the details on Check details: which one, the next one, verify or reject, and the file itself. --}}
@php
    $at = $documents->search(fn ($d) => $d->id === $viewed->id);
    $previous = $at > 0 ? $documents[$at - 1] : null;
    $next = $documents[$at + 1] ?? null;
    $files = app(\App\Domain\Documents\Services\Documents::class);
@endphp
<aside class="pos-beside-side" aria-label="Document" data-document="{{ $viewed->id }}">
    <div class="pos-doc-head">
        <select class="pos-doc-pick" aria-label="Choose a document" wire:key="document-pick-{{ $viewed->id }}" x-on:change="$wire.showDocument(Number($event.target.value))">
            @foreach ($documents as $document)
                <option value="{{ $document->id }}" @selected($document->id === $viewed->id)>{{ $document->title }} · {{ \App\Domain\Documents\Models\EmployeeDocument::STATUSES[$document->status] ?? $document->status }}</option>
            @endforeach
        </select>
        <x-filament::icon-button icon="heroicon-m-x-mark" color="gray" label="Close the document" wire:click="closeDocument" />
    </div>
    <div class="pos-doc-head">
        <div class="flex items-center gap-1">
            <x-filament::icon-button icon="heroicon-m-chevron-left" color="gray" label="Previous document" :disabled="$previous === null" wire:click="showDocument({{ $previous?->id }})" />
            <span class="text-sm">{{ $at + 1 }} of {{ $documents->count() }}</span>
            <x-filament::icon-button icon="heroicon-m-chevron-right" color="gray" label="Next document" :disabled="$next === null" wire:click="showDocument({{ $next?->id }})" />
        </div>
        <div class="flex flex-wrap items-center gap-2">
            {{ $this->verifyAction }}
            {{ $this->rejectAction }}
            @if (\App\Domain\Documents\Services\Documents::shownAs($viewed) !== null)
                <x-filament::icon-button tag="a" icon="heroicon-m-arrow-top-right-on-square" color="gray" label="Open in a new tab" :href="$files->previewUrl($viewed)" target="_blank" rel="noopener" />
            @endif
            <x-filament::icon-button tag="a" icon="heroicon-m-arrow-down-tray" color="gray" label="Download" :href="$files->downloadUrl($viewed, 60)" />
        </div>
    </div>
    @include('filament.employees.document-file', ['document' => $viewed, 'height' => null])
</aside>
