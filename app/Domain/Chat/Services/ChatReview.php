<?php

namespace App\Domain\Chat\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Chat\ChatRefused;
use App\Domain\Chat\Models\ChatConversation;
use App\Domain\Chat\Models\ChatMember;
use App\Domain\Chat\Models\ChatMessage;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * An administrator reads colleagues' conversations (`chat.review`; owner, 2026-12-27). Read only, one person at a time, always
 * with a reason; the look-up and each conversation opened go to the audit trail with it (never what was written). The
 * people of the organisation are told in Messages that this is possible.
 */
final class ChatReview
{
    public const PERMISSION = 'chat.review';

    private const MINUTES = 30;

    private const LIMIT = 200;

    public function __construct(private readonly ChatDirectory $directory, private readonly AuditRecorder $audit) {}

    public static function allowed(User $user): bool
    {
        return $user->hasPermission(self::PERMISSION);
    }

    /** @return array{review: string, conversations: list<array<string, mixed>>, people: object} */
    public function begin(User $me, int $userId, string $reason): array
    {
        $this->assertAllowed($me);
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new ChatRefused('Give a reason.');
        }
        $person = User::query()->where('tenant_id', $me->tenant_id)->find($userId) ?? throw new ChatRefused('This person was not found.');
        $review = Str::random(32);
        Cache::put($this->key($me, $review), ['user' => (int) $person->getKey(), 'reason' => $reason], now()->addMinutes(self::MINUTES));
        $this->audit->record(AuditAction::ConversationsReviewed, 'chat', null, [], $reason, actor: $me, metadata: ['user_id' => (int) $person->getKey(), 'sensitive' => true], entityLabel: 'Conversations of '.$person->name);

        // Also those the person has left.
        $conversations = ChatConversation::query()->whereNotNull('last_message_id')->whereHas('everyone', fn ($q) => $q->where('user_id', $userId))
            ->with('everyone')->orderByDesc('last_message_at')->limit(self::LIMIT)->get();

        return ['review' => $review,
            'conversations' => $conversations->map(fn (ChatConversation $c) => ['id' => (int) $c->id, 'group' => $c->isGroup(), 'name' => $c->name,
                'with' => $c->isGroup() ? null : (int) $c->everyone->firstWhere('user_id', '!=', $userId)?->user_id, 'size' => $c->everyone->whereNull('left_at')->count(),
                'at' => $c->last_message_at?->toIso8601String()])->values()->all(),
            'people' => (object) $this->directory->people($conversations->flatMap(fn (ChatConversation $c) => $c->isGroup() ? [] : $c->everyone->pluck('user_id'))->push($userId))];
    }

    /** @return Collection<int, ChatMessage> a page, oldest first */
    public function page(User $me, string $review, int $conversationId, ?int $before): Collection
    {
        $this->assertAllowed($me);
        $about = Cache::get($this->key($me, $review)) ?? throw new ChatRefused('Your time has run out. Start again.');
        $conversation = ChatConversation::query()->whereKey($conversationId)->whereHas('everyone', fn ($q) => $q->where('user_id', $about['user']))->first()
            ?? throw new ChatRefused('This conversation was not found.');
        if (Cache::add($this->key($me, $review).":{$conversationId}", 1, now()->addMinutes(self::MINUTES))) {
            $this->audit->record(AuditAction::ConversationReviewed, 'chat', $conversation, [], $about['reason'], actor: $me,
                metadata: ['user_id' => $about['user'], 'members' => ChatMember::query()->where('conversation_id', $conversationId)->pluck('user_id')->all(), 'sensitive' => true],
                entityLabel: $conversation->isGroup() ? 'Group '.$conversation->name : 'Direct conversation');
        }

        return ChatMessage::query()->where('conversation_id', $conversationId)->when($before !== null, fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')->limit(Conversations::PAGE)->get()->reverse()->values();
    }

    private function assertAllowed(User $me): void
    {
        if (! self::allowed($me)) {
            throw new ChatRefused('You do not have access to this.');
        }
    }

    private function key(User $me, string $review): string
    {
        return "chat:review:{$me->getKey()}:{$review}";
    }
}
