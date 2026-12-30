{{-- Where the money goes. Needs $split (PayrollRunStory::money). --}}
@php($money = fn ($v) => \App\Support\Money\IndianNumber::format((float) $v, 2))
<section class="pos-run-money" aria-label="Where the money goes">
    <div class="pos-run-money-head">
        <h3 class="pos-step-subhead">Where the money goes</h3>
        <p><span>Employer cost</span> <strong>{{ $money($split['cost']) }}</strong></p>
    </div>
    <div class="pos-run-split" aria-hidden="true">
        @foreach ($split['split'] as $part)<span data-part="{{ $part['key'] }}" style="flex-grow: {{ max(0.4, $part['share']) }}; --i: {{ $loop->index }}"></span>@endforeach
    </div>
    <dl class="pos-run-legend">
        @foreach ($split['split'] as $part)
            <div data-part="{{ $part['key'] }}"><dt>{{ $part['label'] }}</dt><dd><strong>{{ $money($part['amount']) }}</strong><span>{{ $part['share'] }}%</span></dd></div>
        @endforeach
    </dl>
</section>
