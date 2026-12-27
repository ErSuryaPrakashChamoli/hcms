<?php

namespace App\Http\Controllers\Chat;

use App\Domain\Chat\Services\Calls;
use App\Domain\Chat\Services\ChatFeed;
use App\Domain\Chat\Services\ChatSignal;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Broadcasting\Factory as Broadcasting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** "Is there anything new for me?", asked by every open browser, and the key to the live line. */
class ChatSyncController extends Controller
{
    public function sync(Request $request, ChatFeed $feed, Calls $calls): JsonResponse
    {
        $data = $request->validate([
            'stamp' => ['nullable', 'string', 'max:40'], 'open' => ['nullable', 'integer'], 'session' => ['nullable', 'uuid'], 'call' => ['nullable', 'integer'],
            'here' => ['boolean'], 'received' => ['array', 'max:500'], 'received.*' => ['integer'],
        ]);
        $me = $request->user();
        $session = $data['session'] ?? null;
        if ($session !== null) {
            $calls->received($me, $session, array_map('intval', $data['received'] ?? []));
        }
        if ($data['here'] ?? false) {
            $feed->online($me);
            if ($session !== null && isset($data['call'])) {
                $calls->heartbeat($me, (int) $data['call'], $session);
            }
        }

        return response()->json($feed->read($me, $data['stamp'] ?? null, isset($data['open']) ? (int) $data['open'] : null, $session) ?? ['same' => true]);
    }

    /** Lets a browser listen on its own channel and no other. */
    public function line(Request $request, Broadcasting $broadcasting): mixed
    {
        $request->validate(['socket_id' => ['required', 'string', 'max:64'], 'channel_name' => ['required', 'string']]);
        abort_unless(ChatSignal::liveLine() && $request->input('channel_name') === 'private-'.ChatSignal::channel((int) $request->user()->getKey()), 403);

        return $broadcasting->connection('reverb')->validAuthenticationResponse($request, true);
    }
}
