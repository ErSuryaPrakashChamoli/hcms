<?php

namespace App\Domain\Chat\Services;

use Illuminate\Contracts\Broadcasting\Factory as Broadcasting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Telling people's browsers that something changed. The word itself carries no content: a browser that hears it asks ChatFeed
 * what is new, where access is decided. A call is the exception, so that it rings at once: who is calling goes with it.
 *
 * - The stamp (cache): changes whenever something changed for that person, so a browser that only asks "anything new?" is
 *   answered without reading a conversation.
 * - The live line (Laravel Reverb, a WebSocket server on our own machine): rings the browser at once. Without it, or while
 *   it is down, browsers ask every few seconds instead; nothing else changes.
 */
final class ChatSignal
{
    /** Told all at once, more people than this ask back spread over a moment (100 people: a second), not together. */
    public const CROWD = 25;

    private const PAUSED = 'chat:live-line-paused';

    /** @param  iterable<int>  $userIds */
    public function changed(iterable $userIds): void
    {
        $ids = array_values(array_unique(array_map('intval', [...$userIds])));
        if ($ids === []) {
            return;
        }
        DB::afterCommit(function () use ($ids): void {
            Cache::putMany(array_combine(array_map(self::key(...), $ids), array_map(fn () => Str::random(12), $ids)), 86400);
            $this->say($ids, 'changed', count($ids) > self::CROWD ? ['spread' => count($ids) * 10] : []);
        });
    }

    /**
     * Rings these people's browsers now, before they have asked anything.
     *
     * @param  list<int>  $userIds
     * @param  array<string, mixed>  $call
     */
    public function ringing(array $userIds, array $call): void
    {
        DB::afterCommit(fn () => $this->say($userIds, 'ring', $call));
    }

    /** Read before the answer is put together, so a change made meanwhile is asked for again. */
    public function stamp(int $userId): string
    {
        return (string) Cache::remember(self::key($userId), 86400, fn () => Str::random(12));
    }

    public static function liveLine(): bool
    {
        return filled(config('broadcasting.connections.reverb.key')) && filled(config('broadcasting.connections.reverb.secret'));
    }

    public static function channel(int $userId): string
    {
        return "chat.{$userId}";
    }

    /**
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $data
     */
    private function say(array $ids, string $event, array $data): void
    {
        if (! self::liveLine() || Cache::has(self::PAUSED)) {
            return;
        }
        try {
            // A broadcast reaches at most 100 channels.
            foreach (array_chunk($ids, 100) as $some) {
                app(Broadcasting::class)->connection('reverb')->broadcast(array_map(fn (int $id) => 'private-'.self::channel($id), $some), $event, $data);
            }
        } catch (Throwable $e) {
            // The message is saved and browsers still ask: a stopped live line never fails a message. Tried again shortly.
            Cache::put(self::PAUSED, true, 30);
            logger()->warning('Chat: the live line (Reverb) did not answer.', ['error' => $e->getMessage()]);
        }
    }

    private static function key(int $userId): string
    {
        return "chat:stamp:{$userId}";
    }
}
