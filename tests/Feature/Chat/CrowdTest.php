<?php

use App\Domain\Chat\Models\ChatCallParticipant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require_once __DIR__.'/ChatTestHelpers.php';

/* A call of 200 people: everyone is rung with a handful of queries, and joining costs the same however many are in it. */

it('rings 200 people at once and lets them join', function () {
    chatSetUp($this);
    config(['humiq.chat.media' => ['key' => 'k', 'secret' => 's', 'url' => null, 'api' => 'http://calls.test', 'call_max' => 300]]);
    Http::fake(['calls.test/*' => Http::response([])]);
    $people = collect(range(1, 199))->map(fn (int $n) => tenantUser($this->tenant, [], ['name' => "Person {$n}"]));
    $group = chatAs($this->lead, 'POST', 'groups', ['name' => 'All of us', 'users' => $people->pluck('id')->all()])->assertOk()->json('conversation');

    $count = function (Closure $do): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $do();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $call = null;
    $began = microtime(true);
    $start = $count(function () use ($group, &$call) {
        $call = chatAs($this->lead, 'POST', "conversations/{$group}/call", ['session' => (string) Str::uuid()])->assertOk()->json('call.id');
    });
    $took = microtime(true) - $began;
    expect(ChatCallParticipant::query()->where('call_id', $call)->where('status', 'ringing')->count())->toBe(199);

    $join = fn ($user) => $count(fn () => chatAs($user, 'POST', "calls/{$call}/join", ['session' => (string) Str::uuid()])->assertOk());
    $first = $join($people[0]);
    $people->slice(1, 197)->each($join);
    $last = $join($people[198]);
    fwrite(STDERR, sprintf("\nstart: %d queries, %.0f ms; first join: %d; all joined in %.1f s\n", $start, $took * 1000, $first, microtime(true) - $began));
    expect($start)->toBeLessThan(60)->and($last)->toBeLessThan($first + 5)->and(ChatCallParticipant::query()->where('call_id', $call)->where('status', 'joined')->count())->toBe(200);
});
