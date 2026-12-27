@props(['card', 'openable' => false])
{{-- One celebration (Occasions::cards): who and what, the emojis so far, and "Send wishes". The page uses CelebratesColleagues. --}}
@php
    use App\Domain\People\Services\Occasions;
    $e = $card['employee'];
    $kind = $card['kind'];
    [$action, $arguments] = match (true) {
        $kind === 'birthday' => ['wish', ['employee' => $e->id]],
        in_array($kind, Occasions::EVENTS, true) => ['wishOccasion', ['employee' => $e->id, 'kind' => $kind]],
        default => ['wishAnniversary', ['employee' => $e->id, 'kind' => $kind]],
    };
    $where = $kind === 'promotion' || $kind === 'new_joiner' ? $e->currentPosition?->department?->name : ($e->currentPosition?->designation?->name ?? $e->currentPosition?->department?->name);
@endphp
<div {{ $attributes->class(['pos-celebration']) }}>
    <span class="pos-celebration-emoji" aria-hidden="true">{{ Occasions::KINDS[$kind]['emoji'] }}</span>
    <div class="pos-celebration-body">
        <x-pos.person :id="$openable ? $e->id : null" :name="$e->person->display_name" size="sm" />
        <p class="pos-stream-meta">{{ collect([$card['label'], $card['today'] ? null : $card['day'], $where])->filter()->implode(' · ') }}</p>
        <div class="pos-cheers" role="group" aria-label="Emojis for {{ $e->person->display_name }}">
            @foreach (Occasions::REACTIONS as $key => $emoji)
                @php($count = $card['reactions'][$key] ?? 0)
                @if (! $card['mine'])
                    <button type="button" class="pos-cheer" aria-pressed="{{ $card['reaction'] === $key ? 'true' : 'false' }}" aria-label="{{ Occasions::REACTION_LABELS[$key] }}{{ $count ? ', '.$count : '' }}"
                        title="{{ Occasions::REACTION_LABELS[$key] }}" wire:click="cheer({{ $e->id }}, @js($kind), @js($key))" wire:loading.attr="disabled" wire:target="cheer">
                        <span aria-hidden="true">{{ $emoji }}</span>@if ($count)<span class="pos-cheer-count" aria-hidden="true">{{ $count }}</span>@endif
                    </button>
                @elseif ($count)
                    <span class="pos-cheer"><span aria-hidden="true">{{ $emoji }}</span><span class="pos-cheer-count">{{ $count }}</span></span>
                @endif
            @endforeach
        </div>
    </div>
    <div class="pos-celebration-end">
        @if ($card['mine'])
            <x-pos.status tone="success" label="That’s you!" />
        @elseif ($card['wished'])
            <x-pos.status tone="neutral" label="Wished" />
        @else
            <button type="button" class="pos-btn pos-btn-secondary pos-btn-sm" wire:click="mountAction(@js($action), @js($arguments))" data-pos-action="wish">Send wishes</button>
        @endif
    </div>
</div>
