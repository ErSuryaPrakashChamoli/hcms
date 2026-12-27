<?php

namespace App\Http\Controllers\Chat;

use App\Domain\Chat\Models\ChatCall;
use App\Domain\Chat\Services\Calls;
use App\Domain\Chat\Services\CallServer;
use App\Domain\Chat\Services\ChatDirectory;
use App\Domain\Chat\Services\ChatFeed;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Voice calls: ringing, joining, leaving, and passing on what two browsers need to connect. */
class ChatCallController extends Controller
{
    public function __construct(private readonly Calls $calls, private readonly ChatFeed $feed, private readonly CallServer $server, private readonly ChatDirectory $directory) {}

    public function start(Request $request, int $conversation): JsonResponse
    {
        return $this->entered($request, $this->calls->start($request->user(), $conversation, $this->session($request)));
    }

    public function join(Request $request, int $call): JsonResponse
    {
        return $this->entered($request, $this->calls->join($request->user(), $call, $this->session($request)));
    }

    public function decline(Request $request, int $call): JsonResponse
    {
        $this->calls->decline($request->user(), $call);

        return ChatController::done();
    }

    public function leave(Request $request, int $call): JsonResponse
    {
        $this->calls->leave($request->user(), $call, $this->session($request));

        return ChatController::done();
    }

    public function invite(Request $request, int $call): JsonResponse
    {
        $this->calls->invite($request->user(), $call, array_map('intval', $request->validate(ChatController::people())['users']));

        return ChatController::done();
    }

    public function mute(Request $request, int $call): JsonResponse
    {
        $this->calls->mute($request->user(), $call, $this->session($request), (bool) $request->validate(['muted' => ['required', 'boolean']])['muted']);

        return ChatController::done();
    }

    public function muteEveryone(Request $request, int $call): JsonResponse
    {
        $this->calls->muteEveryone($request->user(), $call);

        return ChatController::done();
    }

    public function signal(Request $request, int $call): JsonResponse
    {
        $signals = $request->validate([
            'signals' => ['required', 'array', 'max:50'], 'signals.*.to' => ['required', 'integer'], 'signals.*.session' => ['required', 'uuid'],
            'signals.*.kind' => ['required', 'in:offer,answer,ice'], 'signals.*.payload' => ['required', 'array'],
        ])['signals'];
        abort_if(strlen($request->getContent()) > 262144, 413);
        // Passed on exactly as the browser wrote it: the framework trims what it is sent, and a session description without
        // its last line break is refused by the other browser.
        $written = json_decode($request->getContent(), true)['signals'];
        $this->calls->pass($request->user(), $call, $this->session($request), array_map(fn (array $s, int|string $i) => ['to' => (int) $s['to'], 'session' => (string) $s['session'],
            'kind' => (string) $s['kind'], 'payload' => $written[$i]['payload']], $signals, array_keys($signals)));

        return ChatController::done();
    }

    private function entered(Request $request, ChatCall $call): JsonResponse
    {
        $me = $request->user();
        $name = $this->directory->people([(int) $me->getKey()])[(int) $me->getKey()]['name'] ?? (string) $me->name;

        return response()->json(['call' => $this->feed->call($me, $call), 'media' => $this->server->pass($me, $call, $this->session($request), $name),
            'routes' => CallServer::enabled() ? [] : $this->calls->routes($me)]);
    }

    private function session(Request $request): string
    {
        return (string) $request->validate(['session' => ['required', 'uuid']])['session'];
    }
}
