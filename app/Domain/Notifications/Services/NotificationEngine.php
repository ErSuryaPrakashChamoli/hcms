<?php

namespace App\Domain\Notifications\Services;

use App\Domain\Configuration\Services\RuleEngine;
use App\Domain\Identity\Models\User;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Notifications\Models\NotificationRule;
use App\Support\Database\RunMemo;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/** Event -> matching rules -> audience -> channels -> template -> Notifier. */
final class NotificationEngine
{
    public function __construct(
        private readonly RuleEngine $rules,
        private readonly AudienceResolver $audience,
        private readonly TemplateRenderer $renderer,
        private readonly Notifier $notifier,
    ) {}

    /**
     * @param  array<string, mixed>|Closure(): array<string, mixed>  $context  from NotificationContext::build(); as a
     *                                                                         closure it is built only when a rule listens
     * @param  (Closure(User): bool)|null  $allowed  HCM programme K: only the people this keeps
     *                                               are told (a confidential grievance: who may open it)
     * @return Collection<int, NotificationDelivery>
     */
    public function fire(string $event, array|Closure $context, ?Model $source = null, ?Closure $allowed = null): Collection
    {
        $sent = Collection::make();
        // 2026-11-30: most events have no rule. The rules are read first (once per bulk run, RunMemo), and the context,
        // which loads the employee's position, manager and organisation, is built only when one listens.
        $rules = RunMemo::remember('notifications.rules:'.$event, fn () => NotificationRule::query()
            ->with('template')
            ->where('event', $event)
            ->where('status', 'active')
            ->whereHas('template', fn ($q) => $q->where('status', 'active'))
            ->get());
        if ($rules->isEmpty()) {
            return $sent;
        }
        $context = $context instanceof Closure ? $context() : $context;
        $flat = Arr::dot(array_filter($context, fn ($v) => $v !== null));

        $rules
            ->each(function (NotificationRule $rule) use ($context, $flat, $event, $source, $allowed, &$sent) {
                if (! $this->rules->matches($rule->conditions ?? [], $flat, 'all')) {
                    return;
                }

                $users = $this->audience->resolve($rule->audience ?? [], $context);
                if ($allowed !== null) {
                    $users = $users->filter(fn ($user) => $allowed($user))->values();
                }

                if ($users->isEmpty()) {
                    return;
                }

                $sent = $sent->merge($this->notifier->send(
                    $users,
                    $rule->channels ?? ['in_app'],
                    $this->renderer->render($rule->template->subject, $context),
                    $this->renderer->render($rule->template->body, $context),
                    $event,
                    $source,
                ));
            });

        return $sent;
    }
}
