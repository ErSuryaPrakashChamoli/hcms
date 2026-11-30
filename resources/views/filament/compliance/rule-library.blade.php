{{--
    Compliance rules by law (owner, 2026-11-29: "segregate them, with a clear definition of what is for what"). The laws
    run down the left, grouped as central, state-wise and other countries; the chosen law is explained beside them
    (what it is, the Act, who it covers, who pays, how often, who runs it, what is in force today) above its versions.
    "All rules" explains the page's words instead. Choosing a law sets the page's tab (?tab=), so it can be linked to.
--}}
@php
    $byScope = collect($laws)->groupBy(fn (array $l) => $l['scope'], preserveKeys: true);
    $hue = fn (?array $l) => $l ? '--law: var(--pos-hue-'.$l['hue'].'); --law-bg: var(--pos-hue-'.$l['hue'].'-bg);' : '';
    $lensOptions = ['all' => 'All', 'active' => 'Active', 'proposed' => 'Proposed'];
@endphp
<div class="pos-laws">
    <nav class="pos-laws-nav" aria-label="Laws">
        <button type="button" class="pos-laws-item" wire:click="$set('activeTab', 'all')" @if ($code === null) aria-current="true" @endif>
            <span class="pos-laws-icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-squares-2x2" class="size-4" /></span>
            <span class="pos-laws-body"><span class="pos-laws-label">All rules</span><span class="pos-laws-meta">{{ count($laws) }} laws</span></span>
            <span class="pos-laws-count">{{ $total }}</span>
        </button>
        @foreach ($scopes as $scopeKey => $scope)
            @if ($byScope->has($scopeKey))
                <p class="pos-laws-scope">{{ $scope['label'] }}<span>{{ $scope['note'] }}</span></p>
                @foreach ($byScope[$scopeKey] as $lawCode => $item)
                    @php
                        $meta = $item['scope'] === 'state'
                            ? (count($item['states']) === 1 ? '1 state' : count($item['states']).' states')
                            : ($item['current'] ? 'v'.$item['current']->version.' in force' : 'Not in force yet');
                        if ($item['proposed'] > 0) {
                            $meta .= ' · '.$item['proposed'].' proposed';
                        }
                    @endphp
                    <button type="button" class="pos-laws-item" style="{{ $hue($item) }}" wire:click="$set('activeTab', @js(strtolower($lawCode)))" @if ($code === $lawCode) aria-current="true" @endif>
                        <span class="pos-laws-icon" aria-hidden="true"><x-filament::icon :icon="$item['icon']" class="size-4" /></span>
                        <span class="pos-laws-body"><span class="pos-laws-label">{{ $item['short'] }}</span><span class="pos-laws-meta">{{ $meta }}</span></span>
                        <span class="pos-laws-count" title="{{ $item['total'] }} {{ $item['total'] === 1 ? 'version' : 'versions' }}">{{ $item['total'] }}</span>
                    </button>
                @endforeach
            @endif
        @endforeach
    </nav>

    <div class="pos-laws-main">
        <section class="pos-law" style="{{ $hue($law) }}" aria-labelledby="pos-law-title" wire:key="pos-law-{{ $code ?? 'all' }}"
            x-data="{ more: localStorage.getItem('pos-law-brief') !== 'less' }" x-init="$watch('more', (v) => localStorage.setItem('pos-law-brief', v ? 'more' : 'less'))">
            <header class="pos-law-head">
                <span class="pos-law-icon" aria-hidden="true"><x-filament::icon :icon="$law['icon'] ?? 'heroicon-o-scale'" class="size-6" /></span>
                <div class="pos-law-heading">
                    <p class="pos-law-eyebrow">{{ $law ? $scopes[$law['scope']]['label'].' · '.$scopes[$law['scope']]['note'] : 'Statutory rules payroll uses' }}</p>
                    <h2 id="pos-law-title" class="pos-law-title">{{ $law['label'] ?? 'All rules, by law' }}</h2>
                    <p class="pos-law-summary">{{ $law['summary'] ?? 'Each law has its own rule; a rule has versions, one for each period the law set different figures. Choose a law on the left to see what it is for and its versions.' }}</p>
                </div>
                <div class="pos-law-tools">
                    <div class="pos-law-lens" role="group" aria-label="Show versions">
                        @foreach ($lensOptions as $key => $label)
                            <button type="button" class="pos-law-lens-btn" wire:click="setPosLens({{ $key === 'all' ? 'null' : "'".$key."'" }})"
                                aria-pressed="{{ ($lens ?? 'all') === $key ? 'true' : 'false' }}">{{ $label }} <span>{{ $counts[$key] }}</span></button>
                        @endforeach
                    </div>
                    <button type="button" class="pos-law-toggle" x-on:click="more = ! more" aria-controls="pos-law-more" aria-expanded="true" x-bind:aria-expanded="more.toString()">
                        <span x-text="more ? 'Hide details' : '{{ $law ? 'What this law is' : 'What the words mean' }}'">Hide details</span>
                        <x-filament::icon icon="heroicon-m-chevron-down" class="size-4" />
                    </button>
                </div>
            </header>

            <div id="pos-law-more" class="pos-law-more" x-show="more">
            @if ($law)
                <dl class="pos-law-facts">
                    <div>
                        <dt>The law</dt>
                        <dd>
                            <ul class="pos-law-acts">
                                @foreach ($law['acts'] as [$act, $when])
                                    <li><span>{{ $act }}</span> <em>{{ $when }}</em></li>
                                @endforeach
                            </ul>
                        </dd>
                    </div>
                    <div><dt>Who it covers</dt><dd>{{ $law['covers'] ?? '—' }}</dd></div>
                    <div><dt>Who pays</dt><dd>{{ $law['pays'] ?? '—' }}<em>{{ $law['when'] }}</em></dd></div>
                    <div><dt>Run by</dt><dd>{{ $law['authority'] ?? '—' }}</dd></div>
                </dl>
                @if (filled($law['about']))<p class="pos-law-about"><strong>How it works.</strong> {{ $law['about'] }}</p>@endif

                @if ($law['scope'] === 'state')
                    <div class="pos-law-now">
                        <p class="pos-law-now-title">
                            In force today in {{ count($law['states']) }} {{ count($law['states']) === 1 ? 'state' : 'states' }}
                            <span>Choose a state to see only its versions.</span>
                            @if ($stateLevies)<a href="{{ $stateLevies }}" wire:navigate class="pos-law-link">Which states charge it, and from when →</a>@endif
                        </p>
                        <div class="pos-law-states">
                            @foreach ($law['states'] as $stateCode => $stateName)
                                <button type="button" class="pos-law-state" wire:click="focusState(@js($stateCode))" aria-pressed="{{ $state === $stateCode ? 'true' : 'false' }}">{{ $stateName }}</button>
                            @endforeach
                        </div>
                    </div>
                @elseif ($current)
                    <div class="pos-law-now">
                        <p class="pos-law-now-title">In force today <span>{{ $current->name }}, version {{ $current->version }}, from {{ $current->effective_from->format('j M Y') }}{{ $current->effective_to ? ' to '.$current->effective_to->format('j M Y') : '' }}</span></p>
                        @if ($figures !== [])
                            <ul class="pos-law-figures">
                                @foreach ($figures as $row)
                                    <li><span>{{ $row['label'] }}</span><strong>{{ $row['text'] }}</strong></li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                @else
                    <div class="pos-law-now"><p class="pos-law-now-title">Not in force today <span>No active version applies today; proposed versions take effect only once they are accepted.</span></p></div>
                @endif
            @else
                <dl class="pos-law-glossary">
                    <div>
                        <dt>Versions</dt>
                        <dd>A version is never edited. When the law changes, a new version takes over from the date the change applies; months before it keep the version that applied then.</dd>
                    </div>
                    <div>
                        <dt>Today</dt>
                        <dd>
                            <ul class="pos-law-keys">
                                @foreach (['in_force', 'upcoming', 'replaced', 'proposed'] as $key)
                                    <li><span class="pos-law-key" data-tone="{{ $standings[$key][1] }}">{{ $standings[$key][0] }}</span> {{ $standings[$key][2] }}</li>
                                @endforeach
                            </ul>
                        </dd>
                    </div>
                    <div>
                        <dt>Verification</dt>
                        <dd>
                            <ul class="pos-law-keys">
                                <li><span class="pos-law-key" data-tone="danger">Draft</span> {{ $verification['draft'] }}</li>
                                <li><span class="pos-law-key" data-tone="warning">In review</span> {{ $verification['review'] }}</li>
                                <li><span class="pos-law-key" data-tone="success">Verified</span> {{ $verification['verified'] }}</li>
                            </ul>
                        </dd>
                    </div>
                </dl>
            @endif
            </div>
        </section>

        {{ $getChildSchema() }}
    </div>
</div>
