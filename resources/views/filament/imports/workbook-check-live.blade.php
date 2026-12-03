{{-- Master uploads: where the background check of a workbook stands (CheckProgress::view), refreshed every few seconds
     by the page's poll and on demand. Stage, times, time left, the steps, and what to do when no worker has taken it
     or it stopped part-way. --}}
@php($running = $live['state'] === 'running')
<section class="pos-mu-live" data-state="{{ $live['state'] }}" aria-labelledby="mu-live-title">
    <header class="pos-mu-live-head">
        <span class="pos-mu-live-icon" aria-hidden="true">
            <x-filament::icon :icon="match ($live['state']) { 'stopped' => 'heroicon-o-exclamation-triangle', 'waiting' => 'heroicon-o-clock', default => 'heroicon-o-arrow-path' }"
                @class(['pos-mu-live-svg', 'is-spinning' => $running && $live['stage'] !== 'queued']) />
        </span>
        <div class="pos-mu-live-body">
            <p class="pos-mu-live-eyebrow"><span class="pos-mu-live-dot" aria-hidden="true"></span>Live status · updates every few seconds</p>
            <h3 class="pos-mu-live-title" id="mu-live-title" aria-live="polite">{{ $live['title'] }}</h3>
            @if (filled($live['detail']))<p class="pos-mu-live-sub">{{ $live['detail'] }}</p>@endif
        </div>
        <div class="pos-mu-live-aside">
            <x-filament::button color="gray" icon="heroicon-m-arrow-path" wire:click="refreshStatus" wire:target="refreshStatus" wire:loading.attr="disabled">Refresh</x-filament::button>
            <span class="pos-mu-live-stamp">Updated {{ now(\App\Domain\Employment\Imports\Workbooks\CheckProgress::zone())->format('H:i:s') }}</span>
        </div>
    </header>

    <span class="pos-step-meter pos-mu-live-meter" @if ($live['percent'] === null) data-indeterminate @endif
        style="--pct: {{ $live['percent'] ?? 0 }}; --tone: {{ $live['state'] === 'stopped' ? 'var(--pos-danger)' : ($live['state'] === 'waiting' ? 'var(--pos-warning)' : 'var(--pos-primary)') }}"
        role="progressbar" aria-label="Check progress" aria-valuemin="0" aria-valuemax="100" @if ($live['percent'] !== null) aria-valuenow="{{ $live['percent'] }}" @endif><span></span></span>

    <dl class="pos-mu-live-facts">
        <div><dt>{{ $live['again'] ? 'Names matched' : 'Uploaded' }}</dt><dd>{{ $live['uploaded_at']->format('H:i:s') }} <span>· {{ \App\Domain\Employment\Imports\Workbooks\CheckProgress::duration((int) $live['uploaded_at']->diffInSeconds(now(), true)) }} ago</span></dd></div>
        <div><dt>Started</dt><dd>@if ($live['started_at']){{ $live['started_at']->format('H:i:s') }} <span>· waited {{ \App\Domain\Employment\Imports\Workbooks\CheckProgress::duration($live['waited']) }}</span>@else Not yet <span>· waiting {{ \App\Domain\Employment\Imports\Workbooks\CheckProgress::duration($live['waited']) }}</span>@endif</dd></div>
        <div><dt>Time taken</dt><dd>{{ $live['elapsed'] !== null ? \App\Domain\Employment\Imports\Workbooks\CheckProgress::duration($live['elapsed']) : '—' }}</dd></div>
        <div><dt>Time left</dt><dd>{{ $live['state'] === 'stopped' ? 'Unknown: stopped' : ($live['eta_label'] ?? '—') }}</dd></div>
        <div><dt>{{ $live['again'] ? 'Rows to check' : 'Rows found' }}</dt><dd>{{ $live['rows'] > 0 ? number_format($live['rows']).' in '.$live['sheets'].' worksheet'.($live['sheets'] === 1 ? '' : 's') : 'Not read yet' }}</dd></div>
        <div><dt>Last activity</dt><dd>{{ $live['quiet'] !== null ? \App\Domain\Employment\Imports\Workbooks\CheckProgress::duration($live['quiet']).' ago' : '—' }}</dd></div>
    </dl>

    <ol class="pos-mu-live-steps" aria-label="Check steps">
        @foreach ($live['steps'] as $step)
            <li data-state="{{ $step['state'] }}" @if ($step['state'] === 'current') aria-current="step" @endif>
                <span class="pos-mu-live-mark" aria-hidden="true">@if ($step['state'] === 'done')<x-filament::icon icon="heroicon-m-check" />@endif</span>
                <span class="pos-mu-live-step">{{ $step['label'] }}@if ($step['at'])<small>{{ $step['at'] }}</small>@endif</span>
            </li>
        @endforeach
    </ol>

    @if ($live['waiting_long'] || $live['stopped'])
        <div class="pos-di-note" data-tone="{{ $live['stopped'] ? 'error' : 'warning' }}">
            <x-filament::icon :icon="$live['stopped'] ? 'heroicon-m-exclamation-circle' : 'heroicon-m-clock'" />
            <div class="pos-mu-live-help">
                @if ($live['stopped'])
                    <span><strong>What to do.</strong> Check it again. If it stops again, tell your HumIQ administrator that the background worker stops part-way (its log names the cause).</span>
                @elseif ($live['worker'] === 'running')
                    <span><strong>It is in the queue.</strong> The background worker is running other work first. You can wait here or leave this page; the check starts on its own.</span>
                @else
                    <span><strong>No background worker is running.</strong> Tell your HumIQ administrator that the queue worker on the server is stopped (it runs <code>php artisan queue:work</code>). Until then, check it here: this page does the check itself and shows the result.</span>
                @endif
                @if ((int) $import->uploaded_by === (int) auth()->id())
                    <span class="pos-mu-live-help-actions">
                        @if ($live['can_check_here'])
                            <x-filament::button size="sm" icon="heroicon-m-play" wire:click="checkHere" wire:target="checkHere"
                                wire:confirm="Check this workbook here, on this page? Keep the page open until it finishes; for a large workbook it can take a minute or two.">
                                <span wire:loading.remove wire:target="checkHere">Check it here now</span><span wire:loading wire:target="checkHere">Checking… keep this page open</span>
                            </x-filament::button>
                        @endif
                        @if ($live['stopped'] || ! $live['can_check_here'])
                            <x-filament::button size="sm" color="gray" icon="heroicon-m-arrow-path" wire:click="checkAgain" wire:target="checkAgain">Queue it again</x-filament::button>
                        @endif
                    </span>
                @endif
            </div>
        </div>
    @endif

    <p class="pos-mu-live-foot">
        <x-filament::icon icon="heroicon-m-information-circle" />
        <span>You can leave this page: the check carries on, and this upload stays in Recent uploads with its status. Please don't upload the same file again while it is checked; it would only be checked twice.</span>
    </p>
</section>
