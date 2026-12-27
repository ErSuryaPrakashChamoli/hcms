{{-- The buttons that clear one row: a drawer on this page, or the record in a new tab (the checks count again on return). --}}
@foreach ($fixes as $fix)
    @if (isset($fix['action']))
        <button type="button" @class(['pos-prc-fix', 'is-primary' => $fix['primary'] ?? false]) data-fix="{{ $fix['action'] }}" wire:click="mountAction(@js($fix['action']), @js($fix['arguments'] ?? []))">{{ $fix['label'] }}</button>
    @else
        <a href="{{ $fix['url'] }}" target="_blank" rel="noopener" class="pos-prc-fix" x-on:click="$dispatch('fix-elsewhere')">{{ $fix['label'] }}<x-filament::icon icon="heroicon-m-arrow-top-right-on-square" class="pos-prc-link-icon" /></a>
    @endif
@endforeach
