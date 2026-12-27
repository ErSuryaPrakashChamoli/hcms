<?php

namespace App\Domain\Chat\Services;

use App\Domain\Chat\ChatRefused;
use App\Domain\Chat\Models\ChatCall;
use App\Domain\Chat\Models\ChatCallParticipant as Participant;
use App\Domain\Chat\Models\ChatCallSignal;
use App\Domain\Chat\Models\ChatConversation;
use App\Domain\Identity\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Voice calls. HumIQ rings people and says who is in the call. The sound goes through our own call server (CallServer), which
 * holds hundreds of people. Where none is set up the browsers talk to each other directly: everyone is then connected to
 * everyone else, a call holds a few (humiq.chat.call_max), and HumIQ passes on what two browsers need to connect. Nothing is
 * recorded.
 *
 * - Whoever joins calls out to the people already in: with joins taken one at a time (the call's row is held), each pair has
 *   exactly one side that offers.
 * - A person is in a call from one browser tab (`session`); joining from another tab moves the call there.
 * - A call ends when one person is left and nobody is still being rung.
 */
final class Calls
{
    /** Someone in a call whose browser has been silent this long is out of it (closed laptop, lost connection). */
    public const SILENT_SECONDS = 45;

    private const OVER = 'This call has ended.';

    public function __construct(private readonly Conversations $conversations, private readonly ChatDirectory $directory, private readonly ChatSignal $signal, private readonly CallServer $server) {}

    /** Rings everyone in the conversation, or joins the call already going on there. */
    public function start(User $me, int $conversationId, string $session): ChatCall
    {
        $conversation = $this->conversations->membership($me, $conversationId)->conversation;
        $reachable = array_values(array_diff($this->directory->reachable($this->conversations->memberIds($conversation)), [(int) $me->getKey()]));
        if ($reachable === []) {
            throw new ChatRefused('There is nobody to call here.');
        }

        $call = DB::transaction(function () use ($me, $conversationId, $session, $reachable) {
            ChatConversation::query()->lockForUpdate()->findOrFail($conversationId);
            $open = ChatCall::query()->where('conversation_id', $conversationId)->whereNull('ended_at')->latest('id')->lockForUpdate()->first();
            if ($open !== null && $this->settle($open)) {
                return $this->enter($me, $open, $session);
            }
            $call = ChatCall::query()->create(['conversation_id' => $conversationId, 'started_by' => $me->getKey()]);
            $this->ring($call, $me, $reachable);

            return $this->enter($me, $call, $session);
        });
        $this->leaveOthers($me, $call);

        return $call;
    }

    public function join(User $me, int $callId, string $session): ChatCall
    {
        $call = $this->hold($callId, function (ChatCall $call) use ($me, $session) {
            $this->assertMine($me, $call);
            if (! $this->settle($call)) {
                // Returned, not thrown: what was just settled stays settled.
                return null;
            }

            return $this->enter($me, $call, $session);
        }) ?? throw new ChatRefused(self::OVER);
        $this->leaveOthers($me, $call);

        return $call;
    }

    public function decline(User $me, int $callId): void
    {
        $this->hold($callId, function (ChatCall $call) use ($me) {
            $this->people($call)->where('user_id', $me->getKey())->where('status', Participant::RINGING)->update(['status' => Participant::DECLINED]);
            $this->tell($call, [(int) $me->getKey()]);
            $this->settle($call);
        });
    }

    /** Leaves from this tab; a call moved to another tab goes on there. */
    public function leave(User $me, int $callId, string $session): void
    {
        $this->hold($callId, function (ChatCall $call) use ($me, $session) {
            $left = $this->people($call)->where('user_id', $me->getKey())->where('status', Participant::JOINED)->where('session', $session)->update(['status' => Participant::LEFT]);
            if ($left > 0) {
                $this->server->remove($call, (int) $me->getKey(), $session);
                $this->tell($call, [(int) $me->getKey()]);
                $this->settle($call);
            }
        });
    }

    /**
     * Brings more colleagues into the call, or rings again those who did not answer. They join the call only, not the
     * conversation it started from.
     *
     * @param  list<int>  $userIds
     */
    public function invite(User $me, int $callId, array $userIds): void
    {
        $reachable = $this->directory->reachable($userIds);
        $this->hold($callId, function (ChatCall $call) use ($me, $reachable) {
            if ($call->ended_at !== null || ! $this->people($call)->where('user_id', $me->getKey())->where('status', Participant::JOINED)->exists()) {
                throw new ChatRefused('Join the call first.');
            }
            $busy = $this->people($call)->whereIn('status', [Participant::JOINED, Participant::RINGING])->pluck('user_id')->map(fn ($id) => (int) $id)->all();
            $new = array_values(array_diff($reachable, $busy));
            if ($new === []) {
                throw new ChatRefused('They are already being called.');
            }
            if (count($busy) + count($new) > $this->limit() && ! $this->groupCall($call)) {
                throw new ChatRefused($this->fullMessage());
            }
            $this->ring($call, $me, $new);
            $this->tell($call, [(int) $me->getKey(), ...$new]);
        });
    }

    public function mute(User $me, int $callId, string $session, bool $muted): void
    {
        $call = ChatCall::query()->whereNull('ended_at')->find($callId);
        if ($call !== null && $this->people($call)->where('user_id', $me->getKey())->where('session', $session)->where('status', Participant::JOINED)->update(['muted' => $muted]) > 0) {
            $this->tell($call, [(int) $me->getKey()]);
        }
    }

    /** Whoever started the call mutes everyone else, who can unmute themselves. */
    public function muteEveryone(User $me, int $callId): void
    {
        $call = ChatCall::query()->whereNull('ended_at')->where('started_by', $me->getKey())->find($callId) ?? throw new ChatRefused('Only whoever started the call can do this.');
        $this->server->muteEveryone($call, $me);
    }

    /**
     * Passes on what one browser tells another, only between two people in the same call and to the tab each is in it with.
     *
     * @param  list<array{to: int, session: string, kind: string, payload: array<string, mixed>}>  $signals
     */
    public function pass(User $me, int $callId, string $session, array $signals): void
    {
        $call = ChatCall::query()->whereNull('ended_at')->find($callId);
        $sessions = $call === null ? collect() : $this->people($call)->where('status', Participant::JOINED)->pluck('session', 'user_id');
        if ($call === null || $sessions->get((int) $me->getKey()) !== $session) {
            throw new ChatRefused('You are not in this call.');
        }
        $to = [];
        foreach ($signals as $signal) {
            if ($signal['to'] !== (int) $me->getKey() && $sessions->get($signal['to']) === $signal['session']) {
                ChatCallSignal::query()->create(['call_id' => $call->getKey(), 'from_user_id' => $me->getKey(), 'to_user_id' => $signal['to'],
                    'from_session' => $session, 'to_session' => $signal['session'], 'kind' => $signal['kind'], 'payload' => $signal['payload']]);
                $to[] = $signal['to'];
            }
        }
        $this->signal->changed($to);
    }

    /** @return Collection<int, ChatCallSignal> what waits for this tab, in the order it was said */
    public function waitingFor(User $me, string $session): Collection
    {
        return ChatCallSignal::query()->where('to_user_id', $me->getKey())->where('to_session', $session)->orderBy('id')->limit(200)->get();
    }

    /** @param  list<int>  $signalIds */
    public function received(User $me, string $session, array $signalIds): void
    {
        if ($signalIds !== []) {
            ChatCallSignal::query()->whereKey($signalIds)->where('to_user_id', $me->getKey())->where('to_session', $session)->delete();
        }
    }

    /** The tab is still in the call; also the moment unanswered rings and silent people are settled. */
    public function heartbeat(User $me, int $callId, string $session): void
    {
        Participant::query()->where('call_id', $callId)->where('user_id', $me->getKey())->where('session', $session)->where('status', Participant::JOINED)->update(['seen_at' => now()]);
        // One of a few hundred browsers is enough to settle the call.
        if (Cache::add("chat:settled:{$callId}", 1, 3)) {
            $this->hold($callId, fn (ChatCall $call) => $this->settle($call));
        }
    }

    /** Calls nobody's browser is minding any more (humiq:chat:tidy). */
    public function tidy(): int
    {
        $ended = 0;
        foreach (ChatCall::query()->whereNull('ended_at')->pluck('id') as $id) {
            $ended += $this->hold((int) $id, fn (ChatCall $call) => $this->settle($call)) ? 0 : 1;
        }

        return $ended;
    }

    /** @return Collection<int, ChatCall> calls going on that this person is in, is asked into, or could join from a conversation */
    public function openFor(User $me): Collection
    {
        return ChatCall::query()->whereNull('ended_at')->with(['participants', 'conversation'])
            ->where(fn (Builder $q) => $q->whereHas('participants', fn (Builder $p) => $p->where('user_id', $me->getKey()))
                ->orWhereHas('conversation.members', fn (Builder $m) => $m->where('user_id', $me->getKey())))
            ->orderBy('id')->get();
    }

    /**
     * How browsers find a way to each other. On one office network they need nothing. Over the internet they go through our
     * own relay (coturn), with a password that works for a day and for this person only.
     *
     * @return list<array<string, mixed>>
     */
    public function routes(User $me): array
    {
        $urls = array_values(array_filter(array_map('trim', explode(',', (string) config('humiq.chat.relay.urls')))));
        $secret = (string) config('humiq.chat.relay.secret');
        if ($urls === [] || $secret === '') {
            return [];
        }
        $username = now()->addDay()->timestamp.':'.$me->getKey();

        return [['urls' => $urls, 'username' => $username, 'credential' => base64_encode(hash_hmac('sha1', $username, $secret, true))]];
    }

    private function enter(User $me, ChatCall $call, string $session): ChatCall
    {
        $inside = $this->people($call)->where('status', Participant::JOINED)->where('user_id', '!=', $me->getKey())->count();
        if ($inside >= $this->limit()) {
            throw new ChatRefused($this->fullMessage());
        }
        $before = $this->people($call)->where('user_id', $me->getKey())->where('status', Participant::JOINED)->value('session');
        if ($before !== null && $before !== $session) {
            $this->server->remove($call, (int) $me->getKey(), $before);
        }
        Participant::query()->updateOrCreate(['call_id' => $call->getKey(), 'user_id' => $me->getKey()],
            ['status' => Participant::JOINED, 'session' => $session, 'muted' => false, 'joined_at' => now(), 'seen_at' => now()]);
        if ($inside > 0 && $call->answered_at === null) {
            $call->update(['answered_at' => now()]);
        }
        $this->tell($call, array_filter([(int) $me->getKey(), $inside === 1 ? (int) $call->started_by : 0]));

        return $call->load(['participants', 'conversation']);
    }

    /** @param  list<int>  $userIds */
    private function ring(ChatCall $call, User $by, array $userIds): void
    {
        // All at once: a few hundred people must not wait for each other's row to be written.
        Participant::query()->upsert(array_map(fn (int $id) => ['tenant_id' => $call->tenant_id, 'call_id' => $call->getKey(), 'user_id' => $id, 'status' => Participant::RINGING,
            'invited_by' => $by->getKey(), 'session' => null, 'muted' => false, 'rung_at' => now()], $userIds), ['call_id', 'user_id'], ['status', 'invited_by', 'session', 'rung_at']);
        $conversation = $call->conversation()->firstOrFail();
        $this->signal->ringing($userIds, ['id' => (int) $call->getKey(), 'conversation' => (int) $conversation->getKey(), 'group' => $conversation->isGroup(), 'name' => $conversation->name,
            'by' => (int) $by->getKey(), 'from' => $this->directory->people([(int) $by->getKey()])[(int) $by->getKey()] ?? null, 'rings_for' => (int) config('humiq.chat.ring_seconds')]);
    }

    /** Settles who rang out or went silent, and ends the call when it is over. Whether it goes on. The caller holds the call. */
    private function settle(ChatCall $call): bool
    {
        if ($call->ended_at !== null) {
            return false;
        }
        $missed = $this->people($call)->where('status', Participant::RINGING)->where('rung_at', '<', now()->subSeconds((int) config('humiq.chat.ring_seconds')))->pluck('user_id', 'id');
        $silent = $this->people($call)->where('status', Participant::JOINED)->where('seen_at', '<', now()->subSeconds(self::SILENT_SECONDS))->get();
        if ($missed->isNotEmpty() || $silent->isNotEmpty()) {
            $this->people($call)->whereKey($missed->keys())->update(['status' => Participant::MISSED]);
            $this->people($call)->whereKey($silent->modelKeys())->update(['status' => Participant::LEFT]);
            $silent->each(fn (Participant $p) => $this->server->remove($call, (int) $p->user_id, $p->session));
            $this->tell($call, [...$missed->values(), ...$silent->pluck('user_id')]);
        }
        $joined = $this->people($call)->where('status', Participant::JOINED)->count();
        if ($joined > 1 || ($joined === 1 && $this->people($call)->where('status', Participant::RINGING)->exists())) {
            return true;
        }
        $this->end($call);

        return false;
    }

    private function end(ChatCall $call): void
    {
        $this->tell($call);
        $this->people($call)->where('status', Participant::RINGING)->update(['status' => Participant::MISSED]);
        $this->people($call)->where('status', Participant::JOINED)->update(['status' => Participant::LEFT]);
        $call->update(['ended_at' => now()]);
        $this->server->close($call);
        ChatCallSignal::query()->where('call_id', $call->getKey())->delete();

        $talked = $this->people($call)->whereNotNull('joined_at')->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $declined = $this->people($call)->where('status', Participant::DECLINED)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        // Someone who took the call, or turned it down, has nothing new to read; whoever missed it does.
        $this->conversations->write($call->conversation()->firstOrFail(), User::query()->find($call->started_by), 'call', null, [
            'answered' => $call->answered_at !== null,
            'seconds' => $call->answered_at === null ? 0 : (int) $call->answered_at->diffInSeconds($call->ended_at, true),
            'people' => count($talked),
        ], [...$talked, ...$declined]);
    }

    /**
     * Runs with the call held. The conversation's row is always taken first (start() has only that one), so two people
     * acting on the same call wait for each other instead of deadlocking.
     *
     * @template T
     *
     * @param  Closure(ChatCall): T  $do
     * @return T
     */
    private function hold(int $callId, Closure $do): mixed
    {
        // Outside the transaction: a plain read inside it would fix what the transaction sees before the rows are held.
        $conversationId = ChatCall::query()->whereKey($callId)->value('conversation_id') ?? throw new ChatRefused(self::OVER);

        return DB::transaction(function () use ($callId, $conversationId, $do) {
            ChatConversation::query()->lockForUpdate()->findOrFail($conversationId);

            return $do(ChatCall::query()->lockForUpdate()->findOrFail($callId));
        });
    }

    /** One call at a time: joining one leaves any other. */
    private function leaveOthers(User $me, ChatCall $joined): void
    {
        foreach (Participant::query()->where('user_id', $me->getKey())->where('status', Participant::JOINED)->where('call_id', '!=', $joined->getKey())->get() as $elsewhere) {
            $this->leave($me, (int) $elsewhere->call_id, (string) $elsewhere->session);
        }
    }

    private function assertMine(User $me, ChatCall $call): void
    {
        if (! $this->people($call)->where('user_id', $me->getKey())->exists()) {
            $this->conversations->membership($me, (int) $call->conversation_id);
        }
    }

    private function groupCall(ChatCall $call): bool
    {
        return (bool) $call->conversation()->first()?->isGroup();
    }

    /** @return Builder<Participant> */
    private function people(ChatCall $call): Builder
    {
        return Participant::query()->where('call_id', $call->getKey());
    }

    /**
     * Everyone the call concerns; in a crowded one only those it happened to. The others see who is there from the call server,
     * and a few hundred joins do not each make a few hundred browsers ask.
     *
     * @param  list<int>|null  $touched
     */
    private function tell(ChatCall $call, ?array $touched = null): void
    {
        if ($touched !== null && CallServer::enabled() && $this->people($call)->count() > ChatSignal::CROWD) {
            $this->signal->changed($touched);

            return;
        }
        $this->signal->changed([...$this->people($call)->pluck('user_id'), ...$this->conversations->memberIds($call->conversation()->firstOrFail())]);
    }

    private function fullMessage(): string
    {
        return 'This call is full: '.$this->limit().' people at most.';
    }

    private function limit(): int
    {
        return (int) config(CallServer::enabled() ? 'humiq.chat.media.call_max' : 'humiq.chat.call_max');
    }
}
