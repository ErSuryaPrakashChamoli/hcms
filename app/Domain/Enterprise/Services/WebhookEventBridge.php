<?php

namespace App\Domain\Enterprise\Services;

use App\Domain\Assets\Events\AssetEvent;
use App\Domain\Attendance\Events\AttendanceEvent;
use App\Domain\Career\Events\CareerEvent;
use App\Domain\Communication\Events\CommunicationEvent;
use App\Domain\Compensation\Events\CompensationEvent;
use App\Domain\Compliance\Events\ComplianceEvent;
use App\Domain\Development\Events\DevelopmentEvent;
use App\Domain\Documents\Events\DocumentExpiring;
use App\Domain\Employment\Events\EmploymentEvent;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Services\RecruitmentHandOvers;
use App\Domain\Employment\Services\UpcomingJoiners;
use App\Domain\Engagement\Events\EngagementEvent;
use App\Domain\Exit\Events\ExitEvent;
use App\Domain\Learning\Events\LearningEvent;
use App\Domain\Leave\Events\LeaveEvent;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Events\EmployeeLifecycleChanged;
use App\Domain\Payroll\Events\PayrollEvent;
use App\Domain\Performance\Events\PerformanceEvent;
use App\Domain\ServiceDesk\Events\ServiceDeskEvent;
use App\Domain\Skills\Events\SkillEvent;
use App\Domain\Succession\Events\SuccessionEvent;
use App\Domain\Talent\Events\TalentEvent;
use App\Domain\Workflow\Events\WorkflowCompleted;
use App\Domain\Workforce\Events\WorkforceEvent;
use Illuminate\Events\Dispatcher;

/** Domain events → outbound webhooks (§88). Payloads carry identifiers and business fields, never sensitive detail. */
final class WebhookEventBridge
{
    public function __construct(private readonly Webhooks $webhooks) {}

    public function subscribe(Dispatcher $events): array
    {
        return [
            EmployeeLifecycleChanged::class => 'onLifecycle',
            LeaveEvent::class => 'onNamed', EmploymentEvent::class => 'onNamed', AttendanceEvent::class => 'onNamed', PayrollEvent::class => 'onNamed', PerformanceEvent::class => 'onNamed',
            LearningEvent::class => 'onNamed', AssetEvent::class => 'onNamed', SkillEvent::class => 'onNamed', DevelopmentEvent::class => 'onNamed', ServiceDeskEvent::class => 'onNamed', ExitEvent::class => 'onNamed', ComplianceEvent::class => 'onNamed',
            // Phase 9: only the allow-listed architecture events pass onNamed (never candidacy, pools or readiness).
            CareerEvent::class => 'onNamed', TalentEvent::class => 'onNamed', SuccessionEvent::class => 'onNamed',
            // Phase 10: position capacity events only (no costs, no plan content).
            WorkforceEvent::class => 'onNamed',
            // Phase 11: allow-listed compensation lifecycle facts only (no amounts, reasons or notes).
            CompensationEvent::class => 'onNamed',
            // Phase 13: allow-listed survey / campaign / communication lifecycle facts (never responses, feedback or recipients).
            EngagementEvent::class => 'onNamed', CommunicationEvent::class => 'onNamed',
            WorkflowCompleted::class => 'onWorkflowCompleted', DocumentExpiring::class => 'onDocumentExpiring',
        ];
    }

    public function onLifecycle(EmployeeLifecycleChanged $event): void
    {
        $employee = $event->employee;
        $data = ['employee_id' => $employee->id, 'employee_code' => $employee->employee_code, 'from' => $event->from?->value, 'to' => $event->to->value, 'effective_date' => $event->effectiveDate->toDateString()];
        if ($event->to === LifecycleState::Joined) {
            $data['joining_date'] = ($employee->joining_date ?? $event->effectiveDate)->toDateString();
        }
        if ($event->to === LifecycleState::NotJoined && ($notJoining = app(UpcomingJoiners::class)->notJoining($employee)) !== null) {
            // The reason code and its label (never the note HR typed).
            $data += ['not_joined_reason' => $notJoining['code'], 'not_joined_reason_label' => $notJoining['label'], 'not_joined_at' => now()->toIso8601String()];
        }
        $this->webhooks->publish('employee.'.$event->to->value, $data + RecruitmentHandOvers::webhookContext($employee), $employee);
    }

    public function onNamed(object $event): void
    {
        $name = $event->name ?? null;
        if ($name === null || ! in_array($name, config('humiq.enterprise.webhook_events', []), true)) {
            return;
        }
        $context = array_diff_key($event->context ?? [], array_flip(config('humiq.enterprise.webhook_redacted_context', [])));
        $employee = $event->employee ?? null;
        // RMS integration: an employee a recruitment system handed over also carries its source and references.
        $references = $employee instanceof Employee && str_starts_with($name, 'employee.') ? RecruitmentHandOvers::webhookContext($employee) : [];
        $this->webhooks->publish($name, array_merge(['employee_id' => $employee?->id, 'employee_code' => $employee?->employee_code], array_filter($context, fn ($v) => is_scalar($v) || $v === null), $references), $event->subject ?? null);
    }

    public function onWorkflowCompleted(WorkflowCompleted $event): void
    {
        $instance = $event->instance ?? null;
        $this->webhooks->publish('workflow.completed', ['instance_id' => $instance?->id, 'workflow' => $instance?->workflow?->key, 'outcome' => $instance?->outcome], $instance);
    }

    public function onDocumentExpiring(DocumentExpiring $event): void
    {
        $document = $event->document ?? null;
        $this->webhooks->publish('document.expiring', ['document_id' => $document?->id, 'employee_id' => $document?->employee_id, 'expires_on' => $document?->expires_on?->toDateString()], $document);
    }
}
