{{-- Website studio wordmark: the HumIQ monogram, the name and "Website studio" (styles: theme .pos-brand); HumIQ's own --}}
{{-- logo in place of the monogram once the website publishes one (filament.shell.humiq-logo). --}}
@php($humiqLogo = \App\Filament\Support\TenantBranding::humiqLogo())
<span @class(['pos-brand', 'has-logo' => $humiqLogo !== null]) aria-label="HumIQ Website studio">
    @if ($humiqLogo)
    @include('filament.shell.humiq-logo', ['logo' => $humiqLogo, 'tag' => 'Website studio'])
    @else
    <svg class="pos-brand-mark" viewBox="0 0 32 32" aria-hidden="true" focusable="false">
        <defs>
            <linearGradient id="pos-studio-grad" x1="0" y1="0" x2="1" y2="1">
                <stop offset="0" style="stop-color: var(--pos-mark-from)" />
                <stop offset="1" style="stop-color: var(--pos-mark-to)" />
            </linearGradient>
        </defs>
        <rect width="32" height="32" rx="9" fill="url(#pos-studio-grad)" />
        <circle cx="16" cy="12" r="4.2" fill="#ffffff" />
        <path d="M8.5 24.5c1.1-4.1 4-6.4 7.5-6.4s6.4 2.3 7.5 6.4" fill="none" style="stroke: var(--pos-mark-arc)" stroke-width="2.4" stroke-linecap="round" />
    </svg>
    <span class="pos-brand-text">
        <span class="pos-brand-word">Hum<span>IQ</span></span>
        <span class="pos-brand-tag">Website studio</span>
    </span>
    @endif
</span>
