<?php

namespace App\Http\Controllers\Chat;

use App\Domain\Chat\Services\ChatDirectory;
use App\Domain\Chat\Services\ChatFeed;
use App\Domain\Chat\Services\ChatReview;
use App\Domain\Chat\Services\Conversations;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** An administrator reads colleagues' conversations: with a reason, recorded (ChatReview). */
class ChatReviewController extends Controller
{
    public function __construct(private readonly ChatReview $review) {}

    public function begin(Request $request): JsonResponse
    {
        $data = $request->validate(['user' => ['required', 'integer'], 'reason' => ['required', 'string', 'max:500']]);

        return response()->json($this->review->begin($request->user(), (int) $data['user'], $data['reason']));
    }

    public function messages(Request $request, string $review, int $conversation, ChatFeed $feed, ChatDirectory $directory): JsonResponse
    {
        $before = $request->validate(['before' => ['nullable', 'integer', 'min:1']])['before'] ?? null;
        $page = $this->review->page($request->user(), $review, $conversation, $before === null ? null : (int) $before)->map($feed->message(...))->all();

        return response()->json(['messages' => $page, 'more' => count($page) === Conversations::PAGE,
            'people' => (object) $directory->people(collect($page)->flatMap(ChatFeed::namedIn(...)))]);
    }
}
