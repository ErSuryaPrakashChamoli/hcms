{{--
    Legal document (App\Domain\Website\Support\SiteLegal): the Terms & Conditions and Privacy Policy pages. The page's
    H1, introduction, version and dates; a table of contents (a sticky side list on wide screens, a fold-out list on
    phones; both are plain links, no JavaScript); an "At a glance" summary; numbered sections with stable anchors
    (e.g. /privacy-policy#cookies); and, under a section that asks for it, the company and Grievance Officer card.

    Text is Markdown with HTML escaped (SiteLegal::render); {tokens} come from Website → Legal details, and a required
    detail that is not set shows as "to be confirmed". Styles: site.css "Legal pages".
--}}
@php
    use App\Domain\Website\Support\SiteLegal;
    $sections = array_values(array_filter((array) ($d['sections'] ?? []), fn ($s) => is_array($s) && filled($s['heading'] ?? null)));
    $anchors = SiteLegal::anchors($sections);
    $summary = array_values(array_filter((array) ($d['summary'] ?? []), fn ($s) => is_array($s) && filled($s['text'] ?? null)));
    $day = function (?string $value): ?\Illuminate\Support\Carbon {
        try {
            return filled($value) ? \Illuminate\Support\Carbon::parse($value) : null;
        } catch (\Throwable) {
            return null;
        }
    };
    $effective = $day($d['effective'] ?? null);
    $updated = $day($d['updated'] ?? null);
    $titleId = 'ps-legal-title-'.$index;
@endphp
<section class="ps-section ps-legal" aria-labelledby="{{ $titleId }}">
    <div class="ps-wrap">
        <header class="ps-legal-head">
            @if (filled($d['eyebrow'] ?? null))<p class="ps-eyebrow">{{ $d['eyebrow'] }}</p>@endif
            <h1 class="ps-h1" id="{{ $titleId }}">{{ ($d['title'] ?? '') ?: ($page['title'] ?? '') }}</h1>
            @if (filled($d['intro'] ?? null))<p class="ps-lead">{{ SiteLegal::inline((string) $d['intro'], $site) }}</p>@endif
            @if (filled($d['version'] ?? null) || $effective || $updated)
                <dl class="ps-legal-meta">
                    @if (filled($d['version'] ?? null))<div><dt>Version</dt><dd>{{ $d['version'] }}</dd></div>@endif
                    @if ($effective)<div><dt>Effective from</dt><dd><time datetime="{{ $effective->toDateString() }}">{{ $effective->format('j F Y') }}</time></dd></div>@endif
                    @if ($updated)<div><dt>Last updated</dt><dd><time datetime="{{ $updated->toDateString() }}">{{ $updated->format('j F Y') }}</time></dd></div>@endif
                </dl>
            @endif
        </header>

        <div @class(['ps-legal-layout', 'has-toc' => count($sections) > 1])>
            @if (count($sections) > 1)
                <nav class="ps-legal-toc" aria-label="Contents">
                    <details class="ps-legal-toc-fold">
                        <summary>Contents <span>{{ count($sections) }} sections</span></summary>
                        <ol>
                            @foreach ($sections as $i => $section)
                                <li><a href="#{{ $anchors[$i] }}">{{ $section['heading'] }}</a></li>
                            @endforeach
                        </ol>
                    </details>
                    <div class="ps-legal-toc-side">
                        <p class="ps-legal-toc-title">Contents</p>
                        <ol>
                            @foreach ($sections as $i => $section)
                                <li><a href="#{{ $anchors[$i] }}">{{ $section['heading'] }}</a></li>
                            @endforeach
                        </ol>
                    </div>
                </nav>
            @endif

            <div class="ps-legal-body">
                @if ($summary !== [])
                    <aside class="ps-legal-summary" aria-labelledby="{{ $titleId }}-glance">
                        <h2 id="{{ $titleId }}-glance">At a glance</h2>
                        <ul>
                            @foreach ($summary as $point)
                                <li>{{ SiteLegal::inline((string) $point['text'], $site) }}</li>
                            @endforeach
                        </ul>
                    </aside>
                @endif

                @foreach ($sections as $i => $section)
                    <section class="ps-legal-section" id="{{ $anchors[$i] }}" aria-labelledby="{{ $anchors[$i] }}-title">
                        <h2 id="{{ $anchors[$i] }}-title"><span class="ps-legal-num">{{ $i + 1 }}.</span> {{ $section['heading'] }}</h2>
                        <div class="ps-legal-prose">{{ SiteLegal::render((string) ($section['body'] ?? ''), $site) }}</div>
                        @if ($section['card'] ?? false)
                            <dl class="ps-legal-card">
                                @foreach (SiteLegal::card($site) as $label => $value)
                                    <div><dt>{{ $label }}</dt><dd>{{ new \Illuminate\Support\HtmlString($value) }}</dd></div>
                                @endforeach
                            </dl>
                        @endif
                    </section>
                @endforeach
            </div>
        </div>
    </div>
</section>
