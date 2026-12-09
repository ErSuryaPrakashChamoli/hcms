{{-- The top of the menu (Setup → Core HR → Workspace brand, WorkspaceIdentity): the organisation's or a company's name and --}}
{{-- logo, or the HumIQ wordmark (an iris monogram with a champagne arc, the name in the display serif). Signed out, the --}}
{{-- HumIQ wordmark with the logo of the organisation the browser remembers (branded sign-in), if any. Where HumIQ shows --}}
{{-- without an organisation logo, HumIQ's own logo once the website publishes one (filament.shell.humiq-logo). --}}
@php
    $identity = auth()->check() ? \App\Filament\Support\WorkspaceIdentity::current() : ['kind' => 'humiq', 'name' => 'HumIQ', 'logo' => \App\Filament\Support\TenantBranding::logoUrl(), 'initials' => 'HQ', 'hint' => null];
    $long = mb_strlen($identity['name']) > 18;
@endphp
@if ($identity['kind'] === 'humiq')
@php($humiqLogo = $identity['logo'] ? null : \App\Filament\Support\TenantBranding::humiqLogo())
<span @class(['pos-brand', 'has-logo' => $humiqLogo !== null]) aria-label="HumIQ">
    @if ($humiqLogo)
    @include('filament.shell.humiq-logo', ['logo' => $humiqLogo, 'tag' => 'Employee operating system'])
    @else
    @if ($identity['logo'])
    <img class="pos-brand-mark" src="{{ $identity['logo'] }}" alt="" style="object-fit: contain; border-radius: 8px;" />
    @else
    <svg class="pos-brand-mark" viewBox="0 0 32 32" aria-hidden="true" focusable="false">
        <defs>
            <linearGradient id="pos-brand-grad" x1="0" y1="0" x2="1" y2="1">
                <stop offset="0" style="stop-color: var(--pos-mark-from)" />
                <stop offset="1" style="stop-color: var(--pos-mark-to)" />
            </linearGradient>
        </defs>
        <rect width="32" height="32" rx="9" fill="url(#pos-brand-grad)" />
        <circle cx="16" cy="12" r="4.2" fill="#ffffff" />
        <path d="M8.5 24.5c1.1-4.1 4-6.4 7.5-6.4s6.4 2.3 7.5 6.4" fill="none" style="stroke: var(--pos-mark-arc)" stroke-width="2.4" stroke-linecap="round" />
    </svg>
    @endif
    <span class="pos-brand-text">
        <span class="pos-brand-word">Hum<span>IQ</span></span>
        <span class="pos-brand-tag">Employee operating system</span>
    </span>
    @endif
</span>
@else
{{-- The entity's name, then a quiet "workspace by" line and the HumIQ wordmark beneath it (one line for a long name). --}}
<span @class(['pos-brand is-entity', 'is-long' => $long]) data-brand="{{ $identity['kind'] }}" aria-label="{{ $identity['name'] }}, workspace by HumIQ" @if ($identity['hint']) title="{{ $identity['hint'] }}" @endif>
    @if ($identity['logo'])
    <span class="pos-brand-tile"><img src="{{ $identity['logo'] }}" alt="" /></span>
    @else
    <span class="pos-brand-tile is-initials" aria-hidden="true">{{ $identity['initials'] }}</span>
    @endif
    <span class="pos-brand-stack">
        <span @class(['pos-brand-entity', 'is-long' => $long])>{{ $identity['name'] }}</span>
        <span class="pos-brand-sign" aria-hidden="true">
            <span class="pos-brand-sign-by">workspace by</span>
            <span class="pos-brand-sign-word">Hum<span>IQ</span></span>
        </span>
    </span>
</span>
@endif
