{{-- One wish template per occasion: the occasions down the left, the open one beside them with a live preview. --}}
<x-filament-panels::page>
    <div class="pos-wish-templates">
        <nav class="pos-panel pos-wish-kinds" aria-label="Occasions">
            @foreach (\App\Domain\People\Services\Occasions::KINDS as $key => $occasion)
                <button type="button" class="pos-wish-kind" aria-current="{{ $kind === $key ? 'true' : 'false' }}" wire:click="choose(@js($key))">
                    <span aria-hidden="true">{{ $occasion['emoji'] }}</span>
                    <span>{{ $occasion['label'] }}</span>
                    @unless (app(\App\Domain\People\Services\Occasions::class)->greets($key))<x-pos.status tone="neutral" label="Off" />@endunless
                </button>
            @endforeach
        </nav>
        <form wire:submit="save" class="pos-wish-form">
            {{ $this->form }}
            <div class="flex flex-wrap gap-2">
                <x-filament::button type="submit">Save</x-filament::button>
                <x-filament::button type="button" color="gray" wire:click="restoreDefault">Use the default text</x-filament::button>
                <x-filament::button type="button" color="gray" wire:click="sendTest">E-mail me a test</x-filament::button>
            </div>
        </form>
        @php($preview = $this->preview())
        <section class="pos-panel pos-wish-preview" aria-label="Preview">
            <span class="pos-wish-preview-emoji" aria-hidden="true">{{ \App\Domain\People\Services\Occasions::KINDS[$kind]['emoji'] }}</span>
            <h3 class="pos-wish-preview-title">{{ $preview['subject'] }}</h3>
            <p class="pos-body whitespace-pre-line">{{ $preview['message'] }}</p>
        </section>
    </div>
</x-filament-panels::page>
