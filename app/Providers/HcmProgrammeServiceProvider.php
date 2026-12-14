<?php

namespace App\Providers;

use App\Domain\Compensation\Events\CompensationEvent;
use App\Domain\Employment\Events\EmploymentEvent;
use App\Domain\Employment\Listeners\ContractExtensionWorkflowBridge;
use App\Domain\Employment\Listeners\EmploymentChangeWorkflowBridge;
use App\Domain\Employment\Listeners\StartJoiningApproval;
use App\Domain\Employment\Models\ContractExtension;
use App\Domain\Employment\Policies\ContractExtensionPolicy;
use App\Domain\Experience\Sources\ContractExtensionApprovalSource;
use App\Domain\Experience\Sources\EmploymentChangeApprovalSource;
use App\Domain\Letters\Listeners\DraftChangeLetters;
use App\Domain\Workflow\Events\WorkflowCompleted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * HCM programme 2026-12 (capability gaps): the registrations of fixed-term contract extensions, onboarding IT access,
 * alumni feedback and the manager's team attendance register, kept together instead of spread over the larger providers.
 */
class HcmProgrammeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Fixed-term contracts: extensions waiting for approval in the Approval Center.
        $this->app->tag([ContractExtensionApprovalSource::class], 'humiq.approval_sources');
        // Promotions and manager changes asked for by a line manager or HR, waiting for approval.
        $this->app->tag([EmploymentChangeApprovalSource::class], 'humiq.approval_sources');
    }

    public function boot(): void
    {
        Gate::policy(ContractExtension::class, ContractExtensionPolicy::class);
        Event::listen(WorkflowCompleted::class, ContractExtensionWorkflowBridge::class);
        // Promotion, manager change and transfer requests decided by a workflow; letters drafted when a change is applied.
        Event::listen(WorkflowCompleted::class, EmploymentChangeWorkflowBridge::class);
        Event::listen(EmploymentEvent::class, [DraftChangeLetters::class, 'onEmployment']);
        // L4: the joining approval starts when an upcoming joiner is added, if the organisation chose so.
        Event::listen(EmploymentEvent::class, StartJoiningApproval::class);
        Event::listen(CompensationEvent::class, [DraftChangeLetters::class, 'onCompensation']);
    }
}
