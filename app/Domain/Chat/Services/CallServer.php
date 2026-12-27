<?php

namespace App\Domain\Chat\Services;

use App\Domain\Chat\Models\ChatCall;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Our own call server (LiveKit, open source, on our machine; docs/operations/chat-and-calls.md). Every browser sends its sound
 * to it once and gets the others' from it, so a call holds hundreds of people and works from any network. The sound passes
 * through encrypted and is not recorded. Without it, browsers connect to each other and a call holds a few (Calls).
 */
final class CallServer
{
    /** Only long enough to walk in; a browser already inside is renewed by the call server itself. */
    private const TOKEN_SECONDS = 120;

    public static function enabled(): bool
    {
        return filled(config('humiq.chat.media.key')) && filled(config('humiq.chat.media.secret'));
    }

    /** @return array{url: ?string, token: string}|null what a browser needs to walk into the call */
    public function pass(User $user, ChatCall $call, string $session, string $name): ?array
    {
        if (! self::enabled()) {
            return null;
        }

        return ['url' => config('humiq.chat.media.url') ?: null, 'token' => $this->token([
            'sub' => self::identity((int) $user->getKey(), $session), 'name' => $name,
            // What is left out is allowed, so what a browser may not do is said.
            'video' => ['roomJoin' => true, 'room' => self::room($call), 'canPublish' => true, 'canPublishSources' => ['microphone'], 'canSubscribe' => true,
                'canPublishData' => false, 'canUpdateOwnMetadata' => false],
        ])];
    }

    /** Someone's tab is out of the call, whatever the browser thinks. */
    public function remove(ChatCall $call, int $userId, ?string $session): void
    {
        if ($session !== null) {
            $this->ask('RemoveParticipant', $call, ['identity' => self::identity($userId, $session)]);
        }
    }

    public function close(ChatCall $call): void
    {
        $this->ask('DeleteRoom', $call, []);
    }

    /** Asks every browser in the call to mute itself; each person can unmute again. */
    public function muteEveryone(ChatCall $call, User $but): void
    {
        $this->ask('SendData', $call, ['data' => base64_encode((string) json_encode(['but' => (int) $but->getKey()])), 'kind' => 'RELIABLE', 'topic' => 'mute']);
    }

    private static function room(ChatCall $call): string
    {
        return "call-{$call->tenant_id}-{$call->getKey()}";
    }

    private static function identity(int $userId, string $session): string
    {
        return "{$userId}:{$session}";
    }

    /** @param  array<string, mixed>  $data */
    private function ask(string $what, ChatCall $call, array $data): void
    {
        if (! self::enabled()) {
            return;
        }
        $room = self::room($call);
        DB::afterCommit(function () use ($what, $room, $data): void {
            try {
                Http::timeout(2)->connectTimeout(1)->withToken($this->token(['video' => ['roomAdmin' => true, 'roomCreate' => true, 'room' => $room]]))
                    ->post(rtrim((string) config('humiq.chat.media.api'), '/')."/twirp/livekit.RoomService/{$what}", ['room' => $room, ...$data])
                    // 404: the room or the person is gone already.
                    ->throwIf(fn ($response) => $response->status() !== 404 && $response->failed());
            } catch (Throwable $e) {
                logger()->warning('Calls: the call server did not answer.', ['asked' => $what, 'error' => $e->getMessage()]);
            }
        });
    }

    /** @param  array<string, mixed>  $claims */
    private function token(array $claims): string
    {
        $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $now = now()->getTimestamp();
        $body = $encode((string) json_encode(['alg' => 'HS256', 'typ' => 'JWT'])).'.'.$encode((string) json_encode(
            ['iss' => (string) config('humiq.chat.media.key'), 'nbf' => $now - 10, 'exp' => $now + self::TOKEN_SECONDS, ...$claims]));

        return $body.'.'.$encode(hash_hmac('sha256', $body, (string) config('humiq.chat.media.secret'), true));
    }
}
