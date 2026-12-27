/*
 * Messages and calls between colleagues (docs/architecture/chat-and-calls.md). One store, $store.chat, lives as long as the
 * tab: moving between pages neither closes a conversation nor drops a call.
 *
 * - What to show comes from one question, "anything new?" (sync). It is asked at once when the live line rings (Reverb, our
 *   own WebSocket server), and otherwise on a clock, so everything also works without it.
 * - A call goes through our own call server (chat-room.js), which holds hundreds of people. Where none is set up, it is a WebRTC
 *   connection from this browser to each of the others: HumIQ passes on what two browsers need to find each other, and whoever
 *   joins offers to the people already in, so one side of each pair offers, always the same one.
 */

const uuid = () => (crypto.randomUUID ? crypto.randomUUID() : '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, (c) => (c ^ (crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (c / 4)))).toString(16)));

// Not reactive on purpose: browser objects do not survive being wrapped by Alpine.
const session = uuid();
const peers = new Map();
const audio = { context: null, ring: null, release: null };
let microphone = null;
let routes = [];
let outbox = [];
let outboxTimer = null;
let received = [];
const handled = new Set();
let room = null; // the call through the call server
/** Someone who enters a call with this many people in it starts muted. */
const CROWD = 12;

/** A browser slows the timers of a hidden tab to one a minute, a worker's never: a call must ring there too. */
const everySecond = (tick) => {
    try {
        const url = URL.createObjectURL(new Blob(['setInterval(() => postMessage(0), 1000)'], { type: 'text/javascript' }));
        new Worker(url).onmessage = tick;
    } catch {
        setInterval(tick, 1000);
    }
};

const context = () => (audio.context ??= new (window.AudioContext || window.webkitAudioContext)());
const tone = (at, frequency, length, volume = 0.12) => {
    const c = context();
    const o = c.createOscillator();
    const g = c.createGain();
    o.frequency.value = frequency;
    g.gain.setValueAtTime(0, c.currentTime + at);
    g.gain.linearRampToValueAtTime(volume, c.currentTime + at + 0.02);
    g.gain.setValueAtTime(volume, c.currentTime + at + length - 0.04);
    g.gain.linearRampToValueAtTime(0, c.currentTime + at + length);
    o.connect(g).connect(c.destination);
    o.start(c.currentTime + at);
    o.stop(c.currentTime + at + length);
};
const SOUNDS = {
    message: () => { tone(0, 660, 0.12, 0.08); tone(0.13, 880, 0.16, 0.08); },
    ringing: () => { [0, 0.5].forEach((at) => { tone(at, 740, 0.2); tone(at + 0.2, 930, 0.2); }); },
    calling: () => tone(0, 425, 1, 0.05),
};

export const chat = {
    ready: false,
    off: false,
    me: null,
    mayCreateGroup: false,
    lineUp: false,

    open: false,
    stamp: null,
    conversations: [],
    people: {},
    online: [],
    calls: [],
    now: Date.now(),

    threadId: null,
    thread: null,
    draft: '',
    sending: false,
    loadingOlder: false,
    problem: '',

    term: '',
    results: null,
    review: null, // an administrator reading someone's conversations: { person, reason, id, conversations, open }
    mayReview: false,
    teams: null,
    picker: null, // { mode: 'group' | 'members' | 'call', name, chosen: [] }
    managing: false,

    callId: null,
    links: {},
    there: {}, // the others in a call through the call server, by user id
    media: false,
    muted: false,
    entering: false,
    showCall: false,
    enteredAt: 0,
    toast: null,
    alerts: 'Notification' in window ? Notification.permission : 'unsupported',

    start(config) {
        if (this.ready) return;
        this.ready = true;
        this.me = config.me;
        this.mayCreateGroup = config.group;
        this.mayReview = config.review;
        this.nextSync = 0;
        this.nextHere = 0;
        everySecond(() => this.tick());
        document.addEventListener('visibilitychange', () => { if (!document.hidden) { this.nextSync = 0; this.markRead(); } });
        window.addEventListener('beforeunload', (e) => { if (this.callId) e.preventDefault(); });
        window.addEventListener('pagehide', () => { if (this.callId) this.api('POST', `calls/${this.callId}/leave`, { session }, { keepalive: true }).catch(() => {}); });
        // Browsers let a page make sound only once the person has used it.
        const wake = () => context().resume?.();
        ['pointerdown', 'keydown'].forEach((e) => window.addEventListener(e, wake, { once: true, passive: true }));
        if (config.line) this.listen(config.line);
    },

    /* ---------------------------------------------------------------- asking and hearing */

    async api(method, path, data = null, extra = {}) {
        const response = await fetch(`/chat/${path}`, {
            method, credentials: 'same-origin', ...extra,
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '' },
            body: data === null ? undefined : JSON.stringify(data),
        });
        const body = await response.json().catch(() => ({}));
        if (response.ok) return body;
        throw Object.assign(new Error(response.status === 422 && body.message ? body.message : 'That did not work. Try again.'), { status: response.status });
    },

    /** Runs something the person asked for; a refusal shows in the panel. */
    async attempt(work) {
        this.problem = '';
        try {
            return await work();
        } catch (e) {
            this.problem = e.message;
            return undefined;
        }
    },

    async listen(line) {
        const { default: Pusher } = await import('pusher-js');
        const tls = line.tls ?? location.protocol === 'https:';
        const port = Number(line.port ?? (location.port || (tls ? 443 : 80)));
        const live = new Pusher(line.key, {
            wsHost: line.host ?? location.hostname, wsPort: port, wssPort: port, forceTLS: tls, enabledTransports: ['ws', 'wss'], cluster: 'humiq', disableStats: true,
            channelAuthorization: { customHandler: ({ socketId, channelName }, done) => this.api('POST', 'line', { socket_id: socketId, channel_name: channelName }).then((a) => done(null, a), (e) => done(e, null)) },
        });
        const channel = live.subscribe(`private-chat.${this.me}`);
        channel.bind('changed', (news) => { if (news?.spread) setTimeout(() => this.sync(), Math.random() * news.spread); else this.sync(); });
        channel.bind('ring', (call) => this.rungNow(call));
        channel.bind('pusher:subscription_succeeded', () => { this.lineUp = true; this.sync(); });
        live.connection.bind('state_change', ({ current }) => { if (current !== 'connected') this.lineUp = false; });
    },

    tick() {
        this.now = Date.now();
        if (this.off) return;
        this.sound();
        if (this.now >= this.nextSync || this.now >= this.nextHere) this.sync();
    },

    pause() {
        // Connecting takes several quick exchanges; otherwise the live line rings and the clock is only the safety net.
        if (this.lineUp) return this.callId ? 15000 : 45000;
        if (this.media) return 4000;
        if (this.callId && Object.values(this.links).some((l) => l !== 'connected')) return 1000;
        if (this.callId || this.ringing().length) return 2000;
        return document.hidden ? 8000 : 4000;
    },

    async sync() {
        if (this.off) return;
        if (this.syncing) { this.again = true; return; }
        this.syncing = true;
        this.nextSync = Date.now() + 30000;
        const began = Date.now();
        const here = began >= this.nextHere;
        const acknowledged = received;
        received = [];
        const asked = this.threadId;
        try {
            const news = await this.api('POST', 'sync', { stamp: this.stamp, open: asked, session, call: this.callId, here, received: acknowledged });
            if (here) { this.nextHere = Date.now() + (this.callId ? 15000 : 45000); this.lookWhoIsOnline(); }
            if (!news.same) this.take(news, began, asked);
            this.failures = 0;
        } catch (e) {
            received = [...acknowledged, ...received];
            if ([401, 403, 419].includes(e.status)) { this.off = true; this.drop(); }
            this.failures = (this.failures ?? 0) + 1;
        } finally {
            this.syncing = false;
            this.nextSync = Date.now() + this.pause() * Math.min(5, 1 + (this.failures ?? 0));
            if (this.again) { this.again = false; this.sync(); }
        }
    },

    /** Asks for everything afresh (another conversation was opened, or a call was just entered). */
    refresh() {
        this.stamp = null;
        return this.sync();
    },

    take(news, began, asked) {
        this.people = { ...this.people, ...news.people };
        this.announce(news.conversations);
        this.conversations = news.conversations;
        // A ring that has just come in may be newer than this answer.
        const newer = this.calls.filter((c) => c.pushed && Date.now() - c.pushed < 5000 && !news.calls.some((n) => n.id === c.id));
        this.calls = [...news.calls.map((c) => ({ ...c, until: Date.now() + c.rings_for * 1000 })), ...newer];
        // The answer may be to a question about the conversation open before this one.
        if (asked === this.threadId) {
            this.stamp = news.stamp;
            if (this.threadId && !news.open) this.closeThread();
            else if (news.open) this.showThread(news.open);
        }
        if (this.callId && began < this.enteredAt) { this.stamp = null; this.again = true; return; }
        this.follow();
        news.signals.forEach((s) => this.hear(s));
        this.sound();
        this.announceCalls();
    },

    /** The live line says who is calling: it rings before anything else is asked. */
    rungNow(call) {
        if (this.off || call.id === this.callId || this.calls.some((c) => c.id === call.id && c.status === 'ringing')) return;
        if (call.from) this.people = { ...this.people, [call.by]: call.from };
        this.calls = [...this.calls.filter((c) => c.id !== call.id), { ...call, status: 'ringing', people: [], answered_at: null, until: Date.now() + call.rings_for * 1000, pushed: Date.now() }];
        this.sound();
        this.announceCalls();
    },

    lookWhoIsOnline() {
        const ids = [...new Set([...this.conversations.map((c) => c.with), ...(this.thread?.members ?? []).map((m) => m.id)])].filter((id) => id && id !== this.me).slice(0, 300);
        if (this.open && ids.length) this.api('POST', 'online', { ids }).then((r) => { this.online = r.online; }).catch(() => {});
    },

    /* ---------------------------------------------------------------- telling the person */

    announce(conversations) {
        const known = this.known;
        this.known = Object.fromEntries(conversations.map((c) => [c.id, c.last?.id ?? 0]));
        if (!known) return;
        const fresh = conversations.find((c) => c.unread > 0 && c.last && c.last.id > (known[c.id] ?? 0) && c.last.by !== this.me && c.last.kind !== 'note' && !this.reading(c.id));
        if (!fresh) return;
        const text = this.preview(fresh);
        this.toast = { id: fresh.id, title: this.title(fresh), text };
        clearTimeout(this.toastTimer);
        this.toastTimer = setTimeout(() => { this.toast = null; }, 7000);
        this.once('message', () => SOUNDS.message());
        this.notify(this.title(fresh), text, `chat-${fresh.id}`, () => this.show(fresh.id));
    },

    announceCalls() {
        const ringing = this.ringing();
        const ids = ringing.map((c) => c.id);
        ringing.filter((c) => !(this.rang ?? []).includes(c.id)).forEach((c) => {
            this.notices ??= {};
            this.notices[c.id] = this.notify(`${this.name(c.by)} is calling`, c.group ? c.name : 'Voice call', `call-${c.id}`, () => {}, true);
        });
        (this.rang ?? []).filter((id) => !ids.includes(id)).forEach((id) => { this.notices?.[id]?.close(); delete this.notices?.[id]; });
        this.rang = ids;
    },

    notify(title, body, tag, act, stay = false) {
        if (this.alerts !== 'granted' || (!document.hidden && document.hasFocus())) return null;
        try {
            const n = new Notification(title, { body, tag, requireInteraction: stay, renotify: true, icon: document.querySelector('link[rel~=icon]')?.href });
            n.onclick = () => { window.focus(); n.close(); act(); };
            return n;
        } catch {
            return null; // phones allow notifications from installed apps only
        }
    },

    async allowAlerts() {
        this.alerts = await Notification.requestPermission();
    },

    /** One of the person's tabs makes the sound, not all of them. */
    once(name, play) {
        if (audio.context?.state !== 'running') return;
        if (!navigator.locks) { play(); return; }
        navigator.locks.request(`humiq-chat-${name}`, { ifAvailable: true }, async (lock) => {
            if (!lock) return;
            play();
            await new Promise((r) => { setTimeout(r, 1800); });
        });
    },

    sound() {
        const call = this.call();
        const wanted = this.ringing().length && !this.callId ? 'ringing' : call && !this.inCall(call) && this.others(call, 'ringing').length ? 'calling' : null;
        if (!wanted || Date.now() - (this.soundedAt ?? 0) < 2900) return;
        this.soundedAt = Date.now();
        this.once(wanted, SOUNDS[wanted]);
    },

    /* ---------------------------------------------------------------- names and words */

    name(id) { return id === this.me ? 'You' : this.people[id]?.name ?? 'Someone'; },
    initials(name) { return (name ?? '').trim().split(/\s+/).slice(0, 2).map((w) => w[0]?.toUpperCase() ?? '').join('') || '·'; },
    details(person) { return [person?.code, person?.manager ? `Manager: ${person.manager}` : null].filter(Boolean).join(' · '); },
    title(c) { return !c ? '' : c.group ? c.name : this.name(c.with); },
    conversation(id) { return this.conversations.find((c) => c.id === id); },
    isOnline(id) { return this.online.includes(id); },
    unread() { return this.conversations.reduce((n, c) => n + c.unread, 0); },
    words(m) {
        if (!m) return '';
        if (m.removed) return 'Message deleted';
        if (m.kind === 'text') return m.body;
        if (m.kind === 'call') return m.meta.answered ? `Call · ${this.length(m.meta.seconds)}` : m.by === this.me ? 'Call not answered' : `Missed call from ${this.name(m.by)}`;
        const who = this.name(m.by);
        const whom = (m.meta?.users ?? []).map((id) => (id === this.me ? 'you' : this.name(id))).join(', ');
        return { created: `${who} created the group`, renamed: `${who} named the group “${m.meta?.name}”`, added: `${who} added ${whom}`, removed: `${who} removed ${whom}`, left: `${who} left` }[m.meta?.what] ?? '';
    },
    preview(c) { return c.last ? (c.last.kind === 'text' && (c.group || c.last.by === this.me) ? `${this.name(c.last.by)}: ` : '') + this.words(c.last) : ''; },
    length(seconds) {
        const s = Math.max(0, Math.floor(seconds));
        const two = (n) => String(n).padStart(2, '0');
        return s >= 3600 ? `${Math.floor(s / 3600)}:${two(Math.floor(s / 60) % 60)}:${two(s % 60)}` : `${Math.floor(s / 60)}:${two(s % 60)}`;
    },
    clock(at) { return new Date(at).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }); },
    day(at) {
        const d = new Date(at).toDateString();
        if (d === new Date().toDateString()) return 'Today';
        if (d === new Date(Date.now() - 86400000).toDateString()) return 'Yesterday';
        return new Date(at).toLocaleDateString([], { day: 'numeric', month: 'short', year: 'numeric' });
    },
    when(at) { return !at ? '' : this.day(at) === 'Today' ? this.clock(at) : this.day(at); },
    /** Text and web addresses, apart; every part is shown as text. */
    parts(body) {
        return (body ?? '').split(/(https?:\/\/[^\s<>"']+)/g).filter((t) => t !== '').map((text) => ({ text, url: /^https?:\/\//.test(text) ? text : null }));
    },

    /* ---------------------------------------------------------------- an administrator reading conversations */

    async startReview() {
        const r = this.review;
        const begun = await this.attempt(() => this.api('POST', 'review', { user: r.person.id, reason: r.reason }));
        if (!begun || this.review !== r) return;
        this.people = { ...this.people, ...begun.people, [r.person.id]: r.person };
        Object.assign(this.review, { id: begun.review, conversations: begun.conversations, open: null });
    },
    reviewTitle(c) { return c.group ? c.name : this.name(c.with); },
    async readReview(conversation, before = null) {
        const page = await this.attempt(() => this.api('GET', `review/${this.review.id}/${conversation.id}${before ? `?before=${before}` : ''}`));
        if (!page || !this.review) return;
        this.people = { ...this.people, ...page.people };
        this.review.open = { ...conversation, more: page.more, messages: before ? [...page.messages, ...this.review.open.messages] : page.messages };
    },
    beginReview() {
        this.clearSearch();
        this.picker = null;
        this.closeThread();
        this.review = { person: null, reason: '', id: null, conversations: [], open: null };
    },
    endReview() { this.review = null; this.problem = ''; this.clearSearch(); },

    /* ---------------------------------------------------------------- conversations */

    toggle() {
        this.open = !this.open;
        if (this.open) { this.nextHere = 0; this.lookWhoIsOnline(); this.markRead(); this.sync(); }
    },
    reading(id) { return this.open && this.threadId === id && !document.hidden && document.hasFocus(); },

    async show(id) {
        this.open = true;
        this.toast = null;
        this.problem = '';
        this.picker = null;
        this.review = null;
        this.managing = false;
        this.clearSearch();
        if (this.threadId !== id) { this.threadId = id; this.thread = null; this.draft = ''; }
        await this.refresh();
        this.lookWhoIsOnline();
        document.getElementById('pos-chat-draft')?.focus();
    },
    closeThread() {
        this.threadId = null;
        this.thread = null;
        this.managing = false;
        this.stamp = null;
    },
    showThread(open) {
        const before = this.thread?.id === open.id ? this.thread : null;
        const first = open.messages[0]?.id;
        // Older pages already read stay, as long as they join up with the latest one.
        const older = before && before.messages.some((m) => m.id === first) ? before.messages.filter((m) => m.id < first) : [];
        const last = (list) => list[list.length - 1]?.id;
        const grew = last(open.messages) !== last(before?.messages ?? []);
        const box = document.getElementById('pos-chat-messages');
        const atEnd = !before || !box || box.scrollHeight - box.scrollTop - box.clientHeight < 80 || open.messages[open.messages.length - 1]?.by === this.me;
        this.thread = { ...open, messages: [...older, ...open.messages], more: older.length ? before.more : open.more };
        if (grew && atEnd) this.toEnd();
        this.markRead();
    },
    toEnd() {
        requestAnimationFrame(() => requestAnimationFrame(() => { const box = document.getElementById('pos-chat-messages'); if (box) box.scrollTop = box.scrollHeight; }));
    },
    markRead() {
        const c = this.conversation(this.threadId);
        const last = this.thread?.messages[this.thread.messages.length - 1]?.id;
        if (!c || !last || !c.unread || !this.reading(c.id) || this.readUpTo === last) return;
        this.readUpTo = last;
        this.api('POST', `conversations/${c.id}/read`, { message: last }).then(() => { c.unread = 0; }).catch(() => { this.readUpTo = null; });
    },
    async older() {
        if (!this.thread?.more || this.loadingOlder) return;
        this.loadingOlder = true;
        const thread = this.thread;
        await this.attempt(async () => {
            const page = await this.api('GET', `conversations/${thread.id}/messages?before=${thread.messages[0].id}`);
            if (this.thread?.id !== thread.id) return;
            this.people = { ...this.people, ...page.people };
            const box = document.getElementById('pos-chat-messages');
            const fromEnd = box.scrollHeight - box.scrollTop;
            this.thread = { ...this.thread, messages: [...page.messages, ...this.thread.messages], more: page.more };
            requestAnimationFrame(() => { box.scrollTop = box.scrollHeight - fromEnd; });
        });
        this.loadingOlder = false;
    },
    async send() {
        const id = this.threadId;
        const body = this.draft;
        if (!body.trim() || this.sending) return;
        this.sending = true;
        const sent = await this.attempt(() => this.api('POST', `conversations/${id}/messages`, { body }));
        this.sending = false;
        if (!sent) return;
        if (this.threadId === id) {
            this.draft = '';
            if (this.thread && !this.thread.messages.some((m) => m.id === sent.message.id)) { this.thread.messages.push(sent.message); this.toEnd(); }
        }
        this.sync();
    },
    async takeBack(id) {
        if (window.confirm('Delete this message for everyone?')) { await this.attempt(() => this.api('DELETE', `messages/${id}`)); this.sync(); }
    },
    seen(m) {
        const c = this.conversation(this.threadId);
        return !!c && !c.group && m.by === this.me && m.kind === 'text' && !m.removed && c.seen >= m.id && !this.thread.messages.some((n) => n.id > m.id && n.by === this.me && n.kind === 'text' && !n.removed && c.seen >= n.id);
    },

    /* ---------------------------------------------------------------- finding people */

    search() {
        clearTimeout(this.searchTimer);
        const term = this.term.trim();
        if (term.length < 2) { this.results = null; return; }
        this.searchTimer = setTimeout(async () => {
            const found = await this.attempt(() => this.api('GET', `people?q=${encodeURIComponent(term)}${this.review ? '&former=1' : ''}`));
            if (!found || this.term.trim() !== term) return;
            this.results = found.people;
            this.online = [...new Set([...this.online, ...found.online])];
        }, 200);
    },
    clearSearch() { this.term = ''; this.results = null; },
    async write(person) {
        const r = await this.attempt(() => this.api('POST', 'direct', { user: person.id }));
        if (r) await this.show(r.conversation);
        return r?.conversation;
    },
    pick(mode) {
        this.picker = { mode, name: '', chosen: [] };
        this.review = null;
        if (this.mayCreateGroup) this.attempt(async () => { this.teams = (await this.api('GET', 'teams')).teams; });
        this.open = true;
        this.managing = false;
        this.problem = '';
        this.clearSearch();
    },
    choose(person) {
        const has = this.picker.chosen.some((p) => p.id === person.id);
        this.picker.chosen = has ? this.picker.chosen.filter((p) => p.id !== person.id) : [...this.picker.chosen, person];
    },
    async chooseTeam(id) {
        const picker = this.picker;
        const found = await this.attempt(() => this.api('GET', `teams/${id}`));
        if (!found || this.picker !== picker) return;
        const has = new Set(picker.chosen.map((p) => p.id));
        picker.chosen = [...picker.chosen, ...found.people.filter((p) => !has.has(p.id))];
    },
    chosen(person) { return this.picker?.chosen.some((p) => p.id === person.id); },
    async finishPicking() {
        const { mode, name, chosen } = this.picker;
        const users = chosen.map((p) => p.id);
        if (!users.length) return;
        const done = await this.attempt(() => ({
            group: () => this.api('POST', 'groups', { name, users }),
            members: () => this.api('POST', `conversations/${this.threadId}/members`, { users }),
            call: () => this.api('POST', `calls/${this.callId}/invite`, { users }),
        })[mode]());
        if (!done) return;
        this.picker = null;
        this.clearSearch();
        if (mode === 'group') this.show(done.conversation); else this.refresh();
    },
    async rename() {
        const name = window.prompt('Group name', this.title(this.conversation(this.threadId)));
        if (name) { await this.attempt(() => this.api('PATCH', `conversations/${this.threadId}`, { name })); this.sync(); }
    },
    async remove(userId) {
        if (!window.confirm(userId === this.me ? 'Leave this group?' : `Remove ${this.name(userId)} from this group?`)) return;
        await this.attempt(() => this.api('DELETE', `conversations/${this.threadId}/members/${userId}`));
        this.refresh();
    },

    /* ---------------------------------------------------------------- calls */

    call() { return this.calls.find((c) => c.id === this.callId); },
    ringing() { return this.calls.filter((c) => c.status === 'ringing' && c.until > Date.now() && c.id !== this.callId); },
    joinable(conversationId) { return this.calls.find((c) => c.conversation === conversationId && c.id !== this.callId); },
    /** How many others are in the call. */
    inCall(call) { return this.media ? Object.keys(this.there).length : this.others(call, 'joined').length; },
    /** Everyone the call concerns: speaking first, then in the call, then the rest. */
    callPeople() {
        const listed = this.call()?.people ?? [];
        const all = [...listed, ...Object.keys(this.there).map(Number).filter((id) => !listed.some((p) => p.id === id)).map((id) => ({ id, status: 'joined' }))];
        const rank = (p) => (this.there[p.id]?.speaking ? 0 : p.id === this.me ? 1 : this.there[p.id] || (!this.media && p.status === 'joined') ? 2 : 3);
        return all.sort((a, b) => rank(a) - rank(b));
    },
    others(call, status) { return (call?.people ?? []).filter((p) => p.id !== this.me && p.status === status); },
    callTitle(call) {
        if (!call) return '';
        if (call.group) return call.name;
        const others = call.people.filter((p) => p.id !== this.me && ['joined', 'ringing'].includes(p.status));
        return (others.length ? others : call.people.filter((p) => p.id !== this.me)).map((p) => this.name(p.id)).join(', ');
    },
    callState(call) {
        if (!call) return '';
        const others = this.inCall(call);
        if (others) return [others > 1 ? `${others + 1} people` : '', this.length((this.now - new Date(call.answered_at ?? this.now)) / 1000)].filter(Boolean).join(' · ');
        return this.others(call, 'ringing').length ? 'Ringing…' : 'Waiting…';
    },
    personState(p) {
        const there = this.media ? this.there[p.id] : null;
        if (there) return there.speaking ? 'Speaking' : there.muted ? 'Muted' : 'In the call';
        if (p.status !== 'joined') return { ringing: 'Ringing…', declined: 'Declined', missed: 'No answer', left: 'Left' }[p.status];
        if (p.id === this.me) return this.muted ? 'Muted' : 'In the call';
        return { failed: 'Cannot connect', connected: p.muted ? 'Muted' : 'In the call' }[this.links[p.id]] ?? 'Connecting…';
    },

    async callPerson(person) {
        const id = await this.write(person);
        if (id) await this.enter(`conversations/${id}/call`);
    },
    ring(conversationId) { return this.enter(`conversations/${conversationId}/call`); },
    join(callId) { return this.enter(`calls/${callId}/join`); },
    async decline(callId) {
        this.calls = this.calls.filter((c) => c.id !== callId);
        this.announceCalls();
        await this.attempt(() => this.api('POST', `calls/${callId}/decline`));
        this.sync();
    },

    async enter(path) {
        if (this.entering) return;
        this.entering = true;
        const entered = await this.attempt(async () => {
            const track = await this.listenToMe();
            this.disconnect();
            this.callId = null;
            this.enteredAt = Infinity;
            microphone = track;
            return this.api('POST', path, { session });
        });
        this.entering = false;
        this.enteredAt = Date.now();
        if (!entered) { this.open = true; if (!this.callId) this.drop(); return; }
        routes = entered.routes;
        this.callId = entered.call.id;
        this.muted = this.others(entered.call, 'joined').length >= CROWD;
        this.media = !!entered.media;
        this.calls = [...this.calls.filter((c) => c.id !== entered.call.id), { ...entered.call, until: 0 }];
        this.announceCalls();
        this.nextHere = 0;
        if (this.media) this.walkIn(entered.media);
        else this.others(entered.call, 'joined').forEach((p) => this.offer(this.connect(p.id, p.session, true)));
        this.refresh();
    },

    async walkIn(media) {
        const call = this.callId;
        const mine = () => this.callId === call;
        const { openRoom } = await import('./chat-room.js');
        try {
            const opened = await openRoom(media, microphone, this.muted, this.me, {
                there: (people) => { if (mine()) { this.there = people; this.retries = 0; } },
                muteMe: () => { if (mine() && !this.muted) this.mute(); },
                lost: (removed) => { if (!mine()) return; if (removed) this.drop(); else this.walkBack(call); },
            });
            if (!mine()) { opened.close(); return; }
            room = opened;
            room.mute(this.muted);
        } catch (e) {
            console.warn('Call: call server', e);
            if (mine()) this.walkBack(call);
        }
    },
    /** The connection broke for good: a few fresh tries, then the person is told. */
    walkBack(call) {
        this.there = {};
        this.retries = (this.retries ?? 0) + 1;
        if (this.retries > 3) {
            this.retries = 0;
            this.hangUp();
            this.open = true;
            this.problem = 'The call could not be connected. Try again.';
            return;
        }
        setTimeout(() => { if (this.callId === call) this.join(call); }, 1000 * this.retries);
    },

    async listenToMe() {
        if (!navigator.mediaDevices?.getUserMedia || !window.RTCPeerConnection) throw new Error('Calls need a secure (https) address and a current browser.');
        try {
            const stream = await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true } });
            return stream.getAudioTracks()[0];
        } catch (e) {
            throw new Error(e.name === 'NotFoundError' ? 'No microphone was found.' : 'Allow the microphone for this site to make calls.');
        }
    },

    connect(id, other, offerer) {
        const pc = new RTCPeerConnection({ iceServers: routes });
        const peer = { id, session: other, offerer, pc, early: [], work: Promise.resolve(), tries: 0, sound: new Audio() };
        peers.set(id, peer);
        this.links = { ...this.links, [id]: 'connecting' };
        peer.sound.autoplay = true;
        const stream = new MediaStream([microphone]);
        pc.addTrack(microphone, stream);
        pc.ontrack = (e) => { peer.sound.srcObject = e.streams[0] ?? new MediaStream([e.track]); peer.sound.play().catch(() => {}); };
        pc.onicecandidate = (e) => { if (e.candidate) this.say(peer, 'ice', e.candidate.toJSON()); };
        pc.onconnectionstatechange = () => {
            if (peers.get(id) !== peer) return;
            if (pc.connectionState === 'connected') { peer.tries = 0; this.links = { ...this.links, [id]: 'connected' }; }
            if (pc.connectionState === 'disconnected') this.links = { ...this.links, [id]: 'connecting' };
            if (pc.connectionState === 'failed') {
                this.links = { ...this.links, [id]: 'failed' };
                // The network changed, or no way was found: the side that offered looks for another.
                if (offerer && peer.tries++ < 5) setTimeout(() => { if (peers.get(id) === peer) this.offer(peer, true); }, 1000 * peer.tries);
            }
        };
        return peer;
    },
    offer(peer, again = false) {
        peer.work = peer.work.then(async () => {
            await peer.pc.setLocalDescription(await peer.pc.createOffer({ iceRestart: again }));
            this.say(peer, 'offer', { type: 'offer', sdp: peer.pc.localDescription.sdp });
        }).catch((e) => console.warn('Call: offer', e));
    },
    hear(signal) {
        received.push(signal.id);
        if (handled.has(signal.id) || signal.call !== this.callId) return;
        handled.add(signal.id);
        let peer = peers.get(signal.from);
        if (peer?.session !== signal.session) {
            if (signal.kind !== 'offer') return;
            this.cut(signal.from);
            peer = this.connect(signal.from, signal.session, false);
        }
        peer.work = peer.work.then(async () => {
            if (signal.kind === 'ice') {
                if (peer.pc.remoteDescription) await peer.pc.addIceCandidate(signal.payload); else peer.early.push(signal.payload);
                return;
            }
            await peer.pc.setRemoteDescription(signal.payload);
            for (const candidate of peer.early.splice(0)) await peer.pc.addIceCandidate(candidate);
            if (signal.kind === 'offer') {
                await peer.pc.setLocalDescription(await peer.pc.createAnswer());
                this.say(peer, 'answer', { type: 'answer', sdp: peer.pc.localDescription.sdp });
            }
        }).catch((e) => console.warn('Call: signal', e));
    },
    /** Sent together, a moment later: a browser finds its routes in a burst. */
    say(peer, kind, payload) {
        outbox.push({ to: peer.id, session: peer.session, kind, payload });
        outboxTimer ??= setTimeout(() => this.flush(), kind === 'ice' ? 120 : 0);
    },
    async flush(tries = 0) {
        outboxTimer = null;
        const signals = outbox.splice(0, 50);
        const call = this.callId;
        if (!signals.length || !call) return;
        if (outbox.length) outboxTimer = setTimeout(() => this.flush(), 0);
        try {
            await this.api('POST', `calls/${call}/signal`, { session, signals });
        } catch (e) {
            if (tries < 4 && e.status !== 422) setTimeout(() => { if (this.callId === call) { outbox.unshift(...signals); this.flush(tries + 1); } }, 1000);
        }
    },

    /** Keeps the connections in step with who is in the call. */
    follow() {
        if (!this.callId) return;
        const call = this.call();
        const mine = call?.people.find((p) => p.id === this.me);
        if (mine?.status !== 'joined' || mine.session !== session) { this.drop(); return; }
        const there = Object.fromEntries(this.others(call, 'joined').map((p) => [p.id, p.session]));
        [...peers.values()].filter((p) => there[p.id] !== p.session).forEach((p) => this.cut(p.id));
    },
    cut(id) {
        const peer = peers.get(id);
        if (!peer) return;
        peers.delete(id);
        peer.pc.close();
        peer.sound.srcObject = null;
        const { [id]: gone, ...rest } = this.links;
        this.links = rest;
    },
    disconnect() {
        [...peers.keys()].forEach((id) => this.cut(id));
        room?.close();
        room = null;
        this.there = {};
        microphone?.stop();
        microphone = null;
        outbox = [];
    },
    /** This tab is out of the call. */
    drop() {
        this.disconnect();
        this.callId = null;
        this.media = false;
        this.muted = false;
        this.showCall = false;
        if (this.picker?.mode === 'call') this.picker = null;
    },
    async hangUp() {
        const id = this.callId;
        this.drop();
        this.calls = this.calls.filter((c) => c.id !== id);
        await this.api('POST', `calls/${id}/leave`, { session }).catch(() => {});
        this.sync();
    },
    mute() {
        this.muted = !this.muted;
        if (this.media) { room?.mute(this.muted); return; }
        if (microphone) microphone.enabled = !this.muted;
        this.api('POST', `calls/${this.callId}/mute`, { session, muted: this.muted }).catch(() => {});
    },
    muteEveryone() { return this.attempt(() => this.api('POST', `calls/${this.callId}/mute-everyone`)); },
    async ringAgain(userId) {
        await this.attempt(() => this.api('POST', `calls/${this.callId}/invite`, { users: [userId] }));
        this.sync();
    },
};

const register = () => { if (window.Alpine && !window.Alpine.store('chat')) window.Alpine.store('chat', chat); };
if (window.Alpine) register();
document.addEventListener('alpine:init', register);
