{{-- Everything to celebrate now, whatever the occasion, and what colleagues sent the viewer in the last 30 days. --}}
@php($received = $this->received)
@if ($received['wishes']->isNotEmpty() || $received['reactions']->isNotEmpty())
    <x-pos.section title="Wishes for you" :count="$received['wishes']->count() ?: null">
        <div class="pos-panel pos-stream">
            @if ($received['reactions']->isNotEmpty())
                <div class="pos-received-cheers">
                    @foreach ($received['reactions']->groupBy('reaction') as $key => $group)
                        <span class="pos-cheer" title="{{ $group->pluck('user.name')->filter()->implode(', ') }}"><span aria-hidden="true">{{ \App\Domain\People\Services\Occasions::REACTIONS[$key] }}</span><span class="pos-cheer-count">{{ $group->count() }}</span></span>
                    @endforeach
                    <span class="pos-stream-meta">{{ $received['reactions']->take(5)->pluck('user.name')->filter()->unique()->implode(', ') }}{{ $received['reactions']->count() > 5 ? ' and '.($received['reactions']->count() - 5).' more' : '' }}</span>
                </div>
            @endif
            @foreach ($received['wishes'] as $wish)
                {{-- The latest three; the rest stay folded, so today's celebrations are not pushed down the page. --}}
                @if ($loop->iteration === 4)
                    <details class="pos-received-more"><summary>Show all {{ $loop->count }}</summary>
                @endif
                @php($from = $wish->senderEmployee?->person?->display_name ?? $wish->sender?->name ?? 'A colleague')
                <div class="pos-stream-row" wire:key="received-{{ $wish->id }}">
                    <x-pos.avatar :name="$from" size="sm" />
                    <div class="pos-stream-body">
                        <p class="pos-stream-title">{{ $from }}</p>
                        <p class="pos-body whitespace-pre-line">{{ $wish->message }}</p>
                    </div>
                    <span class="pos-stream-meta">{{ \App\Support\Tenancy\ViewerClock::at($wish->created_at)?->format('D j M') }}</span>
                </div>
                @if ($loop->last && $loop->count > 3)
                    </details>
                @endif
            @endforeach
        </div>
    </x-pos.section>
@endif

<x-pos.section title="Celebrate now" :count="$this->cards->count() ?: null">
    @if ($this->cards->isEmpty())
        <x-pos.state title="Nothing to celebrate today" />
    @else
        <div class="pos-panel">
            @foreach ($this->cards as $card)
                <x-pos.celebration :card="$card" :openable="in_array($card['employee']->id, $this->openable, true)" wire:key="all-{{ $card['kind'] }}-{{ $card['employee']->id }}" />
            @endforeach
        </div>
    @endif
</x-pos.section>
