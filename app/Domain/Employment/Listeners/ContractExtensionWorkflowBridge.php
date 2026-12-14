<?php

namespace App\Domain\Employment\Listeners;

use App\Domain\Employment\Models\ContractExtension;
use App\Domain\Employment\Services\ContractExtensions;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Workflow\Events\WorkflowCompleted;
use App\Domain\Workflow\Support\RequestWorkflows;
use RuntimeException;

/**
 * Fixed-term contracts: a workflow that decides a contract extension — one running on "Contract extension", or on any
 * record and started by `employee.contract_extension_requested` — approves it (the contract's end date moves) or rejects
 * it, in the name of the person who completed its last task.
 */
final class ContractExtensionWorkflowBridge
{
    public function handle(WorkflowCompleted $event): void
    {
        $instance = $event->instance;
        if (! in_array($instance->subject_type, [ContractExtension::class, (new ContractExtension)->getMorphClass()], true)) {
            return;
        }
        $subject = ContractExtension::query()->withoutGlobalScope(AccessScope::class)->find($instance->subject_id);
        if (! $subject instanceof ContractExtension || ! $subject->isPending() || ! RequestWorkflows::decides($instance, $subject)) {
            return;
        }
        $actor = RequestWorkflows::lastCompleter($instance);
        if ($actor === null) {
            return;
        }

        try {
            match ($instance->outcome) {
                'approved' => app(ContractExtensions::class)->approve($subject, $actor, RequestWorkflows::note($instance), viaWorkflow: true),
                'rejected' => app(ContractExtensions::class)->reject($subject, $actor, RequestWorkflows::note($instance) ?: 'Not approved', viaWorkflow: true),
                default => null,
            };
        } catch (RuntimeException) {
            // Decided meanwhile, or the contract changed: the run's log keeps the record and the extension stays as it is.
        }
    }
}
