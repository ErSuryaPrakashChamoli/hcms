<?php

use App\Domain\Chat\Models\ChatConversation;
use App\Domain\Chat\Models\ChatMessage;
use App\Domain\Chat\Services\ChatAccess;
use App\Domain\Chat\Services\ChatSignal;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Platform\Services\FeatureFlags;
use App\Http\Middleware\EnforceSecurityPolicy;
use App\Http\Middleware\EnsureChatAllowed;
use App\Http\Middleware\EnsureSessionIsValid;
use App\Http\Middleware\ReadOnlySession;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

require_once __DIR__.'/ChatTestHelpers.php';

/*
 | Messages between colleagues (docs/architecture/chat-and-calls.md): anyone finds anyone by name or code, sees only name,
 | code and manager, and reads only the conversations they are in.
 */

beforeEach(fn () => chatSetUp($this));

it('finds any colleague by name or code, with the code and manager and nothing more', function () {
    $found = chatAs($this->asha, 'GET', 'people?q=rav')->assertOk()->json('people');
    expect($found)->toBe([['id' => $this->ravi->user_id, 'name' => 'Ravi Rao', 'code' => $this->ravi->employee_code, 'manager' => 'Meera Rao']]);

    expect(chatAs($this->asha, 'GET', 'people?q='.$this->ravi->employee_code)->json('people.0.name'))->toBe('Ravi Rao')
        // Neither oneself, nor by an address, nor another organisation's people.
        ->and(chatAs($this->asha, 'GET', 'people?q=asha')->json('people'))->toBe([])
        ->and(chatAs($this->asha, 'GET', 'people?q='.substr($this->ravi->work_email, 0, 8))->json('people'))->toBe([])
        ->and(chatAs($this->asha, 'GET', 'people?q=%25%25')->json('people'))->toBe([]);
});

it('finds everyone even for someone whose data access is one location', function () {
    $user = User::query()->findOrFail($this->asha->user_id);
    $user->accessScopes()->create(['dimension' => 'location', 'scope_id' => 999999]);

    expect(chatAs($this->asha, 'GET', 'people?q=ravi')->json('people.0.manager'))->toBe('Meera Rao');
});

it('shows someone without a sign-in as not reachable, and leaves out people who have left', function () {
    $this->ravi->forceFill(['user_id' => null])->save();
    expect(chatAs($this->asha, 'GET', 'people?q=ravi')->json('people.0.id'))->toBeNull();

    forceLifecycle($this->boss, LifecycleState::Exited);
    expect(chatAs($this->asha, 'GET', 'people?q=meera')->json('people'))->toBe([]);
    chatAs($this->asha, 'POST', 'direct', ['user' => $this->boss->user_id])->assertStatus(422);
    chatAs($this->boss, 'POST', 'sync')->assertForbidden();
});

it('carries a message to the other person, counts it unread, and shows it seen once read', function () {
    $id = chatAs($this->asha, 'POST', 'direct', ['user' => $this->ravi->user_id])->assertOk()->json('conversation');
    // One conversation per pair, whoever opens it; empty, it does not show to the other person.
    expect(chatAs($this->ravi, 'POST', 'direct', ['user' => $this->asha->user_id])->json('conversation'))->toBe($id)
        ->and(chatSync($this->ravi)['conversations'])->toBe([]);

    $message = chatAs($this->asha, 'POST', "conversations/{$id}/messages", ['body' => " Hello <b>Ravi</b>\n"])->assertOk()->json('message');
    expect($message['body'])->toBe('Hello <b>Ravi</b>');

    $feed = chatSync($this->ravi, ['open' => $id]);
    expect($feed['conversations'][0])->toMatchArray(['id' => $id, 'with' => $this->asha->user_id, 'unread' => 1])
        ->and($feed['open']['messages'][0]['body'])->toBe('Hello <b>Ravi</b>')
        ->and($feed['people'][$this->asha->user_id]['name'])->toBe('Asha Rao')
        ->and(chatSync($this->ravi, ['stamp' => $feed['stamp']]))->toBe(['same' => true])
        ->and(chatSync($this->asha)['conversations'][0]['unread'])->toBe(0);

    chatAs($this->ravi, 'POST', "conversations/{$id}/read", ['message' => $message['id']])->assertOk();
    expect(chatSync($this->ravi)['conversations'][0]['unread'])->toBe(0)
        ->and(chatSync($this->asha)['conversations'][0]['seen'])->toBe($message['id']);
});

it('keeps a conversation to its members', function () {
    $id = chatAs($this->asha, 'POST', 'direct', ['user' => $this->ravi->user_id])->json('conversation');
    $message = chatAs($this->asha, 'POST', "conversations/{$id}/messages", ['body' => 'Private'])->json('message.id');
    $admin = tenantUser($this->tenant, ['*']);

    foreach ([$this->boss, $admin] as $outsider) {
        chatAs($outsider, 'GET', "conversations/{$id}/messages?before=999999")->assertStatus(422)->assertDontSee('Private');
        chatAs($outsider, 'POST', "conversations/{$id}/messages", ['body' => 'Hi'])->assertStatus(422);
        chatAs($outsider, 'POST', "conversations/{$id}/read", ['message' => $message])->assertStatus(422);
        chatAs($outsider, 'POST', "conversations/{$id}/call", ['session' => (string) Str::uuid()])->assertStatus(422);
        chatAs($outsider, 'DELETE', "messages/{$message}")->assertStatus(422);
        expect(chatSync($outsider, ['open' => $id])['open'])->toBeNull();
    }
    chatAs($this->ravi, 'DELETE', "messages/{$message}")->assertStatus(422);
    chatAs($this->asha, 'DELETE', "messages/{$message}")->assertOk();
    expect(ChatMessage::query()->findOrFail($message)->body)->toBeNull();

    // Another organisation reaches nothing.
    actAsTenant($this->other);
    $stranger = tenantUser($this->other, ['*']);
    chatAs($stranger, 'GET', "conversations/{$id}/messages?before=999999")->assertStatus(422);
    chatAs($stranger, 'POST', 'direct', ['user' => $this->asha->user_id])->assertStatus(422);
    expect(chatAs($stranger, 'POST', 'online', ['ids' => [$this->asha->user_id]])->json('online'))->toBe([]);
});

it('lets only people with the access create a group, and only its administrator change it', function () {
    chatAs($this->asha, 'POST', 'groups', ['name' => 'Team', 'users' => [$this->ravi->user_id]])->assertStatus(422)->assertJson(['message' => 'You do not have access to create groups.']);
    $id = chatAs($this->lead, 'POST', 'groups', ['name' => ' Project   X ', 'users' => [$this->ravi->user_id]])->assertOk()->json('conversation');
    expect(ChatConversation::query()->findOrFail($id)->name)->toBe('Project X')
        ->and(chatSync($this->ravi)['conversations'][0])->toMatchArray(['group' => true, 'name' => 'Project X']);

    chatAs($this->ravi, 'POST', "conversations/{$id}/members", ['users' => [$this->asha->user_id]])->assertStatus(422);
    chatAs($this->lead, 'POST', "conversations/{$id}/messages", ['body' => 'Before Asha'])->assertOk();
    chatAs($this->lead, 'POST', "conversations/{$id}/members", ['users' => [$this->asha->user_id]])->assertOk();
    chatAs($this->ravi, 'POST', "conversations/{$id}/messages", ['body' => 'Welcome'])->assertOk();

    // Someone added later reads from then on.
    expect(collect(chatSync($this->asha, ['open' => $id])['open']['messages'])->pluck('body')->filter()->values()->all())->toBe(['Welcome'])
        ->and(collect(chatAs($this->asha, 'GET', "conversations/{$id}/messages?before=999999")->json('messages'))->pluck('body')->contains('Before Asha'))->toBeFalse();

    chatAs($this->ravi, 'DELETE', "conversations/{$id}/members/{$this->asha->user_id}")->assertStatus(422);
    chatAs($this->lead, 'DELETE', "conversations/{$id}/members/{$this->asha->user_id}")->assertOk();
    chatAs($this->asha, 'POST', "conversations/{$id}/messages", ['body' => 'Still here?'])->assertStatus(422);

    // The administrator leaves: the group is run by who is left.
    chatAs($this->lead, 'DELETE', "conversations/{$id}/members/{$this->lead->user_id}")->assertOk();
    chatAs($this->ravi, 'PATCH', "conversations/{$id}", ['name' => 'Project Y'])->assertOk();
});

it('is closed to signed-out visitors, operators and an organisation that switched it off', function () {
    $this->postJson('/chat/sync')->assertUnauthorized();
    app('auth')->forgetGuards();
    $this->actingAs(platformAdmin())->postJson('/chat/sync')->assertForbidden();

    actAsTenant($this->tenant);
    app(FeatureFlags::class)->set(ChatAccess::FEATURE, false, 'test');
    chatAs($this->asha, 'POST', 'sync')->assertForbidden();
});

it('stops reaching a suspended colleague', function () {
    $id = chatAs($this->asha, 'POST', 'direct', ['user' => $this->ravi->user_id])->json('conversation');
    User::query()->findOrFail($this->ravi->user_id)->forceFill(['status' => UserStatus::Suspended])->save();
    chatAs($this->asha, 'POST', "conversations/{$id}/messages", ['body' => 'Hi'])->assertStatus(422);
});

it('opens the session, refuses forged requests and checks the account on every chat address', function () {
    // As the router really resolves it: actingAs() would hide a session step that is never reached.
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with((string) $route->getName(), 'chat.'));
    expect($routes->count())->toBeGreaterThan(15);
    foreach ($routes as $route) {
        expect(Route::gatherRouteMiddleware($route))
            ->toContain(EncryptCookies::class, ReadOnlySession::class, PreventRequestForgery::class, EnsureSessionIsValid::class, EnforceSecurityPolicy::class, EnsureChatAllowed::class)
            ->not->toContain(StartSession::class);
    }
});

it('reads the session without writing it back', function () {
    config(['session.driver' => 'database']);
    $user = User::query()->findOrFail($this->asha->user_id);
    $this->actingAs($user)->withSession(['humiq.last_activity' => 1])->postJson('/chat/sync')->assertOk();
    expect(DB::table('sessions')->count())->toBe(0);
});

it('saves the message although the live line is down, and lets a person listen on their own channel only', function () {
    config(['broadcasting.connections.reverb.key' => 'k', 'broadcasting.connections.reverb.secret' => 's', 'broadcasting.connections.reverb.options.port' => 9]);
    $id = chatAs($this->asha, 'POST', 'direct', ['user' => $this->ravi->user_id])->json('conversation');
    chatAs($this->asha, 'POST', "conversations/{$id}/messages", ['body' => 'Hi'])->assertOk();

    $mine = ['socket_id' => '1.2', 'channel_name' => 'private-'.ChatSignal::channel($this->asha->user_id)];
    chatAs($this->asha, 'POST', 'line', $mine)->assertOk()->assertJson(['auth' => 'k:'.hash_hmac('sha256', '1.2:'.$mine['channel_name'], 's')]);
    chatAs($this->ravi, 'POST', 'line', $mine)->assertForbidden();
});
