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
    The choice is kept in this browser and applied by the head script of TenantBranding::head() (window.humiqTheme),
    which also keeps it on every page move; choosing the theme this page started with (the organisation's, or HumIQ's)
    forgets it, so a later change there applies again.
--}}
<div
    x-data="{
        palette: window.humiqTheme ? window.humiqTheme.current() : document.documentElement.getAttribute('data-pos-theme'),
        pick(key) {
            this.palette = key
            window.humiqTheme ? window.humiqTheme.pick(key) : document.documentElement.setAttribute('data-pos-theme', key)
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
