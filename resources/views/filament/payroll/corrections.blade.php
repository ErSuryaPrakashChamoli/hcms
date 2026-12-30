{{-- Everything a month's pay is worked out from, to correct before it is calculated again. Needs $run; the host has addPay and paySheet actions. --}}
@php
    use App\Filament\Support\PayInputActions;
    use App\Filament\Support\PayrollCorrections;
    $changed = PayrollCorrections::changed($run);
    $canAdd = $this->addPayAction->isVisible();
    $upload = $canAdd ? PayInputActions::uploadUrl() : null;
@endphp
<div class="pos-step-group" data-corrections>
    @if ($changed !== null)
        <x-pos.step-banner tone="warning" :title="$changed" sub="Calculate again to include it." />
    @endif
    @php
        $links = collect(PayrollCorrections::links($run))->keyBy('key');
        $lanes = array_filter(array_map(fn (array $keys) => array_filter($keys, fn (string $k) => isset(PayrollCorrections::DRAWERS[$k]) ? $canAdd : $links->has($k)), PayrollCorrections::GROUPS));
    @endphp
    <div class="pos-run-fixes-room">
        <div class="pos-run-fixes" data-lanes="{{ count($lanes) }}">
            @foreach ($lanes as $heading => $shown)
                <div class="pos-run-fix-group" data-hue="{{ PayrollCorrections::LOOKS[$heading][0] }}">
                    <h4><span class="pos-run-fix-mark" aria-hidden="true"><x-filament::icon :icon="PayrollCorrections::LOOKS[$heading][1]" /></span>{{ $heading }}</h4>
                    <ul>
                        @foreach ($shown as $key)
                            <li>
                                @if (isset(PayrollCorrections::DRAWERS[$key]))
                                    <button type="button" class="pos-run-fix" data-correct="{{ $key }}" wire:click="mountAction('addPay', { type: '{{ $key }}' })"><x-filament::icon :icon="PayrollCorrections::DRAWERS[$key][1]" class="pos-run-fix-icon" />{{ PayrollCorrections::DRAWERS[$key][0] }}<span class="pos-run-fix-end" data-add aria-hidden="true"><x-filament::icon icon="heroicon-m-plus" /></span></button>
                                @else
                                    <a href="{{ $links[$key]['url'] }}" target="_blank" rel="noopener" class="pos-run-fix" data-correct="{{ $key }}"><x-filament::icon :icon="$links[$key]['icon']" class="pos-run-fix-icon" />{{ $links[$key]['label'] }}<span class="pos-run-fix-end" aria-hidden="true"><x-filament::icon icon="heroicon-m-arrow-up-right" /></span></a>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
            @if ($upload)
                <div class="pos-run-bulk" data-bulk>
                    <h4><span class="pos-run-fix-mark" aria-hidden="true"><x-filament::icon icon="heroicon-o-table-cells" /></span>Many at once</h4>
                    <div class="pos-run-bulk-actions">
                        {{ $this->paySheetAction }}
                        <x-filament::button tag="a" :href="$upload" target="_blank" icon="heroicon-o-arrow-up-tray">Upload sheet</x-filament::button>
                    </div>
                </div>
            @endif
        </div>
    </div>
</div>
