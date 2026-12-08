{{--
    A website team invitation link, made for the operator to send themselves (PlatformWebsitePage::invitationLinkShownAction).
    It is not stored anywhere: closing this is the last time it can be seen; "Copy link" on the Team row makes a new one.
--}}
<div class="space-y-3 text-sm" x-data="{ copied: false }">
    <div class="flex items-start gap-2 rounded-lg bg-gray-50 p-3 ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10">
        <code class="flex-1 select-all break-all font-mono text-xs text-gray-950 dark:text-white" x-ref="link" data-invitation-link>{{ $link }}</code>
        <x-filament::button size="sm" color="gray" icon="heroicon-m-clipboard-document"
            x-on:click="
                const text = $refs.link.textContent.trim();
                if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text) } else {
                    const range = document.createRange(); range.selectNodeContents($refs.link);
                    const selection = window.getSelection(); selection.removeAllRanges(); selection.addRange(range); document.execCommand('copy');
                }
                copied = true">
            <span x-show="! copied">Copy</span><span x-show="copied" x-cloak>Copied</span>
        </x-filament::button>
    </div>
    <p class="text-gray-600 dark:text-gray-300">For <span class="font-medium text-gray-950 dark:text-white">{{ $email }}</span> · works for {{ $hours }} hours.</p>
</div>
