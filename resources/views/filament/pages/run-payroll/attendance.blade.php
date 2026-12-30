{{-- Step 2 · Attendance: where the month's attendance stands (one banner), four tiles, then what can be done about it. --}}
@php
    $a = $this->attendance();
@endphp
@if ($a === null)
    <div class="pos-step-loading" role="status"><x-filament::loading-indicator class="pos-step-loading-icon" /> Checking attendance…</div>
@elseif (isset($a['error']))
    <x-pos.step-banner tone="blocked" title="Attendance could not be read" :sub="$a['error']" />
@else
    @php
        $required = $this->attendanceRequired();
        $processed = $a['employees'] - $a['incomplete'];
        $pct = $a['employees'] > 0 ? (int) round($processed * 100 / $a['employees']) : 100;
        $closeLine = 'Attendance month close: '.($a['close_enabled'] ? ($a['closed'] ? 'closed' : 'open') : 'not in use').'.';
        [$tone, $title] = match (true) {
            $a['done'] && $a['employees'] === 0 => ['idle', 'No one to process in '.$this->monthLabel()],
            $a['done'] => ['clear', 'Attendance is ready for payroll'],
            $a['running'] => ['pending', 'Attendance is being processed'],
            $a['skipped'] => ['na', 'Attendance skipped by '.($a['skipped_by'] ?? 'someone').' · '.$a['skipped_at']],
            default => [$required ? 'warning' : 'pending', 'Attendance needs a look'],
        };
    @endphp

    <x-pos.step-banner :tone="$tone" :title="$title" :sub="$closeLine" :icon="$a['employees'] === 0 ? 'heroicon-o-user-group' : null">
        @unless ($a['done'])
            <ul class="pos-step-reasons">
                @foreach ($a['reasons'] as $reason)<li>{{ $reason }}</li>@endforeach
            </ul>
            @if ($a['skipped'] && $a['skip_note'])
                <p class="pos-step-note">{{ $a['skip_note'] }}</p>
            @endif
            @unless ($required)
                <p class="pos-step-note">Payroll reads the attendance processed so far.</p>
            @endunless
        @endunless
    </x-pos.step-banner>

    @php($days = $this->attendanceDays())
    @if ($days !== [] && $a['employees'] > 0)
        <section class="pos-step-group" aria-label="Day by day">
            <h3 class="pos-step-subhead">Day by day</h3>
            <ol class="pos-run-days" data-days>
                @foreach ($days as $day)
                    <li data-state="{{ $day['state'] }}" style="--pct: {{ $day['people'] > 0 ? round($day['done'] / $day['people'] * 100) : 0 }}" title="{{ $day['label'] }}: {{ $day['done'] }} of {{ $day['people'] }}">
                        <i aria-hidden="true"><b></b></i><span aria-hidden="true">{{ $day['day'] }}</span><span class="sr-only">{{ $day['label'] }}: {{ $day['done'] }} of {{ $day['people'] }} processed</span>
                    </li>
                @endforeach
            </ol>
        </section>
    @endif

    <dl class="pos-step-stats">
        <div class="pos-step-stat" data-tone="idle">
            <dt>People in the month</dt><dd>{{ \App\Support\Money\IndianNumber::format($a['employees']) }}</dd>
        </div>
        <div class="pos-step-stat" data-tone="{{ $a['incomplete'] > 0 ? 'warning' : 'clear' }}">
            <dt>Fully processed</dt><dd>{{ \App\Support\Money\IndianNumber::format($processed) }}</dd>
            <span class="pos-step-meter" style="--pct: {{ $pct }}" aria-hidden="true"><span></span></span>
        </div>
        <div class="pos-step-stat" data-tone="{{ $a['missing_days'] > 0 ? 'warning' : 'clear' }}">
            <dt>Days without attendance</dt><dd>{{ \App\Support\Money\IndianNumber::format($a['missing_days']) }}</dd>
        </div>
        <div class="pos-step-stat" data-tone="{{ $a['pending'] > 0 ? 'warning' : 'clear' }}">
            <dt>Requests still pending</dt><dd>{{ \App\Support\Money\IndianNumber::format($a['pending']) }}</dd>
        </div>
    </dl>

    <div class="pos-step-actions">
        @if ($this->nextUp()['name'] !== 'processAttendance' && ! $a['running'] && $this->processAttendanceAction->isVisible()) {{ $this->processAttendanceAction }} @endif
        @if ($a['close_enabled'] && ! $a['closed'] && $this->nextUp()['name'] !== 'closeAttendance')
            @if ($this->closeAttendanceAction->isVisible()) {{ $this->closeAttendanceAction }} @endif
        @endif
        @if ($a['skipped'])
            @if (auth()->user()?->hasPermission('payroll.calculate'))
                <button type="button" class="pos-prc-link" data-undo wire:click="undoCheck('attendance')">Undo skip</button>
            @endif
        @elseif ($required && ! $a['done'] && ! $a['running'] && auth()->user()?->hasPermission('payroll.calculate') && app(\App\Domain\Payroll\Services\PayrollRunChecklist::class)->skippingAllowed())
            <x-filament::button color="gray" icon="heroicon-o-forward" data-skip wire:click="mountAction('skipCheck', {{ \Illuminate\Support\Js::from(['check' => 'attendance']) }})">Skip attendance</x-filament::button>
        @endif
        @if ($url = $this->attendanceUrl())
            <a href="{{ $url }}" wire:navigate class="pos-step-link">Open Run attendance<x-filament::icon icon="heroicon-m-arrow-up-right" class="pos-step-link-icon" /></a>
        @endif
    </div>
@endif
