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
    @php($links = collect(PayrollCorrections::links($run))->keyBy('key'))
    <div class="pos-run-fixes">
        @foreach (PayrollCorrections::GROUPS as $heading => $keys)
            @php($shown = array_filter($keys, fn (string $k) => isset(PayrollCorrections::DRAWERS[$k]) ? $canAdd : $links->has($k)))
            @if ($shown !== [])
                <div class="pos-run-fix-group">
                    <h4>{{ $heading }}</h4>
                    <ul>
                        @foreach ($shown as $key)
                            <li>
                                @if (isset(PayrollCorrections::DRAWERS[$key]))
                                    <button type="button" class="pos-run-fix" data-correct="{{ $key }}" wire:click="mountAction('addPay', { type: '{{ $key }}' })"><x-filament::icon :icon="PayrollCorrections::DRAWERS[$key][1]" class="pos-run-fix-icon" />{{ PayrollCorrections::DRAWERS[$key][0] }}<x-filament::icon icon="heroicon-m-plus" class="pos-run-fix-end" /></button>
                                @else
                                    <a href="{{ $links[$key]['url'] }}" target="_blank" rel="noopener" class="pos-run-fix" data-correct="{{ $key }}"><x-filament::icon :icon="$links[$key]['icon']" class="pos-run-fix-icon" />{{ $links[$key]['label'] }}<x-filament::icon icon="heroicon-m-arrow-up-right" class="pos-run-fix-end" /></a>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        @endforeach
    </div>
    @if ($upload)
        <div class="pos-step-actions" data-bulk>
            <span class="pos-step-subhead">Many at once</span>
            {{ $this->paySheetAction }}
            <x-filament::button tag="a" :href="$upload" target="_blank" color="gray" icon="heroicon-o-arrow-up-tray">Upload sheet</x-filament::button>
        </div>
    @endif
</div>
