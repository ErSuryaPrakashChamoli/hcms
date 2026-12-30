@props(['item', 'compact' => false, 'archivable' => false, 'trailable' => false, 'trail' => null])
@php
    /** @var \App\Domain\Experience\Support\ApprovalItem $item */
    $group = $item->group();
    $requester = $item->requestedBy;
    $changes = $compact ? [] : $item->changes();
    // HROne setup parity P3: the request's discussion, when switched on for its type (Setup → Automation → Inbox actions).
    $discussion = ! $compact && \App\Domain\Experience\Support\InboxActions::enabled('discussion', $item->type);
    $thread = $discussion ? app(\App\Domain\Workflow\Services\TaskComments::class)->thread(\App\Domain\Workflow\Services\TaskComments::threadSubject($item)) : collect();
    // Owner, 2026-12-08: the parts that can be decided one by one (a pay review cycle's employees), all ticked to start.
    $parts = $compact ? [] : app(\App\Domain\Experience\Services\ApprovalDecisions::class)->parts(auth()->user(), $item);
    // Owner, 2026-12-30: back-dated pay is never taken as arrears without asking.
    $arrears = $compact || ! $item->can('approve') ? null : app(\App\Domain\Experience\Services\ApprovalDecisions::class)->arrearsQuestion(auth()->user(), $item);
    $partIds = array_map(fn (array $p) => (string) $p['id'], $parts);
@endphp
{{--
    PeopleApproval: one decision with its context. Person, request, reason, impact, effective date and the
    Before → After are beside the decision; deciding confirms in place with a note (a reason is required to
    reject or send back). Decisions go through ApprovalDecisions to the owning domain service.
--}}
<article {{ $attributes->class(['pos-approval-card', 'pos-card']) }} data-approval-id="{{ $item->id }}" data-group="{{ $group }}" tabindex="-1"
    x-data="{ mode: null, note: '', arrears: null, picked: @js($partIds), total: {{ count($partIds) }} }"
    x-on:pos-approval-shortcut.window="if ($event.detail.id === @js($item->id)) { mode = $event.detail.decision; $nextTick(() => $refs.note?.focus()) }"
    aria-labelledby="pos-appr-{{ md5($item->id) }}">
    <header class="flex flex-wrap items-center gap-2">
        <x-pos.status tone="neutral" :label="$item->typeLabel" />
        @if ($item->risk === 'high')
            <x-pos.status tone="danger" :label="$item->riskReason ?? 'Needs care'" />
        @elseif ($group === 'urgent')
            <x-pos.status tone="warning" label="Urgent" />
        @endif
        @if ($item->effectiveOn && ($compact || $changes === []))
            <span class="pos-change-when ms-auto"><x-filament::icon icon="heroicon-m-calendar" class="size-3.5" />Effective {{ $item->effectiveOn->format('D, j M') }}</span>
        @elseif ($item->dueAt)
            <span class="pos-meta ms-auto">Due {{ $item->dueAt->diffForHumans() }}</span>
        @endif
    </header>

    <h3 id="pos-appr-{{ md5($item->id) }}" class="{{ $compact ? 'pos-h3' : 'pos-section-title' }} mt-3">{{ $item->title }}</h3>

    <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1">
        @if ($item->subject)
            <x-pos.person :id="$item->subjectEmployeeId" :name="$item->subject" size="sm" />
        @endif
        @if ($requester || $item->requestedAt)
            <span class="pos-meta">Requested{{ $requester ? ' by '.$requester : '' }}{{ $item->requestedAt ? ' · '.$item->requestedAt->diffForHumans() : '' }}</span>
        @endif
    </div>

    @if ($item->reason)
        <blockquote class="pos-quote mt-3">{{ $item->reason }}</blockquote>
    @endif

    @if (! $compact)
        @if ($item->impact || $item->facts !== [])
            <ul class="pos-decision-context mt-4" aria-label="Context">
                @if ($item->impact)
                    <li><x-filament::icon icon="heroicon-m-light-bulb" class="size-4" /><span>{{ $item->impact }}</span></li>
                @endif
                @foreach ($item->facts as $fact)
                    <li><x-filament::icon icon="heroicon-m-information-circle" class="size-4" /><span>{{ $fact }}</span></li>
                @endforeach
            </ul>
        @endif
        <x-pos.change :changes="$changes" :effective="$item->effectiveOn" class="mt-4" />
        @if ($parts !== [])
            <fieldset class="mt-4" data-approval-parts>
                <legend class="flex w-full items-center gap-2">
                    <span class="pos-label">Employees</span>
                    <span class="pos-meta" x-text="picked.length + ' of ' + total + ' selected'"></span>
                    <label class="pos-meta ms-auto inline-flex items-center gap-1.5">
                        <input type="checkbox" :checked="picked.length === total" x-on:change="picked = $event.target.checked ? @js($partIds) : []" data-parts-all> All
                    </label>
                </legend>
                <ul class="mt-2 max-h-72 divide-y overflow-y-auto" role="list">
                    @foreach ($parts as $part)
                        <li>
                            <label class="flex items-start gap-2 py-1.5">
                                <input type="checkbox" value="{{ $part['id'] }}" x-model="picked" class="mt-1" data-part="{{ $part['id'] }}">
                                <span class="min-w-0">
                                    <span class="pos-body-sm block">{{ $part['label'] }}</span>
                                    @if ($part['detail'])<span class="pos-meta block">{{ $part['detail'] }}</span>@endif
                                </span>
                            </label>
                        </li>
                    @endforeach
                </ul>
            </fieldset>
        @endif
    @endif

    <footer class="mt-5">
        <div class="flex flex-wrap items-center gap-2" x-show="mode === null">
            @foreach (['approve' => 'pos-btn-success', 'complete' => 'pos-btn-success', 'reject' => 'pos-btn-secondary', 'request_change' => 'pos-btn-ghost', 'send_back' => 'pos-btn-ghost'] as $decision => $style)
                @if ($item->can($decision))
                    <button type="button" class="pos-btn {{ $style }} pos-btn-sm" x-on:click="mode = @js($decision); $nextTick(() => $refs.note?.focus())" data-decision="{{ $decision }}"
                        @if ($parts !== [] && in_array($decision, ['approve', 'reject'], true)) :disabled="picked.length === 0" x-text="@js($item->label($decision)) + (picked.length < total ? ' (' + picked.length + ' of ' + total + ')' : '')" @endif>{{ $item->label($decision) }}</button>
                @endif
            @endforeach
            @if ($archivable && app(\App\Domain\Workflow\Services\InboxArchives::class)->offers($item))
                {{-- HROne setup parity P4 (Move to archive): hides it from this queue only; it stays pending --}}
                <button type="button" class="pos-btn pos-btn-ghost pos-btn-sm" x-on:click="$wire.archive(@js($item->id))" wire:loading.attr="disabled" wire:target="archive" data-decision="archive">Archive</button>
            @endif
            @if ($item->url)
                <a href="{{ $item->url }}" wire:navigate class="pos-link ms-auto">View details</a>
            @endif
        </div>
        @if (! $compact && ! $item->can('request_change') && ! $item->can('send_back') && ($item->can('approve') || $item->can('reject')))
            <p class="pos-meta mt-3" x-show="mode === null">This kind of request can’t be sent back in HumIQ.</p>
        @endif
        <form class="pos-decide" x-show="mode !== null" x-cloak x-on:submit.prevent="$wire.decide(@js($item->id), mode, note, total > 0 && picked.length < total ? picked : null, mode === 'approve' && arrears !== null ? arrears === 'yes' : null)" x-on:keydown.escape.stop="mode = null">
            @if ($arrears !== null)
                <fieldset class="mb-3" x-show="mode === 'approve'" data-arrears-question>
                    <legend class="pos-label">{{ \App\Filament\Support\Compensation\ArrearsQuestion::label($arrears) }}</legend>
                    <div class="mt-1 flex flex-wrap gap-x-4 gap-y-1">
                        <label class="pos-body-sm inline-flex items-center gap-1.5"><input type="radio" name="arrears-{{ md5($item->id) }}" value="yes" x-model="arrears" :required="mode === 'approve'"> Yes, in {{ $arrears['payout'] }} payroll</label>
                        <label class="pos-body-sm inline-flex items-center gap-1.5"><input type="radio" name="arrears-{{ md5($item->id) }}" value="no" x-model="arrears"> No arrears</label>
                    </div>
                </fieldset>
            @endif
            <label class="pos-label" :for="'note-{{ md5($item->id) }}'">
                <span x-text="mode === 'approve' || mode === 'complete' ? 'Note (optional)' : 'Reason (required, the requester sees it)'"></span>
            </label>
            <textarea x-ref="note" id="note-{{ md5($item->id) }}" x-model="note" rows="2" maxlength="2000" class="pos-textarea"
                :required="mode === 'reject' || mode === 'request_change' || mode === 'send_back'"></textarea>
            @error('note.'.$item->id)<p class="pos-caption text-pos-danger" role="alert">{{ $message }}</p>@enderror
            @if ($parts !== [])
                <p class="pos-meta mt-1" x-show="picked.length < total" data-parts-outcome
                    x-text="mode === 'reject' ? picked.length + ' rejected · ' + (total - picked.length) + ' still waiting' : picked.length + ' approved · ' + (total - picked.length) + ' rejected'"></p>
            @endif
            <div class="mt-2 flex items-center gap-2">
                <button type="submit" class="pos-btn pos-btn-sm" :class="mode === 'reject' ? 'pos-btn-danger' : 'pos-btn-primary'" wire:loading.attr="disabled" wire:target="decide">
                    <span x-text="{ approve: @js('Confirm: '.$item->label('approve')), complete: 'Confirm: done', reject: @js('Confirm: '.$item->label('reject')), request_change: @js('Send: '.$item->label('request_change')), send_back: @js('Confirm: '.$item->label('send_back')) }[mode]"></span>
                </button>
                <button type="button" class="pos-btn pos-btn-ghost pos-btn-sm" x-on:click="mode = null">Cancel</button>
                <span class="pos-caption pos-muted ms-auto hidden sm:inline">Esc to cancel</span>
            </div>
        </form>
    </footer>

    @if ($trailable && ! $compact)
        {{-- HROne parity RQ-2 (§20.2.1 #20, #26, #30): earlier levels, whom it waits with, and the policy — loaded on demand --}}
        <section class="mt-5 border-t pt-3" aria-label="Workflow and policy" data-trail>
            @if ($trail === null)
                <button type="button" class="pos-link" x-on:click="$wire.showTrail(@js($item->id))" wire:loading.attr="disabled" wire:target="showTrail">Workflow and policy</button>
            @else
                <h4 class="pos-label">Workflow and policy</h4>
                @if ($trail['trail'] !== null)
                    <div class="mt-2">@include('filament.partials.request-chrome.timeline', ['trail' => $trail['trail'], 'fallback' => null])</div>
                @else
                    <p class="pos-caption pos-muted mt-2">No trail is kept for this kind of item.</p>
                @endif
                @if ($trail['policies'] !== [])
                    <p class="pos-label mt-3">Policy</p>
                    <ul class="mt-1 space-y-1">
                        @foreach ($trail['policies'] as $policy)
                            <li class="pos-body-sm">@if ($policy['url'])<a href="{{ $policy['url'] }}" class="pos-link">{{ $policy['title'] }}</a>@else{{ $policy['title'] }}@endif</li>
                        @endforeach
                    </ul>
                @endif
            @endif
        </section>
    @endif

    @if ($discussion)
        {{-- HROne setup parity P3: the conversation with the requester (and other approvers), oldest first --}}
        <section class="mt-5 border-t pt-3" aria-label="Discussion" x-data="{ body: '' }" x-on:pos-approval-commented.window="if ($event.detail.id === @js($item->id)) { body = '' }">
            <h4 class="pos-label">Discussion</h4>
            @if ($thread->isEmpty())
                <p class="pos-caption pos-muted mt-2">No messages yet.</p>
            @else
                <ul class="mt-2 space-y-2" role="list">
                    @foreach ($thread as $entry)
                        <li>
                            <p class="pos-meta">{{ $entry->author?->name ?? 'Someone' }} · {{ $entry->created_at?->diffForHumans() }}</p>
                            <p class="text-sm whitespace-pre-line">{{ $entry->body }}</p>
                        </li>
                    @endforeach
                </ul>
            @endif
            <form class="mt-3" x-on:submit.prevent="$wire.comment(@js($item->id), body)">
                <label class="pos-label sr-only" for="comment-{{ md5($item->id) }}">Message</label>
                <textarea id="comment-{{ md5($item->id) }}" x-model="body" rows="2" maxlength="2000" class="pos-textarea" placeholder="Write a message the requester and approvers will see" required></textarea>
                @error('comment.'.$item->id)<p class="pos-caption text-pos-danger" role="alert">{{ $message }}</p>@enderror
                <div class="mt-2 flex items-center gap-2">
                    <button type="submit" class="pos-btn pos-btn-secondary pos-btn-sm" wire:loading.attr="disabled" wire:target="comment">Post message</button>
                </div>
            </form>
        </section>
    @endif
</article>
