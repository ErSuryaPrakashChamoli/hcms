{{--
    Pre-payroll checks, simplified: a progress header, then only what needs a look (one line each, opened in place to
    see who and why), then everything that is clear as compact chips. The long descriptions live in the opened panel
    and in the chips' titles; "as of" is said once. Opening a row is Alpine-only (no round trip: the checklist is heavy).
--}}
@php
    $items = collect($this->items() ?? []);
    $required = $this->checklistRequired();
    $canTick = (bool) auth()->user()?->can('payroll.calculate');
    $summary = \App\Domain\Payroll\Services\PayrollRunChecklist::summary($items->all());
    $total = $items->count();
    $canSkip = $canTick && app(\App\Domain\Payroll\Services\PayrollRunChecklist::class)->skippingAllowed();
    $isOpen = \App\Domain\Payroll\Services\PayrollRunChecklist::isOpen(...);
    $fixer = $this->fixes();
    $needsLook = fn (array $i) => $i['status'] === 'blocked' || $i['needs_tick'];
    $attention = $items->filter($needsLook)->sortBy(fn (array $i) => match (true) { ! $isOpen($i) => 2, $i['status'] === 'blocked' => 0, default => 1 })->values();
    $clear = $items->reject($needsLook)->values();
    $checked = $items->filter(fn (array $i) => $i['needs_tick'] && $i['ticked'])->count();
    $done = $total - $summary['blocked'] - $summary['to_tick'];
    $pct = $total > 0 ? (int) round($done * 100 / $total) : 100;
    $tone = $summary['blocked'] > 0 ? 'blocked' : ($summary['to_tick'] > 0 ? 'warning' : 'clear');
    $headline = match ($tone) {
        'blocked' => $summary['blocked'].' '.\Illuminate\Support\Str::plural('check', $summary['blocked']).' blocked: fix or skip '.($summary['blocked'] === 1 ? 'it' : 'them').' before the run',
        'warning' => $summary['to_tick'].' '.\Illuminate\Support\Str::plural('check', $summary['to_tick']).' to tick'.($required ? ' before the run' : ' (optional here)'),
        default => $summary['skipped'] > 0 ? 'Ready to run payroll, '.$summary['skipped'].' skipped.' : 'All clear. Ready to run payroll.',
    };
    $asOf = $items->first()['as_of'] ?? null;
    $segments = array_filter([
        'blocked' => [$summary['blocked'], 'Blocked'],
        'warning' => [$summary['to_tick'], 'To tick'],
        'checked' => [$checked, 'Checked'],
        'skipped' => [$summary['skipped'], 'Skipped'],
        'clear' => [$summary['pass'], 'Clear'],
        'na' => [$summary['not_applicable'], 'Not applicable'],
    ], fn (array $s) => $s[0] > 0);
@endphp

<div class="pos-prc" data-summary data-tone="{{ $tone }}" x-data="{ away: false }" x-on:fix-elsewhere="away = true"
    x-on:visibilitychange.document="if (away && document.visibilityState === 'visible') { away = false; $wire.recount() }">
    <div class="pos-prc-head">
        <div class="pos-prc-ring" style="--pct: {{ $pct }}" role="img" aria-label="{{ $done }} of {{ $total }} checks done">
            <span><strong>{{ $done }}</strong>/{{ $total }}</span>
        </div>
        <div class="pos-prc-head-body">
            <div class="pos-prc-head-top">
                <p class="pos-prc-headline">{{ $headline }}</p>
                @if ($asOf)
                    <button type="button" class="pos-prc-asof" wire:click="recount" title="Count again">
                        <x-filament::icon icon="heroicon-m-arrow-path" class="pos-prc-asof-icon" wire:loading.class="animate-spin" wire:target="recount" />
                        As of {{ \Illuminate\Support\Str::after($asOf, ', ') }}
                    </button>
                @endif
            </div>
            <div class="pos-prc-bar" aria-hidden="true">
                @foreach ($segments as $key => [$n])
                    <span data-tone="{{ $key }}" style="flex-grow: {{ $n }}"></span>
                @endforeach
            </div>
            <ul class="pos-prc-legend">
                @foreach ($segments as $key => [$n, $label])
                    <li data-tone="{{ $key }}"><span class="pos-prc-dot"></span>{{ $label }} <strong>{{ $n }}</strong></li>
                @endforeach
            </ul>
        </div>
    </div>

    @if ($attention->isNotEmpty())
        <section class="pos-prc-group" aria-label="{{ $tone === 'clear' ? 'Looked at' : 'Needs a look' }}" x-data="{ open: null }"
            x-on:open-check.window="open = $event.detail; $nextTick(() => { const row = $el.querySelector(`[data-check='${open}']`); row?.scrollIntoView({ behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'center' }); row?.querySelector('.pos-prc-toggle')?.focus({ preventScroll: true }) })">
            <div class="pos-prc-group-top">
                <h3 class="pos-prc-group-title">{{ $tone === 'clear' ? 'Looked at' : 'Needs a look' }} <span>{{ $attention->count() }}</span></h3>
                @if ($canSkip && $attention->filter($isOpen)->count() > 1)
                    <button type="button" class="pos-prc-fix" data-skip-all wire:click="mountAction('skipCheck')">Skip all still open</button>
                @endif
            </div>
            <ul class="pos-prc-list">
                @foreach ($attention as $item)
                    @php
                        $itemOpen = $isOpen($item);
                        $itemTone = match (true) {
                            $item['skipped'] => 'na',
                            $item['status'] === 'blocked' => 'blocked',
                            $item['ticked'] => 'checked',
                            $item['lapsed'] => 'warning',
                            $item['status'] === 'pending_approval' => 'pending',
                            default => 'warning',
                        };
                        $meta = match (true) {
                            $item['skipped'] => 'Skipped by '.($item['checked_by'] ?? 'someone').' · '.$item['checked_at'].($item['note'] ? ' · '.$item['note'] : ''),
                            $item['status'] === 'blocked' => $item['module'].' · fix or skip before the run',
                            $item['ticked'] => 'Checked by '.($item['checked_by'] ?? 'someone').' · '.$item['checked_at'],
                            $item['lapsed'] => $item['module'].' · changed since it was checked',
                            $item['status'] === 'pending_approval' => $item['module'].' · waiting for approval',
                            $item['pending'] > 0 => $item['module'].' · '.$item['pending'].' waiting for approval',
                            default => $item['module'].' · to review',
                        };
                        $link = $this->resolveLink($item['key']);
                    @endphp
                    <li class="pos-prc-item" wire:key="prc-{{ $item['key'] }}" data-check="{{ $item['key'] }}" data-status="{{ $item['status'] }}" data-tone="{{ $itemTone }}"
                        :class="open === '{{ $item['key'] }}' && 'is-open'">
                        <div class="pos-prc-row">
                            <button type="button" class="pos-prc-toggle" x-on:click="open = open === '{{ $item['key'] }}' ? null : '{{ $item['key'] }}'"
                                :aria-expanded="open === '{{ $item['key'] }}' ? 'true' : 'false'" aria-controls="prc-{{ $item['key'] }}">
                                <span class="pos-prc-tile" aria-hidden="true">
                                    @if ($item['ticked'])
                                        <x-filament::icon icon="heroicon-m-check" class="pos-prc-tile-icon" />
                                    @elseif ($item['skipped'])
                                        <x-filament::icon icon="heroicon-m-forward" class="pos-prc-tile-icon" />
                                    @else
                                        {{ $item['count'] }}
                                    @endif
                                </span>
                                <span class="pos-prc-main">
                                    <span class="pos-prc-label">{{ $item['label'] }}<span class="sr-only">: {{ $item['count'] }}</span></span>
                                    <span class="pos-prc-meta">{{ $meta }}</span>
                                </span>
                                <x-filament::icon icon="heroicon-m-chevron-down" class="pos-prc-chevron" />
                            </button>
                            <div class="pos-prc-actions">
                                @if ($itemOpen)
                                    <button type="button" class="pos-prc-link" data-fix-open x-show="open !== '{{ $item['key'] }}'" x-on:click="open = '{{ $item['key'] }}'">Fix<x-filament::icon icon="heroicon-m-wrench-screwdriver" class="pos-prc-link-icon" /></button>
                                    @if ($canSkip)
                                        <button type="button" class="pos-prc-link" data-skip wire:click="mountAction('skipCheck', @js(['check' => $item['key']]))">Skip</button>
                                    @endif
                                @elseif ($canTick)
                                    <button type="button" class="pos-prc-link" data-undo wire:click="undoCheck('{{ $item['key'] }}')">Undo</button>
                                @endif
                                @if ($itemOpen && $item['needs_tick'] && $canTick)
                                    <x-filament::button size="sm" icon="heroicon-m-check" wire:click="tick('{{ $item['key'] }}')">{{ $item['lapsed'] ? 'Check again' : 'Mark as checked' }}</x-filament::button>
                                @endif
                            </div>
                        </div>
                        <div class="pos-prc-detail" id="prc-{{ $item['key'] }}" x-show="open === '{{ $item['key'] }}'" x-collapse x-cloak>
                            <div class="pos-prc-detail-inner">
                                @php($all = $fixer->forAll($item))
                                @if ($all || $link)
                                    <div class="pos-prc-fixbar">
                                        @if ($all)
                                            <button type="button" class="pos-prc-fix is-primary" data-fix="{{ $all['action'] }}" wire:click="mountAction('{{ $all['action'] }}')">{{ $all['label'] }}</button>
                                        @endif
                                        @if ($link)
                                            <a href="{{ $link['url'] }}" target="_blank" rel="noopener" class="pos-prc-fix" x-on:click="$dispatch('fix-elsewhere')">{{ $link['label'] }}<x-filament::icon icon="heroicon-m-arrow-top-right-on-square" class="pos-prc-link-icon" /></a>
                                        @endif
                                    </div>
                                @endif
                                <p class="pos-prc-desc">
                                    {{ $item['description'] }}
                                    @if ($item['pending'] > 0) Requests not approved before the run are not paid this month. @endif
                                </p>
                                <div class="pos-prc-people" tabindex="0" role="region" aria-label="{{ $item['label'] }}">
                                    @foreach ($item['rows'] as $row)
                                        <div class="pos-prc-person">
                                            <span class="pos-prc-code">{{ $row['code'] }}</span>
                                            <span class="pos-prc-name">{{ $row['name'] }}</span>
                                            <span class="pos-prc-why">{{ $row['detail'] }}</span>
                                            <span class="pos-prc-fixes">@include('filament.pages.run-payroll.fix-buttons', ['fixes' => $fixer->for($item['key'], $row)])</span>
                                        </div>
                                    @endforeach
                                </div>
                                @if ($item['count'] > count($item['rows']))
                                    <p class="pos-prc-more">Showing {{ count($item['rows']) }} of {{ $item['count'] }}@if ($link): the rest are on <a href="{{ $link['url'] }}" wire:navigate>{{ \Illuminate\Support\Str::lcfirst(\Illuminate\Support\Str::after($link['label'], 'Open ')) }}</a>@endif.</p>
                                @endif
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($clear->isNotEmpty())
        <section class="pos-prc-group" aria-label="All clear">
            <h3 class="pos-prc-group-title">All clear <span>{{ $clear->count() }}</span></h3>
            <ul class="pos-prc-chips">
                @foreach ($clear as $item)
                    <li wire:key="prc-{{ $item['key'] }}" data-check="{{ $item['key'] }}" data-status="{{ $item['status'] }}" data-tone="{{ $item['status'] === 'pass' ? 'clear' : 'na' }}" title="{{ $item['description'] }}">
                        <x-filament::icon :icon="$item['status'] === 'pass' ? 'heroicon-m-check-circle' : 'heroicon-m-minus-circle'" class="pos-prc-chip-icon" />
                        <span>{{ $item['label'] }}</span>
                        @if ($item['status'] !== 'pass')<span class="pos-prc-chip-note">n/a</span>@endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
