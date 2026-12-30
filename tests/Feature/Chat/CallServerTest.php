<?php

use App\Domain\Chat\Models\ChatCallParticipant;
use App\Domain\Chat\Services\ChatSignal;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require_once __DIR__.'/ChatTestHelpers.php';

/* Calls through our own call server (LiveKit): who gets in, who is put out, and ringing a crowd. */

beforeEach(function () {
    $this->freezeSecond();
    chatSetUp($this);
    config(['humiq.chat.media' => ['key' => 'k', 'secret' => 's3cret', 'url' => null, 'api' => 'http://calls.test', 'call_max' => 3]]);
    Http::preventStrayRequests();
    Http::fake(['calls.test/*' => Http::response([])]);
    $this->tab = fn () => (string) Str::uuid();
    $this->group = chatAs($this->lead, 'POST', 'groups', ['name' => 'Team', 'users' => [$this->ravi->user_id, $this->asha->user_id, $this->boss->user_id]])->json('conversation');
});

function callClaims(string $token): array
{
    [$head, $body, $signature] = explode('.', $token);
    $decode = fn (string $part) => base64_decode(strtr($part, '-_', '+/'));
    expect($decode($signature))->toBe(hash_hmac('sha256', "{$head}.{$body}", 's3cret', true));

    return json_decode($decode($body), true);
}

it('lets a person into their own call only, to speak and listen, for a short while', function () {
    $tab = ($this->tab)();
    $entered = chatAs($this->lead, 'POST', "conversations/{$this->group}/call", ['session' => $tab])->assertOk()->json();
    $claims = callClaims($entered['media']['token']);
    expect($entered['routes'])->toBe([])
        ->and($claims)->toMatchArray(['iss' => 'k', 'sub' => "{$this->lead->user_id}:{$tab}", 'name' => 'Leena Rao'])
        ->and($claims['exp'] - now()->getTimestamp())->toBe(120)
        ->and($claims['video'])->toBe(['roomJoin' => true, 'room' => "call-{$this->tenant->id}-{$entered['call']['id']}", 'canPublish' => true, 'canPublishSources' => ['microphone'],
            'canSubscribe' => true, 'canPublishData' => false, 'canUpdateOwnMetadata' => false]);
});

it('puts out who leaves or moves to another tab, closes the call at its end, and holds its own number of people', function () {
    [$one, $two] = [($this->tab)(), ($this->tab)()];
    $call = chatAs($this->lead, 'POST', "conversations/{$this->group}/call", ['session' => ($this->tab)()])->json('call.id');
    foreach ([[$this->ravi, $one], [$this->asha, ($this->tab)()]] as [$who, $tab]) {
        chatAs($who, 'POST', "calls/{$call}/join", ['session' => $tab])->assertOk();
    }
    chatAs($this->boss, 'POST', "calls/{$call}/join", ['session' => ($this->tab)()])->assertStatus(422)->assertJson(['message' => 'This call is full: 3 people at most.']);

    chatAs($this->ravi, 'POST', "calls/{$call}/join", ['session' => $two])->assertOk();
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'RoomService/RemoveParticipant') && $r['identity'] === "{$this->ravi->user_id}:{$one}" && callClaims(Str::after($r->header('Authorization')[0], 'Bearer '))['video']['roomAdmin'] === true);
    chatAs($this->ravi, 'POST', "calls/{$call}/leave", ['session' => $two])->assertOk();
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'RoomService/RemoveParticipant') && $r['identity'] === "{$this->ravi->user_id}:{$two}");

    chatAs($this->asha, 'POST', "calls/{$call}/mute-everyone")->assertStatus(422);
    chatAs($this->lead, 'POST', "calls/{$call}/mute-everyone")->assertOk();
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'RoomService/SendData') && json_decode(base64_decode($r['data']), true) === ['but' => $this->lead->user_id]);

    chatAs($this->lead, 'POST', "calls/{$call}/leave", ['session' => ChatCallParticipant::query()->where('user_id', $this->lead->user_id)->value('session')])->assertOk();
    chatAs($this->boss, 'POST', "calls/{$call}/decline")->assertOk();
    chatAs($this->asha, 'POST', "calls/{$call}/leave", ['session' => ChatCallParticipant::query()->where('user_id', $this->asha->user_id)->value('session')])->assertOk();
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'RoomService/DeleteRoom') && $r['room'] === "call-{$this->tenant->id}-{$call}");
});

it('goes on when the call server does not answer', function () {
    Http::swap(new Factory);
    Http::fake(['calls.test/*' => Http::response('', 500)]);
    $tab = ($this->tab)();
    $call = chatAs($this->lead, 'POST', "conversations/{$this->group}/call", ['session' => $tab])->json('call.id');
    chatAs($this->lead, 'POST', "calls/{$call}/leave", ['session' => $tab])->assertOk();
});

it('sends who is calling with the ring itself, to those rung only', function () {
    config(['broadcasting.connections.reverb.key' => 'k', 'broadcasting.connections.reverb.secret' => 's']);
    $line = Mockery::mock();
    $said = collect();
    $line->shouldReceive('broadcast')->andReturnUsing(fn ($channels, $event, $data) => $said->push([$channels, $event, $data]));
    $this->mock(BroadcastManager::class)->shouldReceive('connection')->with('reverb')->andReturn($line);

    chatAs($this->lead, 'POST', "conversations/{$this->group}/call", ['session' => ($this->tab)()])->assertOk();
    [$channels, , $ring] = $said->firstWhere(1, 'ring');
    expect($channels)->toEqualCanonicalizing(array_map(fn ($e) => 'private-'.ChatSignal::channel($e->user_id), [$this->ravi, $this->asha, $this->boss]))
        ->and($ring)->toMatchArray(['group' => true, 'name' => 'Team', 'by' => $this->lead->user_id, 'rings_for' => 40])->and($ring['from']['name'])->toBe('Leena Rao')
        // The ring goes first.
        ->and($said->first()[1])->toBe('ring');
});

it('tells only those concerned when somebody joins a crowded call', function () {
    $call = chatAs($this->lead, 'POST', "conversations/{$this->group}/call", ['session' => ($this->tab)()])->json('call.id');
    $people = collect(range(1, ChatSignal::CROWD))->map(fn ($n) => tenantUser($this->tenant, [], ['name' => "Person {$n}"]));
    $people->each(fn ($user) => ChatCallParticipant::query()->create(['call_id' => $call, 'user_id' => $user->id, 'status' => 'ringing', 'rung_at' => now()]));
    $before = chatSync($this->asha)['stamp'];
    chatAs($this->ravi, 'POST', "calls/{$call}/join", ['session' => ($this->tab)()])->assertOk();
    expect(chatSync($this->asha, ['stamp' => $before]))->toBe(['same' => true])
        // Someone being rung is not sent the whole crowd.
        ->and(chatSync($this->asha)['calls'][0]['people'])->toHaveCount(10);
});

it('leaves the website its pictures: only /media/rtc goes to the call server', function () {
    $script = file_get_contents(base_path('deploy/calls-setup.sh'));
    preg_match_all('~ProxyPass(?:Match)? \\\\?"\\^?(/media/[^"]*)"~', $script, $apache);
    expect($apache[1])->toHaveCount(3)->each->toStartWith('/media/')
        ->and(collect($apache[1])->every(fn ($path) => preg_match('~^/media/\\(?rtc~', $path) === 1))->toBeTrue()
        ->and($script)->toContain('"media/rtc 7880/rtc"');
});
