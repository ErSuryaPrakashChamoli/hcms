<?php

namespace App\Domain\Employment\Listeners;

use App\Domain\Employment\Models\EmploymentChangeRequest;
use App\Domain\Employment\Models\TransferRequest;
use App\Domain\Employment\Services\EmploymentChanges;
use App\Domain\Employment\Services\TransferRequests;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Workflow\Events\WorkflowCompleted;
use App\Domain\Workflow\Support\RequestWorkflows;
use InvalidArgumentException;
use RuntimeException;

/**
 * HCM programme (capability row B): a workflow that decides a promotion, manager change or transfer request — one running
 * on that request type, or on any record and started by employee.promotion_requested / employee.manager_change_requested /
 * employee.transfer_requested — approves it (the change is applied, effective-dated) or rejects it (nothing changes), in
 * the name of the person who completed its last task. Approving needs that person's own rights again: a step its approver
 * may not take leaves the request waiting in the Approval Center.
 */
final class EmploymentChangeWorkflowBridge
{
    public function handle(WorkflowCompleted $event): void
    {
        $instance = $event->instance;
        $class = match (true) {
            in_array($instance->subject_type, [EmploymentChangeRequest::class, (new EmploymentChangeRequest)->getMorphClass()], true) => EmploymentChangeRequest::class,
            in_array($instance->subject_type, [TransferRequest::class, (new TransferRequest)->getMorphClass()], true) => TransferRequest::class,
            default => null,
        };
        if ($class === null) {
            return;
        }
        $subject = $class::query()->withoutGlobalScope(AccessScope::class)->find($instance->subject_id);
        if ($subject === null || $subject->status !== 'pending' || ! RequestWorkflows::decides($instance, $subject)) {
            return;
        }
        $actor = RequestWorkflows::lastCompleter($instance);
        if ($actor === null) {
            return;
        }
        $note = RequestWorkflows::note($instance);

        try {
            if ($subject instanceof EmploymentChangeRequest) {
                match ($instance->outcome) {
                    'approved' => app(EmploymentChanges::class)->approve($subject, $actor, $note, viaWorkflow: true),
                    'rejected' => app(EmploymentChanges::class)->reject($subject, $actor, $note ?: 'Not approved', viaWorkflow: true),
                    default => null,
                };
            } else {
                match ($instance->outcome) {
                    'approved' => app(TransferRequests::class)->approve($subject, $note, $actor, viaWorkflow: true),
                    'rejected' => app(TransferRequests::class)->reject($subject, $note ?: 'Not approved', $actor, viaWorkflow: true),
                    default => null,
                };
            }
        } catch (RuntimeException|InvalidArgumentException) {
            // Decided meanwhile, or refused by the actions' rules: the request waits in the Approval Center; the run's log keeps the record.
        }
    }
}
