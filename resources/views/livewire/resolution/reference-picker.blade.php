{{-- The full list of records for one question of the name review (ReferenceReview), open one at a time. Choosing one counts
     for every row of the question, in every company. --}}
@if ($picking === $key)
    @php($options = $this->options($entry))
    @php($what = mb_strtolower($entry['master_label']))
    @if ($options === [])
        <span class="pos-names-sub">No {{ $what }} you can use applies here yet.</span>
    @else
        <x-filament::input.wrapper class="pos-names-picker">
            <x-filament::input.select wire:model.live="decision.{{ $key }}" aria-label="{{ $this->blank($entry) ? 'Choose the '.$what.' for the blank cells' : 'Choose the '.$what.' \''.$entry['supplied'].'\' means' }}">
                <option value="">Choose an existing {{ $what }}…</option>
                @foreach ($options as $id => $optionLabel)
                    <option value="{{ $id }}">{{ $optionLabel }}</option>
                @endforeach
            </x-filament::input.select>
        </x-filament::input.wrapper>
    @endif
@endif
