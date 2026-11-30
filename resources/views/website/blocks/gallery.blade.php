{{-- A wall of logos or small pictures from the media library (customers, partners, awards), each with an optional link. --}}
@php
    use App\Domain\Website\Support\SiteLink;
    $media = app(\App\Domain\Website\Services\MediaLibrary::class);
    $items = collect((array) ($d['items'] ?? []))->filter(fn ($i) => is_array($i))
        ->map(fn ($i) => ['media' => $media->find($i['image'] ?? null), 'name' => trim((string) ($i['name'] ?? '')), 'url' => $i['url'] ?? null])
        ->filter(fn ($i) => $i['media'] !== null)->values();
@endphp
@if ($items->isNotEmpty())
    <section class="ps-section" style="padding-block: clamp(20px, 2.6vw, 36px)">
        <div class="ps-wrap ps-logos">
            @if (filled($d['heading'] ?? null))<p>{{ $d['heading'] }}</p>@endif
            <ul @class(['ps-logo-wall', 'is-mono' => (bool) ($d['grayscale'] ?? true)])>
                @foreach ($items as $item)
                    <li>
                        @if (filled($item['url']) && SiteLink::isAllowed($item['url']))<a href="{{ SiteLink::href($item['url']) }}" @if (SiteLink::isExternal($item['url'])) target="_blank" rel="noopener" @endif>@endif
                        <img src="{{ $item['media']->url() }}" alt="{{ $item['name'] ?: ($item['media']->alt ?? $item['media']->title) }}" width="{{ $item['media']->width }}" height="{{ $item['media']->height }}" loading="lazy" decoding="async">
                        @if (filled($item['url']) && SiteLink::isAllowed($item['url']))</a>@endif
                    </li>
                @endforeach
            </ul>
        </div>
    </section>
@endif
