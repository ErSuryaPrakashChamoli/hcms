<?php

namespace App\Domain\Notifications\Support;

use App\Domain\Notifications\Exceptions\NotificationInUseException;
use App\Domain\Notifications\Models\NotificationRule;
use App\Domain\Notifications\Models\NotificationTemplate;
use App\Domain\Organisation\Enums\ActiveStatus;
use App\Domain\Workflow\Enums\InstanceStatus;
use App\Domain\Workflow\Models\Workflow;
use Illuminate\Support\Collection;

/**
 * F18 (2026-12-02): what depends on a notification rule or template, so a delete or an edit cannot quietly stop the
 * notices of a process people rely on.
 *
 * - A rule is in use while it is active and a live workflow raises its event: a workflow is live while it is active with
 *   a published version, or while one of its runs is in flight. Every workflow raises the `workflow.…` events; its own
 *   trigger is raised by the request it runs on.
 * - A template is in use while any rule sends it.
 *
 * A rule in use is never deleted and keeps its event. It can be switched off, with a reason: that is reversible and on
 * the audit trail, and a rule that sends the wrong notice must be stoppable at once. The models enforce this (assert…),
 * so it holds for every screen, service and API. Refusals carry counts, never workflow names: someone who looks after
 * notifications may not be allowed to see workflows. Bulk SQL deletes (tenant offboarding, the demo reset) are not
 * model deletes and are not affected.
 */
final class NotificationUse
{
    /** @return Collection<int, Workflow> the live workflows that raise the rule's event (none while the rule is off) */
    public function workflowsUsing(NotificationRule $rule): Collection
    {
        return $this->isActive($rule->getRawOriginal('status')) ? $this->workflowsRaising((string) $rule->getRawOriginal('event')) : collect();
    }

    /** @return Collection<int, NotificationRule> the rules that send the template */
    public function rulesUsing(NotificationTemplate $template): Collection
    {
        return NotificationRule::query()->where('notification_template_id', $template->getKey())->orderBy('name')->get();
    }

    /** Why the rule cannot be deleted now, or null. */
    public function ruleDeletionRefusal(NotificationRule $rule): ?string
    {
        $count = $this->workflowsUsing($rule)->count();

        return $count === 0 ? null : 'This rule tells people about '.$this->workflows($count).' in use, so it cannot be deleted. Switch it off first (Edit, Status, with a reason); you can delete it once it is off.';
    }

    /** Why the template cannot be deleted now, or null. */
    public function templateDeletionRefusal(NotificationTemplate $template): ?string
    {
        $count = $this->rulesUsing($template)->count();

        return $count === 0 ? null : 'This template is sent by '.$count.' notification '.($count === 1 ? 'rule' : 'rules').', so it cannot be deleted. Choose another template in '.($count === 1 ? 'that rule' : 'those rules').' first, or delete '.($count === 1 ? 'it' : 'them').'.';
    }

    public function assertRuleDeletable(NotificationRule $rule): void
    {
        $this->refuse($this->ruleDeletionRefusal($rule));
    }

    public function assertTemplateDeletable(NotificationTemplate $template): void
    {
        $this->refuse($this->templateDeletionRefusal($template));
    }

    /** A rule in use keeps its event, and is switched off only with a reason. */
    public function assertRuleChange(NotificationRule $rule, ?string $reason): void
    {
        $leavesEvent = $rule->isDirty('event');
        $switchedOff = $rule->isDirty('status') && ! $this->isActive($rule->getAttributes()['status'] ?? null);
        if ((! $leavesEvent && ! $switchedOff) || ($count = $this->workflowsUsing($rule)->count()) === 0) {
            return;
        }
        if ($leavesEvent) {
            $this->refuse('This rule tells people about '.$this->workflows($count).' in use, so its event cannot be changed. Create another rule for the other event.');
        }
        if (blank($reason)) {
            $this->refuse('This rule tells people about '.$this->workflows($count).' in use. Give a reason for switching it off.');
        }
    }

    /** A template in use by a rule that is in use is switched off only with a reason: its rules stop sending with it. */
    public function assertTemplateChange(NotificationTemplate $template, ?string $reason): void
    {
        if (! $template->isDirty('status') || $this->isActive($template->getAttributes()['status'] ?? null) || filled($reason)) {
            return;
        }
        $rules = $this->rulesUsing($template)->filter(fn (NotificationRule $rule) => $this->workflowsUsing($rule)->isNotEmpty())->count();
        if ($rules > 0) {
            $this->refuse('This template is sent by '.$rules.' notification '.($rules === 1 ? 'rule' : 'rules').' of workflows in use. Give a reason for switching it off.');
        }
    }

    /** @return Collection<int, Workflow> */
    private function workflowsRaising(string $event): Collection
    {
        return Workflow::query()
            ->when(! str_starts_with($event, 'workflow.'), fn ($q) => $q->where('trigger_event', $event))
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('status', ActiveStatus::Active)->whereHas('published'))
                ->orWhereHas('instances', fn ($q) => $q->whereIn('status', InstanceStatus::inFlight())))
            ->orderBy('name')->get();
    }

    private function isActive(mixed $status): bool
    {
        return ($status instanceof ActiveStatus ? $status : ActiveStatus::tryFrom((string) $status)) === ActiveStatus::Active;
    }

    private function workflows(int $count): string
    {
        return $count === 1 ? 'a workflow' : $count.' workflows';
    }

    private function refuse(?string $message): void
    {
        if ($message !== null) {
            throw new NotificationInUseException($message);
        }
    }
}
