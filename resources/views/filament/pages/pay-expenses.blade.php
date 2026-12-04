<x-filament-panels::page>
    {{-- HROne parity XO-4: one row per report, one row per employee, and what was paid. --}}
    <x-filament::tabs>
        @foreach ($this->tabsFor() as $key => $label)
            <x-filament::tabs.item :active="$this->tab() === $key" wire:click="setTab('{{ $key }}')" data-pay-tab="{{ $key }}">
                {{ $label }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    {{ $this->table }}
</x-filament-panels::page>
