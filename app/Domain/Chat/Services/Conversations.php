<?php

namespace App\Domain\Chat\Services;

use App\Domain\Chat\ChatRefused;
use App\Domain\Chat\Models\ChatConversation;
use App\Domain\Chat\Models\ChatMember;
use App\Domain\Chat\Models\ChatMessage;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Conversations and their messages. Everything starts from the person's own membership: someone who is not a member finds
 * nothing. Writes in a conversation take its row first, so message ids are in the order people see them.
 */
final class Conversations
{
    public const PAGE = 40;

    public function __construct(private readonly ChatDirectory $directory, private readonly ChatAccess $access, private readonly ChatSignal $signal) {}

    /** The person's own membership, or a refusal that does not say whether the conversation exists. */
    public function membership(User $me, int $conversationId): ChatMember
    {
        return ChatMember::query()->with('conversation')->where('conversation_id', $conversationId)->where('user_id', $me->getKey())->whereNull('left_at')->first()
            ?? throw new ChatRefused('You are not in this conversation.');
    }

    public function direct(User $me, int $userId): ChatConversation
    {
        if ($userId === (int) $me->getKey() || $this->directory->reachable([$userId]) === []) {
            throw new ChatRefused('This person cannot be reached here.');
        }
        $pair = [(int) $me->getKey(), $userId];
        sort($pair);
        $key = implode(':', $pair);

        return DB::transaction(function () use ($me, $pair, $key) {
            $conversation = ChatConversation::query()->where('direct_key', $key)->first()
                ?? ChatConversation::query()->createOrFirst(['direct_key' => $key], ['kind' => ChatConversation::DIRECT, 'created_by' => $me->getKey()]);
            foreach ($pair as $id) {
                ChatMember::query()->createOrFirst(['conversation_id' => $conversation->getKey(), 'user_id' => $id]);
            }

            return $conversation;
        });
    }

    /** @param  list<int>  $userIds */
    public function createGroup(User $me, string $name, array $userIds): ChatConversation
    {
        if (! $this->access->mayCreateGroup($me)) {
            throw new ChatRefused('You do not have access to create groups.');
        }
        $name = $this->groupName($name);
        $members = array_values(array_diff($this->directory->reachable($userIds), [(int) $me->getKey()]));
        if ($members === []) {
            throw new ChatRefused('Choose at least one colleague.');
        }
        $this->assertSize(count($members) + 1);

        return DB::transaction(function () use ($me, $name, $members) {
            $group = ChatConversation::query()->create(['kind' => ChatConversation::GROUP, 'name' => $name, 'created_by' => $me->getKey()]);
            foreach ([(int) $me->getKey(), ...$members] as $id) {
                ChatMember::query()->create(['conversation_id' => $group->getKey(), 'user_id' => $id, 'is_admin' => $id === (int) $me->getKey()]);
            }
            $this->write($group, $me, 'note', null, ['what' => 'created']);

            return $group;
        });
    }

    public function rename(User $me, int $conversationId, string $name): void
    {
        $name = $this->groupName($name);
        DB::transaction(function () use ($me, $conversationId, $name) {
            $group = $this->groupIRun($me, $conversationId);
            $group->update(['name' => $name]);
            $this->write($group, $me, 'note', null, ['what' => 'renamed', 'name' => $name]);
        });
    }

    /** @param  list<int>  $userIds */
    public function addMembers(User $me, int $conversationId, array $userIds): void
    {
        $reachable = $this->directory->reachable($userIds);
        DB::transaction(function () use ($me, $conversationId, $reachable) {
            $group = $this->groupIRun($me, $conversationId);
            $already = $group->members()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
            $new = array_values(array_diff($reachable, $already));
            if ($new === []) {
                throw new ChatRefused('They are already in the group.');
            }
            $this->assertSize(count($already) + count($new));
            foreach ($new as $id) {
                ChatMember::query()->updateOrCreate(['conversation_id' => $group->getKey(), 'user_id' => $id],
                    ['left_at' => null, 'is_admin' => false, 'sees_after_id' => (int) $group->last_message_id, 'last_read_id' => (int) $group->last_message_id]);
            }
            $this->write($group, $me, 'note', null, ['what' => 'added', 'users' => $new]);
        });
    }

    /** An administrator of the group takes someone out, or anyone leaves. */
    public function removeMember(User $me, int $conversationId, int $userId): void
    {
        DB::transaction(function () use ($me, $conversationId, $userId) {
            $leaving = $userId === (int) $me->getKey();
            $group = $leaving ? $this->lockedGroup($me, $conversationId) : $this->groupIRun($me, $conversationId);
            $member = $group->members()->where('user_id', $userId)->first() ?? throw new ChatRefused('They are not in the group.');
            $this->write($group, $me, 'note', null, $leaving ? ['what' => 'left'] : ['what' => 'removed', 'users' => [$userId]]);
            $member->update(['left_at' => now(), 'is_admin' => false]);
            // A group is never left without someone to run it.
            if (! $group->members()->where('is_admin', true)->exists()) {
                $group->members()->orderBy('id')->first()?->update(['is_admin' => true]);
            }
        });
    }

    public function send(User $me, int $conversationId, string $body): ChatMessage
    {
        $body = trim(str_replace("\r\n", "\n", $body));
        if ($body === '') {
            throw new ChatRefused('Write a message first.');
        }
        if (mb_strlen($body) > (int) config('humiq.chat.message_max')) {
            throw new ChatRefused('This message is too long.');
        }
        $conversation = $this->membership($me, $conversationId)->conversation;
        if (! $conversation->isGroup() && $this->directory->reachable($this->others($conversation, $me)) === []) {
            throw new ChatRefused('This person can no longer be reached here.');
        }

        return DB::transaction(function () use ($me, $conversationId, $body) {
            $conversation = ChatConversation::query()->lockForUpdate()->findOrFail($conversationId);

            return $this->write($conversation, $me, 'text', $body);
        });
    }

    /** Someone takes back their own message; what it said is gone. */
    public function takeBack(User $me, int $messageId): void
    {
        $message = ChatMessage::query()->whereKey($messageId)->where('user_id', $me->getKey())->where('kind', 'text')->first();
        if ($message === null) {
            throw new ChatRefused('Only your own messages can be deleted.');
        }
        $conversation = $this->membership($me, (int) $message->conversation_id)->conversation;
        $message->update(['body' => null, 'removed_at' => now()]);
        $this->signal->changed($this->memberIds($conversation));
    }

    public function read(User $me, int $conversationId, int $messageId): void
    {
        $member = $this->membership($me, $conversationId);
        $upTo = min($messageId, (int) $member->conversation->last_message_id);
        if ($upTo <= $member->last_read_id) {
            return;
        }
        $member->update(['last_read_id' => $upTo]);
        // The person's other tabs lose the unread count; the other side of a direct conversation sees "Seen".
        $this->signal->changed($member->conversation->isGroup() ? [(int) $me->getKey()] : $this->memberIds($member->conversation));
    }

    /**
     * A page of messages, oldest first, up to (not including) $before.
     *
     * @return Collection<int, ChatMessage>
     */
    public function page(ChatMember $member, ?int $before = null): Collection
    {
        return ChatMessage::query()->where('conversation_id', $member->conversation_id)->where('id', '>', $member->sees_after_id)
            ->when($before !== null, fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')->limit(self::PAGE)->get()->reverse()->values();
    }

    /**
     * Adds to a conversation whose row the caller holds, and tells its members.
     *
     * @param  array<string, mixed>|null  $meta
     * @param  list<int>|null  $readBy  who has it read already (null: its writer)
     */
    public function write(ChatConversation $conversation, ?User $by, string $kind, ?string $body, ?array $meta = null, ?array $readBy = null): ChatMessage
    {
        $message = ChatMessage::query()->create(['conversation_id' => $conversation->getKey(), 'user_id' => $by?->getKey(), 'kind' => $kind, 'body' => $body, 'meta' => $meta]);
        $conversation->update(['last_message_id' => $message->getKey(), 'last_message_at' => $message->created_at]);
        ChatMember::query()->where('conversation_id', $conversation->getKey())->whereIn('user_id', $readBy ?? array_filter([$by?->getKey()]))->update(['last_read_id' => $message->getKey()]);
        $this->signal->changed($this->memberIds($conversation));

        return $message;
    }

    /** @return list<int> */
    public function memberIds(ChatConversation $conversation): array
    {
        return $conversation->members()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return list<int> */
    private function others(ChatConversation $conversation, User $me): array
    {
        return array_values(array_diff($this->memberIds($conversation), [(int) $me->getKey()]));
    }

    private function lockedGroup(User $me, int $conversationId): ChatConversation
    {
        $group = ChatConversation::query()->lockForUpdate()->find($conversationId);
        // Read after the row is held: what another request changed meanwhile counts.
        $this->membership($me, $conversationId);
        if ($group === null || ! $group->isGroup()) {
            throw new ChatRefused('This is not a group.');
        }

        return $group;
    }

    private function groupIRun(User $me, int $conversationId): ChatConversation
    {
        $group = $this->lockedGroup($me, $conversationId);
        if (! $this->membership($me, $conversationId)->is_admin) {
            throw new ChatRefused('Only the group\'s administrator can do this.');
        }

        return $group;
    }

    private function groupName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 80) {
            throw new ChatRefused('Give the group a name of up to 80 characters.');
        }

        return $name;
    }

    private function assertSize(int $people): void
    {
        $max = (int) config('humiq.chat.group_max');
        if ($people > $max) {
            throw new ChatRefused("A group has at most {$max} people.");
        }
    }
}
