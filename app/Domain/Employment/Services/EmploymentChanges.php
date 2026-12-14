<?php

namespace App\Domain\Employment\Services;

use App\Domain\Compensation\Exceptions\CompensationRuleViolation;
use App\Domain\Compensation\Models\CompensationChange;
use App\Domain\Compensation\Services\SalaryAssignments;
use App\Domain\Employment\Actions\ChangeManagerAction;
use App\Domain\Employment\Actions\PromoteEmployeeAction;
use App\Domain\Employment\Events\EmploymentEvent;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Employment\Models\EmploymentChangeRequest;
use App\Domain\Employment\Models\ReportingRelationship;
use App\Domain\Employment\Models\TransferRequest;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Notifications\Services\Notifier;
use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Workflow\Enums\InstanceStatus;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Domain\Workflow\Services\WorkflowEngine;
use App\Domain\Workflow\Support\RequestWorkflows;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * HCM programme (capability row B): promotions, transfers and reporting-manager changes asked for by a line manager (for a
 * direct report) or by HR, applied only once approved.
 *
 * - Who may ask and who decides: EmploymentChangeAccess (checked here again, whatever the screen).
 * - A promotion or manager change is an EmploymentChangeRequest. Raising it fires employee.promotion_requested /
 *   employee.manager_change_requested: a published workflow listening for it (or running on these requests) decides it
 *   (RequestWorkflows, EmploymentChangeWorkflowBridge). With none, `employee.changes.without_workflow` decides: approval
 *   (default) = someone else with employee.position decides it in the Approval Center; direct_for_hr = a request HR raises
 *   is applied at once (a manager's request still waits for HR).
 * - A transfer is the existing transfer request and its approval (TransferRequests): this only lets a line manager start one.
 * - Approving applies the change through the effective-dated actions: PromoteEmployeeAction (the one promotion path) and
 *   ChangeManagerAction::change (its own rules: permission, scope, no loops). A promotion's pay change is proposed through
 *   Compensation (SalaryAssignments → CompensationChanges, change type promotion) in the approver's name and goes on through
 *   its own review, approval and execution by other people; it is never approved here. If anything refuses, nothing is
 *   applied and the request stays pending. Rejecting leaves every record as it was.
 */
final class EmploymentChanges
{
    public const SETTING = 'employee.changes.without_workflow';

    public const WITHOUT_WORKFLOW = ['approval' => 'HR approves', 'direct_for_hr' => 'Applied at once when HR asks'];

    /** Position fields a line manager may ask a promotion to change. */
    public const MANAGER_DIMENSIONS = ['designation_id', 'level_id', 'grade_id', 'department_id', 'team_id'];

    /** Further position attributes HR passes from Transfer / promote: the seat, the FTE, fields removed. */
    private const HR_EXTRAS = ['position_id', 'fte', 'vacate_position', 'clear'];

    public function __construct(
        private readonly EmploymentChangeAccess $access,
        private readonly SettingsRepository $settings,
        private readonly Notifier $notifier,
    ) {}

    /** What happens to a request no workflow takes: approval (the default) or direct_for_hr. */
    public function withoutWorkflow(): string
    {
        $value = (string) ($this->settings->get(self::SETTING, 'approval') ?? 'approval');

        return array_key_exists($value, self::WITHOUT_WORKFLOW) ? $value : 'approval';
    }

    /** 'hr', 'manager' or null (EmploymentChangeAccess::initiator). */
    public function initiator(User $user, Employee $employee): ?string
    {
        return $this->access->initiator($user, $employee);
    }

    /**
     * @param  array{effective_date?: mixed, changes?: array<string, mixed>, new_manager_id?: mixed, pay?: array<string, mixed>|null, reason?: mixed}  $data
     */
    public function requestPromotion(Employee $employee, array $data, User $by): EmploymentChangeRequest
    {
        $as = $this->mayAsk($by, $employee);
        $date = $this->date($data['effective_date'] ?? null);
        $reason = $this->reason($data['reason'] ?? null);
        $changes = $this->promotionChanges($employee, (array) ($data['changes'] ?? []), $as, $date);
        $managerId = $this->managerId($employee, $data['new_manager_id'] ?? null, false, $by);

        return $this->open($employee, 'promotion', $date, ['changes' => $changes, 'new_manager_id' => $managerId, 'pay' => $this->pay($data['pay'] ?? null)], $reason, $as, $by);
    }

    /** @param  array{effective_date?: mixed, new_manager_id?: mixed, reason?: mixed}  $data */
    public function requestManagerChange(Employee $employee, array $data, User $by): EmploymentChangeRequest
    {
        $as = $this->mayAsk($by, $employee);
        $date = $this->date($data['effective_date'] ?? null);
        $reason = $this->reason($data['reason'] ?? null);
        $managerId = (int) $this->managerId($employee, $data['new_manager_id'] ?? null, true, $by);
        $current = ReportingRelationship::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)
            ->where('is_primary', true)->effectiveOn($date)->value('manager_id');
        if ($current !== null && (int) $current === $managerId) {
            throw new RuntimeException('That person is already the reporting manager on that date.');
        }

        return $this->open($employee, 'manager_change', $date, ['new_manager_id' => $managerId], $reason, $as, $by);
    }

    /**
     * A transfer: the existing transfer request and its approval (TransferRequests, which checks who may ask again).
     *
     * @param  array{effective_date?: mixed, changes?: array<string, mixed>, new_manager_id?: mixed, workforce_reason_id?: mixed, reason?: mixed}  $data
     */
    public function requestTransfer(Employee $employee, array $data, User $by): TransferRequest
    {
        $this->mayAsk($by, $employee);

        return app(TransferRequests::class)->request($employee, (string) ($data['effective_date'] ?? ''), array_intersect_key((array) ($data['changes'] ?? []), EmployeePosition::DIMENSIONS),
            filled($data['new_manager_id'] ?? null) ? (int) $data['new_manager_id'] : null, filled($data['workforce_reason_id'] ?? null) ? (int) $data['workforce_reason_id'] : null,
            filled($data['reason'] ?? null) ? trim(strip_tags((string) $data['reason'])) : null, $by);
    }

    /**
     * Someone else with employee.position who reaches the employee (and the new manager); for a promotion with a pay change
     * also compensation.propose, as the pay change is proposed in their name. $employee / $manager: already read (lists).
     */
    public function mayDecide(User $user, EmploymentChangeRequest $request, ?Employee $employee = null, ?Employee $manager = null): bool
    {
        if (! $request->isPending()) {
            return false;
        }
        $employee ??= Employee::query()->withoutGlobalScope(AccessScope::class)->find($request->employee_id);
        $manager ??= $request->new_manager_id !== null ? Employee::query()->withoutGlobalScope(AccessScope::class)->find($request->new_manager_id) : null;
        if ($employee === null || ($request->new_manager_id !== null && $manager === null)) {
            return false;
        }
        if ($request->kind === 'promotion' && (array) ($request->pay ?? []) !== [] && ! $user->hasPermission('compensation.propose')) {
            return false;
        }

        return $this->access->mayDecide($user, $employee, $request->requested_by !== null ? (int) $request->requested_by : null, $manager);
    }

    /** Approve and apply in the approver's name. $viaWorkflow: called by the workflow bridge for the run that decided it. */
    public function approve(EmploymentChangeRequest $request, User $actor, ?string $note = null, bool $viaWorkflow = false): EmploymentChangeRequest
    {
        return $this->decide($request, $actor, 'approved', $note, $viaWorkflow);
    }

    public function reject(EmploymentChangeRequest $request, User $actor, ?string $note, bool $viaWorkflow = false): EmploymentChangeRequest
    {
        if (trim(strip_tags((string) $note)) === '') {
            throw new RuntimeException('Say why the request is rejected.');
        }

        return $this->decide($request, $actor, 'rejected', $note, $viaWorkflow);
    }

    /** The requester calls off their own request while it waits (its workflow run, if any, is cancelled). */
    public function cancel(EmploymentChangeRequest $request, User $actor, ?string $reason = null): EmploymentChangeRequest
    {
        if ($request->requested_by === null || (int) $request->requested_by !== (int) $actor->id) {
            throw new RuntimeException('Only the person who asked for it can call it off.');
        }

        return DB::transaction(function () use ($request, $reason) {
            $locked = $this->lockPending($request);
            $reason = trim(strip_tags((string) $reason)) ?: 'Called off by the requester';
            $locked->withAuditReason($reason, $locked->reference())->update(['status' => 'cancelled', 'open_key' => null, 'decided_at' => now(), 'decision_note' => mb_substr($reason, 0, 1000)]);
            WorkflowInstance::query()->where('subject_type', $locked->getMorphClass())->where('subject_id', $locked->getKey())
                ->whereIn('status', InstanceStatus::inFlight())->get()
                ->each(fn (WorkflowInstance $run) => app(WorkflowEngine::class)->cancel($run, 'Request called off'));

            return $locked;
        });
    }

    // --- raising ------------------------------------------------------------------------------------------------------

    private function mayAsk(User $by, Employee $employee): string
    {
        $as = $this->access->initiator($by, $employee)
            ?? throw new RuntimeException('You can ask for changes only for people in your team or your scope, and never for yourself.');
        if (! ($employee->lifecycle_state?->isEmployed() ?? false)) {
            throw new RuntimeException('Only a current employee can be promoted, transferred or given a new manager.');
        }

        return $as;
    }

    /** @param  array<string, mixed>  $content */
    private function open(Employee $employee, string $kind, Carbon $date, array $content, string $reason, string $as, User $by): EmploymentChangeRequest
    {
        $busy = 'A '.mb_strtolower(EmploymentChangeRequest::KINDS[$kind]).' request for this employee is already waiting.';

        try {
            return DB::transaction(function () use ($employee, $kind, $date, $content, $reason, $as, $by, $busy) {
                $key = $employee->id.':'.$kind;
                if (EmploymentChangeRequest::query()->withoutGlobalScope(AccessScope::class)->where('open_key', $key)->exists()) {
                    throw new RuntimeException($busy);
                }
                $request = new EmploymentChangeRequest($content + [
                    'employee_id' => $employee->id, 'kind' => $kind, 'effective_date' => $date, 'reason' => $reason,
                    'initiated_as' => $as, 'status' => 'pending', 'open_key' => $key, 'requested_by' => $by->id,
                ]);
                $request->withAuditReason($reason)->save();

                return $this->route($request, $employee, $by);
            });
        } catch (UniqueConstraintViolationException) {
            throw new RuntimeException($busy);
        }
    }

    /** Raise the event (workflows start on it), then route: a workflow, at once for HR (by setting), or the Approval Center. */
    private function route(EmploymentChangeRequest $request, Employee $employee, User $by): EmploymentChangeRequest
    {
        EmploymentEvent::dispatch('employee.'.$request->kind.'_requested', $employee, $request, $this->context($request));
        $request->refresh();
        if (! $request->isPending()) {
            return $request; // a workflow decided it already
        }
        if (RequestWorkflows::inFlight($request, [$request->getKey()]) !== []) {
            $request->withAuditReason('Waiting for its approval workflow')->update(['route' => 'workflow']);

            return $request;
        }
        if ($request->initiated_as === 'hr' && $this->withoutWorkflow() === 'direct_for_hr') {
            return $this->apply($this->lockPending($request), $employee, $by, null, 'direct');
        }
        $request->withAuditReason('Waiting for approval')->update(['route' => 'approval']);
        $manager = $request->new_manager_id !== null ? Employee::query()->withoutGlobalScope(AccessScope::class)->find($request->new_manager_id) : null;
        $deciders = $this->access->deciders($employee, (int) $by->id, $manager)
            ->filter(fn (User $u) => $request->kind !== 'promotion' || (array) ($request->pay ?? []) === [] || $u->hasPermission('compensation.propose'));
        if ($deciders->isNotEmpty()) {
            $employee->loadMissing('person');
            try {
                $this->notifier->send($deciders, ['in_app'], $request->kindLabel().' waiting for approval', $request->reference().' · '.$employee->display_name.' · from '.$request->effective_date->format('d M Y'),
                    'employee.'.$request->kind.'_requested', $request);
            } catch (Throwable $e) {
                report($e); // a message that cannot be stored never stops the request
            }
        }

        return $request;
    }

    // --- deciding -----------------------------------------------------------------------------------------------------

    private function decide(EmploymentChangeRequest $request, User $actor, string $status, ?string $note, bool $viaWorkflow): EmploymentChangeRequest
    {
        $current = EmploymentChangeRequest::query()->withoutGlobalScope(AccessScope::class)->find($request->getKey())
            ?? throw new RuntimeException('This request no longer exists.');
        if (! $current->isPending()) {
            throw new RuntimeException('This request is no longer waiting ('.mb_strtolower(EmploymentChangeRequest::STATUSES[$current->status] ?? $current->status).').');
        }
        if (! $viaWorkflow && RequestWorkflows::inFlight(new EmploymentChangeRequest, [$current->getKey()]) !== []) {
            throw new RuntimeException('An approval workflow decides this request.');
        }
        // Approving always needs the decider's own rights (a workflow never weakens them: a step its approver cannot take
        // waits in the Approval Center). A workflow's rejection ends the request whoever took the step: nothing changes.
        if (($status === 'approved' || ! $viaWorkflow) && ! $this->mayDecide($actor, $current)) {
            throw new RuntimeException('You cannot decide this request.');
        }
        $note = trim(strip_tags((string) $note));
        $route = $viaWorkflow ? 'workflow' : 'approval';

        $decided = DB::transaction(function () use ($request, $actor, $status, $note, $route) {
            $locked = $this->lockPending($request);
            $employee = Employee::query()->withoutGlobalScope(AccessScope::class)->findOrFail($locked->employee_id);
            if ($status === 'rejected') {
                $locked->withAuditReason($note !== '' ? $note : 'Rejected', $locked->reference())->update(['status' => 'rejected', 'route' => $route, 'open_key' => null,
                    'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $note !== '' ? mb_substr($note, 0, 1000) : null]);
                EmploymentEvent::dispatch('employee.change_request_rejected', $employee, $locked, $this->context($locked));

                return $locked;
            }

            return $this->apply($locked, $employee, $actor, $note !== '' ? $note : null, $route);
        });
        $this->tellRequester($decided, $actor);

        return $decided;
    }

    /** Apply through the effective-dated actions, then close the request as approved (the caller holds its row lock). */
    private function apply(EmploymentChangeRequest $locked, Employee $employee, User $actor, ?string $note, string $route): EmploymentChangeRequest
    {
        $reason = $locked->reference().' '.$locked->kindLabel().': '.$locked->reason.($note !== null ? ' — '.$note : '');
        $done = [];
        try {
            if ($locked->kind === 'promotion') {
                $position = app(PromoteEmployeeAction::class)->handle($employee, (array) ($locked->changes ?? []), $locked->effective_date, $locked->new_manager_id, $reason);
                $done['employee_position_id'] = $position->id;
                $locked->requirementWarnings = $position->requirementWarnings;
                if ((array) ($locked->pay ?? []) !== []) {
                    $done['compensation_change_id'] = $this->proposePay($employee, $locked, $actor)->id;
                }
            } else {
                $manager = Employee::query()->withoutGlobalScope(AccessScope::class)->findOrFail($locked->new_manager_id);
                $done['reporting_relationship_id'] = app(ChangeManagerAction::class)->change($employee, $manager, $actor, 'line', $locked->effective_date, $reason)->id;
            }
        } catch (InvalidArgumentException $e) {
            // The actions' own rules (position overlap, data requirements, loops): nothing is applied, the request waits.
            throw new RuntimeException($e->getMessage(), 0, $e);
        }
        $locked->withAuditReason($note ?? ($route === 'direct' ? 'Applied at once (raised by HR)' : 'Approved'), $locked->reference())->update([
            'status' => 'approved', 'route' => $route, 'open_key' => null, 'decided_by' => $actor->id, 'decided_at' => now(),
            'decision_note' => $note !== null ? mb_substr($note, 0, 1000) : null,
        ] + $done);
        EmploymentEvent::dispatch('employee.change_request_approved', $employee, $locked, $this->context($locked));

        return $locked;
    }

    /**
     * The promotion's pay change as a compensation proposal (change type promotion), submitted for review in the approver's
     * name: on the structure that applies to the employee in the new position, else the one in force.
     */
    private function proposePay(Employee $employee, EmploymentChangeRequest $request, User $actor): CompensationChange
    {
        $pay = (array) $request->pay;
        $input = ['effective_from' => $request->effective_date->toDateString(), 'change_type' => 'promotion', 'ctc_mode' => $pay['ctc_mode'] ?? 'percent',
            'increase_percent' => $pay['increase_percent'] ?? null, 'ctc_annual' => $pay['ctc_annual'] ?? null,
            'reason' => 'Promotion '.$request->reference().': '.$request->reason];
        $assignments = app(SalaryAssignments::class);
        $refusal = null;
        foreach ([SalaryAssignments::APPLIES, 'keep'] as $structure) {
            try {
                $assignments->check($employee, $input + ['salary_structure_id' => $structure], $actor);

                return $assignments->propose($employee, $input + ['salary_structure_id' => $structure], $actor);
            } catch (CompensationRuleViolation $e) {
                $refusal = $e;
            }
        }

        throw new RuntimeException('The pay change cannot be proposed: '.$refusal?->getMessage());
    }

    private function tellRequester(EmploymentChangeRequest $request, User $actor): void
    {
        if ($request->requested_by === null || (int) $request->requested_by === (int) $actor->id) {
            return;
        }
        $requester = User::forCurrentTenant()->find($request->requested_by);
        if ($requester === null || ! $requester->isActive()) {
            return;
        }
        $name = Employee::query()->withoutGlobalScope(AccessScope::class)->with('person')->find($request->employee_id)?->display_name;
        $what = $request->status === 'approved' ? 'approved' : 'rejected';
        try {
            $this->notifier->send([$requester], ['in_app'], $request->kindLabel().' '.$what, $request->reference().' · '.$name.($request->decision_note ? ' — '.$request->decision_note : ''),
                'employee.change_request_'.$what, $request);
        } catch (Throwable $e) {
            report($e); // a message that cannot be stored never undoes the decision
        }
    }

    private function lockPending(EmploymentChangeRequest $request): EmploymentChangeRequest
    {
        $locked = EmploymentChangeRequest::query()->withoutGlobalScope(AccessScope::class)->whereKey($request->getKey())->lockForUpdate()->firstOrFail();
        if (! $locked->isPending()) {
            throw new RuntimeException('This request is no longer waiting ('.mb_strtolower(EmploymentChangeRequest::STATUSES[$locked->status] ?? $locked->status).').');
        }

        return $locked;
    }

    // --- checks -------------------------------------------------------------------------------------------------------

    /**
     * The position attributes a promotion changes: the position fields (a line manager: designation, level, grade,
     * department, team), plus for HR the seat, FTE and fields removed. Something must differ from the position held on
     * the date, and the date must come after it (positions never overlap).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function promotionChanges(Employee $employee, array $input, string $as, Carbon $date): array
    {
        $allowed = $as === 'hr' ? [...array_keys(EmployeePosition::DIMENSIONS), ...self::HR_EXTRAS] : self::MANAGER_DIMENSIONS;
        $changes = [];
        foreach (array_intersect_key($input, array_flip($allowed)) as $key => $value) {
            if ($key === 'clear') {
                $clear = array_values(array_filter((array) $value, fn ($c) => is_string($c) && array_key_exists($c, EmployeePosition::DIMENSIONS)));
                if ($clear !== []) {
                    $changes['clear'] = $clear;
                }

                continue;
            }
            if ($key === 'vacate_position') {
                if ((bool) $value) {
                    $changes['vacate_position'] = true;
                }

                continue;
            }
            if ($value === null || $value === '') {
                continue;
            }
            if (! is_numeric($value)) {
                throw new RuntimeException('Choose each new value from the list.');
            }
            $changes[$key] = $key === 'fte' ? (float) $value : (int) $value;
        }
        foreach (array_intersect_key($changes, EmployeePosition::DIMENSIONS) as $column => $id) {
            [$relation, $label] = EmployeePosition::DIMENSIONS[$column];
            if (! (new EmployeePosition)->{$relation}()->getRelated()->newQuery()->whereKey($id)->exists()) {
                throw new RuntimeException('Choose the '.mb_strtolower($label).' from the list.');
            }
        }

        $held = EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)->effectiveOn($date)->orderByDesc('effective_from')->first();
        $differs = collect($changes)->contains(fn ($value, string $key) => ! array_key_exists($key, EmployeePosition::DIMENSIONS) || (int) $held?->getAttribute($key) !== (int) $value);
        if (! $differs) {
            throw new RuntimeException('Choose what the promotion changes.');
        }
        if ($held !== null && $held->effective_from->gte($date)) {
            throw new RuntimeException('The promotion must start after the current position ('.$held->effective_from->format('d M Y').').');
        }
        $later = EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)->where('effective_from', '>', $date->toDateString())->min('effective_from');
        if ($later !== null) {
            throw new RuntimeException('A position already starts on '.Carbon::parse($later)->format('d M Y').': choose a later date.');
        }

        return $changes;
    }

    /** The new manager: a current employee, not the employee, within the requester's scope (as ChangeManagerAction::change asks). */
    private function managerId(Employee $employee, mixed $value, bool $required, User $by): ?int
    {
        if ($value === null || $value === '') {
            if ($required) {
                throw new RuntimeException('Choose the new manager.');
            }

            return null;
        }
        if (! is_numeric($value)) {
            throw new RuntimeException('Choose the new manager from the list.');
        }
        if ((int) $value === (int) $employee->id) {
            throw new RuntimeException('An employee cannot report to themselves.');
        }
        $manager = Employee::query()->withoutGlobalScope(AccessScope::class)->find((int) $value);
        if ($manager === null || ! app(AccessScopes::class)->allows($by, $manager)) {
            throw new RuntimeException('Choose the new manager from the list.');
        }
        if (! ($manager->lifecycle_state?->isEmployed() ?? false)) {
            throw new RuntimeException('Choose a current employee as the new manager.');
        }

        return (int) $manager->id;
    }

    /** @return array{ctc_mode: string, increase_percent?: float, ctc_annual?: float}|null */
    private function pay(mixed $pay): ?array
    {
        if (! is_array($pay) || blank($pay['ctc_mode'] ?? null)) {
            return null;
        }
        if ($pay['ctc_mode'] === 'percent') {
            $percent = $pay['increase_percent'] ?? null;
            if (! is_numeric($percent) || (float) $percent <= 0 || (float) $percent > 1000) {
                throw new RuntimeException('Give the pay increase as a percentage above 0 and at most 1000.');
            }

            return ['ctc_mode' => 'percent', 'increase_percent' => round((float) $percent, 2)];
        }
        if ($pay['ctc_mode'] === 'amount') {
            $ctc = $pay['ctc_annual'] ?? null;
            if (! is_numeric($ctc) || (float) $ctc <= 0 || (float) $ctc >= 1e12) {
                throw new RuntimeException('Give the new annual CTC.');
            }

            return ['ctc_mode' => 'amount', 'ctc_annual' => round((float) $ctc, 2)];
        }

        throw new RuntimeException('Choose how the pay changes.');
    }

    private function date(mixed $value): Carbon
    {
        try {
            if ($value === null || $value === '') {
                throw new RuntimeException;
            }

            return Carbon::parse((string) $value)->startOfDay();
        } catch (Throwable) {
            throw new RuntimeException('Give the effective date.');
        }
    }

    private function reason(mixed $value): string
    {
        $reason = trim(strip_tags((string) $value));
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw new RuntimeException('Give the reason (up to 1000 characters).');
        }

        return $reason;
    }

    /** @return array<string, scalar|null> references only (notification rules and workflow conditions read them; never pay) */
    private function context(EmploymentChangeRequest $request): array
    {
        return ['reference' => $request->reference(), 'kind' => (string) $request->kind, 'kind_label' => $request->kindLabel(),
            'effective_date' => $request->effective_date?->toDateString(), 'initiated_as' => (string) $request->initiated_as,
            'route' => (string) ($request->route ?? ''), 'status' => (string) $request->status, 'pay_change' => (array) ($request->pay ?? []) !== []];
    }
}
