{{-- HumIQ's own logo in a menu's brand block (TenantBranding::humiqLogo: the public website's, from Site and brand).    --}}
{{-- The picture for light paper, and on the navy rail, the desktop brand block and in dark mode the one for dark        --}}
{{-- backgrounds; a logo without that version sits on a white plate there (theme.css .pos-brand-logo). The HumIQ name     --}}
{{-- follows when the picture does not carry it. $logo: humiqLogo(); $tag: the line under the name.                      --}}
@if ($logo['dark'])
    <img @class(['pos-brand-logo is-on-light', 'is-mark' => $logo['with_name']]) src="{{ $logo['light'] }}" alt="" />
    <img @class(['pos-brand-logo is-on-dark', 'is-mark' => $logo['with_name']]) src="{{ $logo['dark'] }}" alt="" />
@else
    <img @class(['pos-brand-logo is-plated', 'is-mark' => $logo['with_name']]) src="{{ $logo['light'] }}" alt="" />
@endif
@if ($logo['with_name'])
    <span class="pos-brand-text">
        <span class="pos-brand-word">Hum<span>IQ</span></span>
        <span class="pos-brand-tag">{{ $tag }}</span>
    </span>
@endif
