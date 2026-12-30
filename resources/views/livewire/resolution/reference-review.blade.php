{{-- The name review (ReferenceReview): every name the file uses that HumIQ does not know, once each. The name from the file
     is on the left, the answers are on the right: one click answers it, and Save changes every row that uses the name.
     Kinds of names down the left when there are several. Nothing is written before Save. Styles: theme.css §AA. --}}
@php
    $left = $counts['open'] - $counts['decided'];
    $choices = $counts['decided'] + $counts['filled'];
    $here = $kind === '' ? $groups : array_intersect_key($groups, [$kind => true]);
    $newable = array_sum(array_column($here, 'newable'));
    $suggested = array_sum(array_column($here, 'suggested'));
    $percent = $counts['open'] > 0 ? (int) round(100 * $counts['decided'] / $counts['open']) : 100;
    $additions = $this->additions();
    $section = null;
    $setUps = false;
@endphp
<section class="pos-match" aria-labelledby="refs-title" x-data="posMatch(@js($namesFirst))" x-on:pos-match-answered.window="advance($event.detail)">
    @if ($counts['open'] > 0)
        <header class="pos-match-hero" @if ($left === 0) data-done @endif>
            <div class="pos-match-hero-body">
                <h3 class="pos-match-title" id="refs-title">
                    @if ($left === 0)All answered
                    @elseif ($counts['decided'] > 0){{ $left }} {{ $left === 1 ? 'name' : 'names' }} to go
                    @else{{ $left }} {{ $counts['settled'] > 0 ? 'more ' : '' }}{{ $left === 1 ? 'name needs' : 'names need' }} your answer
                    @endif
                </h3>
            </div>
            <div class="pos-match-ring" role="img" aria-label="{{ $counts['decided'] }} of {{ $counts['open'] }} answered" style="--pct: {{ $percent }}">
                <svg viewBox="0 0 120 120" aria-hidden="true">
                    <defs><linearGradient id="pos-match-ring-ink" x1="0" y1="0" x2="1" y2="1"><stop offset="0" class="pos-match-ring-a" /><stop offset="1" class="pos-match-ring-b" /></linearGradient></defs>
                    <circle class="pos-match-ring-track" cx="60" cy="60" r="50" pathLength="100" />
                    <circle class="pos-match-ring-fill" cx="60" cy="60" r="50" pathLength="100" />
                </svg>
                <span class="pos-match-ring-text" aria-hidden="true">
                    @if ($left === 0)<x-filament::icon icon="heroicon-m-check" />@else<strong>{{ $counts['decided'] }}</strong><span>of {{ $counts['open'] }}</span>@endif
                </span>
            </div>
        </header>
    @else
        <header class="pos-match-calm">
            <x-filament::icon icon="heroicon-m-check-circle" />
            <div>
                <h3 id="refs-title">{{ $rest['fix'] === [] && $unlisted === 0 ? 'Every name is matched' : 'Correct the rest in your file' }}</h3>
            </div>
        </header>
    @endif
    <p class="sr-only" aria-live="polite">{{ $counts['open'] > 0 ? "{$counts['decided']} of {$counts['open']} answered" : '' }}</p>

    @if ($counts['open'] > 0)
        <div class="pos-match-body" x-ref="body" @if (count($groups) > 1) data-rail @endif>
            @if (count($groups) > 1)
                <nav class="pos-match-rail" aria-label="Kinds of names">
                    <button type="button" wire:click="show('')" x-on:click="toTop()" wire:key="rail-all" class="pos-match-kind" @if ($kind === '') aria-current="true" @endif style="--hue: var(--pos-primary); --hue-bg: var(--pos-primary-soft)">
                        <span class="pos-match-kind-icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-queue-list" /></span>
                        <span class="pos-match-kind-name">All names</span>
                        <span class="pos-match-kind-count">{{ $counts['decided'] }}/{{ $counts['open'] }}</span>
                    </button>
                    @foreach ($groups as $g)
                        <button type="button" wire:click="show('{{ $g['master'] }}')" x-on:click="toTop()" wire:key="rail-{{ $g['master'] }}" class="pos-match-kind" @if ($kind === $g['master']) aria-current="true" @endif
                            @if ($g['decided'] === $g['names']) data-done @endif style="--hue: var(--pos-hue-{{ $g['hue'] }}); --hue-bg: var(--pos-hue-{{ $g['hue'] }}-bg); --pct: {{ (int) round(100 * $g['decided'] / $g['names']) }}">
                            <span class="pos-match-kind-icon" aria-hidden="true"><x-filament::icon :icon="$g['icon']" /></span>
                            <span class="pos-match-kind-name">{{ $g['label'] }}</span>
                            <span class="pos-match-kind-count">@if ($g['decided'] === $g['names'])<x-filament::icon icon="heroicon-m-check" /><span class="sr-only">All answered</span>@else{{ $g['decided'] }}/{{ $g['names'] }}@endif</span>
                        </button>
                    @endforeach
                </nav>
            @endif

            <div class="pos-match-main">
                @if ($newable > 1 || $suggested > 1 || $counts['decided'] > 0)
                    <div class="pos-match-bulk" role="group" aria-label="Answer many at once">
                        @if ($suggested > 1)
                            <button type="button" class="pos-match-alt" data-kind="best" wire:click="decideAll('{{ $kind ?: '*' }}', 'suggested')"><x-filament::icon icon="heroicon-m-sparkles" />Take the {{ $suggested }} best matches</button>
                        @endif
                        @if ($newable > 1)
                            <button type="button" class="pos-match-alt" wire:click="decideAll('{{ $kind ?: '*' }}', 'new')"><x-filament::icon icon="heroicon-m-plus" />Add {{ $newable }} names as new</button>
                        @endif
                        @if (array_sum(array_column($here, 'decided')) > 0)
                            <button type="button" class="pos-match-alt" data-kind="quiet" wire:click="decideAll('{{ $kind ?: '*' }}', 'clear')"><x-filament::icon icon="heroicon-m-arrow-uturn-left" />Clear answers</button>
                        @endif
                    </div>
                @endif

                <ul class="pos-match-list" role="list">
                    @foreach ($entries as $entry)
                        @if ($entry['master'] !== $section)
                            @php($opening = $section === null)
                            @php($section = $entry['master'])
                            @php($g = $groups[$section])
                            <li class="pos-match-section" wire:key="section-{{ $section }}" style="--hue: var(--pos-hue-{{ $g['hue'] }}); --hue-bg: var(--pos-hue-{{ $g['hue'] }}-bg)">
                                <span class="pos-match-kind-icon" aria-hidden="true"><x-filament::icon :icon="$g['icon']" /></span>
                                <h4>{{ $g['label'] }}</h4>
                                <span>{{ $g['names'] }} {{ $g['names'] === 1 ? 'name' : 'names' }}</span>
                            </li>
                            @if ($opening)<li class="pos-match-heads" wire:key="heads" aria-hidden="true"><span>In your file</span><span>In HumIQ</span></li>@endif
                        @endif
                        @php($setUps = $setUps || $this->setUp($entry) !== null)
                        @include('livewire.resolution.match-card')
                    @endforeach
                </ul>

                @if ($more > 0)
                    <button type="button" class="pos-match-more" wire:click="showMore">Show {{ min($more, \App\Livewire\Resolution\ReferenceReview::PAGE) }} more <span>of {{ \App\Support\Money\IndianNumber::format($more) }}</span></button>
                @endif
                @if ($setUps)
                    <p class="pos-match-note"><x-filament::icon icon="heroicon-m-arrow-path" /><button type="button" class="pos-link" wire:click="checkAgain">Check the file again</button></p>
                @endif
            </div>
        </div>
    @endif

    {{-- Empty cells of columns that may stay empty: nothing to answer, but a column can be filled in one go. --}}
    @if ($empties !== [])
        <details class="pos-match-fold" wire:key="refs-empty" @if ($counts['filled'] > 0 || in_array($picking, array_column($empties, 'key'), true)) open @endif>
            <summary><x-filament::icon icon="heroicon-m-pencil-square" />Fill empty cells <span>{{ count($empties) }} {{ count($empties) === 1 ? 'column' : 'columns' }} · optional</span></summary>
            <ul class="pos-match-list" role="list">
                @foreach ($empties as $entry)
                    @include('livewire.resolution.match-card')
                @endforeach
            </ul>
        </details>
    @endif

    @if ($rest['fix'] !== [])
        <div class="pos-match-fix" wire:key="refs-fix">
            <h4><x-filament::icon icon="heroicon-m-exclamation-triangle" />Correct these in your file</h4>
            <ul role="list">
                @foreach (array_slice($rest['fix'], 0, \App\Livewire\Resolution\ReferenceReview::PAGE) as $entry)
                    <li wire:key="fix-{{ $entry['key'] }}"><strong>{{ $entry['supplied'] }}</strong><span>{{ $entry['message'] }} <em>{{ $this->rowsOf($entry) }}</em></span></li>
                @endforeach
            </ul>
        </div>
    @endif
    @if ($unlisted > 0)
        <p class="pos-match-note" data-tone="warning"><x-filament::icon icon="heroicon-m-exclamation-triangle" /><span>{{ \App\Support\Money\IndianNumber::format($unlisted) }} more names: correct them in your file.</span></p>
    @endif

    @if ($rest['settled'] !== [])
        <details class="pos-match-fold" wire:key="refs-settled">
            <summary><x-filament::icon icon="heroicon-m-check-circle" data-tone="success" />Answered by you <span>{{ count($rest['settled']) }}</span></summary>
            <ul class="pos-match-pairs" role="list">
                @foreach ($rest['settled'] as $entry)
                    <li wire:key="settled-{{ $entry['key'] }}"><span>{{ $this->blank($entry) ? 'Empty '.mb_strtolower($this->column($entry)) : $entry['supplied'] }}</span><x-filament::icon icon="heroicon-m-arrow-long-right" /><strong>{{ $entry['record'] ?? '—' }}</strong><em>{{ ($entry['via'] ?? null) === 'created' ? 'added' : $entry['master_label'] }}</em></li>
                @endforeach
            </ul>
        </details>
    @endif
    @if ($counts['names_matched'] > 0)
        <div class="pos-match-fold" wire:key="refs-matched">
            <button type="button" class="pos-match-fold-toggle" wire:click="$toggle('all')" aria-expanded="{{ $all ? 'true' : 'false' }}"><x-filament::icon icon="heroicon-m-sparkles" data-tone="primary" />Matched by HumIQ <span>{{ \App\Support\Money\IndianNumber::format($counts['names_matched']) }} · {{ $all ? 'Hide' : 'See them' }}</span></button>
            @if ($all)
                <ul class="pos-match-pairs" role="list">
                    @foreach ($rest['matched'] as $entry)
                        <li wire:key="matched-{{ $entry['key'] }}"><span>{{ $entry['supplied'] }}</span><x-filament::icon icon="heroicon-m-arrow-long-right" /><strong>{{ $entry['record'] ?? '—' }}</strong><em>{{ $entry['warnings'][0] ?? $entry['master_label'] }}</em></li>
                    @endforeach
                </ul>
                @if ($unlistedMatched > 0)<p class="pos-match-note"><span>{{ \App\Support\Money\IndianNumber::format($unlistedMatched) }} more</span></p>@endif
            @endif
        </div>
    @endif

    @if ($counts['open'] > 0 || $counts['filled'] > 0 || $namesFirst)
        <footer class="pos-match-dock" x-ref="dock" @if ($counts['open'] > 0 && $left === 0) data-ready @endif>
            <span class="pos-match-dock-bar" aria-hidden="true" style="--pct: {{ $percent }}"><span></span></span>
            <div class="pos-match-dock-text" x-show="! sure">
                <strong>{{ $counts['open'] === 0 ? 'Nothing left to answer' : $counts['decided'].' of '.$counts['open'].' answered' }}</strong>
                @if ($counts['filled'] > 0)<span>{{ $counts['filled'] }} empty {{ $counts['filled'] === 1 ? 'column' : 'columns' }} to fill</span>
                @endif
                @if ($counts['remember'] > 0)
                    <label class="pos-match-remember">
                        <x-filament::input.checkbox wire:model="remember" />
                        <span>Remember for next uploads</span>
                    </label>
                @endif
            </div>
            <div class="pos-match-dock-actions" x-show="! sure">
                {{-- With every name answered the next step is Save: going on without it would lose the answers. --}}
                @if ($namesFirst && ($counts['open'] === 0 || $left > 0))
                    <button type="button" class="pos-btn pos-btn-ghost" wire:click="continueToRows" wire:target="continueToRows,apply" wire:loading.attr="disabled">{{ $counts['open'] > 0 ? 'Skip for now' : 'Go to the rows' }}</button>
                @endif
                @if ($counts['open'] > 0 || $counts['filled'] > 0)
                    <button type="button" class="pos-match-save" x-ref="save" wire:target="apply" wire:loading.attr="disabled" @disabled($choices === 0)
                        @if ($additions !== null) x-on:click="ask()" @else wire:click="apply" @endif>
                        <span wire:loading.remove wire:target="apply">{{ $choices === 0 ? 'Save' : ($left > 0 && $counts['open'] > 0 ? 'Save '.$choices.' '.($choices === 1 ? 'answer' : 'answers') : 'Save and check the rows') }}</span>
                        <span wire:loading wire:target="apply">Saving…</span>
                        <x-filament::icon icon="heroicon-m-arrow-right" />
                    </button>
                @endif
            </div>
            @if ($additions !== null)
                <div class="pos-match-dock-text" x-show="sure" x-cloak role="alert"><strong>{{ $additions }}</strong></div>
                <div class="pos-match-dock-actions" x-show="sure" x-cloak>
                    <button type="button" class="pos-btn pos-btn-ghost" x-on:click="sure = false">Go back</button>
                    <button type="button" class="pos-match-save" x-ref="yes" wire:click="apply" wire:target="apply" wire:loading.attr="disabled">
                        <span wire:loading.remove wire:target="apply">Yes, save</span><span wire:loading wire:target="apply">Saving…</span><x-filament::icon icon="heroicon-m-check" />
                    </button>
                </div>
            @endif
        </footer>
    @endif

    <div class="pos-match-busy" wire:loading.flex wire:target="apply,checkAgain,continueToRows" role="status">
        <span class="pos-match-busy-orb" aria-hidden="true"></span><strong>Checking the rows…</strong>
    </div>
</section>
