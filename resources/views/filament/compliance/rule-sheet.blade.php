{{--
    One statutory rule version, everything about it (owner, 2026-11-29): where it stands today, the law it belongs to,
    its figures in plain words, where they come from, the verification trail and the evidence. Read-only; changes are
    under the row's Manage menu (Law change, Correct this version, evidence and verification).
--}}
@php
    $hueStyle = '--law: var(--pos-hue-'.$law['hue'].'); --law-bg: var(--pos-hue-'.$law['hue'].'-bg);';
    $tone = fn (?string $t) => match ($t) { 'success' => 'success', 'warning' => 'warning', 'danger' => 'danger', 'info' => 'info', default => 'neutral' };
    $verificationTone = match ($rule->verification_status) { 'verified' => 'success', 'review' => 'warning', 'draft' => 'danger', default => 'neutral' };
@endphp
<div class="pos-rulesheet" style="{{ $hueStyle }}">
    <div class="pos-rulesheet-status">
        <div>
            <span class="pos-law-key" data-tone="{{ $tone($standing['tone'] ?? null) }}">{{ $standing['label'] ?? '—' }}</span>
            <p>{{ $standing['note'] ?? '' }}@if (! empty($standing['by'])) Today: {{ $standing['by']->label() }}, from {{ $standing['by']->effective_from->format('j M Y') }}.@endif</p>
        </div>
        <div>
            <span class="pos-law-key" data-tone="{{ $verificationTone }}">{{ $verificationLabel }}</span>
            <p>{{ $verificationNote }}</p>
        </div>
        <div>
            <span class="pos-rulesheet-dates">{{ $rule->effective_from->format('j M Y') }} → {{ $rule->effective_to?->format('j M Y') ?? 'open' }}</span>
            <p>{{ $place }} · {{ $rule->status === 'proposed' ? 'Proposed, not used by payroll' : 'Active: used by payroll for its dates' }}</p>
        </div>
    </div>

    <section class="pos-rulesheet-block">
        <h3><span class="pos-rulesheet-mark" aria-hidden="true"><x-filament::icon :icon="$law['icon']" class="size-4" /></span>{{ $law['label'] }}</h3>
        @if (filled($law['summary']))<p class="pos-rulesheet-lead">{{ $law['summary'] }}</p>@endif
        @if ($law['acts'] !== [])
            <ul class="pos-law-acts">
                @foreach ($law['acts'] as [$act, $when])
                    <li><span>{{ $act }}</span><em>{{ $when }}</em></li>
                @endforeach
            </ul>
        @endif
    </section>

    <section class="pos-rulesheet-block">
        <h3>Figures in this version</h3>
        @if ($rows === [])
            <p class="pos-rulesheet-empty">This version holds no figures.</p>
        @else
            <dl class="pos-rulesheet-figures">
                @foreach ($rows as $row)
                    @php($parts = str_contains($row['text'], ' · ') ? explode(' · ', $row['text']) : null)
                    <div @if ($parts) class="is-wide" @endif>
                        <dt>{{ $row['label'] }}</dt>
                        <dd>
                            @if ($parts)
                                <ul class="pos-rulesheet-slabs">
                                    @foreach ($parts as $part)<li>{{ $part }}</li>@endforeach
                                </ul>
                            @else
                                {{ $row['text'] }}
                            @endif
                        </dd>
                    </div>
                @endforeach
            </dl>
        @endif
    </section>

    <section class="pos-rulesheet-block">
        <h3>Where it comes from</h3>
        <dl class="pos-rulesheet-facts">
            <div><dt>Authority</dt><dd>{{ $authority ?? '—' }}</dd></div>
            <div><dt>Official source</dt><dd>
                @if (filled($rule->source_url))
                    <a href="{{ $rule->source_url }}" target="_blank" rel="noopener noreferrer" class="pos-law-link">{{ $rule->source_title ?: parse_url($rule->source_url, PHP_URL_HOST) }}<x-filament::icon icon="heroicon-m-arrow-top-right-on-square" class="pos-law-link-out size-3.5" /></a>
                @else
                    {{ $rule->source_title ?: 'Not recorded yet' }}
                @endif
            </dd></div>
            @if ($rule->source_published_date)<div><dt>Published</dt><dd>{{ $rule->source_published_date->format('j M Y') }}</dd></div>@endif
            @if (filled($rule->source))<div class="is-wide"><dt>Legal basis</dt><dd>{{ $rule->source }}</dd></div>@endif
            @if ($rule->corrects)<div class="is-wide"><dt>Corrects</dt><dd>{{ $rule->corrects->label() }} — {{ $rule->correction_reason }}</dd></div>@endif
            @if ($rule->verified_at)<div><dt>Verified on</dt><dd>{{ $rule->verified_at->format('j M Y') }}</dd></div>@endif
            <div class="is-wide"><dt>Checksum</dt><dd><code>{{ $rule->checksum }}</code></dd></div>
        </dl>
    </section>

    <section class="pos-rulesheet-block">
        <h3>Verification trail</h3>
        @if ($history->isEmpty())
            <p class="pos-rulesheet-empty">Nothing recorded yet, loaded as a {{ strtolower($verificationLabel) }}.</p>
        @else
            <ol class="pos-rulesheet-trail">
                @foreach ($history as $v)
                    <li>
                        <span class="pos-rulesheet-trail-when">{{ \App\Support\Tenancy\ViewerClock::at($v->created_at)?->format('j M Y, H:i') }}</span>
                        <span class="pos-rulesheet-trail-what"><strong>{{ ucfirst(str_replace('_', ' ', $v->action)) }}</strong> by {{ $v->actor_label ?? 'the system' }} · {{ config('humiq.compliance.verification_statuses.'.$v->from_status, $v->from_status ?? 'new') }} → {{ config('humiq.compliance.verification_statuses.'.$v->to_status, $v->to_status) }}</span>
                        @if (filled($v->notes))<span class="pos-rulesheet-trail-note">{{ $v->notes }}</span>@endif
                        @if (filled($v->source_url))<a href="{{ $v->source_url }}" target="_blank" rel="noopener noreferrer" class="pos-law-link">{{ $v->source_url }}</a>@endif
                    </li>
                @endforeach
            </ol>
        @endif
    </section>

    <section class="pos-rulesheet-block">
        <h3>Evidence</h3>
        @if ($documents->isEmpty())
            <p class="pos-rulesheet-empty">No official document attached.</p>
        @else
            <ul class="pos-rulesheet-docs">
                @foreach ($documents as $d)
                    <li><x-filament::icon icon="heroicon-m-document-text" class="size-4" /><span><strong>{{ $d->filename }}</strong> · retrieved {{ $d->retrieved_at?->format('j M Y') }} · by {{ $d->uploaded_label ?? 'the system' }} · sha256 {{ substr((string) $d->sha256, 0, 12) }}…</span></li>
                @endforeach
            </ul>
        @endif
        @if ($coverage->isNotEmpty())
            <h4>Each figure against the source (latest submission)</h4>
            <ul class="pos-rulesheet-coverage">
                @foreach ($coverage as $p)
                    <li><span class="pos-law-key" data-tone="{{ $p->status === 'covered' ? 'success' : ($p->status === 'not_applicable' ? 'neutral' : 'warning') }}">{{ ucfirst(str_replace('_', ' ', $p->status)) }}</span> <code>{{ $p->parameter }}</code> — {{ $p->requirement_excerpt ?? $p->note }}</li>
                @endforeach
            </ul>
        @endif
        @if ($gaps !== [])
            <div class="pos-rulesheet-gaps" role="note">
                <x-filament::icon icon="heroicon-m-exclamation-triangle" class="size-4" />
                <div><strong>Before it can be verified</strong><ul>@foreach ($gaps as $gap)<li>{{ ucfirst($gap) }}</li>@endforeach</ul></div>
            </div>
        @endif
    </section>
</div>
