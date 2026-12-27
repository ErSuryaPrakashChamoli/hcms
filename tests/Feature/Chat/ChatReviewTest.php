<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Chat\Services\ChatReview;
use App\Domain\Lifecycle\Enums\LifecycleState;

require_once __DIR__.'/ChatTestHelpers.php';

/* An administrator reads colleagues' conversations: with the permission, with a reason, read only and recorded. */

beforeEach(function () {
    chatSetUp($this);
    $this->admin = chatPerson('Farah', null, [ChatReview::PERMISSION]);
    $this->talk = chatAs($this->asha, 'POST', 'direct', ['user' => $this->ravi->user_id])->json('conversation');
    chatAs($this->asha, 'POST', "conversations/{$this->talk}/messages", ['body' => 'Between us'])->assertOk();
    $this->begin = ['user' => $this->asha->user_id, 'reason' => 'Complaint 14 about conduct'];
});

it('reads a colleague\'s conversations with a reason, and records it without what was written', function () {
    chatAs($this->admin, 'POST', 'review', ['reason' => '  no ', ...['user' => $this->asha->user_id]])->assertStatus(422);
    $begun = chatAs($this->admin, 'POST', 'review', $this->begin)->assertOk()->json();
    expect($begun['conversations'])->toHaveCount(1)->and($begun['conversations'][0])->toMatchArray(['id' => $this->talk, 'with' => $this->ravi->user_id]);
    chatAs($this->admin, 'GET', "review/{$begun['review']}/{$this->talk}")->assertOk()->assertJsonPath('messages.0.body', 'Between us');
    chatAs($this->admin, 'GET', "review/{$begun['review']}/{$this->talk}")->assertOk();

    $events = AuditEvent::query()->where('module', 'chat')->orderBy('id')->get();
    expect($events->map(fn ($e) => $e->action->value ?? $e->action)->all())->toBe(['CONVERSATIONS_REVIEWED', 'CONVERSATION_REVIEWED'])
        ->and($events->pluck('reason')->unique()->all())->toBe(['Complaint 14 about conduct'])->and($events->toJson())->not->toContain('Between us');
    // Reading leaves no trace in the conversation and gives no way to write in it.
    expect(chatSync($this->ravi)['conversations'][0]['unread'])->toBe(1);
    chatAs($this->admin, 'POST', "conversations/{$this->talk}/messages", ['body' => 'Hi'])->assertStatus(422);
});

it('is closed to everyone else, to other people\'s conversations and after its time', function () {
    chatAs($this->boss, 'POST', 'review', $this->begin)->assertStatus(422);
    $review = chatAs($this->admin, 'POST', 'review', $this->begin)->json('review');
    chatAs($this->boss, 'GET', "review/{$review}/{$this->talk}")->assertStatus(422);
    $elsewhere = chatAs($this->boss, 'POST', 'direct', ['user' => $this->ravi->user_id])->json('conversation');
    chatAs($this->admin, 'GET', "review/{$review}/{$elsewhere}")->assertStatus(422);
    $this->travel(31)->minutes();
    chatAs($this->admin, 'GET', "review/{$review}/{$this->talk}")->assertStatus(422);
    $stranger = tenantUser($this->other);
    actAsTenant($this->tenant);
    chatAs($this->admin, 'POST', 'review', ['user' => $stranger->id, 'reason' => 'Complaint'])->assertStatus(422);
});

it('finds people who have left only for whoever may read conversations', function () {
    $this->asha->forceFill(['lifecycle_state' => LifecycleState::Exited])->saveQuietly();
    expect(chatAs($this->boss, 'GET', 'people?q=ash&former=1')->json('people'))->toBe([])
        ->and(chatAs($this->admin, 'GET', 'people?q=ash&former=1')->json('people.0.id'))->toBe($this->asha->user_id);
});

it('offers whole departments to those who make groups', function () {
    chatAs($this->asha, 'GET', 'teams')->assertForbidden();
    expect(chatAs($this->lead, 'GET', 'teams')->assertOk()->json('teams.0'))->toBe(['id' => 0, 'name' => 'Everyone', 'people' => 4])
        ->and(collect(chatAs($this->lead, 'GET', 'teams/0')->json('people'))->pluck('id')->all())->toEqualCanonicalizing([$this->boss->user_id, $this->asha->user_id, $this->ravi->user_id, $this->admin->user_id]);
});
