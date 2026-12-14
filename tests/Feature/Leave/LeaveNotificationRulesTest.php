<?php

use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveAccrual;
use App\Domain\Leave\Services\Leaves;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Notifications\Models\NotificationRule;
use App\Domain\Notifications\Models\NotificationTemplate;

require_once __DIR__.'/LeaveTestHelpers.php';
require_once __DIR__.'/../Attendance/AttendanceTestHelpers.php';
require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';

/*
| Go-live capability review: leave notifications through a tenant notification rule (NotificationEventBridge::onLeave →
| NotificationEngine). A rule on leave applied, approved or rejected tells exactly the rule's audience, with the subject
| rendered from the leave; nobody else is told, and a rule whose conditions do not match tells nobody.
*/

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00'); // Monday
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    leavePolicy(['EL' => ['days' => 24, 'accrual_frequency' => 'annual', 'min_notice_days' => 2, 'negative_balance_limit' => 0, 'max_consecutive_days' => 0]]);
    $schedule = weeklySchedule(generalShift());
    $this->manager = employeeWithUser();
    $this->employee = employeeWithUser($this->manager, ['leave.apply', 'task.view', 'task.act']);
    forceLifecycle($this->employee, LifecycleState::Active, ['joining_date' => '2025-01-01']);
    assignSchedule($this->employee, $schedule);
    app(LeaveAccrual::class)->accrue($this->employee);
    $this->bystander = employeeWithUser($this->manager);
    $this->observer = tenantUser($this->tenant, ['leave.view']);
    $this->leaves = app(Leaves::class);
    $this->el = LeaveType::query()->where('code', 'EL')->firstOrFail();

    $rule = function (string $event, string $subject, array $audience, array $conditions = []) {
        $template = NotificationTemplate::create(['key' => 'test_'.str_replace('.', '_', $event).'_'.count($conditions), 'name' => $event, 'subject' => $subject, 'body' => 'Leave {{ leave.from }} to {{ leave.to }}']);

        return NotificationRule::create(['name' => $event, 'event' => $event, 'audience' => $audience, 'channels' => ['in_app'], 'notification_template_id' => $template->id, 'conditions' => $conditions]);
    };
    $rule('leave.requested', 'Leave applied: {{ employee.name }}, {{ leave.leave_type }} {{ leave.from }} to {{ leave.to }} ({{ leave.days }} day(s))',
        [['type' => 'manager'], ['type' => 'user', 'user_id' => $this->observer->id]]);
    // Same event, a condition the request does not meet: nobody is told by this rule.
    $rule('leave.requested', 'Sick leave applied: {{ employee.name }}', [['type' => 'user', 'user_id' => $this->hr->id]], [['field' => 'leave.leave_type', 'operator' => 'equals', 'value' => 'SL']]);
    $rule('leave.approved', 'Your {{ leave.leave_type }} leave from {{ leave.from }} is approved: {{ leave.note }}', [['type' => 'subject']]);
    $rule('leave.rejected', '{{ employee.name }}: {{ leave.leave_type }} leave rejected ({{ leave.note }})', [['type' => 'subject'], ['type' => 'manager']]);
});

/** @return array<int, string> user id => subject of the deliveries for one event, by user id */
function leaveRuleDeliveries(string $event, LeaveRequest $request): array
{
    return NotificationDelivery::query()->where('event', $event)->where('source_type', $request->getMorphClass())->where('source_id', $request->id)
        ->orderBy('user_id')->pluck('subject', 'user_id')->all();
}

it('tells the leave-applied rule\'s audience, with the rendered subject, and nobody else', function () {
    $request = $this->leaves->request($this->employee, $this->el, '2026-09-23', '2026-09-24', 'Family', requester: $this->employee->user);
    $name = $this->employee->person->display_name;

    $expected = [$this->manager->user_id => "Leave applied: {$name}, EL 2026-09-23 to 2026-09-24 (2 day(s))", $this->observer->id => "Leave applied: {$name}, EL 2026-09-23 to 2026-09-24 (2 day(s))"];
    ksort($expected);
    expect(leaveRuleDeliveries('leave.requested', $request))->toBe($expected)
        ->and(NotificationDelivery::query()->where('event', 'leave.requested')->pluck('channel')->unique()->all())->toBe(['in_app'])
        ->and(NotificationDelivery::query()->whereIn('user_id', [$this->employee->user_id, $this->bystander->user_id, $this->hr->id])->count())->toBe(0)
        ->and(NotificationDelivery::query()->count())->toBe(2);
});

it('tells the approved and rejected rules\' audiences when leave is decided, and nobody else', function () {
    $approved = $this->leaves->request($this->employee, $this->el, '2026-09-23', '2026-09-24', 'Family', requester: $this->employee->user);
    $rejected = $this->leaves->request($this->employee, $this->el, '2026-10-05', '2026-10-06', 'Trip', requester: $this->employee->user);
    $applied = NotificationDelivery::query()->count();
    expect($applied)->toBe(4);

    $this->leaves->approve($approved, 'Enjoy', $this->manager->user);
    expect(leaveRuleDeliveries('leave.approved', $approved))->toBe([$this->employee->user_id => 'Your EL leave from 2026-09-23 is approved: Enjoy'])
        ->and(NotificationDelivery::query()->count())->toBe($applied + 1);

    $this->leaves->reject($rejected, 'Team offsite', $this->manager->user);
    $name = $this->employee->person->display_name;
    $expected = [$this->employee->user_id => "{$name}: EL leave rejected (Team offsite)", $this->manager->user_id => "{$name}: EL leave rejected (Team offsite)"];
    ksort($expected);
    expect(leaveRuleDeliveries('leave.rejected', $rejected))->toBe($expected)
        ->and(leaveRuleDeliveries('leave.rejected', $approved))->toBe([])
        ->and(leaveRuleDeliveries('leave.approved', $rejected))->toBe([])
        ->and(NotificationDelivery::query()->count())->toBe($applied + 3)
        ->and(NotificationDelivery::query()->whereIn('user_id', [$this->bystander->user_id, $this->hr->id])->count())->toBe(0)
        ->and(NotificationDelivery::query()->where('user_id', $this->observer->id)->where('event', '!=', 'leave.requested')->count())->toBe(0);
});
