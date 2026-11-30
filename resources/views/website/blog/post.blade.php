{{--
    One blog post (/{base}/{slug}). The body is Markdown: HTML typed into it is shown as text and unsafe links are
    dropped (CommonMark safe options). $related: other posts, the same category first.
--}}
@php
    use App\Domain\Website\Support\SiteLink;
    $blog = $site->blog();
    $base = $site->blogBase();
    $cover = app(\App\Domain\Website\Services\MediaLibrary::class)->find($post->cover);
    $tone = 'light';
    $previewNote = $post->isVisible() ? '' : ' (this post is '.mb_strtolower($post->stateLabel()).': visitors cannot see it)';
@endphp
@extends('website.layout')

@section('main')
    <article class="ps-article">
        <header class="ps-wrap ps-article-head">
            <nav class="ps-crumbs" aria-label="Breadcrumb"><a href="{{ url('/'.$base) }}">{{ $blog['eyebrow'] ?: 'Blog' }}</a>@if ($post->category) <span aria-hidden="true">/</span> <a href="{{ url('/'.$base.'/category/'.$post->categorySlug()) }}">{{ $post->category }}</a>@endif</nav>
            <h1 class="ps-h1">{{ $post->title }}</h1>
            @if ($post->excerpt)<p class="ps-lead">{{ $post->excerpt }}</p>@endif
            <p class="ps-post-meta">
                @if (($blog['show_author'] ?? true) && $post->author_name)<span class="ps-post-author">{{ $post->author_name }}@if ($post->author_role) · {{ $post->author_role }}@endif</span>@endif
                <time datetime="{{ $post->published_at?->toDateString() }}">{{ $post->published_at?->format('j F Y') ?? 'Not published' }}</time>
                <span>· {{ $post->readingMinutes() }} min read</span>
            </p>
        </header>
        @if ($cover)
            <figure class="ps-figure is-wide ps-article-cover"><img src="{{ $cover->url() }}" alt="{{ $cover->alt ?? '' }}" width="{{ $cover->width }}" height="{{ $cover->height }}" fetchpriority="high"></figure>
        @endif
        <div class="ps-wrap">
            <div class="ps-prose ps-article-body">
                {!! \Illuminate\Support\Str::markdown((string) $post->body, ['html_input' => 'escape', 'allow_unsafe_links' => false, 'max_nesting_level' => 10]) !!}
            </div>
            @if ($post->tags)
                <ul class="ps-tags" aria-label="Tags">@foreach ($post->tags as $tag)<li>{{ $tag }}</li>@endforeach</ul>
            @endif
            @php($shareUrl = urlencode(url('/'.$base.'/'.$post->slug)))
            <p class="ps-share">Share:
                <a href="https://www.linkedin.com/sharing/share-offsite/?url={{ $shareUrl }}" target="_blank" rel="noopener noreferrer">LinkedIn</a>
                <a href="https://x.com/intent/post?url={{ $shareUrl }}&text={{ urlencode($post->title) }}" target="_blank" rel="noopener noreferrer">X</a>
                <a href="https://wa.me/?text={{ urlencode($post->title.' '.url('/'.$base.'/'.$post->slug)) }}" target="_blank" rel="noopener noreferrer">WhatsApp</a>
                <a href="mailto:?subject={{ rawurlencode($post->title) }}&body={{ $shareUrl }}">E-mail</a>
            </p>
        </div>
    </article>

    @if (filled($blog['cta_heading'] ?? null))
        <section class="ps-section">
            <div class="ps-wrap">
                <div class="ps-cta">
                    <h2 class="ps-h2">{{ $blog['cta_heading'] }}</h2>
                    @if (filled($blog['cta_text'] ?? null))<p class="ps-lead">{{ $blog['cta_text'] }}</p>@endif
                    @if (filled($blog['cta_label'] ?? null))
                        <div class="ps-hero-actions"><a class="ps-btn ps-btn-gold" href="{{ SiteLink::href($blog['cta_url'] ?? '/contact') }}">{{ $blog['cta_label'] }} {{ svg('heroicon-m-arrow-right', 'ps-icon') }}</a></div>
                    @endif
                </div>
            </div>
        </section>
    @endif

    @if ($related->isNotEmpty())
        <section class="ps-section is-tint">
            <div class="ps-wrap">
                <div class="ps-section-head is-center"><h2 class="ps-h2">Keep reading</h2></div>
                <div class="ps-posts">
                    @foreach ($related as $item)
                        @include('website.blog.card', ['post' => $item, 'site' => $site])
                    @endforeach
                </div>
            </div>
        </section>
    @endif
@endsection
