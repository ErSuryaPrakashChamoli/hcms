@php
    use Filament\Support\Icons\Heroicon;
@endphp

<div
    x-data="{ theme: null }"
    x-init="
        $watch('theme', () => {
            $dispatch('theme-changed', theme)
        })

        theme = localStorage.getItem('filament:theme:mode') || @js(filament()->getDefaultThemeMode()->value)
    "
    role="group"
    aria-label="{{ __('filament-panels::layout.actions.theme_switcher.label') }}"
    class="fi-theme-switcher"
>
    <x-filament-panels::theme-switcher.button
        :icon="Heroicon::Sun"
        theme="light"
    />

    <x-filament-panels::theme-switcher.button
        :icon="Heroicon::Moon"
        theme="dark"
    />

    <x-filament-panels::theme-switcher.button
        :icon="Heroicon::ComputerDesktop"
        theme="system"
    />
</div>

{{--
    HumIQ override (owner, 2026-12-08): the colour theme (App\Support\Branding\Themes) under Filament's light / dark
    buttons, which are unchanged above. Shown only where Filament shows its switcher (TenantBranding::mayChangeTheme).
    The choice is kept in this browser and applied before paint by TenantBranding::head(); choosing the theme this
    page started with (the organisation's, or HumIQ's) forgets it, so a later change there applies again.
--}}
<div
    x-data="{
        palette: document.documentElement.getAttribute('data-pos-theme'),
        bars: @js(array_map(fn (array $theme) => $theme[1], \App\Support\Branding\Themes::ALL)),
        pick(key) {
            const root = document.documentElement
            this.palette = key
            root.setAttribute('data-pos-theme', key)
            document.querySelector('meta[name=theme-color]')?.setAttribute('content', this.bars[key])
            try {
                key === root.getAttribute('data-pos-theme-default')
                    ? localStorage.removeItem(@js(\App\Filament\Support\TenantBranding::OWN_THEME))
                    : localStorage.setItem(@js(\App\Filament\Support\TenantBranding::OWN_THEME), key)
            } catch (e) {}
        },
    }"
    role="group"
    aria-label="Theme"
    class="pos-palette-switcher"
>
    @foreach (\App\Support\Branding\Themes::options() as $key => $label)
        <button
            type="button"
            role="menuitemradio"
            tabindex="-1"
            data-palette="{{ $key }}"
            x-on:click="pick(@js($key))"
            x-bind:aria-checked="palette === @js($key) ? 'true' : 'false'"
            x-bind:class="{ 'fi-active': palette === @js($key) }"
            class="pos-palette"
        >
            <span class="pos-palette-swatch" aria-hidden="true"></span>
            <span class="pos-palette-label">{{ $label }}</span>
        </button>
    @endforeach
</div>
