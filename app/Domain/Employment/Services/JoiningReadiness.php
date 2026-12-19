<?php

namespace App\Domain\Employment\Services;

use App\Domain\Documents\Models\DocumentType;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Documents\Scopes\RestrictedDocumentScope;
use App\Domain\Documents\Services\DocumentRules;
use App\Domain\Employment\Exceptions\JoiningNotReady;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Onboarding\Models\OnboardingPlan;
use App\Domain\Onboarding\Models\OnboardingTask;
use App\Domain\Onboarding\Support\ProfileSections;
use App\Domain\Organisation\Enums\ActiveStatus;
use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Workflow\Enums\InstanceStatus;
use App\Domain\Workflow\Models\Workflow;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Domain\Workflow\Services\WorkflowEngine;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Employee intake (docs/architecture/employee-intake.md): what must be true before an upcoming joiner becomes an employee.
 * One rule for every intake channel (manual hire with a future date, bulk upload, a recruitment system's hand-over): the
 * joiner record is the pre-hire case, and confirming the joining is the step that turns it into employment. The lifecycle
 * engine asks this service on every move from a pre-joining state into an employed one, so the screen, the API and any
 * later caller meet the same check; nothing here is a screen-only rule.
 *
 * Each requirement is an organisation setting (Setup → Workforce → Before joining), off by default (as before) except the check
 * of what a recruitment system handed over:
 * - documents present: every document type mandatory for onboarding has a current document (documents.block_joining_without_mandatory,
 *   the existing HROne-parity switch);
 * - documents verified: each of those has a document HR verified (a recruitment system's own "verified" flag never counts);
 * - details: the profile sections the organisation lists are filled in;
 * - preboarding tasks: the mandatory preboarding items of the joiner's open onboarding plans are done or skipped;
 * - checked: HR confirmed every section a recruitment system handed over (JoinerChecks; on by default, only for those joiners);
 * - approval: the organisation's joining-approval workflow has run for this joiner and ended approved.
 *
 * A direct hire (someone recorded after they have already joined, in the same action that creates them) has no pre-hire
 * phase and is not checked: HireEmployeeAction marks that transition `hire = direct`.
 */
final class JoiningReadiness
{
    public const SETTING_VERIFIED = 'employee.joining.require_verified_documents';

    public const SETTING_SECTIONS = 'employee.joining.required_profile_sections';

    public const SETTING_TASKS = 'employee.joining.require_preboarding_tasks';

    public const SETTING_APPROVAL = 'employee.joining.approval_workflow';

    /** HCM programme L4: 'on_create' starts the approval when the joiner is created; 'manual' waits for HR. */
    public const SETTING_APPROVAL_START = 'employee.joining.approval_start';

    /** The states a joiner can be confirmed from (as "Mark as joined" offers). */
    public const FROM = [LifecycleState::PreEmployee, LifecycleState::Preboarding, LifecycleState::Onboarding];

    public function __construct(private readonly SettingsRepository $settings, private readonly DocumentRules $documents, private readonly JoinerChecks $checks) {}

    /** True when the move is a joiner becoming employed (the moves this service guards). */
    public static function guards(LifecycleState $from, LifecycleState $to): bool
    {
        return in_array($from, self::FROM, true) && $to->isEmployed();
    }

    /**
     * Every requirement the organisation switched on, with whether this joiner meets it. Empty when none is on.
     *
     * @return list<array{key: string, label: string, met: bool, detail: ?string}>
     */
    public function requirements(Employee $employee): array
    {
        return AccessScope::withoutScoping(function () use ($employee) {
            $out = [];

            if ((bool) $this->settings->get('documents.block_joining_without_mandatory', false)) {
                $missing = $this->documents->missing($employee, 'onboarding')->pluck('name')->all();
                $out[] = ['key' => 'documents', 'label' => 'Mandatory documents uploaded', 'met' => $missing === [],
                    'detail' => $missing === [] ? null : 'These documents are needed before joining: '.implode(', ', $missing).'.'];
            }

            if ((bool) $this->settings->get(self::SETTING_VERIFIED, false)) {
                $unverified = $this->unverifiedDocuments($employee);
                $out[] = ['key' => 'verified', 'label' => 'Mandatory documents verified', 'met' => $unverified === [],
                    'detail' => $unverified === [] ? null : 'These documents must be verified before joining: '.implode(', ', $unverified).'.'];
            }

            $sections = array_values(array_filter(array_map('strval', (array) $this->settings->get(self::SETTING_SECTIONS, []))));
            if ($sections !== []) {
                $missing = array_values(array_map(fn (string $s) => ProfileSections::label($s), array_filter($sections, fn (string $s) => ! ProfileSections::filled($employee, $s))));
                $out[] = ['key' => 'details', 'label' => 'Required details filled in', 'met' => $missing === [],
                    'detail' => $missing === [] ? null : 'These details are needed before joining: '.implode(', ', $missing).'.'];
            }

            if ((bool) $this->settings->get(self::SETTING_TASKS, false)) {
                $open = $this->openPreboardingTasks($employee);
                $out[] = ['key' => 'tasks', 'label' => 'Preboarding tasks done', 'met' => $open === [],
                    'detail' => $open === [] ? null : 'These preboarding tasks are still open: '.implode(', ', $open).'.'];
            }

            if ($this->checks->required($employee)) {
                $open = $this->checks->open($employee);
                $out[] = ['key' => 'checked', 'label' => 'Details from recruitment checked by HR', 'met' => $open === [],
                    'detail' => $open === [] ? null : 'HR checks these before joining (Upcoming joiners → Check details): '.implode(', ', $open).'.'];
            }

            if (($workflow = $this->approvalWorkflow()) !== null) {
                [$met, $detail] = $this->approval($employee, $workflow);
                $out[] = ['key' => 'approval', 'label' => 'Joining approved', 'met' => $met, 'detail' => $detail];
            }

            return $out;
        });
    }

    /** @return list<array{key: string, label: string, met: bool, detail: ?string}> the requirements not met yet */
    public function unmet(Employee $employee): array
    {
        return array_values(array_filter($this->requirements($employee), fn (array $r) => ! $r['met']));
    }

    /** Refuses the joining while a requirement is not met (one sentence per requirement). */
    public function assertCanJoin(Employee $employee): void
    {
        $unmet = $this->unmet($employee);
        if ($unmet !== []) {
            throw new JoiningNotReady(implode(' ', array_map(fn (array $r) => (string) $r['detail'], $unmet)), array_column($unmet, 'key'));
        }
    }

    /** The organisation's joining-approval workflow, when one is set and can still run. */
    public function approvalWorkflow(): ?Workflow
    {
        $id = (int) $this->settings->get(self::SETTING_APPROVAL, 0);

        return $id > 0 ? Workflow::query()->whereKey($id)->first() : null;
    }

    /** The latest run of the joining-approval workflow for this joiner (null when none ran). */
    public function latestApprovalRun(Employee $employee, ?Workflow $workflow = null): ?WorkflowInstance
    {
        $workflow ??= $this->approvalWorkflow();
        if ($workflow === null) {
            return null;
        }

        return WorkflowInstance::query()->where('workflow_id', $workflow->id)
            ->where('subject_type', $employee->getMorphClass())->where('subject_id', $employee->getKey())
            ->latest('id')->first();
    }

    /** True when HR can start the approval now: a workflow is set and no run is open or approved. */
    public function canRequestApproval(Employee $employee): bool
    {
        $workflow = $this->approvalWorkflow();
        if ($workflow === null || ! in_array($employee->lifecycle_state, self::FROM, true)) {
            return false;
        }
        $run = $this->latestApprovalRun($employee, $workflow);

        return $run === null || in_array($run->status, [InstanceStatus::Cancelled, InstanceStatus::Failed], true) || self::rejected($run);
    }

    /**
     * Starts the joining-approval workflow for this joiner (its approvers, escalations and inbox are the workflow's own).
     *
     * @throws RuntimeException when no approval is set, the person is not an upcoming joiner, or a run is open or approved
     */
    public function requestApproval(Employee $employee, ?User $by = null, ?string $note = null): WorkflowInstance
    {
        $workflow = $this->approvalWorkflow() ?? throw new RuntimeException('No joining approval is set up.');
        if (! $this->canRequestApproval($employee)) {
            throw new RuntimeException('Joining approval is already requested or given for this joiner.');
        }
        if ($workflow->status !== ActiveStatus::Active || ! $workflow->published()->exists()) {
            throw new RuntimeException("\"{$workflow->name}\" is not active and published.");
        }

        return app(WorkflowEngine::class)->start($workflow, $employee, ['trigger' => 'joining_approval', 'reason' => $note], $by);
    }

    /**
     * HCM programme L4: starts the approval for a joiner just created, when the organisation chose "When the joiner is
     * added". Never refuses the creation: a workflow that cannot start is logged and left to HR's request on Employee 360.
     */
    public function startAutomatically(Employee $employee, ?User $by = null): ?WorkflowInstance
    {
        if ($this->settings->get(self::SETTING_APPROVAL_START, 'manual') !== 'on_create' || ! $this->canRequestApproval($employee)) {
            return null;
        }
        try {
            return $this->requestApproval($employee, $by, 'Started when the joiner was added');
        } catch (RuntimeException $e) {
            Log::warning('Joining approval not started automatically', ['employee_id' => $employee->id, 'reason' => $e->getMessage()]);

            return null;
        }
    }

    /** @return array{0: bool, 1: ?string} */
    private function approval(Employee $employee, Workflow $workflow): array
    {
        $run = $this->latestApprovalRun($employee, $workflow);
        $name = $workflow->name;

        return match (true) {
            $run === null => [false, "Joining needs approval: start \"{$name}\"."],
            $run->status === InstanceStatus::Completed && ! self::rejected($run) => [true, null],
            self::rejected($run) => [false, "Joining was not approved (\"{$name}\"); start it again after the changes."],
            in_array($run->status, [InstanceStatus::Cancelled, InstanceStatus::Failed], true) => [false, "Joining needs approval: \"{$name}\" was {$run->status->value}; start it again."],
            default => [false, "Joining is waiting for approval (\"{$name}\")."],
        };
    }

    private static function rejected(WorkflowInstance $run): bool
    {
        return in_array((string) $run->outcome, ['rejected', 'cancelled'], true);
    }

    /** @return list<string> names of the onboarding-mandatory document types without a verified document */
    private function unverifiedDocuments(Employee $employee): array
    {
        $types = $this->documents->requiredFor($employee, 'onboarding');
        if ($types->isEmpty()) {
            return [];
        }
        // Documents governance: the joining gate counts every verified document, also those of a restricted type.
        $verified = EmployeeDocument::query()->withoutGlobalScope(RestrictedDocumentScope::class)->where('employee_id', $employee->id)->where('status', 'verified')
            ->whereIn('document_type_id', $types->modelKeys())->distinct()->pluck('document_type_id')->map(fn ($id) => (int) $id)->all();

        return $types->reject(fn (DocumentType $t) => in_array($t->id, $verified, true))->pluck('name')->map(fn ($n) => (string) $n)->values()->all();
    }

    /** @return list<string> titles of mandatory preboarding items still pending on the joiner's open plans */
    private function openPreboardingTasks(Employee $employee): array
    {
        $plans = OnboardingPlan::query()->where('employee_id', $employee->id)->where('status', 'in_progress')->pluck('id');
        if ($plans->isEmpty()) {
            return [];
        }

        return OnboardingTask::query()->whereIn('onboarding_plan_id', $plans)->where('phase', 'preboarding')->where('is_mandatory', true)
            ->where('status', 'pending')->orderBy('sort_order')->orderBy('id')->pluck('title')->map(fn ($t) => (string) $t)->all();
    }
}
