{{--
    Public website page (App\Http\Controllers\Website\SiteController). $site: SiteContent, $page: the page's array,
    $meta: SiteMeta::forPage, $preview: platform operators looking at the draft. Every text is escaped; links go through
    SiteLink::href. Shell: website/layout. Styles: resources/css/site.css (ps-*); behaviour: resources/js/site.js.
--}}
@php
    $blocks = array_values(array_filter((array) ($page['blocks'] ?? []), fn ($b) => is_array($b) && isset($b['type'])));
    $first = $blocks[0] ?? null;
    $tone = ($first['type'] ?? null) === 'hero' && (($first['data']['tone'] ?? 'ink') === 'ink') ? 'ink' : 'light';
    $previewNote = ($page['status'] ?? 'published') === 'hidden' ? ' (this page is hidden from visitors)' : '';
@endphp
@extends('website.layout')

@section('main')
    @forelse ($blocks as $i => $block)
        @if (array_key_exists($block['type'], \App\Domain\Website\Support\SiteDefaults::BLOCKS))
            @include('website.blocks.'.$block['type'], ['d' => (array) ($block['data'] ?? []), 'index' => $i, 'site' => $site])
        @endif
    @empty
        <section class="ps-section"><div class="ps-wrap ps-section-head"><h1 class="ps-h2">{{ $page['title'] ?? '' }}</h1></div></section>
    @endforelse
@endsection
