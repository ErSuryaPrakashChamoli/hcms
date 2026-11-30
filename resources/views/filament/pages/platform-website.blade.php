{{--
    Platform → Public website (App\Filament\Pages\PlatformWebsitePage). The masthead says what is live and what the draft
    changes, with Preview / Publish / Discard; the areas run down the left and the open one fills the panel beside them.
    Every edit opens a short wizard and saves to the draft; nothing reaches visitors before Publish.
--}}
<x-filament-panels::page>
    @php
        $status = $this->status();
        $isStudio = \Filament\Facades\Filament::getCurrentPanel()?->getId() === 'studio';
        $draft = $this->draft();
        $areas = $this->areas();
        $live = $status['live'];
        $changed = $status['changed'];
        $menus = $draft->section('header')['menus'] ?? [];
        $pages = $draft->pages();
        $newEnquiries = $this->newEnquiries();
        $brief = $live === null
            ? 'Not live yet: "/" still opens the workspace sign-in. Edit the draft, preview it, then publish to put the website on '.url('/').'.'
            : (! $status['enabled'] ? 'Published but switched off (Site and brand): "/" opens the workspace sign-in.' : 'Live at '.url('/').' since '.$live->published_at?->format('j M Y, H:i').($live->publisher ? ' (published by '.$live->publisher->name.')' : '').'.');
    @endphp

    <x-pos.masthead icon="heroicon-m-globe-alt" :eyebrow="$isStudio ? 'Website studio' : 'Platform'" title="Public website" :brief="$brief">
        <div class="mt-4 flex flex-wrap items-center gap-2">
            {{ $this->publishAction }}
            {{ $this->previewAction }}
            {{ $this->discardAction }}
        </div>
        @if (! $this->can('publish'))
            <p class="pos-ws-brief mt-3 text-sm">Your changes are saved to the draft. A website manager reviews them in Preview and publishes.</p>
        @endif
        @if ($status['draft'])
            <p class="pos-ws-brief mt-3 text-sm">
                <strong>Unpublished changes:</strong> {{ $changed === [] ? 'none — the draft matches the live site' : implode(', ', $changed) }}.
                Last edit {{ $status['draft']->updated_at?->diffForHumans() }}{{ $status['draft']->editor ? ' by '.$status['draft']->editor->name : '' }}.
            </p>
        @endif
        <x-slot:glance>
            <x-pos.glance label="Website at a glance" :rows="[
                ['label' => 'Status', 'value' => $live === null ? 'Not live' : ($status['enabled'] ? 'Live' : 'Off'), 'icon' => 'heroicon-m-signal', 'tone' => $live !== null && $status['enabled'] ? 'success' : 'neutral'],
                ['label' => 'Unpublished areas', 'value' => count($changed), 'icon' => 'heroicon-m-pencil-square', 'tone' => $changed === [] ? 'success' : 'info', 'meta' => $changed === [] ? 'Nothing waiting' : 'Waiting for Publish'],
                ['label' => 'Pages', 'value' => count($pages), 'icon' => 'heroicon-m-document-duplicate', 'tone' => 'neutral', 'click' => 'open(\'pages\')'],
                ...($this->can('leads') ? [['label' => 'New enquiries', 'value' => $newEnquiries, 'icon' => 'heroicon-m-inbox', 'tone' => $newEnquiries > 0 ? 'warning' : 'success', 'click' => 'open(\'enquiries\')']] : []),
            ]" />
        </x-slot:glance>
    </x-pos.masthead>

    <div class="pos-site-editor">
        <nav class="pos-site-areas" aria-label="Website areas">
            @foreach ($areas as $key => $meta)
                <button type="button" wire:click="open('{{ $key }}')" class="pos-site-area" aria-current="{{ $area === $key ? 'true' : 'false' }}">
                    <x-filament::icon :icon="$meta['icon']" class="size-5 shrink-0" />
                    <span class="min-w-0">
                        <span class="pos-site-area-label">{{ $meta['label'] }}
                            @if ($this->areaChanged($key))<span class="pos-site-dot" title="Unpublished changes"><span class="sr-only">(unpublished changes)</span></span>@endif
                            @if ($key === 'enquiries' && $newEnquiries > 0)<span class="pos-count" data-tone="warning">{{ $newEnquiries }}</span>@endif
                        </span>
                        <span class="pos-site-area-sub">{{ $meta['sub'] }}</span>
                    </span>
                </button>
            @endforeach
        </nav>

        <section class="pos-panel pos-site-panel" aria-labelledby="site-area-title">
            <header class="pos-site-panel-head">
                <div class="min-w-0">
                    <h2 id="site-area-title" class="pos-browse-panel-title">{{ $areas[$area]['label'] }}</h2>
                    <p class="pos-browse-panel-sub">{{ $areas[$area]['sub'] }}</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    @switch($area)
                        @case('pages') {{ $this->addFromLibraryAction }} {{ $this->addPageAction }} @break
                        @case('blog') {{ $this->editBlogSettingsAction }} {{ $this->addPostAction }} @break
                        @case('media') {{ $this->uploadMediaAction }} @break
                        @case('header') {{ $this->editHeaderAction }} {{ $this->addMenuAction }} @break
                        @case('announcement') {{ $this->editAnnouncementAction }} @break
                        @case('footer') {{ $this->editFooterAction }} @break
                        @case('sign_in') {{ $this->editSignInAction }} @break
                        @case('site') {{ $this->editSiteAction }} @break
                        @case('legal') {{ $this->editLegalAction }} @break
                        @case('seo') {{ $this->editSeoAction }} @break
                        @case('redirects') {{ $this->addRedirectAction }} @break
                        @case('marketing') {{ $this->editMarketingAction }} @break
                        @case('enquiries') {{ $this->exportEnquiriesAction }} @break
                        @case('team') {{ $this->inviteMemberAction }} @break
                    @endswitch
                </div>
            </header>

            <div class="pos-site-panel-body">
                @if ($area === 'pages')
                    <ul class="pos-site-rows" role="list">
                        @foreach ($pages as $page)
                            @php($slug = trim((string) ($page['slug'] ?? ''), '/'))
                            <li class="pos-site-row" wire:key="page-{{ $slug ?: 'home' }}">
                                <div class="min-w-0 flex-1">
                                    <p class="pos-site-row-title">
                                        {{ $page['title'] ?? 'Untitled' }}
                                        @if (($page['status'] ?? 'published') === 'hidden')<x-filament::badge color="gray" size="sm">Hidden</x-filament::badge>@endif
                                        @if ($slug === '')<x-filament::badge color="primary" size="sm">Home</x-filament::badge>@endif
                                    </p>
                                    <p class="pos-site-row-meta"><span class="font-mono">/{{ $slug }}</span> · {{ $this->blockSummary($page) }}</p>
                                    @php($check = $this->seo($page))
                                    <details class="pos-site-seo" data-tone="{{ $check['issues'] === [] ? 'ok' : ($check['score'] >= $check['total'] - 1 ? 'fair' : 'poor') }}">
                                        <summary>SEO {{ $check['score'] }}/{{ $check['total'] }}@if ($page['noindex'] ?? false) · hidden from search @endif</summary>
                                        @if ($check['issues'] === [])
                                            <p>Title, description, main heading, share image and alt text all look right.</p>
                                        @else
                                            <ul>@foreach ($check['issues'] as $issue)<li>{{ $issue }}</li>@endforeach</ul>
                                        @endif
                                    </details>
                                </div>
                                <div class="flex shrink-0 items-center gap-1">
                                    <a href="{{ $this->previewUrl($slug) }}" target="_blank" rel="noopener" class="pos-site-icon-link" title="Preview /{{ $slug }}"><x-filament::icon icon="heroicon-m-arrow-top-right-on-square" class="size-4" /><span class="sr-only">Preview {{ $page['title'] ?? '' }}</span></a>
                                    {{ ($this->editPageAction)(['slug' => $slug]) }}
                                    {{ ($this->editPageSeoAction)(['slug' => $slug]) }}
                                    {{ ($this->duplicatePageAction)(['slug' => $slug]) }}
                                    @if ($slug !== ''){{ ($this->deletePageAction)(['slug' => $slug]) }}@endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @elseif ($area === 'header')
                    @php($header = $draft->section('header'))
                    <p class="pos-site-note">Buttons: <strong>{{ $header['sign_in_label'] ?: '— no sign-in button' }}</strong> (opens sign-in) and <strong>{{ $header['cta_label'] ?: '— no main button' }}</strong>@if (filled($header['cta_label'])) → <span class="font-mono">{{ $header['cta_url'] }}</span>@endif. Menus appear in this order; on phones they fold into the menu sheet.</p>
                    <ul class="pos-site-rows" role="list">
                        @forelse ($menus as $i => $menu)
                            @php($columns = array_values(array_filter((array) ($menu['columns'] ?? []), fn ($c) => is_array($c) && ! empty($c['links']))))
                            @php($linkCount = array_sum(array_map(fn ($c) => count((array) $c['links']), $columns)))
                            <li class="pos-site-row" wire:key="menu-{{ $i }}-{{ md5($menu['label'] ?? '') }}">
                                <div class="min-w-0 flex-1">
                                    <p class="pos-site-row-title">{{ $menu['label'] ?? '' }}</p>
                                    <p class="pos-site-row-meta">
                                        @if ($columns === []) Link to <span class="font-mono">{{ $menu['url'] ?: '—' }}</span>
                                        @else {{ count($columns) }} {{ str('column')->plural(count($columns)) }} · {{ $linkCount }} {{ str('link')->plural($linkCount) }}@if ($menu['feature']['enabled'] ?? false) · feature card “{{ $menu['feature']['title'] ?? '' }}”@endif
                                        @endif
                                    </p>
                                    @if ($columns !== [])
                                        <p class="pos-site-row-links">@foreach ($columns as $c){{ $c['heading'] ?: 'Links' }}: {{ collect($c['links'])->pluck('label')->filter()->implode(', ') }}@if (! $loop->last) <span aria-hidden="true">·</span> @endif @endforeach</p>
                                    @endif
                                </div>
                                <div class="flex shrink-0 items-center gap-1">
                                    @if ($i > 0){{ ($this->moveMenuAction)(['index' => $i, 'by' => -1]) }}@endif
                                    @if ($i < count($menus) - 1){{ ($this->moveMenuAction)(['index' => $i, 'by' => 1]) }}@endif
                                    {{ ($this->editMenuAction)(['index' => $i]) }}
                                    {{ ($this->deleteMenuAction)(['index' => $i]) }}
                                </div>
                            </li>
                        @empty
                            <li class="pos-site-note">No menus: the header shows only the wordmark and buttons. Add menu to create one.</li>
                        @endforelse
                    </ul>
                @elseif ($area === 'announcement')
                    @php($a = $draft->section('announcement'))
                    <div class="pos-site-mock-announce" @if (! ($a['enabled'] ?? false)) data-off @endif>
                        @if (filled($a['badge'] ?? null))<span class="pos-site-mock-badge">{{ $a['badge'] }}</span>@endif
                        <span>{{ $a['text'] ?: 'No message' }}</span>
                        @if (filled($a['link_label'] ?? null))<span class="pos-site-mock-link">{{ $a['link_label'] }} →</span>@endif
                    </div>
                    <p class="pos-site-note">{{ ($a['enabled'] ?? false) ? 'Shown above the header on every page. Visitors can dismiss it; a new message shows again.' : 'Hidden. Turn it on in Edit announcement.' }}</p>
                @elseif ($area === 'footer')
                    @php($f = $draft->section('footer'))
                    <p class="pos-site-note">{{ $f['blurb'] ?? '' }}</p>
                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        @foreach ((array) ($f['columns'] ?? []) as $c)
                            <div><p class="pos-site-row-title">{{ $c['heading'] ?? '' }}</p><p class="pos-site-row-meta">{{ collect($c['links'] ?? [])->pluck('label')->filter()->implode(' · ') }}</p></div>
                        @endforeach
                    </div>
                    <p class="pos-site-note mt-4">Bottom line: {{ $draft->legal() }}@if (! empty($f['legal_links'])) · {{ collect($f['legal_links'])->pluck('label')->implode(' · ') }}@endif @if (! empty($f['social'])) · {{ count($f['social']) }} social {{ str('profile')->plural(count($f['social'])) }}@endif</p>
                @elseif ($area === 'sign_in')
                    @php($s = $draft->signIn())
                    <div class="pos-site-signin">
                        <div class="pos-site-signin-art">
                            <p class="pos-site-signin-title">{{ $s['headline'] ?? '' }}@if (filled($s['highlight'] ?? null))<br><em>{{ $s['highlight'] }}</em>@endif</p>
                            <p class="pos-site-signin-lead">{{ $s['text'] ?? '' }}</p>
                        </div>
                        <div class="pos-site-signin-form">
                            @if ($s['notice_enabled'] ?? false)<p class="pos-site-signin-notice" data-tone="{{ $s['notice_tone'] ?? 'info' }}">{{ $s['notice_text'] ?? '' }}</p>@endif
                            <p class="pos-site-row-title">Sign in to PeopleOS</p>
                            <span class="pos-site-signin-field"></span><span class="pos-site-signin-field"></span><span class="pos-site-signin-button"></span>
                            <p class="pos-site-row-meta">
                                {{ filled($s['help_url'] ?? null) ? ($s['help_label'] ?: 'Help').' → '.$s['help_url'] : 'No help link' }}
                                · {{ ($s['apps_enabled'] ?? false) ? 'App store badges on' : 'No app badges' }}
                            </p>
                        </div>
                    </div>
                    <p class="pos-site-note">This is the PeopleOS sign-in page. A browser that remembers an organisation shows that organisation's own branding instead (each organisation sets it in Setup → Core HR → Sign-in page); the notice and the help and app links show on both.</p>
                @elseif ($area === 'site')
                    @php($site = $draft->section('site'))
                    <dl class="pos-site-facts">
                        <div><dt>Website</dt><dd>{{ ($site['enabled'] ?? false) ? 'On (when published)' : 'Off: "/" goes to sign-in' }}</dd></div>
                        <div><dt>Name</dt><dd>{{ $site['name'] ?? '' }}</dd></div>
                        <div><dt>Tagline</dt><dd>{{ $site['tagline'] ?: '—' }}</dd></div>
                        <div><dt>Sales e-mail</dt><dd>{{ $site['contact_email'] ?: '—' }}</dd></div>
                        <div><dt>Sales phone</dt><dd>{{ $site['contact_phone'] ?: '—' }}</dd></div>
                        <div><dt>Logo</dt><dd>{{ ($m = app(\App\Domain\Website\Services\MediaLibrary::class)->find($site['logo'] ?? null)) ? $m->title : 'PeopleOS monogram and name' }}</dd></div>
                        <div><dt>Favicon</dt><dd>{{ ($m = app(\App\Domain\Website\Services\MediaLibrary::class)->find($site['favicon'] ?? null)) ? $m->title : 'PeopleOS mark' }}</dd></div>
                        <div><dt>Page not found</dt><dd>{{ $site['not_found_title'] ?: '—' }}</dd></div>
                    </dl>
                @elseif ($area === 'legal')
                    @php($legal = \App\Domain\Website\Support\SiteLegal::details($draft))
                    @php($missing = \App\Domain\Website\Support\SiteLegal::missing($draft))
                    @if ($missing !== [])
                        <p class="pos-site-note"><x-filament::badge color="warning" size="sm">To fill in</x-filament::badge> {{ implode(' · ', $missing) }}. Until then the legal pages show “to be confirmed” in their place.</p>
                    @endif
                    <dl class="pos-site-facts">
                        <div><dt>Company</dt><dd>{{ $legal['company'] ?: '—' }}@if ($legal['cin'] !== '') · CIN {{ $legal['cin'] }}@endif</dd></div>
                        <div><dt>Registered office</dt><dd>{{ $legal['registered_office'] ?: '—' }}</dd></div>
                        <div><dt>Disputes</dt><dd>Arbitration and courts at {{ $legal['city'] ?: 'the registered office’s city' }}</dd></div>
                        <div><dt>Office</dt><dd>{{ $legal['office_address'] ?: '—' }}</dd></div>
                        <div><dt>General e-mail</dt><dd>{{ $legal['email'] ?: '—' }}</dd></div>
                        <div><dt>{{ $legal['grievance_designation'] ?: 'Grievance Officer' }}</dt><dd>{{ $legal['grievance_name'] ?: '—' }}@if ($legal['grievance_contact'] !== '') · {{ $legal['grievance_contact'] }}@endif</dd></div>
                        <div><dt>Privacy requests</dt><dd>{{ $legal['privacy_contact'] ?: '—' }}</dd></div>
                        <div><dt>Hosting</dt><dd>{{ $legal['hosting'] ?: 'Not stated: “with a third-party cloud infrastructure provider”' }}</dd></div>
                    </dl>
                    <p class="pos-site-note">
                        @foreach ([\App\Domain\Website\Support\SiteLegal::TERMS => 'Terms & Conditions', \App\Domain\Website\Support\SiteLegal::PRIVACY => 'Privacy Policy'] as $legalSlug => $legalTitle)
                            {{ $legalTitle }} (<span class="font-mono">/{{ $legalSlug }}</span>): {{ $draft->page($legalSlug, includeHidden: true) ? 'on the site — edit its text under Pages' : 'not on the site yet — Pages → Add from library' }}.
                        @endforeach
                        These details fill the {tokens} in both pages and {company} in the footer’s copyright line. The texts were drafted for the Indian law in force on 29 November 2026 (IT Act and SPDI Rules 2011, DPDP Act 2023 and Rules 2025 as they come into force): have qualified legal counsel approve them before the site goes public.
                    </p>
                @elseif ($area === 'seo')
                    @php($seo = $draft->section('seo'))
                    <dl class="pos-site-facts">
                        <div><dt>Home page title</dt><dd>{{ $seo['title'] ?? '' }}</dd></div>
                        <div><dt>Description</dt><dd>{{ $seo['description'] ?: '—' }}</dd></div>
                        <div><dt>Search engines</dt><dd>{{ ($seo['allow_indexing'] ?? false) ? 'May list the published site pages and blog posts (sitemap at /sitemap.xml)' : 'Kept out: every page says noindex and robots.txt disallows everything' }}</dd></div>
                        <div><dt>Share image</dt><dd>{{ ($m = app(\App\Domain\Website\Services\MediaLibrary::class)->find($seo['share_image'] ?? null)) ? $m->title : 'None: shared links show no picture' }}</dd></div>
                        <div><dt>Organisation</dt><dd>{{ $seo['org_name'] ?: $draft->name() }} · language {{ $draft->lang() }}@if (filled($seo['x_handle'] ?? null)) · X {{ '@'.$seo['x_handle'] }}@endif</dd></div>
                        <div><dt>Verified with</dt><dd>{{ collect(\App\Domain\Website\Support\SiteContent::VERIFICATIONS)->keys()->filter(fn ($k) => filled($seo[$k] ?? null))->map(fn ($k) => ['verify_google' => 'Google', 'verify_bing' => 'Bing', 'verify_yandex' => 'Yandex', 'verify_pinterest' => 'Pinterest', 'verify_facebook' => 'Meta'][$k])->implode(', ') ?: 'Nothing yet' }}</dd></div>
                    </dl>
                    @php($weak = collect($pages)->map(fn ($p) => $this->seo($p))->filter(fn ($c) => $c['score'] < $c['total'])->count())
                    <p class="pos-site-note">{{ $weak === 0 ? 'Every page passes the SEO checks.' : $weak.' of '.count($pages).' pages have SEO suggestions; open Pages to see them.' }} Structured data (organisation, breadcrumbs, FAQs, articles) is added automatically. The workspace (/admin, /studio and everything after sign-in) is never indexed.</p>
                @elseif ($area === 'enquiries')
                    <div class="mb-3 flex flex-wrap gap-2" role="group" aria-label="Show enquiries">
                        @foreach (['new' => 'New', 'contacted' => 'Contacted', 'closed' => 'Closed', 'all' => 'All'] as $key => $label)
                            <button type="button" class="pos-chip" aria-pressed="{{ $enquiryFilter === $key ? 'true' : 'false' }}" wire:click="filterEnquiries('{{ $key }}')">{{ $label }}</button>
                        @endforeach
                    </div>
                    @php($rows = $this->enquiries())
                    @if ($rows->isEmpty())
                        <p class="pos-site-note">No {{ $enquiryFilter === 'all' ? '' : $enquiryFilter.' ' }}enquiries. Visitors send them from the contact form (Talk to sales).</p>
                    @else
                        <ul class="pos-site-rows" role="list">
                            @foreach ($rows as $enquiry)
                                <li class="pos-site-row" wire:key="enq-{{ $enquiry->id }}">
                                    <div class="min-w-0 flex-1">
                                        <p class="pos-site-row-title">{{ $enquiry->name }} <span class="font-normal text-gray-500">· {{ $enquiry->company ?: 'No company given' }}</span>
                                            <x-filament::badge :color="$enquiry->status->color()" size="sm">{{ $enquiry->status->label() }}</x-filament::badge></p>
                                        <p class="pos-site-row-meta">
                                            <a href="mailto:{{ $enquiry->email }}" class="underline">{{ $enquiry->email }}</a>@if ($enquiry->phone) · <a href="tel:{{ $enquiry->phone }}" class="underline">{{ $enquiry->phone }}</a>@if ($enquiry->phone_verified_at) <x-filament::badge color="success" size="sm" icon="heroicon-m-check-badge">Verified</x-filament::badge>@else <x-filament::badge color="gray" size="sm">Not verified</x-filament::badge>@endif @endif
                                            @if ($enquiry->team_size) · {{ \App\Domain\Website\Services\Enquiries::TEAM_SIZES[$enquiry->team_size] ?? $enquiry->team_size }} employees @endif
                                            · {{ $enquiry->created_at?->format('j M Y, H:i') }}@if ($enquiry->source_path) · from <span class="font-mono">{{ $enquiry->source_path }}</span>@endif
                                        </p>
                                        @if ($source = \App\Domain\Website\Services\Enquiries::attributionSummary($enquiry->attribution))
                                            <p class="pos-site-row-meta"><x-filament::badge color="info" size="sm" icon="heroicon-m-signal">{{ $source }}</x-filament::badge>
                                                @if ($enquiry->attribution['landing'] ?? null) first page <span class="font-mono">{{ $enquiry->attribution['landing'] }}</span>@endif
                                                @if ($enquiry->attribution['referrer'] ?? null) · came from {{ parse_url($enquiry->attribution['referrer'], PHP_URL_HOST) }}@endif</p>
                                        @endif
                                        @if ($enquiry->message)<p class="pos-site-row-links whitespace-pre-line">{{ $enquiry->message }}</p>@endif
                                        @if ($enquiry->handler)<p class="pos-site-row-meta">{{ $enquiry->status->label() }} by {{ $enquiry->handler->name }} · {{ $enquiry->handled_at?->diffForHumans() }}</p>@endif
                                    </div>
                                    <div class="flex shrink-0 items-center gap-1">{{ ($this->enquiryStatusAction)(['enquiry' => $enquiry->id]) }} {{ ($this->eraseEnquiryAction)(['enquiry' => $enquiry->id]) }}</div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                @elseif ($area === 'blog')
                    @php($blog = $draft->blog())
                    <p class="pos-site-note">
                        {{ ($blog['enabled'] ?? false) ? 'The blog is on' : 'The blog is off (Blog settings)' }} at <span class="font-mono">/{{ $draft->blogBase() }}</span>.
                        Posts go live on their own when published (Publish at the top is for pages and settings). @if (! $this->can('blog_publish')) You write drafts; a manager publishes them. @endif
                    </p>
                    <div class="mb-3 flex flex-wrap items-center gap-2" role="group" aria-label="Show posts">
                        @foreach (['all' => 'All', 'draft' => 'Drafts', 'scheduled' => 'Scheduled', 'published' => 'Published'] as $key => $label)
                            <button type="button" class="pos-chip" aria-pressed="{{ $postFilter === $key ? 'true' : 'false' }}" wire:click="filterPosts('{{ $key }}')">{{ $label }}</button>
                        @endforeach
                        <input type="search" wire:model.live.debounce.400ms="search" placeholder="Search posts" class="pos-site-search" aria-label="Search posts">
                    </div>
                    @php($posts = $this->posts())
                    @if ($posts->isEmpty())
                        <p class="pos-site-note">No posts here yet. New post starts one.</p>
                    @else
                        <ul class="pos-site-rows" role="list">
                            @foreach ($posts as $post)
                                <li class="pos-site-row" wire:key="post-{{ $post->id }}">
                                    @if ($cover = app(\App\Domain\Website\Services\MediaLibrary::class)->find($post->cover))
                                        <img src="{{ $cover->url() }}" alt="" class="pos-site-thumb" loading="lazy">
                                    @endif
                                    <div class="min-w-0 flex-1">
                                        <p class="pos-site-row-title">{{ $post->title }}
                                            <x-filament::badge :color="match ($post->stateLabel()) { 'Published' => 'success', 'Scheduled' => 'info', default => 'gray' }" size="sm">{{ $post->stateLabel() }}</x-filament::badge>
                                            @if ($post->featured)<x-filament::badge color="warning" size="sm">Featured</x-filament::badge>@endif
                                        </p>
                                        <p class="pos-site-row-meta">
                                            <span class="font-mono">/{{ $draft->blogBase() }}/{{ $post->slug }}</span>
                                            @if ($post->category) · {{ $post->category }}@endif
                                            · {{ $post->published_at ? ($post->isScheduled() ? 'goes live '.$post->published_at->format('j M Y, H:i') : $post->published_at->format('j M Y')) : 'not published' }}
                                            · {{ $post->readingMinutes() }} min read
                                            @if ($post->editor) · last edit by {{ $post->editor->name }} {{ $post->updated_at?->diffForHumans() }}@endif
                                        </p>
                                    </div>
                                    <div class="flex shrink-0 items-center gap-1">
                                        <a href="{{ $this->postPreviewUrl($post) }}" target="_blank" rel="noopener" class="pos-site-icon-link" title="Preview"><x-filament::icon icon="heroicon-m-arrow-top-right-on-square" class="size-4" /><span class="sr-only">Preview {{ $post->title }}</span></a>
                                        {{ ($this->editPostAction)(['post' => $post->id]) }}
                                        {{ ($this->publishPostAction)(['post' => $post->id]) }}
                                        {{ ($this->duplicatePostAction)(['post' => $post->id]) }}
                                        {{ ($this->deletePostAction)(['post' => $post->id]) }}
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                @elseif ($area === 'media')
                    <div class="mb-3 flex flex-wrap items-center gap-2">
                        <input type="search" wire:model.live.debounce.400ms="search" placeholder="Search pictures" class="pos-site-search" aria-label="Search pictures">
                        <span class="pos-site-row-meta">Pick pictures in any section, post or setting; or copy a picture's address into a blog post as ![what it shows](/media/…).</span>
                    </div>
                    @php($items = $this->media())
                    @if ($items->isEmpty())
                        <p class="pos-site-note">No pictures yet. Upload pictures to add the first.</p>
                    @else
                        <ul class="pos-site-media" role="list">
                            @foreach ($items as $item)
                                <li wire:key="media-{{ $item->id }}">
                                    <img src="{{ $item->url() }}" alt="{{ $item->alt ?? '' }}" loading="lazy">
                                    <div class="pos-site-media-body">
                                        <p class="pos-site-row-title">{{ $item->title }}</p>
                                        <p class="pos-site-row-meta">{{ $item->width }} × {{ $item->height }} · {{ \Illuminate\Support\Number::fileSize($item->bytes) }}@if (blank($item->alt)) · <span class="text-warning-600">no alt text</span>@endif</p>
                                        <input type="text" readonly value="{{ route('website.media', ['key' => $item->key], false) }}" class="pos-site-media-path" aria-label="Address of {{ $item->title }}" onclick="this.select()">
                                        <div class="flex items-center gap-1">
                                            {{ ($this->editMediaAction)(['media' => $item->id]) }}
                                            {{ ($this->deleteMediaAction)(['media' => $item->id]) }}
                                        </div>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                @elseif ($area === 'redirects')
                    <p class="pos-site-note">When a page moves or goes away, send its old address somewhere useful so search rankings and saved links keep working. Moving or removing a page offers this for you. A page always wins over a redirect; campaign tags (?utm_…) are passed on.</p>
                    @php($redirects = $draft->redirects())
                    @if ($redirects === [])
                        <p class="pos-site-note">No redirects.</p>
                    @else
                        <ul class="pos-site-rows" role="list">
                            @foreach ($redirects as $i => $redirect)
                                <li class="pos-site-row" wire:key="redirect-{{ $i }}-{{ md5($redirect['from']) }}">
                                    <div class="min-w-0 flex-1">
                                        <p class="pos-site-row-title"><span class="font-mono">{{ $redirect['from'] }}</span> → <span class="font-mono">{{ $redirect['to'] }}</span>
                                            <x-filament::badge color="gray" size="sm">{{ (int) ($redirect['code'] ?? 301) === 302 ? 'Temporary 302' : 'Permanent 301' }}</x-filament::badge></p>
                                        @if (filled($redirect['note'] ?? null))<p class="pos-site-row-meta">{{ $redirect['note'] }}</p>@endif
                                    </div>
                                    <div class="flex shrink-0 items-center gap-1">
                                        {{ ($this->editRedirectAction)(['index' => $i]) }}
                                        {{ ($this->deleteRedirectAction)(['index' => $i]) }}
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                @elseif ($area === 'marketing')
                    @php($marketing = $draft->section('marketing'))
                    @php($trackers = $draft->trackers())
                    <dl class="pos-site-facts">
                        @foreach (\App\Domain\Website\Support\SiteContent::TRACKERS as $key => $meta)
                            <div><dt>{{ $meta['label'] }}</dt><dd class="font-mono">{{ $trackers[$key] ?? '—' }}</dd></div>
                        @endforeach
                        <div><dt>Cookie banner</dt><dd>{{ ['ask' => 'Asks first: nothing loads until the visitor accepts', 'notice' => 'Informs only: tools load straight away', 'off' => 'No banner'][$draft->consentMode()] }}</dd></div>
                    </dl>
                    @if ($trackers !== [] && $draft->consentMode() !== 'ask' && $draft->page(\App\Domain\Website\Support\SiteLegal::PRIVACY))
                        <p class="pos-site-note"><x-filament::badge color="warning" size="sm">Check</x-filament::badge> The Privacy Policy says analytics and advertising tools load only after the visitor accepts. With the banner on “{{ $draft->consentMode() === 'notice' ? 'informs only' : 'off' }}”, they load without asking, which no longer matches it (and from 13 May 2027 the DPDP Act needs consent for them). Set the banner to “asks first”, or change the policy’s Cookies section.</p>
                    @endif
                    <p class="pos-site-note">The site writes each tool's code from the identifier; nothing typed here can run as a script. Nothing loads in Preview. A sent contact form counts as a lead (“generate_lead” in Google Analytics and Tag Manager, “Lead” for Meta) and the enquiry records its campaign (UTM tags, ad clicks, the page it came from).</p>
                @elseif ($area === 'team')
                    <p class="pos-site-note">Members sign in at <a href="{{ url('/studio') }}" class="underline" target="_blank">{{ url('/studio') }}</a> with their e-mail, a password they choose from the invitation and an authenticator app. They see only the website editor, and only the parts their permissions allow. They never reach the workspace, any organisation's data, the sign-in page or this list.</p>
                    @php($members = $this->members())
                    @if ($members->isEmpty())
                        <p class="pos-site-note">No one yet. Invite member to add your SEO, marketing or content people.</p>
                    @else
                        <ul class="pos-site-rows" role="list">
                            @foreach ($members as $member)
                                <li class="pos-site-row" wire:key="member-{{ $member->id }}">
                                    <div class="min-w-0 flex-1">
                                        <p class="pos-site-row-title">{{ $member->name }} <span class="font-normal text-gray-500">· {{ $member->email }}</span>
                                            <x-filament::badge :color="match ($member->status) { \App\Domain\Identity\Enums\UserStatus::Active => 'success', \App\Domain\Identity\Enums\UserStatus::Invited => 'info', default => 'danger' }" size="sm">{{ $member->status === \App\Domain\Identity\Enums\UserStatus::Invited ? 'Invited' : ucfirst($member->status->value) }}</x-filament::badge>
                                            <x-filament::badge color="gray" size="sm">{{ \App\Domain\Website\Support\WebsiteAccess::roleLabel($member->website_role) }}</x-filament::badge></p>
                                        <p class="pos-site-row-meta">{{ collect(\App\Domain\Website\Support\WebsiteAccess::clean((array) $member->website_permissions))->map(fn ($c) => \App\Domain\Website\Support\WebsiteAccess::CAPABILITIES[$c][0])->implode(' · ') }}
                                            @if ($member->last_login_at) · last signed in {{ $member->last_login_at->diffForHumans() }}@endif</p>
                                    </div>
                                    <div class="flex shrink-0 items-center gap-1">
                                        {{ ($this->editMemberAction)(['member' => $member->id]) }}
                                        {{ ($this->resendInviteAction)(['member' => $member->id]) }}
                                        {{ ($this->suspendMemberAction)(['member' => $member->id]) }}
                                        {{ ($this->removeMemberAction)(['member' => $member->id]) }}
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                @elseif ($area === 'history')
                    @php($versions = $this->history())
                    @if ($versions->isEmpty())
                        <p class="pos-site-note">Nothing has been published yet.</p>
                    @else
                        <ul class="pos-site-rows" role="list">
                            @foreach ($versions as $version)
                                <li class="pos-site-row" wire:key="rev-{{ $version->id }}">
                                    <div class="min-w-0 flex-1">
                                        <p class="pos-site-row-title">{{ $version->published_at?->format('j M Y, H:i') }}
                                            <x-filament::badge :color="$version->status === \App\Domain\Website\Enums\RevisionStatus::Published ? 'success' : 'gray'" size="sm">{{ $version->status->label() }}</x-filament::badge></p>
                                        <p class="pos-site-row-meta">{{ $version->publisher?->name ?? 'Unknown' }}@if ($version->note) · “{{ $version->note }}”@endif</p>
                                    </div>
                                    <div class="shrink-0">{{ ($this->restoreAction)(['revision' => $version->id]) }}</div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                @endif
            </div>
        </section>
    </div>
</x-filament-panels::page>
