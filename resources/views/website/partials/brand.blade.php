{{--
    The site's wordmark. With a logo in Site and brand: the logo picture (a second picture for dark backgrounds is used
    on the ink hero and in the footer), optionally followed by the site name. Without one: the HumIQ monogram and the
    site name in the display serif, the last two letters accented when the name ends in "IQ".
    $onDark (optional): the wordmark sits on a dark background (footer).
--}}
@php
    $name = $site->name();
    $info = $site->section('site');
    $media = app(\App\Domain\Website\Services\MediaLibrary::class);
    $logo = $media->find($info['logo'] ?? null);
    $logoDark = $media->find($info['logo_on_dark'] ?? null);
    $showName = $logo === null || (bool) ($info['logo_name'] ?? true);
@endphp
<a href="{{ url('/') }}" @class(['ps-brand', 'has-logo' => $logo !== null]) aria-label="{{ $name }} home">
    @if ($logo !== null)
        <img class="ps-brand-logo {{ $logoDark ? 'is-light-only' : '' }}" src="{{ $logo->url() }}" alt="{{ $showName ? '' : $name }}" width="{{ $logo->width }}" height="{{ $logo->height }}">
        @if ($logoDark)<img class="ps-brand-logo is-dark-only" src="{{ $logoDark->url() }}" alt="{{ $showName ? '' : $name }}" width="{{ $logoDark->width }}" height="{{ $logoDark->height }}">@endif
    @else
        <svg class="ps-brand-mark" viewBox="0 0 32 32" aria-hidden="true" focusable="false">
            <rect width="32" height="32" rx="9" style="fill: var(--ps-iris)" />
            <circle cx="16" cy="12" r="4.2" fill="#ffffff" />
            <path d="M8.5 24.5c1.1-4.1 4-6.4 7.5-6.4s6.4 2.3 7.5 6.4" fill="none" style="stroke: var(--ps-champagne)" stroke-width="2.4" stroke-linecap="round" />
        </svg>
    @endif
    @if ($showName)
        @if (str_ends_with($name, 'IQ') && mb_strlen($name) > 2)
            <span class="ps-brand-word">{{ mb_substr($name, 0, -2) }}<span>IQ</span></span>
        @else
            <span class="ps-brand-word">{{ $name }}</span>
        @endif
    @endif
</a>
