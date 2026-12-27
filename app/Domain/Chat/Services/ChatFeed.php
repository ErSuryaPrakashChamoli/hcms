<?php

namespace App\Domain\Chat\Services;

use App\Domain\Chat\Models\ChatCall;
use App\Domain\Chat\Models\ChatCallParticipant as Participant;
use App\Domain\Chat\Models\ChatMember;
use App\Domain\Chat\Models\ChatMessage;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * What one person's browser shows: their conversations with unread counts, the open conversation's latest page, the calls
 * that concern them, and the names behind it all. The only reader the browser has.
 */
final class ChatFeed
{
    public const CONVERSATIONS = 100;

    /** A browser says it is there about every 45 seconds. */
    private const ONLINE_SECONDS = 110;

    public function __construct(private readonly Calls $calls, private readonly Conversations $conversations, private readonly ChatDirectory $directory, private readonly ChatSignal $signal) {}

    public function online(User $me): void
    {
        Cache::put("chat:online:{$me->getKey()}", 1, self::ONLINE_SECONDS);
    }

    /**
     * @param  iterable<int>  $userIds
     * @return list<int>
     */
    public function onlineAmong(iterable $userIds): array
    {
        $ids = array_values(array_unique([...$userIds]));
        $seen = $ids === [] ? [] : Cache::many(array_map(fn (int $id) => "chat:online:{$id}", $ids));

        return array_values(array_filter($ids, fn (int $id) => ($seen["chat:online:{$id}"] ?? null) !== null));
    }

    /** @return array<string, mixed>|null null: nothing changed since $stamp */
    public function read(User $me, ?string $stamp, ?int $openId, ?string $session): ?array
    {
        $now = $this->signal->stamp((int) $me->getKey());
        if ($stamp === $now) {
            return null;
        }
        $memberships = $this->memberships($me, $openId);
        $unread = $this->unread($me);
        $last = ChatMessage::query()->whereKey($memberships->pluck('conversation.last_message_id')->filter())->get()->keyBy('id');
        $others = ChatMember::query()->whereIn('conversation_id', $memberships->reject(fn (ChatMember $m) => $m->conversation->isGroup())->pluck('conversation_id'))
            ->where('user_id', '!=', $me->getKey())->get()->keyBy('conversation_id');

        $conversations = $memberships->map(fn (ChatMember $m) => [
            'id' => (int) $m->conversation_id,
            'group' => $m->conversation->isGroup(),
            'name' => $m->conversation->name,
            'with' => $m->conversation->isGroup() ? null : (int) ($others->get($m->conversation_id)?->user_id ?? 0),
            'seen' => $m->conversation->isGroup() ? null : (int) ($others->get($m->conversation_id)?->last_read_id ?? 0),
            'unread' => (int) ($unread[$m->conversation_id] ?? 0),
            'last' => ($message = $last->get($m->conversation->last_message_id)) !== null && $message->id > $m->sees_after_id ? $this->message($message) : null,
            'at' => ($m->conversation->last_message_at ?? $m->created_at)?->toIso8601String(),
        ])->values();

        $calls = $this->calls->openFor($me)->map(fn (ChatCall $c) => $this->call($me, $c))->values();
        $open = $this->open($memberships, $openId);
        $signals = $session === null ? [] : $this->calls->waitingFor($me, $session)->map(fn ($s) => [
            'id' => (int) $s->id, 'call' => (int) $s->call_id, 'from' => (int) $s->from_user_id, 'session' => $s->from_session, 'kind' => $s->kind, 'payload' => $s->payload,
        ])->all();

        $named = collect([(int) $me->getKey()])->merge($conversations->pluck('with'))->merge($conversations->pluck('last')->filter()->flatMap(self::namedIn(...)))
            ->merge($calls->flatMap(fn (array $c) => [...array_column($c['people'], 'id'), $c['by']]))
            ->merge($open === null ? [] : [...array_column($open['members'], 'id'), ...collect($open['messages'])->flatMap(self::namedIn(...))])
            ->filter()->unique()->values();

        return ['stamp' => $now, 'conversations' => $conversations->all(), 'open' => $open, 'calls' => $calls->all(), 'signals' => $signals,
            'people' => (object) $this->directory->people($named)];
    }

    /** @return array{id: int, kind: string, by: ?int, body: ?string, meta: ?array<string, mixed>, removed: bool, at: ?string} */
    public function message(ChatMessage $message): array
    {
        return ['id' => (int) $message->id, 'kind' => (string) $message->kind, 'by' => $message->user_id === null ? null : (int) $message->user_id, 'body' => $message->body,
            'meta' => $message->meta, 'removed' => $message->removed_at !== null, 'at' => $message->created_at?->toIso8601String()];
    }

    /** @return array<string, mixed> */
    public function call(User $me, ChatCall $call): array
    {
        $mine = $call->participants->firstWhere('user_id', $me->getKey());
        $left = $mine?->status === Participant::RINGING ? (int) config('humiq.chat.ring_seconds') - (int) $mine->rung_at->diffInSeconds(now(), true) : 0;

        // Someone being rung needs who is calling, not a few hundred names.
        $shown = $mine?->status === Participant::JOINED ? $call->participants : $call->participants->sortBy(fn (Participant $p) => $p->status === Participant::JOINED ? 0 : 1)->take(10);

        return [
            'id' => (int) $call->id, 'mine' => (int) $call->started_by === (int) $me->getKey(), 'conversation' => (int) $call->conversation_id, 'group' => $call->conversation->isGroup(), 'name' => $call->conversation->name,
            'by' => (int) ($mine?->invited_by ?? $call->started_by), 'status' => $mine?->status, 'session' => $mine?->session,
            'rings_for' => max(0, $left), 'answered_at' => $call->answered_at?->toIso8601String(),
            'people' => $shown->map(fn (Participant $p) => ['id' => (int) $p->user_id, 'status' => $p->status, 'session' => $p->session, 'muted' => $p->muted])->values()->all(),
        ];
    }

    /** @return Collection<int, ChatMember> */
    private function memberships(User $me, ?int $openId): Collection
    {
        // A direct conversation nobody has written in yet shows only while it is open.
        return ChatMember::query()->with('conversation')->select('chat_members.*')
            ->join('chat_conversations', 'chat_conversations.id', '=', 'chat_members.conversation_id')
            ->where('chat_members.user_id', $me->getKey())->whereNull('chat_members.left_at')
            ->where(fn ($q) => $q->whereNotNull('chat_conversations.last_message_id')->orWhere('chat_conversations.id', $openId ?? 0))
            ->orderByRaw('case when chat_conversations.id = ? then 0 else 1 end', [$openId ?? 0])
            ->orderByDesc('chat_conversations.last_message_at')->limit(self::CONVERSATIONS)->get()
            ->sortByDesc(fn (ChatMember $m) => ($m->conversation->last_message_at ?? $m->created_at)?->getTimestamp())->values();
    }

    /** @return array<int, int> */
    private function unread(User $me): array
    {
        return ChatMessage::query()->join('chat_members', 'chat_members.conversation_id', '=', 'chat_messages.conversation_id')
            ->where('chat_members.user_id', $me->getKey())->whereNull('chat_members.left_at')
            ->whereColumn('chat_messages.id', '>', 'chat_members.last_read_id')->whereColumn('chat_messages.id', '>', 'chat_members.sees_after_id')
            ->groupBy('chat_messages.conversation_id')->selectRaw('chat_messages.conversation_id as conversation, count(*) as unread')
            ->toBase()->pluck('unread', 'conversation')->map(fn ($n) => (int) $n)->all();
    }

    /**
     * @param  Collection<int, ChatMember>  $memberships
     * @return array{id: int, admin: bool, members: list<array{id: int, admin: bool}>, messages: list<array<string, mixed>>, more: bool}|null
     */
    private function open(Collection $memberships, ?int $openId): ?array
    {
        $member = $openId === null ? null : $memberships->firstWhere('conversation_id', $openId);
        if ($member === null) {
            return null;
        }
        $page = $this->conversations->page($member);

        return ['id' => $openId, 'admin' => (bool) $member->is_admin,
            'members' => $member->conversation->members()->orderBy('id')->get()->map(fn (ChatMember $m) => ['id' => (int) $m->user_id, 'admin' => (bool) $m->is_admin])->all(),
            'messages' => $page->map($this->message(...))->all(), 'more' => $page->count() === Conversations::PAGE];
    }

    /**
     * @param  array<string, mixed>  $message
     * @return list<int>
     */
    public static function namedIn(array $message): array
    {
        return array_values(array_filter([$message['by'], ...((array) ($message['meta']['users'] ?? []))]));
    }
}
