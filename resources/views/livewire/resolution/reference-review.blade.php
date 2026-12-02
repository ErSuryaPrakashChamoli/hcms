{{-- The name review (ReferenceReview): every name the file uses that is not in HumIQ, once each, grouped by what it is.
     Choose what each means (a suggestion, another record, or add it as new), in bulk per group where safe, then apply
     every choice at once: the rows are checked again one time. Nothing is written before Apply. --}}
@php
    $Status = \App\Domain\Organisation\Resolution\ResolutionStatus::class;
    $openRows = array_sum(array_column($groups, 'rows'));
    $newable = array_sum(array_column($groups, 'newable'));
    $suggested = array_sum(array_column($groups, 'suggested'));
    $section = null;
@endphp
<section class="pos-names" aria-labelledby="refs-title">
    <div class="pos-di-card-head">
        <div>
            <h3 class="pos-di-card-title" id="refs-title">{{ $namesFirst ? 'Match the names in your file' : 'Names in your file' }}</h3>
            <p class="pos-di-card-sub">Departments, units, divisions, companies and the other records your file names. Each name is listed once, however many rows use it: decide it once and every row follows. Nothing is guessed: a near miss is only suggested, and nothing is saved until you apply your choices.</p>
        </div>
    </div>

    <div class="pos-di-stats">
        <div class="pos-di-stat" @if ($counts['open']) data-tone="decide" @endif><span class="pos-di-stat-value">{{ number_format($counts['open']) }}</span><span class="pos-di-stat-label">Names to decide</span></div>
        <div class="pos-di-stat" @if ($counts['open_rows']) data-tone="error" @endif><span class="pos-di-stat-value">{{ number_format($counts['open_rows']) }}</span><span class="pos-di-stat-label">Rows that use them</span></div>
        <div class="pos-di-stat" @if ($counts['matched']) data-tone="add" @endif><span class="pos-di-stat-value">{{ number_format($counts['matched']) }}</span><span class="pos-di-stat-label">Matched</span></div>
        <div class="pos-di-stat" @if ($counts['settled']) data-tone="update" @endif><span class="pos-di-stat-value">{{ number_format($counts['settled']) }}</span><span class="pos-di-stat-label">Settled here</span></div>
    </div>

    @if (count($groups) > 0)
        <div class="pos-names-bar" role="group" aria-label="Decide many names at once">
            <span class="pos-names-bar-text"><strong>Decide many at once.</strong> Names that match nothing can be added as new; near misses can take their closest match. Each group below has the same buttons for one kind of record.</span>
            <span class="pos-names-bar-actions">
                @if ($newable > 0)
                    <x-filament::button size="sm" color="gray" icon="heroicon-m-plus" wire:click="decideAll('*', 'new')">Add all {{ $newable }} not found as new</x-filament::button>
                @endif
                @if ($suggested > 0)
                    <x-filament::button size="sm" color="gray" icon="heroicon-m-sparkles" wire:click="decideAll('*', 'suggested')">Use the closest match for all {{ $suggested }}</x-filament::button>
                @endif
                @if ($counts['decided'] > 0)
                    <x-filament::button size="sm" color="gray" icon="heroicon-m-x-mark" wire:click="decideAll('*', 'clear')">Clear my choices</x-filament::button>
                @endif
            </span>
        </div>
    @endif

    <label class="pos-names-toggle">
        <x-filament::input.checkbox wire:model.live="all" />
        <span>Show matched names too</span>
    </label>

    @if ($entries === [])
        <div class="pos-di-note" data-tone="success"><x-filament::icon icon="heroicon-m-check-circle" /><span>Every name in the file matched one record.</span></div>
    @else
        <div class="pos-step-table-wrap" tabindex="0" role="region" aria-label="Names in your file">
            <table class="pos-step-table pos-names-table">
                <caption class="sr-only">Names in your file, what they matched and what to do</caption>
                <thead>
                    <tr>
                        <th scope="col">Name in your file</th>
                        <th scope="col">Company</th>
                        <th scope="col" class="is-num">Rows</th>
                        <th scope="col">What it means</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($entries as $entry)
                        @php
                            $status = $Status::from($entry['status']);
                            $open = $this->open($entry);
                            $settled = in_array($entry['via'] ?? null, ['mapping', 'created'], true);
                            $key = $entry['key'];
                            $now = $open ? 'open:'.$entry['master'] : ($settled ? 'settled' : ($status->ok() ? 'matched' : 'fix'));
                            $first = $entry['at'][0] ?? null;
                            $where = $first ? trim(($first['sheet'] ?? '').($first['row'] ? ' row '.$first['row'] : '').($first['column'] ? ' · '.$first['column'] : '')) : null;
                        @endphp
                        @if ($now !== $section)
                            @php($section = $now)
                            <tr class="pos-names-group" wire:key="refs-group-{{ $now }}">
                                <th scope="rowgroup" colspan="4">
                                    @if ($open && isset($groups[$entry['master']]))
                                        @php($g = $groups[$entry['master']])
                                        <span class="pos-names-group-head">
                                            <span class="pos-names-group-title">{{ $g['label'] }}</span>
                                            <span class="pos-names-group-meta">{{ $g['names'] }} {{ $g['names'] === 1 ? 'name' : 'names' }} · {{ number_format($g['rows']) }} {{ $g['rows'] === 1 ? 'row' : 'rows' }} · {{ $g['decided'] }} decided</span>
                                            <span class="pos-names-group-actions">
                                                @if ($g['newable'] > 0)
                                                    <x-filament::button size="xs" color="gray" icon="heroicon-m-plus" wire:click="decideAll(@js($g['master']), 'new')">Add the {{ $g['newable'] }} not found as new</x-filament::button>
                                                @endif
                                                @if ($g['suggested'] > 0)
                                                    <x-filament::button size="xs" color="gray" icon="heroicon-m-sparkles" wire:click="decideAll(@js($g['master']), 'suggested')">Use the closest match for {{ $g['suggested'] }}</x-filament::button>
                                                @endif
                                                @if ($g['decided'] > 0)
                                                    <x-filament::button size="xs" color="gray" wire:click="decideAll(@js($g['master']), 'clear')">Clear</x-filament::button>
                                                @endif
                                            </span>
                                        </span>
                                    @else
                                        <span class="pos-names-group-head">
                                            <span class="pos-names-group-title">{{ match ($now) { 'settled' => 'Settled here', 'matched' => 'Matched', default => 'Correct these in the file' } }}</span>
                                            @if ($now === 'fix')<span class="pos-names-group-meta">A name and code that disagree, or a record of another company: the review cannot settle these.</span>@endif
                                        </span>
                                    @endif
                                </th>
                            </tr>
                        @endif
                        <tr wire:key="ref-{{ $key }}" @class(['is-decided' => isset($decision[$key]) && $decision[$key] !== '', 'is-failed' => isset($failed[$key])])>
                            <td>
                                <span class="pos-names-name">{{ $entry['supplied'] }}</span>
                                <span class="pos-names-sub">@if ($open || $now === 'fix'){{ $status->label() }} · @endif{{ $entry['master_label'] }}@if ($where) · {{ $where }}@endif</span>
                            </td>
                            <td class="is-quiet">{{ $entry['company'] ?? 'Any' }}</td>
                            <td class="is-num">{{ number_format((int) $entry['count']) }}</td>
                            <td>
                                @if ($settled || $status->ok())
                                    <span class="pos-names-done"><x-filament::icon icon="heroicon-m-check-circle" />{{ $entry['record'] ?? '—' }}</span>
                                    <span class="pos-names-sub">{{ match ($entry['via'] ?? null) { 'mapping' => 'by your choice', 'created' => 'added now', 'code' => 'by code', 'planned' => 'added by this workbook', default => 'by name' } }}</span>
                                    @foreach ($entry['warnings'] ?? [] as $warning)<span class="pos-names-sub">{{ $warning }}</span>@endforeach
                                @elseif (! $open)
                                    <span class="pos-names-sub is-strong">{{ $entry['message'] }}</span>
                                @elseif (($label = $this->choiceLabel($entry)) !== null)
                                    <span class="pos-names-choice">
                                        <x-filament::icon :icon="$decision[$key] === \App\Livewire\Resolution\ReferenceReview::NEW ? 'heroicon-m-plus-circle' : 'heroicon-m-arrow-right-circle'" />
                                        <span>{{ $label }}</span>
                                        <button type="button" class="pos-link" wire:click="undecide(@js($key))">Change</button>
                                    </span>
                                @else
                                    {{-- "Does not exist" only repeats the status; a near miss or namesakes say what they found. --}}
                                    @if ($status !== $Status::Unmatched)<span class="pos-names-sub">{{ $entry['message'] }}</span>@endif
                                    @php($setUp = $this->setUp($entry))
                                    @php($setUps = ($setUps ?? false) || $setUp !== null)
                                    <span class="pos-names-options">
                                        @foreach ($entry['candidates'] ?? [] as $candidate)
                                            <x-filament::button size="xs" color="gray" icon="heroicon-m-check" wire:click="decide(@js($key), {{ (int) $candidate['id'] }})">
                                                {{ $candidate['name'] }}{{ $candidate['code'] && $candidate['code'] !== $candidate['name'] ? ' ('.$candidate['code'].')' : '' }}{{ ($candidate['company'] ?? null) && $entry['master'] === \App\Domain\Organisation\Resolution\MasterCatalogue::EMPLOYEE ? ' · '.$candidate['company'] : '' }}
                                            </x-filament::button>
                                        @endforeach
                                        @if ($this->canCreate($entry))
                                            <x-filament::button size="xs" color="gray" icon="heroicon-m-plus" wire:click="decide(@js($key), 'new')">Add as new</x-filament::button>
                                        @elseif ($setUp !== null)
                                            <x-filament::button size="xs" color="gray" icon="heroicon-m-arrow-top-right-on-square" tag="a" :href="$setUp['url']" target="_blank" rel="noopener">Set up a new {{ mb_strtolower($entry['master_label']) }}</x-filament::button>
                                        @endif
                                        <button type="button" class="pos-link" wire:click="pick(@js($key))" aria-expanded="{{ $picking === $key ? 'true' : 'false' }}">{{ $picking === $key ? 'Close the list' : 'Choose another…' }}</button>
                                    </span>
                                    @if ($entry['master'] === \App\Domain\Organisation\Resolution\MasterCatalogue::EMPLOYEE && empty($entry['candidates']))
                                        <span class="pos-names-sub">People are added by the employee upload: correct the employee code, work e-mail or name in the file.</span>
                                    @endif
                                    @if ($picking === $key)
                                        @php($options = $this->options($entry))
                                        @if ($options === [])
                                            <span class="pos-names-sub">No {{ mb_strtolower($entry['master_label']) }} you can use applies here yet.</span>
                                        @else
                                            <x-filament::input.wrapper class="pos-names-picker">
                                                <x-filament::input.select wire:model.live="decision.{{ $key }}" aria-label="Choose the {{ mb_strtolower($entry['master_label']) }} '{{ $entry['supplied'] }}' means">
                                                    <option value="">Choose an existing {{ mb_strtolower($entry['master_label']) }}…</option>
                                                    @foreach ($options as $id => $optionLabel)
                                                        <option value="{{ $id }}">{{ $optionLabel }}</option>
                                                    @endforeach
                                                </x-filament::input.select>
                                            </x-filament::input.wrapper>
                                        @endif
                                    @endif
                                @endif
                                @if (isset($failed[$key]))
                                    <span class="pos-names-failed"><x-filament::icon icon="heroicon-m-exclamation-circle" />{{ $failed[$key] }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($more > 0)
            <div>
                <x-filament::button size="xs" color="gray" wire:click="showMore">Show {{ min($more, \App\Livewire\Resolution\ReferenceReview::PAGE) }} more ({{ $more }} not shown yet)</x-filament::button>
                <span class="pos-names-sub">The buttons for a group cover all of its names, shown or not.</span>
            </div>
        @endif
        @if ($setUps ?? false)
            <div class="pos-di-note"><x-filament::icon icon="heroicon-m-arrow-path" /><span>Added what was missing on its own screen? <x-filament::link tag="button" wire:click="checkAgain">Check the file again</x-filament::link> so the new records are matched.</span></div>
        @endif
    @endif

    @if ($unlisted > 0)
        <div class="pos-di-note" data-tone="warning"><x-filament::icon icon="heroicon-m-exclamation-triangle" /><span>{{ $unlisted }} more names need attention but are not listed: too many to settle here. Correct them in the file and upload it again.</span></div>
    @endif
    @if ($all && $unlistedMatched > 0)
        <div class="pos-names-sub">{{ $unlistedMatched }} more names matched one record each and are not listed.</div>
    @endif

    @if ($counts['open'] > 0 || $namesFirst)
        <div class="pos-names-foot">
            <div class="pos-names-foot-text">
                <strong>{{ $counts['decided'] }} of {{ $counts['open'] }} {{ $counts['open'] === 1 ? 'name' : 'names' }} decided</strong>
                @if ($counts['decided'] > 0)<span>{{ collect([$counts['new'] ? $counts['new'].' to add as new' : null, $counts['map'] ? $counts['map'].' to match to existing records' : null])->filter()->implode(' · ') }}</span>@endif
                @if ($counts['open'] > $counts['decided'])<span>Rows using a name left undecided keep an error until it is settled or corrected in the file.</span>@endif
                @if ($counts['map'] > 0)
                    <label class="pos-names-toggle">
                        <x-filament::input.checkbox wire:model="remember" />
                        <span>Remember my matches for later uploads (where I may manage that list)</span>
                    </label>
                @endif
            </div>
            <div class="pos-names-foot-actions">
                @if ($namesFirst)
                    <x-filament::button color="gray" wire:click="continueToRows" wire:target="continueToRows,apply" wire:loading.attr="disabled">
                        {{ $counts['open'] > 0 ? 'Continue to the rows without these' : 'Continue to the rows' }}
                    </x-filament::button>
                @endif
                @if ($counts['open'] > 0)
                    <x-filament::button icon="heroicon-m-check" wire:click="apply" wire:target="apply" wire:loading.attr="disabled" :disabled="$counts['decided'] === 0"
                        wire:confirm="Apply {{ $counts['decided'] }} {{ $counts['decided'] === 1 ? 'choice' : 'choices' }}?{{ $counts['new'] ? ' '.$counts['new'].' new '.($counts['new'] === 1 ? 'record is' : 'records are').' added (each one is kept in the audit trail).' : '' }} Then the rows are checked again, once.">
                        <span wire:loading.remove wire:target="apply">Apply {{ $counts['decided'] }} {{ $counts['decided'] === 1 ? 'choice' : 'choices' }} and check the rows</span>
                        <span wire:loading wire:target="apply">Applying…</span>
                    </x-filament::button>
                @endif
            </div>
        </div>
    @endif
</section>
