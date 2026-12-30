{{-- Where a master upload stands, at a glance: the four steps, with a live fact where there is one. `at` is the page's step
     (MasterImport::STEPS: 2 match names, 3 check rows, 4 import). Styles: theme.css §AA (.pos-flow). --}}
@php
    $names = $r['names'];
    $done = in_array($import->status, ['imported'], true);
    $failed = $import->status === 'failed';
    $checking = $r['checking'];
    $rows = \App\Support\Money\IndianNumber::format((int) $import->row_count).((int) $import->row_count === 1 ? ' row' : ' rows');
    $steps = [
        ['Upload', $import->original_name, 'heroicon-m-arrow-up-tray'],
        ['Match names', match (true) {
            $at === 2 && $checking => 'Reading your file…',
            $names['decide'] > 0 => $names['decide'].' to answer',
            $at < 2 => null,
            default => 'All matched',
        }, 'heroicon-m-arrows-right-left'],
        ['Check rows', match (true) {
            $at < 3 => null,
            $at === 3 && $checking => 'Checking…',
            (int) $import->error_count > 0 && $at === 3 => \App\Support\Money\IndianNumber::format((int) $import->error_count).' of '.$rows.' to fix',
            default => $rows,
        }, 'heroicon-m-clipboard-document-check'],
        ['Import', match (true) {
            $done => 'Done',
            $failed && $at === 4 => 'Stopped',
            $import->status === 'importing' => $r['progress']['percent'].'% done',
            $import->status === 'approved' => 'Ready to start',
            default => null,
        }, 'heroicon-m-rocket-launch'],
    ];
    $now = $done ? 4 : $at - 1;
@endphp
<ol class="pos-flow" aria-label="Steps of this upload">
    @foreach ($steps as $i => [$name, $line, $icon])
        <li data-state="{{ $i < $now ? 'done' : ($i === $now ? 'current' : 'next') }}" @if ($i === $now) aria-current="step" @endif
            @if ($i === 1 && $names['decide'] > 0 && $now > 1) data-warn @endif>
            <span class="pos-flow-dot" aria-hidden="true"><x-filament::icon :icon="$i < $now && ! ($i === 1 && $names['decide'] > 0) ? 'heroicon-m-check' : $icon" /></span>
            <span class="pos-flow-text"><strong>{{ $name }}</strong>@if (filled($line))<span title="{{ $line }}">{{ $line }}</span>@endif</span>
        </li>
    @endforeach
</ol>
