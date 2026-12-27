<?php

use App\Domain\Chat\Models\ChatCall;
use App\Domain\Chat\Models\ChatCallSignal;
use App\Domain\Chat\Models\ChatMessage;
use App\Domain\Chat\Services\Calls;
use Illuminate\Support\Str;

require_once __DIR__.'/ChatTestHelpers.php';

/* Voice calls: ringing, answering, group calls and passing on what two browsers need. The sound itself never comes here. */

beforeEach(function () {
    $this->freezeSecond();
    chatSetUp($this);
    $this->tab = fn () => (string) Str::uuid();
    $this->talk = chatAs($this->asha, 'POST', 'direct', ['user' => $this->ravi->user_id])->json('conversation');
});

it('rings the other person, connects who answers, and logs the call when it ends', function () {
    [$a, $r] = [($this->tab)(), ($this->tab)()];
    $call = chatAs($this->asha, 'POST', "conversations/{$this->talk}/call", ['session' => $a])->assertOk()->json('call');

    $ring = chatSync($this->ravi)['calls'][0];
    expect($ring)->toMatchArray(['id' => $call['id'], 'status' => 'ringing', 'by' => $this->asha->user_id, 'rings_for' => 40]);

    $joined = chatAs($this->ravi, 'POST', "calls/{$call['id']}/join", ['session' => $r])->assertOk()->json('call');
    expect(collect($joined['people'])->firstWhere('id', $this->asha->user_id))->toMatchArray(['status' => 'joined', 'session' => $a]);

    // An offer reaches the tab it is for, until that tab says it has it.
    chatAs($this->ravi, 'POST', "calls/{$call['id']}/signal", ['session' => $r, 'signals' => [['to' => $this->asha->user_id, 'session' => $a, 'kind' => 'offer', 'payload' => ['sdp' => "v=0\r\n", 'none' => '']]]])->assertOk();
    $got = chatSync($this->asha, ['session' => $a])['signals'];
    expect($got)->toHaveCount(1)->and($got[0])->toMatchArray(['from' => $this->ravi->user_id, 'session' => $r, 'kind' => 'offer', 'payload' => ['sdp' => "v=0\r\n", 'none' => '']])
        ->and(chatSync($this->asha, ['session' => ($this->tab)()])['signals'])->toBe([]);
    chatSync($this->asha, ['session' => $a, 'received' => [$got[0]['id']]]);
    expect(ChatCallSignal::query()->count())->toBe(0);

    $this->travel(20)->seconds();
    chatAs($this->ravi, 'POST', "calls/{$call['id']}/leave", ['session' => $r])->assertOk();
    $log = ChatMessage::query()->where('kind', 'call')->sole();
    expect(chatSync($this->asha)['calls'])->toBe([])->and($log->meta)->toMatchArray(['answered' => true, 'seconds' => 20, 'people' => 2])
        ->and(chatSync($this->ravi)['conversations'][0]['unread'])->toBe(0);
});

it('ends a call that is declined, and leaves a missed call unread', function () {
    $call = chatAs($this->asha, 'POST', "conversations/{$this->talk}/call", ['session' => ($this->tab)()])->json('call.id');
    chatAs($this->ravi, 'POST', "calls/{$call}/decline")->assertOk();
    expect(ChatCall::query()->findOrFail($call)->ended_at)->not->toBeNull()->and(chatSync($this->ravi)['conversations'][0]['unread'])->toBe(0);

    $tab = ($this->tab)();
    $second = chatAs($this->asha, 'POST', "conversations/{$this->talk}/call", ['session' => $tab])->json('call.id');
    $this->travel(41)->seconds();
    chatSync($this->asha, ['here' => true, 'call' => $second, 'session' => $tab]);
    expect(ChatCall::query()->findOrFail($second)->ended_at)->not->toBeNull()->and(chatSync($this->ravi)['conversations'][0]['unread'])->toBe(1);
    chatAs($this->ravi, 'POST', "calls/{$second}/join", ['session' => ($this->tab)()])->assertStatus(422)->assertJson(['message' => 'This call has ended.']);
});

it('ends a call whose browsers went away', function () {
    $call = chatAs($this->asha, 'POST', "conversations/{$this->talk}/call", ['session' => ($this->tab)()])->json('call.id');
    chatAs($this->ravi, 'POST', "calls/{$call}/join", ['session' => ($this->tab)()])->assertOk();
    expect(app(Calls::class)->tidy())->toBe(0);
    $this->travel(Calls::SILENT_SECONDS + 1)->seconds();
    $this->artisan('humiq:chat:tidy')->assertSuccessful();
    actAsTenant($this->tenant);
    expect(ChatCall::query()->findOrFail($call)->ended_at)->not->toBeNull();
});

it('rings a whole group, and brings a colleague from outside into the call without showing them the conversation', function () {
    $group = chatAs($this->lead, 'POST', 'groups', ['name' => 'Team', 'users' => [$this->ravi->user_id, $this->asha->user_id]])->json('conversation');
    chatAs($this->lead, 'POST', "conversations/{$group}/messages", ['body' => 'Secret plan'])->assertOk();
    $call = chatAs($this->lead, 'POST', "conversations/{$group}/call", ['session' => ($this->tab)()])->json('call.id');
    expect(chatSync($this->ravi)['calls'][0]['status'])->toBe('ringing')->and(chatSync($this->asha)['calls'][0])->toMatchArray(['status' => 'ringing', 'name' => 'Team']);

    chatAs($this->boss, 'POST', "calls/{$call}/join", ['session' => ($this->tab)()])->assertStatus(422);
    chatAs($this->ravi, 'POST', "calls/{$call}/invite", ['users' => [$this->boss->user_id]])->assertStatus(422);
    chatAs($this->ravi, 'POST', "calls/{$call}/join", ['session' => ($this->tab)()])->assertOk();
    chatAs($this->ravi, 'POST', "calls/{$call}/invite", ['users' => [$this->boss->user_id]])->assertOk();
    expect(chatSync($this->boss)['calls'][0])->toMatchArray(['status' => 'ringing', 'by' => $this->ravi->user_id])
        ->and(chatSync($this->boss, ['open' => $group]))->toMatchArray(['conversations' => [], 'open' => null]);
    chatAs($this->boss, 'POST', "calls/{$call}/join", ['session' => ($this->tab)()])->assertOk();

    // Starting it again joins the call already going on.
    expect(chatAs($this->asha, 'POST', "conversations/{$group}/call", ['session' => ($this->tab)()])->json('call.id'))->toBe($call);
});

it('holds a limited number of people, and one call at a time for each', function () {
    config(['humiq.chat.call_max' => 2]);
    $group = chatAs($this->lead, 'POST', 'groups', ['name' => 'Team', 'users' => [$this->ravi->user_id, $this->asha->user_id]])->json('conversation');
    $call = chatAs($this->lead, 'POST', "conversations/{$group}/call", ['session' => ($this->tab)()])->json('call.id');
    chatAs($this->ravi, 'POST', "calls/{$call}/join", ['session' => ($this->tab)()])->assertOk();
    chatAs($this->asha, 'POST', "calls/{$call}/join", ['session' => ($this->tab)()])->assertStatus(422);

    $other = chatAs($this->ravi, 'POST', "conversations/{$this->talk}/call", ['session' => ($this->tab)()])->json('call.id');
    expect(collect(chatSync($this->ravi)['calls'])->where('status', 'joined')->pluck('id')->all())->toBe([$other]);
});

it('passes nothing between people who are not in the call together', function () {
    [$a, $x] = [($this->tab)(), ($this->tab)()];
    $call = chatAs($this->asha, 'POST', "conversations/{$this->talk}/call", ['session' => $a])->json('call.id');
    $signal = ['session' => $x, 'signals' => [['to' => $this->asha->user_id, 'session' => $a, 'kind' => 'offer', 'payload' => ['sdp' => 'x']]]];
    chatAs($this->boss, 'POST', "calls/{$call}/signal", $signal)->assertStatus(422);
    chatAs($this->ravi, 'POST', "calls/{$call}/signal", $signal)->assertStatus(422);
    expect(ChatCallSignal::query()->count())->toBe(0);
});

it('gives a passing password for our own relay, and none when there is no relay', function () {
    $start = fn () => chatAs($this->asha, 'POST', "conversations/{$this->talk}/call", ['session' => ($this->tab)()])->assertOk()->json('routes');
    expect($start())->toBe([]);
    config(['humiq.chat.relay' => ['urls' => 'turn:calls.example:3478, turns:calls.example:5349', 'secret' => 'shh']]);
    $route = $start()[0];
    expect($route['urls'])->toBe(['turn:calls.example:3478', 'turns:calls.example:5349'])
        ->and($route['credential'])->toBe(base64_encode(hash_hmac('sha1', $route['username'], 'shh', true)));
});
