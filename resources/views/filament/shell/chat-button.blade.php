{{-- Messages and calls: opens the panel (shell/chat); the count is unread messages. --}}
@if (app(\App\Domain\Chat\Services\ChatAccess::class)->allowed(auth()->user()))
    <button type="button" class="pos-icon-btn pos-chat-launch" x-data x-on:click="$store.chat.toggle()" x-bind:aria-expanded="$store.chat.open" aria-controls="pos-chat"
        x-bind:aria-label="$store.chat.unread() ? `Messages, ${$store.chat.unread()} unread` : 'Messages'" title="Messages and calls">
        <x-filament::icon icon="heroicon-o-chat-bubble-left-right" class="size-5" />
        <span class="pos-bottom-badge" x-show="$store.chat.unread() > 0" x-text="Math.min(99, $store.chat.unread())" x-cloak aria-hidden="true"></span>
    </button>
@endif
