<x-filament-panels::page>
    {{-- RMS integration: the Connect wizard, then the one-time credentials and the wait for the recruitment system's test. --}}
    @if ($this->systemId === null)
        <form wire:submit="connect">
            {{ $this->form }}
        </form>
    @else
        <x-filament::section heading="Enter these in the recruitment system" icon="heroicon-o-key">
            <x-slot name="description">Shown once. Rotate on the connection page if one is lost.</x-slot>
            <dl class="pos-rms-credentials grid gap-3">
                @foreach ([
                    'events_url' => 'Events URL',
                    'code' => 'Connection code',
                    'api_key' => 'API key (X-Api-Key)',
                    'signing_secret' => 'Signing secret',
                    'webhook_secret' => 'Webhook secret',
                ] as $key => $label)
                    @if (filled($this->credentials[$key] ?? null))
                        <div class="grid gap-1 sm:grid-cols-3 sm:items-center">
                            <dt class="text-sm font-medium text-gray-600 dark:text-gray-300">{{ $label }}</dt>
                            <dd class="sm:col-span-2 flex items-center gap-2">
                                <code class="block w-full overflow-x-auto rounded-md bg-gray-100 px-3 py-2 text-sm dark:bg-white/5" data-credential="{{ $key }}">{{ $this->credentials[$key] }}</code>
                                <x-filament::icon-button icon="heroicon-m-clipboard-document" color="gray" label="Copy"
                                    x-on:click="window.navigator.clipboard.writeText(@js($this->credentials[$key])); $tooltip('Copied', { timeout: 1200 })" />
                            </dd>
                        </div>
                    @endif
                @endforeach
            </dl>
        </x-filament::section>

        <x-filament::section heading="Connection test" icon="heroicon-o-signal" wire:poll.5s>
            @if ($tested = $this->tested())
                <p class="text-sm font-medium text-success-600 dark:text-success-400">Connected — test received {{ $tested }}.</p>
            @else
                <p class="text-sm text-gray-600 dark:text-gray-300">Waiting for the recruitment system's test…</p>
            @endif
        </x-filament::section>

        <div class="flex flex-wrap gap-3">
            <x-filament::button wire:click="downloadKit" color="gray" icon="heroicon-m-arrow-down-tray">Connection kit</x-filament::button>
            <x-filament::button tag="a" :href="$this->connectionUrl()" icon="heroicon-m-arrow-right">Open the connection</x-filament::button>
        </div>
    @endif
</x-filament-panels::page>
