<x-filament-panels::page>
    {{-- HROne parity XO-6: unrecovered and recovered employees. --}}
    <x-filament::tabs>
        @foreach ($this->tabsFor() as $key => $label)
            <x-filament::tabs.item :active="$this->tab() === $key" wire:click="setTab('{{ $key }}')" data-recovery-tab="{{ $key }}">
                {{ $label }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    {{ $this->table }}
</x-filament-panels::page>
