{{-- Every file of the run in one list. Needs $run. --}}
<section class="pos-step-group" aria-label="Files">
    <h3 class="pos-step-subhead">Files</h3>
    <ul class="pos-run-files" data-files>
        @foreach (\App\Domain\Payroll\Services\PayrollReport::LAYOUTS as $layout => $label)
            <li>
                <x-filament::icon icon="heroicon-o-table-cells" class="pos-run-files-icon" />
                <span>{{ $label }}</span>
                @foreach (array_reverse(\App\Domain\Payroll\Services\PayrollReport::FORMATS, true) as $format => $name)
                    <button type="button" class="pos-prc-link" data-file="{{ $layout }}-{{ $format }}" wire:click="mountAction('layoutFile', @js(['layout' => $layout, 'format' => $format]))" aria-label="{{ $label }}, {{ $name }}">{{ $name }}</button>
                @endforeach
            </li>
        @endforeach
        @if ($this->reportAction->isVisible())
            <li><x-filament::icon icon="heroicon-o-view-columns" class="pos-run-files-icon" /><span>Your own columns</span><button type="button" class="pos-prc-link" wire:click="mountAction('report')">Choose</button></li>
        @endif
        @if ($this->bankFileAction->isVisible())
            <li><x-filament::icon icon="heroicon-o-building-library" class="pos-run-files-icon" /><span>Bank file</span><button type="button" class="pos-prc-link" wire:click="mountAction('bankFile')">Download</button></li>
        @endif
        @if ($this->journalVoucherAction->isVisible())
            <li><x-filament::icon icon="heroicon-o-book-open" class="pos-run-files-icon" /><span>Journal voucher</span><button type="button" class="pos-prc-link" wire:click="mountAction('journalVoucher')">Download</button></li>
        @endif
    </ul>
</section>
