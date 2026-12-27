{{-- Celebrations the viewer can see (Occasions::cards): birthdays, anniversaries, promotions, confirmations and joiners,
     each with emojis and one-click wishes. --}}
@if ($h['birthdays'] ?? null)
    @php($b = $h['birthdays'])
    <x-pos.section :title="$b['title']" :count="$b['count']" :link="$b['url']" link-label="Celebrations">
        <div class="pos-panel">
            @foreach ($b['cards'] as $card)
                <x-pos.celebration :card="$card" wire:key="cel-{{ $card['kind'] }}-{{ $card['employee']->id }}" />
            @endforeach
        </div>
    </x-pos.section>
@endif
