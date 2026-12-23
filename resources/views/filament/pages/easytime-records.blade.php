<x-filament-panels::page>
    @php($devices = $this->easyTimeDevices())
    {{-- The table reads EasyTime first, so a failure while reading it is known before the line that tells it. --}}
    @php($records = $this->table->toHtml())

    <x-filament::tabs>
        @foreach (\App\Filament\Pages\EasyTimeRecords::VIEWS as $key => $label)
            <x-filament::tabs.item :active="$this->show === $key" tag="a" :href="$this->viewUrl($key)">{{ $label }}</x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    @if ($devices !== [])
        <div class="pos-panel pos-panel-pad pos-figures">
            @foreach ($devices as $device)
                <div class="pos-figure">
                    <span class="pos-figure-value">{{ $device['alias'] ?: $device['sn'] }}</span>
                    <span class="pos-figure-label">{{ $device['sn'] }}{{ $device['ip'] ? ' · '.$device['ip'] : '' }} · last heard {{ $device['last_activity'] ? \Illuminate\Support\Carbon::parse($device['last_activity'])->format('d M, H:i') : 'never' }}{{ $device['users'] !== null ? ' · '.$device['users'].' people' : '' }}</span>
                </div>
            @endforeach
        </div>
    @endif

    @if ($this->failure)
        <div class="pos-panel pos-panel-pad" data-meaning="bad">{{ $this->failure }}</div>
    @endif

    {!! $records !!}
</x-filament-panels::page>
