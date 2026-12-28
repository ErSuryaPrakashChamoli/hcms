<?php

use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Support\RecruitmentReviewTaskSource;
use App\Domain\Experience\Services\ExperienceTasks;
use App\Domain\Integration\Models\InboundEvent;
use App\Domain\Integration\Services\InboundEvents;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Filament\Pages\NotificationCenter;
use App\Filament\Pages\RecruitmentConnection;
use Livewire\Livewire;

require_once __DIR__.'/RecruitmentTestHelpers.php';

/* What a recruitment system sent and HumIQ parked: the people who answer it are told, find it in their tasks, and answer it from there. */

beforeEach(function () {
    $this->travelTo('2026-12-28 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->company = Company::factory()->create(['code' => 'ACME', 'name' => 'Acme India']);
    $this->department = Department::factory()->create(['code' => 'ENG', 'name' => 'Engineering']);
    $this->rms = rmsConnection([$this->company->id], 'handed_over');
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->send = function (string $eventId, string $type, string $department = 'Research') {
        $data = rmsPayload(['position' => ['location' => null, 'designation' => null, 'employment_type' => null, 'department' => $department],
            'handover' => ['reference' => 'HO-0001', 'handed_over_at' => '2026-12-28T09:00:00Z', 'preboarding_completed_at' => '2026-12-27T17:00:00Z']]);
        $body = rmsBody($eventId, $type, $data);
        actAsTenant(null);
        $this->call('POST', '/api/v1/integrations/rms/events', [], [], [], $this->transformHeadersToServerVars(rmsHeaders($this->rms, $body, $eventId)), $body)->assertStatus(202);
        $this->flushHeaders();
        actAsTenant($this->tenant);

        return InboundEvent::query()->where('external_event_id', $eventId)->sole();
    };
    // An offer that has its own question, parked before the hand-over.
    $this->parkOffer = function () {
        $this->rms['system']->update(['settings' => ['create_on' => 'offer_accepted'] + (array) $this->rms['system']->settings]);

        return ($this->send)('evt-1', 'offer.accepted');
    };
    $this->notices = fn () => NotificationDelivery::query()->where('event', 'employee.recruitment_hand_over_waiting')->where('user_id', $this->hr->id)->where('channel', 'in_app')->orderBy('id')->get();
});

it('tells the people who answer of a parked offer, and of the hand-over held behind it once', function () {
    expect(($this->parkOffer)()->status)->toBe('needs_review')
        ->and(($this->notices)()->pluck('subject')->all())->toBe(['Recruitment update waiting for an answer: Asha Verma']);

    expect(($this->send)('evt-2', 'candidate.handed_over')->review[0]['kind'])->toBe('waiting');
    ($this->send)('evt-3', 'candidate.handed_over');

    $notices = ($this->notices)();
    expect($notices->pluck('subject')->all())->toBe(['Recruitment update waiting for an answer: Asha Verma', 'Hand-over waiting for an answer: Asha Verma'])
        ->and($notices->last()->body)->toContain('Research')->not->toContain('1200000')
        ->and(NotificationDelivery::query()->where('event', 'employee.recruitment_hand_over_waiting')->where('user_id', $this->hr->id)->where('channel', 'email')->count())->toBe(2);
});

it('lists one task per question for the people who answer only, and it opens the answer form', function () {
    $offer = ($this->parkOffer)();
    $handOver = ($this->send)('evt-2', 'candidate.handed_over');

    $tasks = app(ExperienceTasks::class)->for($this->hr, null)->where('kind', 'recruitment_review');
    $url = RecruitmentConnection::getUrl(['system' => $this->rms['system']->id, 'tableAction' => 'answer', 'tableActionRecord' => $offer->id]);
    expect($tasks)->toHaveCount(1)->and($tasks->first()->url)->toBe($url)
        ->and(app(RecruitmentReviewTaskSource::class)->tasksFor(tenantUser($this->tenant, ['integration.view', 'employee.lifecycle']), null))->toBeEmpty();

    $this->actingAs($this->hr);
    // The notice of the hand-over that waits opens the offer's question.
    expect(app(NotificationCenter::class)->linkFor($handOver->getMorphClass(), $handOver->id))->toBe($url);
    Livewire::withQueryParams(['system' => $this->rms['system']->id, 'tableAction' => 'answer', 'tableActionRecord' => $offer->id])
        ->test(RecruitmentConnection::class)->assertOk()->call('mountDefaultActions')
        ->assertMountedActionModalSee('Needs review: APP-0001')->assertMountedActionModalSee('Research');
    $this->get($url)->assertOk();
});

it('answers the earlier event from the row that waits, and everything is applied', function () {
    $offer = ($this->parkOffer)();
    $handOver = ($this->send)('evt-2', 'candidate.handed_over');
    $this->actingAs($this->hr);

    Livewire::test(RecruitmentConnection::class, ['system' => $this->rms['system']->id])
        ->assertTableActionVisible('answer', $handOver)->callTableAction('answer', $handOver, ['map_0' => $this->department->id]);

    expect($offer->refresh()->status)->toBe('succeeded')->and($handOver->refresh()->status)->toBe('succeeded')
        ->and(Employee::query()->where('source', 'rms')->count())->toBe(1)
        ->and(app(ExperienceTasks::class)->for($this->hr, null)->where('kind', 'recruitment_review'))->toBeEmpty();
});

it('goes on with the other due events after one is parked by the scheduled run', function () {
    $offer = ($this->parkOffer)();
    InboundEvent::query()->whereKey($offer->id)->update(['status' => 'received', 'next_attempt_at' => now()]);

    expect(app(InboundEvents::class)->processDue()['needs_review'])->toBe(1);
});

it('says when no receiver URL is set yet', function () {
    $rms = rmsConnection([$this->company->id], 'handed_over', null, 'rms2');
    $this->actingAs($this->hr);

    Livewire::test(RecruitmentConnection::class, ['system' => $rms['system']->id])->assertSee('No receiver URL yet')->assertDontSee('[invalid url]');
});
