{{--
    Messages and calls (docs/architecture/chat-and-calls.md; resources/js/chat.js). Kept across page changes (@persist), so a
    call goes on while the person works. Everything a colleague wrote is shown with x-text, never as HTML.
--}}
@php
    $chatUser = auth()->user();
    $chatLine = \App\Domain\Chat\Services\ChatSignal::liveLine() ? ['key' => config('broadcasting.connections.reverb.key'), ...config('humiq.chat.line')] : null;
    $chatConfig = ['me' => (int) $chatUser->getKey(), 'group' => app(\App\Domain\Chat\Services\ChatAccess::class)->mayCreateGroup($chatUser), 'review' => \App\Domain\Chat\Services\ChatReview::allowed($chatUser), 'line' => $chatLine];
@endphp
@persist('humiq-chat')
<div x-data x-init="$store.chat.start({{ \Illuminate\Support\Js::from($chatConfig) }})">
    {{-- Someone is calling --}}
    <template x-for="call in $store.chat.ringing()" :key="call.id">
        <div class="pos-call-in" role="alertdialog" :aria-label="`${$store.chat.name(call.by)} is calling`">
            <span class="pos-avatar pos-avatar-lg pos-call-pulse" :data-tone="call.by % 5" x-text="$store.chat.initials($store.chat.name(call.by))" aria-hidden="true"></span>
            <div class="pos-chat-grow">
                <p class="pos-chat-name" x-text="$store.chat.name(call.by)"></p>
                <p class="pos-chat-sub" x-text="call.group ? `Calling ${call.name}` : 'Calling you'"></p>
                <p class="pos-chat-sub" x-text="$store.chat.details($store.chat.people[call.by])"></p>
            </div>
            <button type="button" class="pos-call-btn is-danger" x-on:click="$store.chat.decline(call.id)" aria-label="Decline"><x-filament::icon icon="heroicon-s-phone-x-mark" class="size-5" /></button>
            <button type="button" class="pos-call-btn is-go" x-on:click="$store.chat.join(call.id)" :disabled="$store.chat.entering" aria-label="Answer"><x-filament::icon icon="heroicon-s-phone" class="size-5" /></button>
        </div>
    </template>

    {{-- A new message, while the conversation is not in view --}}
    <template x-if="$store.chat.toast && ! $store.chat.ringing().length">
        <button type="button" class="pos-chat-toast" role="status" x-on:click="$store.chat.show($store.chat.toast.id)">
            <span class="pos-chat-name" x-text="$store.chat.toast.title"></span>
            <span class="pos-chat-sub pos-chat-clip" x-text="$store.chat.toast.text"></span>
        </button>
    </template>

    {{-- The call this tab is in --}}
    <template x-if="$store.chat.callId">
        <section class="pos-call" aria-label="Call" :data-chat="$store.chat.open">
            <ul class="pos-call-people" x-show="$store.chat.showCall">
                <template x-for="person in $store.chat.callPeople()" :key="person.id">
                    <li>
                        <span class="pos-avatar pos-avatar-sm" :data-tone="person.id % 5" x-text="$store.chat.initials($store.chat.people[person.id]?.name ?? $store.chat.there[person.id]?.name)" aria-hidden="true"></span>
                        <span class="pos-chat-grow pos-chat-clip" x-text="$store.chat.people[person.id] || person.id === $store.chat.me ? $store.chat.name(person.id) : ($store.chat.there[person.id]?.name ?? 'Someone')"></span>
                        <span class="pos-chat-sub" x-text="$store.chat.personState(person)"></span>
                        <button type="button" class="pos-btn pos-btn-ghost pos-btn-sm" x-show="person.id !== $store.chat.me && ['declined', 'missed', 'left'].includes(person.status)" x-on:click="$store.chat.ringAgain(person.id)">Ring</button>
                    </li>
                </template>
            </ul>
            <button type="button" class="pos-btn pos-btn-ghost pos-btn-sm pos-call-quiet" x-show="$store.chat.showCall && $store.chat.media && $store.chat.call()?.mine && $store.chat.inCall($store.chat.call()) > 1" x-on:click="$store.chat.muteEveryone()">Mute everyone</button>
            <div class="pos-call-bar">
                <button type="button" class="pos-call-who" x-on:click="$store.chat.showCall = ! $store.chat.showCall" :aria-expanded="$store.chat.showCall">
                    <span class="pos-chat-name pos-chat-clip" x-text="$store.chat.callTitle($store.chat.call())"></span>
                    <span class="pos-chat-sub" x-text="$store.chat.callState($store.chat.call())"></span>
                </button>
                <button type="button" class="pos-call-btn" x-on:click="$store.chat.mute()" :aria-pressed="$store.chat.muted" aria-label="Mute" title="Mute">
                    <x-filament::icon icon="heroicon-s-microphone" class="size-5" />
                </button>
                <button type="button" class="pos-call-btn" x-on:click="$store.chat.pick('call')" aria-label="Add people" title="Add people"><x-filament::icon icon="heroicon-s-user-plus" class="size-5" /></button>
                <button type="button" class="pos-call-btn is-danger" x-on:click="$store.chat.hangUp()" aria-label="Leave the call" title="Leave the call"><x-filament::icon icon="heroicon-s-phone-x-mark" class="size-5" /></button>
            </div>
        </section>
    </template>

    <section id="pos-chat" class="pos-chat" role="dialog" aria-label="Messages" x-show="$store.chat.open" x-cloak x-on:keydown.escape.stop="$store.chat.open = false"
        :data-view="$store.chat.picker || $store.chat.threadId || $store.chat.review?.person ? 'thread' : 'list'">
        <header class="pos-chat-head">
            <h2 class="pos-h3 pos-chat-grow">Messages</h2>
            <button type="button" class="pos-btn pos-btn-ghost pos-btn-sm" x-show="$store.chat.alerts === 'default'" x-on:click="$store.chat.allowAlerts()">Turn on notifications</button>
            <button type="button" class="pos-btn pos-btn-ghost pos-btn-sm" x-show="$store.chat.mayReview && ! $store.chat.review" x-on:click="$store.chat.beginReview()">Read conversations</button>
            <button type="button" class="pos-btn pos-btn-secondary pos-btn-sm" x-show="$store.chat.review" x-on:click="$store.chat.endReview()">Done reading</button>
            <button type="button" class="pos-btn pos-btn-secondary pos-btn-sm" x-show="$store.chat.mayCreateGroup && ! $store.chat.review" x-on:click="$store.chat.pick('group')">New group</button>
            <button type="button" class="pos-icon-btn" x-on:click="$store.chat.open = false" aria-label="Close"><x-filament::icon icon="heroicon-m-x-mark" class="size-5" /></button>
        </header>
        <p class="pos-chat-problem" role="alert" x-show="$store.chat.problem" x-text="$store.chat.problem"></p>

        <div class="pos-chat-list">
            <template x-if="! $store.chat.picker">
                <input type="search" class="pos-chat-input" :placeholder="$store.chat.review ? 'Whose conversations?' : 'Name or employee code'" aria-label="Find a colleague" autocomplete="off" x-model="$store.chat.term" x-on:input="$store.chat.search()">
            </template>
            <template x-if="! $store.chat.picker && $store.chat.results !== null">
                <ul class="pos-chat-rows" aria-label="People">
                    <template x-for="person in $store.chat.results" :key="person.code">
                        <li class="pos-chat-row">
                            <button type="button" class="pos-chat-row-main" :disabled="! person.id" x-on:click="$store.chat.review ? ($store.chat.review = { person, reason: '', id: null, conversations: [], open: null }) : $store.chat.write(person)">
                                <span class="pos-avatar" :data-tone="(person.id ?? 0) % 5" :data-online="$store.chat.isOnline(person.id)" x-text="$store.chat.initials(person.name)" aria-hidden="true"></span>
                                <span class="pos-chat-grow">
                                    <span class="pos-chat-name pos-chat-clip" x-text="person.name"></span>
                                    <span class="pos-chat-sub" x-text="person.id ? $store.chat.details(person) : `${person.code} · No sign-in yet`"></span>
                                </span>
                            </button>
                            <button type="button" class="pos-icon-btn" x-show="person.id && ! $store.chat.review" x-on:click="$store.chat.callPerson(person)" :disabled="$store.chat.entering" :aria-label="`Call ${person.name}`"><x-filament::icon icon="heroicon-o-phone" class="size-5" /></button>
                        </li>
                    </template>
                    <li class="pos-chat-none" x-show="$store.chat.results.length === 0">Nobody found</li>
                </ul>
            </template>
            <template x-if="! $store.chat.review && ($store.chat.picker || $store.chat.results === null)">
                <ul class="pos-chat-rows" aria-label="Conversations">
                    <template x-for="talk in $store.chat.conversations" :key="talk.id">
                        <li class="pos-chat-row">
                            <button type="button" class="pos-chat-row-main" :aria-current="talk.id === $store.chat.threadId" x-on:click="$store.chat.show(talk.id)">
                                <span class="pos-avatar" :data-tone="(talk.with ?? talk.id) % 5" :data-online="! talk.group && $store.chat.isOnline(talk.with)" x-text="$store.chat.initials($store.chat.title(talk))" aria-hidden="true"></span>
                                <span class="pos-chat-grow">
                                    <span class="pos-chat-line"><span class="pos-chat-name pos-chat-clip pos-chat-grow" x-text="$store.chat.title(talk)"></span><span class="pos-chat-time" x-text="$store.chat.when(talk.at)"></span></span>
                                    <span class="pos-chat-line"><span class="pos-chat-sub pos-chat-clip pos-chat-grow" x-text="$store.chat.preview(talk)"></span><span class="pos-chat-count" x-show="talk.unread" x-text="talk.unread" :aria-label="`${talk.unread} unread`"></span></span>
                                </span>
                            </button>
                        </li>
                    </template>
                    <li class="pos-chat-none" x-show="$store.chat.conversations.length === 0">No messages yet</li>
                </ul>
            </template>
        </div>

        <div class="pos-chat-main">
            {{-- An administrator reading someone's conversations: the reason first, then the list, then one of them --}}
            <template x-if="$store.chat.review?.person">
                <div class="pos-chat-pane">
                    <div class="pos-chat-bar">
                        <button type="button" class="pos-icon-btn" x-on:click="$store.chat.review.open ? ($store.chat.review.open = null) : ($store.chat.review.person = null)" aria-label="Back"><x-filament::icon icon="heroicon-m-arrow-left" class="size-5" /></button>
                        <div class="pos-chat-grow">
                            <h3 class="pos-chat-name pos-chat-clip" x-text="$store.chat.review.open ? $store.chat.reviewTitle($store.chat.review.open) : $store.chat.review.person.name"></h3>
                            <p class="pos-chat-sub pos-chat-clip" x-text="$store.chat.review.open ? `With ${$store.chat.review.person.name}` : $store.chat.details($store.chat.review.person)"></p>
                        </div>
                    </div>
                    <template x-if="! $store.chat.review.id">
                        <form class="pos-chat-form" x-on:submit.prevent="$store.chat.startReview()">
                            <input type="text" class="pos-chat-input" placeholder="Reason (recorded)" aria-label="Reason" minlength="5" maxlength="500" required x-model="$store.chat.review.reason">
                            <button type="submit" class="pos-btn pos-btn-primary">Continue</button>
                        </form>
                    </template>
                    <template x-if="$store.chat.review.id && ! $store.chat.review.open">
                        <ul class="pos-chat-rows pos-chat-grow" aria-label="Their conversations">
                            <template x-for="talk in $store.chat.review.conversations" :key="talk.id">
                                <li class="pos-chat-row">
                                    <button type="button" class="pos-chat-row-main" x-on:click="$store.chat.readReview(talk)">
                                        <span class="pos-avatar" :data-tone="(talk.with ?? talk.id) % 5" x-text="$store.chat.initials($store.chat.reviewTitle(talk))" aria-hidden="true"></span>
                                        <span class="pos-chat-grow"><span class="pos-chat-name pos-chat-clip" x-text="$store.chat.reviewTitle(talk)"></span><span class="pos-chat-sub" x-text="talk.group ? `${talk.size} people` : $store.chat.details($store.chat.people[talk.with])"></span></span>
                                        <span class="pos-chat-time" x-text="$store.chat.when(talk.at)"></span>
                                    </button>
                                </li>
                            </template>
                            <li class="pos-chat-none" x-show="$store.chat.review.conversations.length === 0">No conversations</li>
                        </ul>
                    </template>
                    <template x-if="$store.chat.review.open">
                        <div class="pos-chat-messages" tabindex="0" aria-label="Conversation">
                            <button type="button" class="pos-btn pos-btn-ghost pos-btn-sm pos-chat-more" x-show="$store.chat.review.open.more" x-on:click="$store.chat.readReview($store.chat.review.open, $store.chat.review.open.messages[0].id)">Earlier messages</button>
                            <template x-for="(message, i) in $store.chat.review.open.messages" :key="message.id">
                                <div class="pos-chat-item" :data-mine="message.by === $store.chat.review.person.id">
                                    <p class="pos-chat-day" x-show="i === 0 || $store.chat.day(message.at) !== $store.chat.day($store.chat.review.open.messages[i - 1]?.at)" x-text="$store.chat.day(message.at)"></p>
                                    <p class="pos-chat-note" x-show="message.kind !== 'text'"><span x-text="$store.chat.words(message)"></span> <span class="pos-chat-time" x-text="$store.chat.clock(message.at)"></span></p>
                                    <template x-if="message.kind === 'text'">
                                        <div class="pos-chat-bubble-row"><div class="pos-chat-bubble">
                                            <p class="pos-chat-by" x-text="$store.chat.name(message.by)"></p>
                                            <p class="pos-chat-text" :data-removed="message.removed" x-text="$store.chat.words(message)"></p>
                                            <p class="pos-chat-time" x-text="$store.chat.clock(message.at)"></p>
                                        </div></div>
                                    </template>
                                </div>
                            </template>
                        </div>
                    </template>
                </div>
            </template>

            {{-- Choosing people: a new group, more members, or more people in the call --}}
            <template x-if="$store.chat.picker">
                <form class="pos-chat-pane" x-on:submit.prevent="$store.chat.finishPicking()">
                    <div class="pos-chat-bar">
                        <button type="button" class="pos-icon-btn" x-on:click="$store.chat.picker = null; $store.chat.clearSearch()" aria-label="Back"><x-filament::icon icon="heroicon-m-arrow-left" class="size-5" /></button>
                        <h3 class="pos-chat-name" x-text="{ group: 'New group', members: 'Add to the group', call: 'Add to the call' }[$store.chat.picker.mode]"></h3>
                    </div>
                    <div class="pos-chat-form">
                        <template x-if="$store.chat.picker.mode === 'group'">
                            <input type="text" class="pos-chat-input" placeholder="Group name" aria-label="Group name" maxlength="80" required x-model="$store.chat.picker.name">
                        </template>
                         <p class="pos-chat-sub" x-show="$store.chat.picker.chosen.length > 1" x-text="`${$store.chat.picker.chosen.length} chosen`"></p>
                        <ul class="pos-chat-chips" x-show="$store.chat.picker.chosen.length" aria-label="Chosen">
                            <template x-for="person in $store.chat.picker.chosen" :key="person.id">
                                <li><button type="button" class="pos-chat-chip" x-on:click="$store.chat.choose(person)" :aria-label="`Remove ${person.name}`"><span x-text="person.name"></span><x-filament::icon icon="heroicon-m-x-mark" class="size-4" /></button></li>
                            </template>
                        </ul>
                        <input type="search" class="pos-chat-input" placeholder="Name or employee code" aria-label="Find colleagues to add" autocomplete="off" x-model="$store.chat.term" x-on:input="$store.chat.search()" x-on:keydown.enter.prevent>
                        <template x-if="$store.chat.teams && $store.chat.results === null">
                            <ul class="pos-chat-chips" aria-label="Add a whole department">
                                <template x-for="team in $store.chat.teams.filter((t) => t.people)" :key="team.id">
                                    <li><button type="button" class="pos-chat-chip" x-on:click="$store.chat.chooseTeam(team.id)"><x-filament::icon icon="heroicon-m-plus" class="size-4" /><span x-text="`${team.name} (${team.people})`"></span></button></li>
                                </template>
                            </ul>
                        </template>
                    </div>
                    <ul class="pos-chat-rows pos-chat-grow">
                        <template x-for="person in ($store.chat.results ?? []).filter((p) => p.id)" :key="person.id">
                            <li class="pos-chat-row">
                                <button type="button" class="pos-chat-row-main" role="checkbox" :aria-checked="$store.chat.chosen(person)" x-on:click="$store.chat.choose(person)">
                                    <span class="pos-avatar" :data-tone="person.id % 5" :data-online="$store.chat.isOnline(person.id)" x-text="$store.chat.initials(person.name)" aria-hidden="true"></span>
                                    <span class="pos-chat-grow"><span class="pos-chat-name pos-chat-clip" x-text="person.name"></span><span class="pos-chat-sub pos-chat-clip" x-text="$store.chat.details(person)"></span></span>
                                    <span x-show="$store.chat.chosen(person)"><x-filament::icon icon="heroicon-s-check-circle" class="size-5 pos-chat-tick" /></span>
                                </button>
                            </li>
                        </template>
                        <li class="pos-chat-none" x-show="$store.chat.results?.length === 0">Nobody found</li>
                    </ul>
                    <div class="pos-chat-foot">
                        <button type="submit" class="pos-btn pos-btn-primary" :disabled="! $store.chat.picker.chosen.length" x-text="{ group: 'Create group', members: 'Add', call: 'Ring them' }[$store.chat.picker.mode]"></button>
                    </div>
                </form>
            </template>

            <template x-if="! $store.chat.picker && $store.chat.threadId">
                <div class="pos-chat-pane">
                    <div class="pos-chat-bar">
                        <button type="button" class="pos-icon-btn pos-chat-back" x-on:click="$store.chat.closeThread()" aria-label="Back to conversations"><x-filament::icon icon="heroicon-m-arrow-left" class="size-5" /></button>
                        <div class="pos-chat-grow">
                            <h3 class="pos-chat-name pos-chat-clip" x-text="$store.chat.title($store.chat.conversation($store.chat.threadId))"></h3>
                            <p class="pos-chat-sub pos-chat-clip" x-text="$store.chat.conversation($store.chat.threadId)?.group ? `${$store.chat.thread?.members.length ?? ''} people` : $store.chat.details($store.chat.people[$store.chat.conversation($store.chat.threadId)?.with])"></p>
                        </div>
                        <template x-if="$store.chat.joinable($store.chat.threadId)">
                            <button type="button" class="pos-btn pos-btn-success pos-btn-sm" x-on:click="$store.chat.join($store.chat.joinable($store.chat.threadId).id)" :disabled="$store.chat.entering">Join call</button>
                        </template>
                        <button type="button" class="pos-icon-btn" x-show="! $store.chat.joinable($store.chat.threadId) && $store.chat.call()?.conversation !== $store.chat.threadId" x-on:click="$store.chat.ring($store.chat.threadId)" :disabled="$store.chat.entering" aria-label="Call" title="Call"><x-filament::icon icon="heroicon-o-phone" class="size-5" /></button>
                        <button type="button" class="pos-icon-btn" x-show="$store.chat.conversation($store.chat.threadId)?.group" x-on:click="$store.chat.managing = ! $store.chat.managing" :aria-expanded="$store.chat.managing" aria-label="People in the group" title="People in the group"><x-filament::icon icon="heroicon-o-user-group" class="size-5" /></button>
                    </div>

                    <template x-if="$store.chat.managing && $store.chat.thread">
                        <div class="pos-chat-members">
                            <ul>
                                <template x-for="member in $store.chat.thread.members" :key="member.id">
                                    <li>
                                        <span class="pos-chat-grow pos-chat-clip"><span x-text="$store.chat.name(member.id)"></span> <span class="pos-chat-sub" x-text="$store.chat.details($store.chat.people[member.id])"></span></span>
                                        <span class="pos-status pos-status-neutral" x-show="member.admin">Admin</span>
                                        <button type="button" class="pos-btn pos-btn-ghost pos-btn-sm" x-show="member.id === $store.chat.me || $store.chat.thread.admin" x-on:click="$store.chat.remove(member.id)" x-text="member.id === $store.chat.me ? 'Leave' : 'Remove'"></button>
                                    </li>
                                </template>
                            </ul>
                            <div class="pos-chat-line" x-show="$store.chat.thread.admin">
                                <button type="button" class="pos-btn pos-btn-secondary pos-btn-sm" x-on:click="$store.chat.pick('members')">Add people</button>
                                <button type="button" class="pos-btn pos-btn-secondary pos-btn-sm" x-on:click="$store.chat.rename()">Rename</button>
                            </div>
                        </div>
                    </template>

                    <div class="pos-chat-messages" id="pos-chat-messages" tabindex="0" role="log" aria-label="Conversation">
                        <button type="button" class="pos-btn pos-btn-ghost pos-btn-sm pos-chat-more" x-show="$store.chat.thread?.more" :disabled="$store.chat.loadingOlder" x-on:click="$store.chat.older()">Earlier messages</button>
                        <template x-for="(message, i) in ($store.chat.thread?.messages ?? [])" :key="message.id">
                            <div class="pos-chat-item" :data-mine="message.by === $store.chat.me" :data-kind="message.kind">
                                <p class="pos-chat-day" x-show="i === 0 || $store.chat.day(message.at) !== $store.chat.day($store.chat.thread.messages[i - 1]?.at)" x-text="$store.chat.day(message.at)"></p>
                                <p class="pos-chat-note" x-show="message.kind !== 'text'"><span x-text="$store.chat.words(message)"></span> <span class="pos-chat-time" x-text="$store.chat.clock(message.at)"></span></p>
                                <template x-if="message.kind === 'text'">
                                    <div class="pos-chat-bubble-row">
                                        <button type="button" class="pos-icon-btn pos-chat-delete" x-show="message.by === $store.chat.me && ! message.removed" x-on:click="$store.chat.takeBack(message.id)" aria-label="Delete message" title="Delete"><x-filament::icon icon="heroicon-o-trash" class="size-4" /></button>
                                        <div class="pos-chat-bubble">
                                            <p class="pos-chat-by" x-show="$store.chat.conversation($store.chat.threadId)?.group && message.by !== $store.chat.me" x-text="$store.chat.name(message.by)"></p>
                                            <p class="pos-chat-text" :data-removed="message.removed"><template x-for="(part, n) in $store.chat.parts($store.chat.words(message))" :key="n"><span><a x-show="part.url" :href="part.url" target="_blank" rel="noopener noreferrer nofollow" x-text="part.url"></a><span x-show="! part.url" x-text="part.url ? '' : part.text"></span></span></template></p>
                                            <p class="pos-chat-time"><span x-text="$store.chat.clock(message.at)"></span><span x-show="$store.chat.seen(message)"> · Seen</span></p>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </template>
                    </div>

                    <form class="pos-chat-foot" x-on:submit.prevent="$store.chat.send()">
                        <textarea id="pos-chat-draft" class="pos-chat-input" rows="1" maxlength="{{ (int) config('humiq.chat.message_max') }}" placeholder="Message" aria-label="Message" x-model="$store.chat.draft"
                            x-on:keydown.enter="if (! $event.shiftKey && ! $event.isComposing) { $event.preventDefault(); $store.chat.send() }"></textarea>
                        <button type="submit" class="pos-btn pos-btn-primary" :disabled="! $store.chat.draft.trim() || $store.chat.sending" aria-label="Send"><x-filament::icon icon="heroicon-s-paper-airplane" class="size-5" /></button>
                    </form>
                </div>
            </template>

            <div class="pos-chat-blank" x-show="! $store.chat.picker && ! $store.chat.threadId && ! $store.chat.review?.person"><p class="pos-chat-sub" x-text="$store.chat.review ? 'Choose a person' : 'Find a colleague to message or call'"></p><p class="pos-chat-time pos-chat-notice">Administrators can read messages when there is a reason.</p></div>
        </div>
    </section>
</div>
@endpersist
