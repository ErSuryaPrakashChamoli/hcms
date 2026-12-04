<x-filament-panels::page>
    <x-filament::section heading="Available packs" description="Applying a pack adds or updates records by code.">
        <div style="display:grid; grid-template-columns: repeat(auto-fill, minmax(16rem, 1fr)); gap: 1rem;">
            @foreach ($this->packs as $key => $pack)
                <div style="border:1px solid rgb(var(--gray-200)); border-radius:.75rem; padding:1rem;">
                    <div style="font-weight:600; margin-bottom:.25rem;">{{ $pack['name'] }}</div>
                    <div style="font-size:.875rem; opacity:.75;">{{ $pack['description'] }}</div>
                    <div style="font-size:.75rem; opacity:.5; margin-top:.5rem;">{{ $key }}</div>
                </div>
            @endforeach
        </div>
    </x-filament::section>

    <x-filament::section heading="Blueprints" description="Configuration only, never employee data.">
        <p style="font-size:.875rem; opacity:.8;">Imports are additive and match records by code.</p>
    </x-filament::section>

    <x-filament-actions::modals />
</x-filament-panels::page>
