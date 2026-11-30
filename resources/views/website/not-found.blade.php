{{-- The website's own "page not found" (404), in the site's header and footer; its words come from Site and brand. --}}
@php
    $info = $site->section('site');
    $tone = 'light';
    $suggest = collect($site->menus())->filter(fn ($m) => filled($m['url'] ?? null))->take(4)->values();
@endphp
@extends('website.layout')

@section('main')
    <section class="ps-section ps-notfound">
        <div class="ps-wrap ps-section-head is-center">
            <p class="ps-eyebrow">404</p>
            <h1 class="ps-h2">{{ $info['not_found_title'] ?: 'We could not find that page' }}</h1>
            @if (filled($info['not_found_text'] ?? null))<p class="ps-lead">{{ $info['not_found_text'] }}</p>@endif
            <div class="ps-hero-actions" style="justify-content:center">
                <a class="ps-btn ps-btn-primary" href="{{ url('/') }}">Go to the home page</a>
                @foreach ($suggest as $menu)
                    <a class="ps-btn ps-btn-ghost" href="{{ \App\Domain\Website\Support\SiteLink::href($menu['url']) }}">{{ $menu['label'] }}</a>
                @endforeach
            </div>
        </div>
    </section>
@endsection
