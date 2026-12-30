<?php

namespace App\Domain\Experience\Services;

use App\Domain\Attendance\Models\AttendanceRegularisation;
use App\Domain\Compensation\Models\CompensationChange;
use App\Domain\Compensation\Services\CompensationAccess;
use App\Domain\Compensation\Support\CompensationDuties;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\ReportingRelationship;
use App\Domain\Experience\Contracts\ApprovalSource;
use App\Domain\Experience\Contracts\DescribesApprovalKinds;
use App\Domain\Experience\Contracts\SupportsSendBack;
use App\Domain\Experience\Support\ApprovalItem;
use App\Domain\Experience\Support\InboxActions;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Identity\Services\AuthorizationContext;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveBalances;
use App\Domain\Leave\Services\LeaveYear;
use App\Domain\Letters\Models\Letter;
use App\Domain\People\Models\ProfileChangeRequest;
use App\Domain\People\Services\ProfileChanges;
use App\Domain\Workflow\Enums\InstanceStatus;
use App\Domain\Workflow\Enums\TaskStatus;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Domain\Workflow\Models\WorkflowTask;
use App\Domain\Workflow\Services\InboxArchives;
use App\Domain\Workflow\Services\RequestReturns;
use App\Domain\Workflow\Services\TaskDelegations;
use App\Domain\Workflow\Support\RequestWorkflows;
use App\Filament\Resources\AttendanceRegularisations\AttendanceRegularisationResource;
use App\Filament\Resources\CompensationChanges\CompensationChangeResource;
use App\Filament\Resources\LeaveRequests\LeaveRequestResource;
use App\Filament\Resources\Letters\LetterResource;
use App\Filament\Resources\WorkflowInstances\WorkflowInstanceResource;
use App\Support\Money\IndianNumber;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * UX: the Approval Center read model. It gathers the decisions waiting for the viewer from the systems
 * of record (workflow tasks, leave, regularisations, compensation changes, letters) and keeps only those
 * the viewer's existing policies allow them to decide. It owns no state and decides nothing:
 * ApprovalDecisions sends each decision to the owning domain service, which checks again.
 */
final class ApprovalCenter
{
    private const SCAN = 200;

    /** HROne setup parity P3: the request types the center gathers itself (sources add theirs). */
    public const KINDS = [
        'workflow_task' => 'Workflow step', 'leave' => 'Leave', 'leave_cancellation' => 'Leave cancellation',
        'regularisation' => 'Attendance regularisation', 'compensation' => 'Compensation change', 'letter' => 'Letter',
    ];

    /** HROne setup parity P3: built-in types that may be sent back (a workflow run, or a pending leave request). */
    private const SEND_BACK = ['workflow_task', 'leave'];

    /** @var array<string, Collection<int, ApprovalItem>> */
    private array $memo = [];

    /** @var array<int, int> */
    private array $teamAway = [];

    /** @var array<string, bool> memo key => a source returned SCAN rows, so more may be waiting than are listed */
    private array $capped = [];

    /** @var array<string, Collection<int, ApprovalItem>> HROne setup parity P4: memo key => the person's archived items */
    private array $archived = [];

    private string $scanning = '';

    /** HROne setup parity P4: while gathering a delegator's queue for their delegate (delegations never chain). */
    private bool $forDelegate = false;

    public function __construct(private readonly TenantContext $tenants) {}

    /** @return list<ApprovalSource> the tagged extension sources (HROne parity) */
    public static function sources(): array
    {
        return array_values(iterator_to_array(app()->tagged('humiq.approval_sources'), false));
    }

    /**
     * HROne setup parity P3 (Inbox actions): every request type the Approval Center lists, by name — its own and those of
     * each tagged source (named by the source when it implements DescribesApprovalKinds). Settings inbox.*.types and
     * the Setup centre's `approval_kinds` options read it.
     *
     * @return array<string, string>
     */
    public static function kinds(): array
    {
        $kinds = self::KINDS;
        foreach (self::sources() as $source) {
            $labels = $source instanceof DescribesApprovalKinds ? $source->kindLabels() : [];
            foreach ($source->types() as $type) {
                $kinds[$type] ??= $labels[$type] ?? Str::headline($type);
            }
        }

        return $kinds;
    }

    /** @return list<string> the request types that can be sent back to their requester (RequestReturns) */
    public static function sendBackKinds(): array
    {
        $kinds = self::SEND_BACK;
        foreach (self::sources() as $source) {
            if ($source instanceof SupportsSendBack) {
                $kinds = [...$kinds, ...array_values(array_intersect($source->sendBackTypes(), $source->types()))];
            }
        }

        return array_values(array_unique($kinds));
    }

    /** @return Collection<int, ApprovalItem> pending decisions, most urgent first */
    public function pending(User $user): Collection
    {
        return $this->gather($user, null);
    }

    /**
     * UX.15.20: the pending decisions about one person (the person workspace), without building the whole
     * queue. Same sources, same policies, each source constrained to that employee.
     *
     * @return Collection<int, ApprovalItem>
     */
    public function pendingAbout(User $user, int $employeeId): Collection
    {
        $key = $this->tenants->id().':'.$user->id;

        return isset($this->memo[$key]) ? $this->memo[$key]->where('subjectEmployeeId', $employeeId)->values() : $this->gather($user, $employeeId);
    }

    /** @return Collection<int, ApprovalItem> */
    private function gather(User $user, ?int $about): Collection
    {
        if (! $this->tenants->has()) {
            return collect();
        }
        $key = $this->tenants->id().':'.$user->id.($about === null ? '' : ':about:'.$about);
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        $this->scanning = $key;
        // UX.15 closure P1-02: one authorisation pass for the whole queue. Every item is still decided by its own
        // policy; inside the pass, scope reachability and "own record" are looked up once instead of per item.
        $items = app(AuthorizationContext::class)->run(fn () => collect([
            fn () => $this->workflowTasks($user, $about),
            fn () => $this->leaveRequests($user, $about),
            fn () => $this->regularisations($user, $about),
            fn () => $this->compensationChanges($user, $about),
            fn () => $this->letters($user, $about),
            // HROne parity: further systems of record plug in as tagged ApprovalSources.
            ...array_map(fn (ApprovalSource $source) => fn () => $source->pending($user, $about), self::sources()),
        ])->flatMap(function (callable $source) {
            try {
                return $source();
            } catch (Throwable $e) {
                report($e);

                return [];
            }
        }));
        $order = ['urgent' => 0, 'today' => 1, 'upcoming' => 2];
        // HROne setup parity P3: while sending back is switched on, a request sent back to its requester waits for them,
        // not for an approver, and the types switched on offer it (nothing is read while it is off).
        if (InboxActions::kinds('send_back') !== []) {
            $returns = app(RequestReturns::class);
            $items = $items->reject(fn (ApprovalItem $i) => $returns->isReturned($i))
                ->map(fn (ApprovalItem $i) => $returns->offers($i, $user) ? $i->withDecision('send_back') : $i);
        }
        // HROne setup parity P4 (out of office): the queues of the people who delegated to this person, as those people see
        // them, for the request types delegated (never the person's own requests, never twice). Nothing is read while
        // delegation is switched off.
        if (! $this->forDelegate && TaskDelegations::switchedOn()) {
            $items = $items->concat($this->delegatedItems($user, $about, $items->pluck('id')->flip()->all()));
        }
        // HROne setup parity P4 (archive): items the person archived leave the queue and its counts (they are not decided).
        $this->archived[$key] = collect();
        $archives = app(InboxArchives::class);
        if ($archives->active()) {
            [$archived, $items] = $items->partition(fn (ApprovalItem $i) => $archives->isArchived($user, $i))->all();
            $this->archived[$key] = $archived->values();
        }

        return $this->memo[$key] = $items->sortBy(fn (ApprovalItem $i) => [$order[$i->group()], $i->dueAt?->timestamp ?? $i->effectiveOn?->timestamp ?? PHP_INT_MAX])->values();
    }

    /**
     * HROne setup parity P4: items waiting for the people who delegated their approvals to this person today, gathered as
     * each delegator sees them (signed in as them, so their scope and permissions decide what is listed).
     *
     * @param  array<string, int>  $own  ids already in the person's own queue (kept once, under their own authority)
     * @return list<ApprovalItem>
     */
    private function delegatedItems(User $user, ?int $about, array $own): array
    {
        $delegations = app(TaskDelegations::class);
        $items = [];
        foreach ($delegations->running($user) as $delegation) {
            $delegator = $delegation->delegator;
            if ($delegator === null) {
                continue;
            }
            $this->forgetMemo($delegator);
            $this->forDelegate = true;
            try {
                $theirs = ScreenAccess::as($delegator, fn () => $this->gather($delegator, $about));
            } catch (Throwable $e) {
                report($e);
                $theirs = collect();
            } finally {
                $this->forDelegate = false;
                $this->forgetMemo($delegator);
            }
            foreach ($theirs as $item) {
                if (isset($own[$item->id]) || isset($items[$item->id]) || ! $delegations->covers($delegation, $item->type)
                    || $delegations->isOwnRequest($user, $item->subjectEmployeeId, $item->record)) {
                    continue;
                }
                $items[$item->id] = $item->delegatedBy((int) $delegation->id, (int) $delegator->id, $delegator->name, $delegation->ends_on);
            }
        }

        return array_values($items);
    }

    /**
     * HROne setup parity P4: the person's archived items that are still waiting (restorable).
     *
     * @return Collection<int, ApprovalItem>
     */
    public function archived(User $user): Collection
    {
        $this->pending($user);

        return $this->archived[$this->tenants->id().':'.$user->id] ?? collect();
    }

    /** @return array{urgent: Collection, today: Collection, upcoming: Collection, completed: Collection} */
    public function grouped(User $user): array
    {
        $pending = $this->pending($user)->groupBy(fn (ApprovalItem $i) => $i->group());

        return ['urgent' => $pending->get('urgent', collect()), 'today' => $pending->get('today', collect()), 'upcoming' => $pending->get('upcoming', collect()), 'completed' => $this->completed($user)];
    }

    /**
     * UX.15.20: whether a source reached its scan limit, so the queue lists the first SCAN of that kind (oldest
     * effective dates first) and more may be waiting. Screens then say "200+" instead of under-counting.
     */
    public function capped(User $user): bool
    {
        $this->pending($user);

        return $this->capped[$this->tenants->id().':'.$user->id] ?? false;
    }

    /** A pending item by id, re-resolved and re-authorised (never trusted from the browser). */
    public function find(User $user, string $id): ?ApprovalItem
    {
        $this->forgetMemo($user);

        return $this->pending($user)->first(fn (ApprovalItem $i) => $i->id === $id);
    }

    /** Cheap count for the navigation badge (cached briefly, cleared after each decision). */
    public function count(User $user): int
    {
        if (! $this->tenants->has()) {
            return 0;
        }

        return (int) Cache::remember($this->countKey($user), 60, fn () => $this->pending($user)->count());
    }

    /**
     * Owner, 2026-12-08: of the count, the items that are decisions (the Inbox lists only these); the rest are workflow steps
     * to do, listed in the Task inbox. Cached like count().
     */
    public function decisionCount(User $user): int
    {
        if (! $this->tenants->has()) {
            return 0;
        }

        return (int) Cache::remember($this->countKey($user).':decisions', 60, fn () => $this->pending($user)->filter(fn (ApprovalItem $i) => $i->isDecision())->count());
    }

    public function forget(User $user): void
    {
        $this->forgetMemo($user);
        Cache::forget($this->countKey($user));
        Cache::forget($this->countKey($user).':decisions');
    }

    private function forgetMemo(User $user): void
    {
        $prefix = $this->tenants->id().':'.$user->id;
        $mine = fn (string $key) => $key === $prefix || str_starts_with($key, $prefix.':about:');
        $this->memo = array_filter($this->memo, fn (string $key) => ! $mine($key), ARRAY_FILTER_USE_KEY);
        $this->capped = array_filter($this->capped, fn (string $key) => ! $mine($key), ARRAY_FILTER_USE_KEY);
        $this->archived = array_filter($this->archived, fn (string $key) => ! $mine($key), ARRAY_FILTER_USE_KEY);
    }

    /** Decisions the viewer took in the last two weeks (their own trail, newest first). */
    public function completed(User $user, int $days = 14): Collection
    {
        if (! $this->tenants->has()) {
            return collect();
        }
        $since = now()->subDays($days);
        $rows = collect();
        WorkflowTask::query()->with('instance')->where(fn ($q) => $q->where('completed_by', $user->id)->orWhere('delegate_id', $user->id))->where('completed_at', '>=', $since)->latest('completed_at')->limit(20)->get()
            ->each(fn (WorkflowTask $t) => $rows->push(['title' => $t->title, 'type' => 'Workflow', 'subject' => $t->instance?->subject_label, 'status' => $t->status->getLabel(), 'at' => $t->completed_at, 'url' => $t->instance ? $this->safeUrl(fn () => WorkflowInstanceResource::getUrl('view', ['record' => $t->instance])) : null]));
        LeaveRequest::query()->with(['employee.person', 'leaveType'])->where('reviewed_by', $user->id)->where('reviewed_at', '>=', $since)->latest('reviewed_at')->limit(20)->get()
            ->each(fn (LeaveRequest $r) => $rows->push(['title' => ($r->leaveType?->name ?? 'Leave').' · '.($r->isHourly() ? $r->quantityLabel() : $this->days($r->days)), 'type' => 'Leave', 'subject' => $r->employee?->display_name, 'status' => ucfirst((string) $r->status), 'at' => $r->reviewed_at, 'url' => $this->safeUrl(fn () => LeaveRequestResource::getUrl('index'))]));
        AttendanceRegularisation::query()->with('employee.person')->where('reviewed_by', $user->id)->where('reviewed_at', '>=', $since)->latest('reviewed_at')->limit(20)->get()
            ->each(fn (AttendanceRegularisation $r) => $rows->push(['title' => 'Attendance correction · '.$r->date?->format('d M'), 'type' => 'Attendance', 'subject' => $r->employee?->display_name, 'status' => ucfirst((string) $r->status), 'at' => $r->reviewed_at, 'url' => $this->safeUrl(fn () => AttendanceRegularisationResource::getUrl('index'))]));

        return $rows->sortByDesc(fn ($r) => $r['at']?->timestamp ?? 0)->take(25)->values();
    }

    /** @return list<ApprovalItem> */
    private function workflowTasks(User $user, ?int $about = null): array
    {
        // HROne parity RQ-8: the starter is read for every item; loaded with the runs so strict models (outside production) never
        // drop the whole source when the person has steps of several runs.
        $tasks = WorkflowTask::query()->with(['instance.workflow', 'instance.starter'])->where('status', TaskStatus::Pending)->actionableBy($user)->orderBy('due_at')->limit(self::SCAN)->get()->tap(fn (Collection $rows) => $this->noteScan($rows));
        $items = [];
        foreach ($tasks as $task) {
            if (! $user->can('act', $task)) {
                continue;
            }
            $instance = $task->instance;
            $subject = $this->subjectOf($instance);
            $employee = $subject instanceof Employee ? $subject : ($subject !== null && isset($subject->employee_id) ? Employee::query()->with('person')->find($subject->employee_id) : null);
            if ($about !== null && (int) $employee?->id !== $about) {
                continue;
            }
            $isApproval = $task->type === 'approval';
            $items[] = new ApprovalItem(
                id: 'workflow_task:'.$task->id,
                type: 'workflow_task',
                typeLabel: $instance?->workflow?->name ?? 'Workflow',
                title: $task->title,
                subject: $employee?->display_name ?? $instance?->subject_label,
                subjectEmployeeId: $employee?->id,
                reason: $task->instructions,
                impact: $subject instanceof LeaveRequest ? $this->leaveImpact($subject) : null,
                effectiveOn: $subject instanceof LeaveRequest ? $subject->from_date : null,
                dueAt: $task->due_at,
                requestedAt: $task->created_at,
                requestedBy: $instance?->starter?->name ?? null,
                risk: $task->escalation_level > 0 ? 'high' : 'normal',
                riskReason: $task->escalation_level > 0 ? 'Escalated '.$task->escalation_level.' time(s)' : null,
                decisions: $isApproval ? ['approve', 'reject'] : ['complete'],
                url: $instance ? $this->safeUrl(fn () => WorkflowInstanceResource::getUrl('view', ['record' => $instance])) : null,
                record: $task,
                changesUsing: match (true) {
                    $subject instanceof LeaveRequest => fn () => $this->leaveChanges($subject),
                    // HROne parity MS-3: a profile change decided by its workflow shows earlier → new to the step's approver.
                    $subject instanceof ProfileChangeRequest => fn () => app(ProfileChanges::class)->diff($subject, $user),
                    default => null,
                },
            );
        }

        return $items;
    }

    /** @return list<ApprovalItem> */
    private function leaveRequests(User $user, ?int $about = null): array
    {
        if (! $user->hasPermission('leave.approve')) {
            return [];
        }
        // employee.currentManager is read by teamAway(); eager-loaded so strict mode (no lazy loading) never drops the source.
        $requests = LeaveRequest::query()->with(['employee.person', 'employee.currentManager', 'leaveType', 'requester'])->whereIn('status', ['pending', 'cancel_requested'])
            ->when($about !== null, fn ($q) => $q->where('employee_id', $about))->orderBy('from_date')->limit(self::SCAN)->get()->tap(fn (Collection $rows) => $this->noteScan($rows));
        // A request with a running workflow is decided through its workflow task (listed above).
        $inWorkflow = WorkflowInstance::query()->where('subject_type', (new LeaveRequest)->getMorphClass())->whereIn('subject_id', $requests->pluck('id'))
            ->whereIn('status', InstanceStatus::inFlight())->pluck('subject_id')->all();
        $requests = $requests->reject(fn (LeaveRequest $r) => in_array($r->id, $inWorkflow, false));
        app(AccessScopes::class)->primeEmployeeIds($user, $requests->pluck('employee_id'));
        $requests = $requests->filter(fn (LeaveRequest $r) => $user->can('approve', $r));
        $this->preloadTeamAway($requests);
        $items = [];
        foreach ($requests as $request) {
            $cancellation = $request->status === 'cancel_requested';
            [$risk, $riskReason] = $this->leaveRisk($request);
            $items[] = new ApprovalItem(
                id: 'leave:'.$request->id,
                type: $cancellation ? 'leave_cancellation' : 'leave',
                typeLabel: $cancellation ? 'Leave cancellation' : 'Leave',
                title: ($cancellation ? 'Cancel ' : '').($request->leaveType?->name ?? 'Leave').' · '.($request->isHourly() ? $request->quantityLabel() : $this->days($request->days)),
                subject: $request->employee?->display_name,
                subjectEmployeeId: $request->employee_id,
                reason: $request->reason,
                impact: $this->leaveImpact($request),
                effectiveOn: $request->from_date,
                dueAt: null,
                requestedAt: $request->created_at,
                requestedBy: $request->requester?->name,
                risk: $risk,
                riskReason: $riskReason,
                decisions: ['approve', 'reject'],
                url: $this->safeUrl(fn () => LeaveRequestResource::getUrl('index')),
                record: $request,
                // HROne parity RQ-8 (R.3.3 #1): a cancellation shows the balance after cancelling and why it is cancelled.
                changesUsing: $cancellation ? fn () => $this->leaveChanges($request, cancelling: true) : fn () => $this->leaveChanges($request),
                facts: array_values(array_filter([$this->range($request->from_date, $request->to_date), $request->contact_details ? 'Reachable: '.$request->contact_details : null,
                    $cancellation && filled($request->cancel_reason) ? 'Why cancel: '.$request->cancel_reason : null])),
                decisionLabels: $cancellation ? ['approve' => 'Approve cancellation', 'reject' => 'Keep leave'] : [],
            );
        }

        return $items;
    }

    /** @return list<ApprovalItem> */
    private function regularisations(User $user, ?int $about = null): array
    {
        if (! $user->hasPermission('attendance.approve') && ! $user->hasPermission('attendance.manage')) {
            return [];
        }
        $items = [];
        $regularisations = AttendanceRegularisation::query()->with(['employee.person', 'requester'])->where('status', 'pending')->when($about !== null, fn ($q) => $q->where('employee_id', $about))->orderBy('date')->limit(self::SCAN)->get()->tap(fn (Collection $rows) => $this->noteScan($rows));
        // HROne setup parity P5: a regularisation a workflow decides is decided through its workflow task (listed above).
        $inWorkflow = RequestWorkflows::inFlight(new AttendanceRegularisation, $regularisations->pluck('id'));
        $regularisations = $regularisations->reject(fn (AttendanceRegularisation $r) => in_array((int) $r->id, $inWorkflow, true));
        app(AccessScopes::class)->primeEmployeeIds($user, $regularisations->pluck('employee_id'));
        foreach ($regularisations as $r) {
            if (! $user->can('approve', $r)) {
                continue;
            }
            $items[] = new ApprovalItem(
                id: 'regularisation:'.$r->id,
                type: 'regularisation',
                typeLabel: 'Attendance',
                title: config("humiq.attendance.regularisation_types.{$r->type}", ucfirst((string) $r->type)).' · '.$r->date?->format('D, d M'),
                subject: $r->employee?->display_name,
                subjectEmployeeId: $r->employee_id,
                reason: $r->reason,
                impact: 'Attendance for '.$r->date?->format('d M').' is reprocessed on approval',
                effectiveOn: null,
                // Corrections hold up attendance (and payroll inputs): decide within two days.
                dueAt: $r->created_at?->copy()->addDays(2),
                requestedAt: $r->created_at,
                requestedBy: $r->requester?->name,
                risk: $r->date !== null && $r->date->lt(now()->subDays(20)) ? 'high' : 'normal',
                riskReason: $r->date !== null && $r->date->lt(now()->subDays(20)) ? 'Close to the payroll cut-off' : null,
                decisions: ['approve', 'reject'],
                url: $this->safeUrl(fn () => AttendanceRegularisationResource::getUrl('index')),
                record: $r,
                changes: array_values(array_filter([
                    $r->requested_in ? ['label' => 'In', 'before' => null, 'after' => $r->requested_in->copy()->setTimezone($r->clockZone())->format('H:i')] : null,
                    $r->requested_out ? ['label' => 'Out', 'before' => null, 'after' => $r->requested_out->copy()->setTimezone($r->clockZone())->format('H:i')] : null,
                ])),
            );
        }

        return $items;
    }

    /** @return list<ApprovalItem> */
    private function compensationChanges(User $user, ?int $about = null): array
    {
        $reviewer = $user->hasPermission('compensation.review');
        $approver = $user->hasPermission('compensation.approve');
        if (! $reviewer && ! $approver) {
            return [];
        }
        $access = app(CompensationAccess::class);
        $items = [];
        // A pay review cycle's lines are decided through the cycle (CompensationCycleApprovalSource), as one item.
        $changes = CompensationChange::query()->with(['employee.person'])->whereIn('status', CompensationChange::PENDING)->whereNull('compensation_cycle_id')->when($about !== null, fn ($q) => $q->where('employee_id', $about))->orderBy('effective_from')->limit(self::SCAN)->get()->tap(fn (Collection $rows) => $this->noteScan($rows));
        // HROne setup parity P5: a change a workflow decides is decided through its workflow task (listed above).
        $inWorkflow = RequestWorkflows::inFlight(new CompensationChange, $changes->pluck('id'));
        foreach ($changes as $change) {
            if ((int) $change->proposed_by === (int) $user->id || in_array((int) $change->id, $inWorkflow, true)) {
                continue;
            }
            $decisions = [];
            $labels = [];
            if ($change->status === 'submitted' && $reviewer) {
                $decisions[] = 'approve';
                $labels['approve'] = 'Mark reviewed';
            } elseif ($change->status === 'under_review' && $approver && CompensationDuties::mayAct($user->id, $change->proposed_by, [$change->reviewed_by, $change->approved_by, $change->scheduled_by])) {
                $decisions[] = 'approve';
            }
            $decisions[] = 'reject';
            $decisions[] = 'request_change';
            $labels['request_change'] = 'Return to proposer';
            $visible = $access->mayViewChange($user, $change);
            $items[] = new ApprovalItem(
                id: 'compensation:'.$change->id,
                type: 'compensation',
                typeLabel: 'Compensation',
                title: $change->typeLabel().' · '.$change->reference,
                subject: $change->employee?->display_name,
                subjectEmployeeId: $change->employee_id,
                reason: $visible ? $change->reason : null,
                impact: $visible && $change->previous_ctc_annual !== null ? $this->money($change->annualIncrease(), $change->currency, signed: true).' a year' : null,
                effectiveOn: $change->effective_from,
                dueAt: null,
                requestedAt: $change->submitted_at ?? $change->created_at,
                requestedBy: User::query()->find($change->proposed_by)?->name,
                risk: $change->effective_from !== null && $change->effective_from->lt(now()) ? 'high' : 'normal',
                riskReason: $change->effective_from !== null && $change->effective_from->lt(now()) ? 'Effective date already passed' : null,
                decisions: $decisions,
                url: $this->safeUrl(fn () => CompensationChangeResource::getUrl('index')),
                record: $change,
                changes: $visible ? array_values(array_filter([
                    ['label' => 'Annual CTC', 'before' => $change->previous_ctc_annual !== null ? $this->money((float) $change->previous_ctc_annual, $change->previous_currency ?? $change->currency) : null, 'after' => $this->money((float) $change->ctc_annual, $change->currency)],
                    $change->increase_percent !== null ? ['label' => 'Increase', 'before' => null, 'after' => rtrim(rtrim(IndianNumber::format((float) $change->increase_percent, 2), '0'), '.').'%'] : null,
                ])) : [],
                facts: $visible ? [] : ['Amounts are hidden by your compensation access level'],
                decisionLabels: $labels,
            );
        }

        return $items;
    }

    /** @return list<ApprovalItem> */
    private function letters(User $user, ?int $about = null): array
    {
        if (! $user->hasPermission('letter.issue')) {
            return [];
        }
        $items = [];
        $letters = Letter::query()->with(['employee.person', 'requester'])->where('status', 'pending_approval')->when($about !== null, fn ($q) => $q->where('employee_id', $about))->latest('id')->limit(self::SCAN)->get()->tap(fn (Collection $rows) => $this->noteScan($rows));
        // HROne setup parity P5: a letter a workflow decides is decided through its workflow task (listed above).
        $inWorkflow = RequestWorkflows::inFlight(new Letter, $letters->pluck('id'));
        foreach ($letters as $letter) {
            if (($letter->requested_by !== null && (int) $letter->requested_by === (int) $user->id) || in_array((int) $letter->id, $inWorkflow, true)) {
                continue;
            }
            $items[] = new ApprovalItem(
                id: 'letter:'.$letter->id,
                type: 'letter',
                typeLabel: 'Letter',
                title: ($letter->subject ?: config("humiq.letters.types.{$letter->type}", 'Letter')).' · '.$letter->number,
                subject: $letter->employee?->display_name,
                subjectEmployeeId: $letter->employee_id,
                reason: null,
                impact: 'Issued to the employee once approved',
                effectiveOn: null,
                dueAt: null,
                requestedAt: $letter->created_at,
                requestedBy: $letter->requester?->name,
                risk: 'normal',
                riskReason: null,
                decisions: ['approve', 'reject'],
                url: $this->safeUrl(fn () => LetterResource::getUrl('view', ['record' => $letter])),
                record: $letter,
            );
        }

        return $items;
    }

    private function noteScan(Collection $rows): void
    {
        if ($rows->count() >= self::SCAN) {
            $this->capped[$this->scanning] = true;
        }
    }

    private function subjectOf(?WorkflowInstance $instance): mixed
    {
        if ($instance === null || $instance->subject_type === null) {
            return null;
        }
        try {
            return Relation::getMorphedModel($instance->subject_type) !== null || class_exists($instance->subject_type) ? $instance->subject : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function leaveImpact(LeaveRequest $request): ?string
    {
        $overlap = $this->teamAway($request);

        return $overlap > 0 ? $overlap.' other '.($overlap === 1 ? 'person' : 'people').' in the team away on these dates' : 'No one else in the team is away on these dates';
    }

    /**
     * The leave type's balance before → after the request; for a cancellation (HROne parity RQ-8), before → after cancelling
     * (the days come back).
     *
     * @return list<array{label: string, before: ?string, after: string}>
     */
    private function leaveChanges(LeaveRequest $request, bool $cancelling = false): array
    {
        if ($request->leaveType === null || $request->employee === null || $request->leaveType->category === 'unpaid') {
            return [];
        }
        try {
            $balance = app(LeaveBalances::class)->balance($request->employee, $request->leaveType, app(LeaveYear::class)->periodFor($request->from_date));
        } catch (Throwable) {
            return [];
        }
        $closing = (float) $balance->closing;
        // HCM programme: an hourly type's balance is in hours.
        $show = fn (float $v) => $request->leaveType->isHourly() ? LeaveType::hoursLabel($v) : $this->days($v);
        if ($cancelling) {
            return [['label' => $request->leaveType->name.' balance after cancelling', 'before' => $show($closing), 'after' => $show($closing + (float) $request->days)]];
        }

        return [['label' => $request->leaveType->name.' balance', 'before' => $show($closing), 'after' => $show($closing - (float) $request->days)]];
    }

    /** @return array{0: string, 1: ?string} */
    private function leaveRisk(LeaveRequest $request): array
    {
        if ($request->from_date !== null && $request->from_date->lt(now()->startOfDay())) {
            return ['high', 'The leave has already started'];
        }
        if ($this->teamAway($request) >= 2) {
            return ['high', 'Several people in the team are away'];
        }

        return ['normal', null];
    }

    /**
     * UX.15.20: every request's team overlap in two queries instead of two per request. The rule is
     * teamAway()'s: people with a current reporting relationship to the requester's line manager, as the
     * viewer may see them (the Employee and LeaveRequest access scopes apply), with approved leave
     * overlapping the request.
     *
     * @param  Collection<int, LeaveRequest>  $requests
     */
    private function preloadTeamAway(Collection $requests): void
    {
        $requests = $requests->filter(fn (LeaveRequest $r) => ! isset($this->teamAway[$r->id]) && $r->employee?->currentManager?->manager_id !== null && $r->from_date !== null && $r->to_date !== null);
        if ($requests->isEmpty()) {
            return;
        }
        $managers = $requests->map(fn (LeaveRequest $r) => (int) $r->employee->currentManager->manager_id)->unique()->values()->all();
        $teams = [];
        foreach (array_chunk($managers, 500) as $chunk) {
            ReportingRelationship::query()->whereIn('manager_id', $chunk)->currentlyEffective()->whereIn('employee_id', Employee::query()->select('employees.id'))
                ->get(['employee_id', 'manager_id'])->each(function (ReportingRelationship $r) use (&$teams) {
                    $teams[(int) $r->manager_id][(int) $r->employee_id] = true;
                });
        }
        $members = array_keys(array_replace(...array_values($teams ?: [[]])));
        $from = $requests->min(fn (LeaveRequest $r) => $r->from_date->toDateString());
        $to = $requests->max(fn (LeaveRequest $r) => $r->to_date->toDateString());
        $away = collect();
        foreach (array_chunk($members, 1000) as $chunk) {
            $away = $away->concat(LeaveRequest::query()->whereIn('employee_id', $chunk)->where('status', 'approved')->whereDate('from_date', '<=', $to)->whereDate('to_date', '>=', $from)
                ->get(['employee_id', 'from_date', 'to_date'])->map(fn (LeaveRequest $l) => [(int) $l->employee_id, $l->from_date->toDateString(), $l->to_date->toDateString()]));
        }
        foreach ($requests as $request) {
            $team = $teams[(int) $request->employee->currentManager->manager_id] ?? [];
            unset($team[(int) $request->employee_id]);
            [$start, $end] = [$request->from_date->toDateString(), $request->to_date->toDateString()];
            $this->teamAway[$request->id] = $away->filter(fn (array $l) => isset($team[$l[0]]) && $l[1] <= $end && $l[2] >= $start)->pluck(0)->unique()->count();
        }
    }

    private function teamAway(LeaveRequest $request): int
    {
        if (isset($this->teamAway[$request->id])) {
            return $this->teamAway[$request->id];
        }
        $managerId = $request->employee?->currentManager?->manager_id;
        if ($managerId === null || $request->from_date === null || $request->to_date === null) {
            return $this->teamAway[$request->id] = 0;
        }
        $team = Employee::query()->whereHas('reportingRelationships', fn ($q) => $q->where('manager_id', $managerId)->currentlyEffective())->whereKeyNot($request->employee_id)->pluck('id');

        return $this->teamAway[$request->id] = LeaveRequest::query()->whereIn('employee_id', $team)->where('status', 'approved')
            ->whereDate('from_date', '<=', $request->to_date)->whereDate('to_date', '>=', $request->from_date)->distinct()->count('employee_id');
    }

    private function days(float|string|null $days): string
    {
        $d = (float) $days;

        return LeaveType::figure($d).' '.(abs($d) === 1.0 ? 'day' : 'days');
    }

    private function range(?CarbonInterface $from, ?CarbonInterface $to): ?string
    {
        if ($from === null) {
            return null;
        }

        return $to === null || $from->isSameDay($to) ? $from->format('D, d M') : $from->format('d M').' → '.$to->format('d M');
    }

    private function money(float $amount, ?string $currency, bool $signed = false): string
    {
        return ($signed && $amount > 0 ? '+' : '').($currency ? $currency.' ' : '').IndianNumber::format($amount, 0, $currency);
    }

    private function safeUrl(callable $url): ?string
    {
        try {
            return $url();
        } catch (Throwable) {
            return null;
        }
    }

    private function countKey(User $user): string
    {
        return 'humiq:approvals:count:'.$this->tenants->id().':'.$user->id;
    }
}
