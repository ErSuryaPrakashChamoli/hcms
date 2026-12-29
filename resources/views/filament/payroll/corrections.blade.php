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
        <x-pos.step-banner tone="warning" :title="$changed" sub="Recalculate to include it." />
    @endif
    <div class="pos-step-facts">
        @if ($canAdd)
            @foreach (PayrollCorrections::DRAWERS as $type => [$label, $icon])
                <button type="button" class="pos-step-fact is-link" data-correct="{{ $type }}" wire:click="mountAction('addPay', { type: '{{ $type }}' })">
                    <span class="pos-step-fact-icon" aria-hidden="true"><x-filament::icon :icon="$icon" class="pos-step-fact-svg" /></span>
                    <span class="pos-step-fact-text"><strong>{{ $label }}</strong></span>
                </button>
            @endforeach
        @endif
        @foreach (PayrollCorrections::links($run) as $link)
            <a href="{{ $link['url'] }}" target="_blank" rel="noopener" class="pos-step-fact is-link" data-correct="{{ $link['key'] }}">
                <span class="pos-step-fact-icon" aria-hidden="true"><x-filament::icon :icon="$link['icon']" class="pos-step-fact-svg" /></span>
                <span class="pos-step-fact-text"><strong>{{ $link['label'] }}</strong></span>
            </a>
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
