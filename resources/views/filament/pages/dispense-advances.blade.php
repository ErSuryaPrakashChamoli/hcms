<x-filament-panels::page>
    <p class="text-sm text-gray-500">Advances paid with payroll go out in the next run unless dispensed here first.</p>

    {{-- HROne parity XO-5: what is waiting to be paid out, and what was paid out. --}}
    <x-filament::tabs>
        @foreach ($this->tabsFor() as $key => $label)
            <x-filament::tabs.item tag="a" :href="$this->tabUrl($key)" :active="$this->tab() === $key" data-dispense-tab="{{ $key }}">
                {{ $label }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    {{ $this->table }}
</x-filament-panels::page>
