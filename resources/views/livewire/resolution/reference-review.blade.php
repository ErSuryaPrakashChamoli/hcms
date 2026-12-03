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
            <p class="pos-di-card-sub">Departments, units, divisions, companies and the other records your file names. Each name is asked once, however many rows or companies use it: decide it once and every row follows. Blank cells of a column are one question too. Nothing is guessed: a near miss is only suggested, and nothing is saved until you apply your choices.</p>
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
                                                    <x-filament::button size="xs" color="gray" icon="heroicon-m-plus" wire:click="decideAll('{{ $g['master'] }}', 'new')">Add the {{ $g['newable'] }} not found as new</x-filament::button>
                                                @endif
                                                @if ($g['suggested'] > 0)
                                                    <x-filament::button size="xs" color="gray" icon="heroicon-m-sparkles" wire:click="decideAll('{{ $g['master'] }}', 'suggested')">Use the closest match for {{ $g['suggested'] }}</x-filament::button>
                                                @endif
                                                @if ($g['decided'] > 0)
                                                    <x-filament::button size="xs" color="gray" wire:click="decideAll('{{ $g['master'] }}', 'clear')">Clear</x-filament::button>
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
                        @php($failure = $open ? $this->failure($entry) : null)
                        <tr wire:key="ref-{{ $key }}" @class(['is-decided' => $open && $this->decided($entry), 'is-failed' => $failure !== null])>
                            <td>
                                @if ($this->blank($entry))
                                    <span class="pos-names-name">No {{ mb_strtolower($this->column($entry)) }} given</span>
                                    <span class="pos-names-sub">Blank, an Excel error such as #N/A, or a formula with no answer{{ $where ? ' · first at '.$where : '' }}</span>
                                @else
                                    <span class="pos-names-name">{{ $entry['supplied'] }}</span>
                                    <span class="pos-names-sub">@if ($open || $now === 'fix'){{ $status->label() }} · @endif{{ $entry['master_label'] }}@if ($where) · {{ $where }}@endif</span>
                                @endif
                                @if ($open && ($entry['companies'] ?? 1) > 1)
                                    <button type="button" class="pos-link pos-names-split" wire:click="splitUp(@js($key))">Answer each company separately</button>
                                @elseif ($open && ($entry['is_split'] ?? false))
                                    <button type="button" class="pos-link pos-names-split" wire:click="joinUp(@js($key))">One answer for all companies</button>
                                @endif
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
                                        <x-filament::icon :icon="match ($decision[$key] ?? null) { \App\Livewire\Resolution\ReferenceReview::NEW => 'heroicon-m-plus-circle', \App\Livewire\Resolution\ReferenceReview::NONE => 'heroicon-m-minus-circle', default => 'heroicon-m-arrow-right-circle' }" />
                                        <span>{{ $label }}</span>
                                        <button type="button" class="pos-link" wire:click="undecide(@js($key))">Change</button>
                                    </span>
                                @else
                                    {{-- "Does not exist" only repeats the status; a near miss or namesakes say what they found. --}}
                                    @if ($status !== $Status::Unmatched)<span class="pos-names-sub">{{ $entry['message'] }}</span>@endif
                                    @if ($this->blank($entry))<span class="pos-names-sub">{{ ($entry['required'] ?? false) ? 'Every row needs one: choose it once for all '.number_format((int) $entry['count']).' rows.' : 'Leave them blank, or choose one for all '.number_format((int) $entry['count']).' rows.' }}</span>@endif
                                    @php($setUp = $this->setUp($entry))
                                    @php($setUps = ($setUps ?? false) || $setUp !== null)
                                    <span class="pos-names-options">
                                        @foreach ($entry['candidates'] ?? [] as $candidate)
                                            <x-filament::button size="xs" color="gray" icon="heroicon-m-check" wire:click="decide('{{ $key }}', {{ (int) $candidate['id'] }})">
                                                {{ $candidate['name'] }}{{ $candidate['code'] && $candidate['code'] !== $candidate['name'] ? ' ('.$candidate['code'].')' : '' }}{{ ($candidate['company'] ?? null) && $entry['master'] === \App\Domain\Organisation\Resolution\MasterCatalogue::EMPLOYEE ? ' · '.$candidate['company'] : '' }}
                                            </x-filament::button>
                                        @endforeach
                                        @if ($this->mayLeaveBlank($entry))
                                            <x-filament::button size="xs" color="gray" icon="heroicon-m-minus" wire:click="decide('{{ $key }}', 'none')">Leave blank</x-filament::button>
                                        @endif
                                        @if ($this->canCreate($entry))
                                            <x-filament::button size="xs" color="gray" icon="heroicon-m-plus" wire:click="decide('{{ $key }}', 'new')">Add as new</x-filament::button>
                                        @elseif ($setUp !== null)
                                            <x-filament::button size="xs" color="gray" icon="heroicon-m-arrow-top-right-on-square" tag="a" :href="$setUp['url']" target="_blank" rel="noopener">Set up a new {{ mb_strtolower($entry['master_label']) }}</x-filament::button>
                                        @endif
                                        <button type="button" class="pos-link" wire:click="pick(@js($key))" aria-expanded="{{ $picking === $key ? 'true' : 'false' }}">{{ $picking === $key ? 'Close the list' : ($this->blank($entry) ? 'Choose one for all…' : 'Choose another…') }}</button>
                                    </span>
                                    @if ($entry['master'] === \App\Domain\Organisation\Resolution\MasterCatalogue::EMPLOYEE && empty($entry['candidates']))
                                        <span class="pos-names-sub">People are added by the employee upload: correct the employee code, work e-mail or name in the file.</span>
                                    @endif
                                    @include('livewire.resolution.reference-picker')
                                @endif
                                @if ($failure !== null)
                                    <span class="pos-names-failed"><x-filament::icon icon="heroicon-m-exclamation-circle" />{{ $failure }}</span>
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

    {{-- Empty cells of optional columns: nothing to decide, but a column can be filled for all its rows in one go. --}}
    @if ($empties !== [])
        <details class="pos-names-empty" wire:key="refs-empty" @if ($counts['filled'] > 0 || in_array($picking, array_column($empties, 'key'), true)) open @endif>
            <summary>Empty cells you can fill in one go <span class="pos-names-sub">They stay empty unless you choose a record for them.</span></summary>
            <ul>
                @foreach ($empties as $entry)
                    @php($key = $entry['key'])
                    <li wire:key="empty-{{ $key }}">
                        <span><strong>{{ $this->column($entry) }}</strong> <span class="pos-names-sub">{{ number_format((int) $entry['count']) }} {{ (int) $entry['count'] === 1 ? 'row' : 'rows' }} · {{ $entry['company'] }}</span></span>
                        <span class="pos-names-options">
                            @if (($label = $this->choiceLabel($entry)) !== null)
                                <span class="pos-names-choice"><x-filament::icon icon="heroicon-m-arrow-right-circle" /><span>{{ $label }}</span><button type="button" class="pos-link" wire:click="undecide('{{ $key }}')">Change</button></span>
                            @else
                                <button type="button" class="pos-link" wire:click="pick(@js($key))" aria-expanded="{{ $picking === $key ? 'true' : 'false' }}">{{ $picking === $key ? 'Close the list' : 'Choose one for all…' }}</button>
                            @endif
                        </span>
                        @if ($label === null)@include('livewire.resolution.reference-picker')@endif
                        @if (($failure = $this->failure($entry)) !== null)<span class="pos-names-failed"><x-filament::icon icon="heroicon-m-exclamation-circle" />{{ $failure }}</span>@endif
                    </li>
                @endforeach
            </ul>
        </details>
    @endif

    @if ($unlisted > 0)
        <div class="pos-di-note" data-tone="warning"><x-filament::icon icon="heroicon-m-exclamation-triangle" /><span>{{ $unlisted }} more names need attention but are not listed: too many to settle here. Correct them in the file and upload it again.</span></div>
    @endif
    @if ($all && $unlistedMatched > 0)
        <div class="pos-names-sub">{{ $unlistedMatched }} more names matched one record each and are not listed.</div>
    @endif

    @php($choices = $counts['decided'] + $counts['filled'])
    @if ($counts['open'] > 0 || $counts['filled'] > 0 || $namesFirst)
        <div class="pos-names-foot">
            <div class="pos-names-foot-text">
                <strong>{{ $counts['decided'] }} of {{ $counts['open'] }} {{ $counts['open'] === 1 ? 'name' : 'names' }} decided</strong>
                @if ($choices > 0)<span>{{ collect([$counts['new'] ? $counts['new'].' to add as new'.($counts['records'] > $counts['new'] ? ' ('.$counts['records'].' records: one for each company)' : '') : null, $counts['map'] ? $counts['map'].' to match to existing records' : null, $counts['blank'] ? $counts['blank'].' to leave blank' : null, $counts['filled'] ? $counts['filled'].' empty '.($counts['filled'] === 1 ? 'column' : 'columns').' to fill' : null])->filter()->implode(' · ') }}</span>@endif
                @if ($counts['open'] > $counts['decided'])<span>Rows using a name left undecided keep an error until it is settled or corrected in the file.</span>@endif
                @if ($counts['remember'] > 0)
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
                @if ($counts['open'] > 0 || $counts['filled'] > 0)
                    <x-filament::button icon="heroicon-m-check" wire:click="apply" wire:target="apply" wire:loading.attr="disabled" :disabled="$choices === 0"
                        wire:confirm="Apply {{ $choices }} {{ $choices === 1 ? 'choice' : 'choices' }}?{{ $counts['records'] ? ' '.$counts['records'].' new '.($counts['records'] === 1 ? 'record is' : 'records are').' added (each one is kept in the audit trail).' : '' }} Then the rows are checked again, once.">
                        <span wire:loading.remove wire:target="apply">Apply {{ $choices }} {{ $choices === 1 ? 'choice' : 'choices' }} and check the rows</span>
                        <span wire:loading wire:target="apply">Applying…</span>
                    </x-filament::button>
                @endif
            </div>
        </div>
    @endif
</section>
