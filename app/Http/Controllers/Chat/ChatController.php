<?php

namespace App\Http\Controllers\Chat;

use App\Domain\Chat\Services\ChatAccess;
use App\Domain\Chat\Services\ChatDirectory;
use App\Domain\Chat\Services\ChatFeed;
use App\Domain\Chat\Services\ChatReview;
use App\Domain\Chat\Services\Conversations;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Messages (docs/architecture/chat-and-calls.md). Refusals (ChatRefused) answer 422 with their words. */
class ChatController extends Controller
{
    public function __construct(private readonly Conversations $conversations, private readonly ChatDirectory $directory, private readonly ChatFeed $feed) {}

    public function search(Request $request): JsonResponse
    {
        $term = (string) $request->validate(['q' => ['required', 'string', 'min:2', 'max:80'], 'former' => ['nullable', 'boolean']])['q'];
        // Those who left are found only by an administrator reading conversations.
        $people = $this->directory->search($request->user(), $term, $request->boolean('former') && ChatReview::allowed($request->user()));

        return response()->json(['people' => $people, 'online' => $this->feed->onlineAmong(array_filter(array_column($people, 'id')))]);
    }

    /** Whole departments, for those who make groups. */
    public function teams(Request $request, ChatAccess $access): JsonResponse
    {
        abort_unless($access->mayCreateGroup($request->user()), 403);

        return response()->json(['teams' => $this->directory->teams($request->user())]);
    }

    public function team(Request $request, int $department, ChatAccess $access): JsonResponse
    {
        abort_unless($access->mayCreateGroup($request->user()), 403);

        return response()->json(['people' => $this->directory->team($request->user(), $department)]);
    }

    public function online(Request $request): JsonResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'max:300'], 'ids.*' => ['integer']])['ids'];
        // Only colleagues: another organisation's people are never answered about.
        $known = array_map('intval', array_keys($this->directory->people($ids)));

        return response()->json(['online' => $this->feed->onlineAmong($known)]);
    }

    public function direct(Request $request): JsonResponse
    {
        $user = (int) $request->validate(['user' => ['required', 'integer']])['user'];

        return response()->json(['conversation' => (int) $this->conversations->direct($request->user(), $user)->getKey()]);
    }

    public function createGroup(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:200'], ...self::people()]);

        return response()->json(['conversation' => (int) $this->conversations->createGroup($request->user(), $data['name'], array_map('intval', $data['users']))->getKey()]);
    }

    public function rename(Request $request, int $conversation): JsonResponse
    {
        $this->conversations->rename($request->user(), $conversation, (string) $request->validate(['name' => ['required', 'string', 'max:200']])['name']);

        return self::done();
    }

    public function addMembers(Request $request, int $conversation): JsonResponse
    {
        $this->conversations->addMembers($request->user(), $conversation, array_map('intval', $request->validate(self::people())['users']));

        return self::done();
    }

    public function removeMember(Request $request, int $conversation, int $user): JsonResponse
    {
        $this->conversations->removeMember($request->user(), $conversation, $user);

        return self::done();
    }

    public function messages(Request $request, int $conversation): JsonResponse
    {
        $before = (int) $request->validate(['before' => ['required', 'integer', 'min:1']])['before'];
        $page = $this->conversations->page($this->conversations->membership($request->user(), $conversation), $before)->map($this->feed->message(...))->all();

        return response()->json(['messages' => $page, 'more' => count($page) === Conversations::PAGE,
            'people' => (object) $this->directory->people(collect($page)->flatMap(ChatFeed::namedIn(...)))]);
    }

    public function send(Request $request, int $conversation): JsonResponse
    {
        $body = (string) $request->validate(['body' => ['required', 'string', 'max:20000']])['body'];

        return response()->json(['message' => $this->feed->message($this->conversations->send($request->user(), $conversation, $body))]);
    }

    public function read(Request $request, int $conversation): JsonResponse
    {
        $this->conversations->read($request->user(), $conversation, (int) $request->validate(['message' => ['required', 'integer']])['message']);

        return self::done();
    }

    public function takeBack(Request $request, int $message): JsonResponse
    {
        $this->conversations->takeBack($request->user(), $message);

        return self::done();
    }

    /** @return array<string, list<string>> */
    public static function people(): array
    {
        return ['users' => ['required', 'array', 'min:1', 'max:'.(int) config('humiq.chat.group_max')], 'users.*' => ['integer']];
    }

    public static function done(): JsonResponse
    {
        return response()->json(['ok' => true]);
    }
}
