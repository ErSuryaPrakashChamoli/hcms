{{-- Owner, 2026-12-10: the pay changes an upload prepared — where each stands, with whom, since when, and every step (CycleProgress). --}}
@php
    /** @var \Illuminate\Support\Collection<int, \App\Domain\Compensation\Models\CompensationCycle> $cycles */
    use App\Domain\Compensation\Support\CycleProgress;
    use App\Filament\Resources\CompensationCycles\CompensationCycleResource;
@endphp
<section class="pos-panel pos-panel-pad space-y-4" aria-label="{{ $heading ?? 'Pay changes' }}" data-pay-changes>
    <h3 class="pos-section-title">{{ $heading ?? 'Pay changes' }}</h3>
    @foreach ($cycles as $cycle)
        @php($p = CycleProgress::of($cycle))
        @php($url = rescue(fn () => CompensationCycleResource::getUrl('view', ['record' => $cycle]), null, false))
        <article class="space-y-2 {{ $loop->first ? '' : 'border-t pt-4' }}" data-pay-cycle="{{ $cycle->code }}">
            <div class="flex flex-wrap items-center gap-2">
                <x-pos.status :tone="$p['tone']" :label="$p['stage']" />
                <span class="pos-body-sm font-semibold">{{ $cycle->code }}</span>
                <span class="pos-meta">{{ $cycle->employee_count }} {{ $cycle->employee_count === 1 ? 'employee' : 'employees' }}{{ $cycle->company ? ' · '.$cycle->company->name : '' }}{{ $cycle->effective_from ? ' · from '.$cycle->effective_from->format('d M Y') : '' }}</span>
                @if (($link ?? true) && $url)<a href="{{ $url }}" wire:navigate class="pos-link ms-auto">Open cycle</a>@endif
            </div>
            @if ($p['open'])
                <p class="pos-body-sm" data-pay-with>
                    <span class="font-semibold">With:</span>
                    {{ $p['waiting'] !== [] ? implode(', ', $p['waiting']) : 'nobody: no one else may take this step' }}
                    @if ($p['since'])<span class="pos-muted">· since <time datetime="{{ $p['since']->toIso8601String() }}">{{ $p['since']->format('d M Y, H:i') }}</time> ({{ $p['since']->diffForHumans(short: true, parts: 2) }})</span>@endif
                </p>
                @if ($p['not_with'] !== [])
                    <p class="pos-meta" data-cannot-act>Can't act: {{ implode(', ', $p['not_with']) }}</p>
                @endif
            @endif
            <ol class="pos-stream" aria-label="Timeline of {{ $cycle->code }}">
                @foreach (CycleProgress::timeline($cycle) as $entry)
                    <li class="pos-stream-row" data-tone="{{ $entry['tone'] }}" data-kind="{{ $entry['kind'] }}">
                        <span class="pos-stream-mark" aria-hidden="true"></span>
                        <div class="pos-stream-body">
                            <p class="pos-stream-title">{{ $entry['title'] }}</p>
                            <p class="pos-stream-meta">
                                @if ($entry['by']){{ $entry['by'] }} · @endif
                                @if ($entry['at'])<time datetime="{{ $entry['at']->toIso8601String() }}">{{ $entry['at']->format('d M Y, H:i') }}</time>@endif
                            </p>
                            @if ($entry['note'])<p class="pos-body-sm whitespace-pre-line">“{{ $entry['note'] }}”</p>@endif
                        </div>
                    </li>
                @endforeach
            </ol>
        </article>
    @endforeach
</section>
