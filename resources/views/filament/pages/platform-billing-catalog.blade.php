<x-filament-panels::page>
    <x-filament::section>
        <p class="text-sm text-gray-600 dark:text-gray-300 max-w-4xl">Publishing needs a second operator, price increases {{ \App\Domain\Billing\Services\PriceNotices::noticeDays(now()->toDateString()) }} days' written notice today.</p>
    </x-filament::section>

    <x-filament::section heading="Markets">
        <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Markets">
        <table class="w-full text-sm">
            <thead><tr class="text-left text-gray-500 dark:text-gray-400"><th scope="col" class="py-1 pe-4">Code</th><th scope="col" class="pe-4">Name</th><th scope="col" class="pe-4">Currency</th><th scope="col" class="pe-4">Countries</th><th scope="col" class="pe-4">Selling entity</th><th scope="col">Display locale</th></tr></thead>
            <tbody>
                @forelse ($this->markets() as $market)
                    <tr class="border-t border-gray-100 dark:border-gray-800"><td class="py-1 pe-4 font-medium">{{ $market->code }}</td><td class="pe-4">{{ $market->name }}</td><td class="pe-4"><code>{{ $market->currency->value }}</code></td><td class="pe-4">{{ implode(', ', $market->countries) }}</td><td class="pe-4"><code>{{ $market->supplier_entity }}</code></td><td>{{ $market->locale }}</td></tr>
                @empty
                    <tr><td colspan="6" class="py-2 text-gray-500 dark:text-gray-400">No market yet.</td></tr>
                @endforelse
            </tbody>
        </table>
        </div>
    </x-filament::section>

    <x-filament::section heading="Price matrix today" description="NO PRICE CONFIGURED means nothing is billed.">
        <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Price matrix">
        <table class="w-full text-sm">
            <thead><tr class="text-left text-gray-500 dark:text-gray-400"><th scope="col" class="py-1 pe-4">Plan version</th><th scope="col" class="pe-4">Market</th><th scope="col" class="pe-4">Interval</th><th scope="col" class="pe-4">State</th><th scope="col">Amount</th></tr></thead>
            <tbody>
                @forelse ($this->matrix() as $row)
                    <tr class="border-t border-gray-100 dark:border-gray-800">
                        <td class="py-1 pe-4"><code>{{ $row['plan_version']->label() }}</code></td>
                        <td class="pe-4">{{ $row['market']->code }} <span class="text-gray-500 dark:text-gray-400">({{ $row['market']->currency->value }})</span></td>
                        <td class="pe-4">{{ $row['interval']->label() }}</td>
                        <td class="pe-4"><x-filament::badge size="sm" :color="static::stateColor($row['state'])">{{ str_replace('_', ' ', $row['state']) }}</x-filament::badge></td>
                        <td>
                            @if ($row['version'])
                                {{ $this->money($row['version'], $row['market']) }} {{ $row['price']->basis->label() }}{{ $row['version']->minimum_quantity > 0 ? ' · minimum '.$row['version']->minimum_quantity : '' }} (v{{ $row['version']->version }})
                            @endif
                            @if ($row['next'])
                                <span class="text-gray-500 dark:text-gray-400">· next {{ $this->money($row['next'], $row['market']) }} from {{ $row['next']->effective_from->toDateString() }}</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="py-2 text-gray-500 dark:text-gray-400">No published plan version or no market yet.</td></tr>
                @endforelse
            </tbody>
        </table>
        </div>
    </x-filament::section>

    <x-filament::section heading="Prices" description="A published version never changes.">
        <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Prices">
        <table class="w-full text-sm">
            <thead><tr class="text-left text-gray-500 dark:text-gray-400"><th scope="col" class="py-1 pe-4">Plan version</th><th scope="col" class="pe-4">Market</th><th scope="col" class="pe-4">Basis and interval</th><th scope="col" class="pe-4">On sale today</th><th scope="col">Versions</th></tr></thead>
            <tbody>
                @forelse ($this->prices() as $price)
                    @php($current = $this->onSaleToday($price))
                    <tr class="border-t border-gray-100 dark:border-gray-800 align-top">
                        <td class="py-1 pe-4"><code>{{ $price->planVersion->label() }}</code></td>
                        <td class="pe-4">{{ $price->market->code }}</td>
                        <td class="pe-4">{{ $price->basis->label() }}, {{ $price->interval->label() }}</td>
                        <td class="pe-4 font-medium">{{ $current ? $this->money($current, $price->market) : 'not on sale' }}</td>
                        <td>
                            <ul class="space-y-0.5">
                                @foreach ($price->versions as $version)
                                    @php($state = $this->versionState($version))
                                    @php($ends = $this->versionEnds($version))
                                    <li>v{{ $version->version }} · <x-filament::badge size="sm" :color="static::stateColor($state)">{{ str_replace('_', ' ', $state) }}</x-filament::badge> {{ $this->money($version, $price->market) }}{{ $version->minimum_quantity > 0 ? ' · minimum '.$version->minimum_quantity : '' }}{{ $version->effective_from ? ' from '.$version->effective_from->toDateString() : '' }}{{ $ends ? ' to '.$ends : '' }}</li>
                                @endforeach
                            </ul>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="py-2 text-gray-500 dark:text-gray-400">No price yet.</td></tr>
                @endforelse
            </tbody>
        </table>
        </div>
    </x-filament::section>

    <x-filament::section heading="Currency catalogue" collapsible collapsed>
        <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Currency catalogue">
        <table class="w-full text-sm">
            <thead><tr class="text-left text-gray-500 dark:text-gray-400"><th scope="col" class="py-1 pe-4">Code</th><th scope="col" class="pe-4">Name</th><th scope="col">Decimals</th></tr></thead>
            <tbody>
                @foreach (\App\Support\Money\Currency::cases() as $currency)
                    <tr class="border-t border-gray-100 dark:border-gray-800"><td class="py-1 pe-4"><code>{{ $currency->value }}</code></td><td class="pe-4">{{ $currency->label() }}</td><td>{{ $currency->minorUnits() }}</td></tr>
                @endforeach
            </tbody>
        </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>
