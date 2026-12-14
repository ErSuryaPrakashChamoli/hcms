<?php

namespace App\Domain\ServiceDesk\Services;

use App\Domain\Identity\Models\User;
use App\Domain\Notifications\Models\NotificationTemplate;
use App\Domain\Notifications\Services\Notifier;
use App\Domain\Notifications\Services\TemplateRenderer;
use App\Domain\Organisation\Enums\ActiveStatus;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * HCM programme K (2026-12-14): the message an escalation level sends to the people it names, through the Notifier on
 * the level's channels (a channel without a provider is recorded "not_sent" there).
 *
 * The wording comes from the tenant's active notification template with the given key when there is one, else the
 * built-in line. Either way the template sees references only — `case.number`, `case.level`, `case.overdue`,
 * `case.due`, `case.priority` — never the subject, the details, the person who raised it or anyone named in it.
 */
final class EscalationNotices
{
    public function __construct(private readonly Notifier $notifier, private readonly TemplateRenderer $renderer, private readonly TenantContext $tenants) {}

    /**
     * @param  Collection<int, User>  $users
     * @param  list<string>  $channels
     * @param  array<string, scalar|null>  $case
     * @return int deliveries recorded
     */
    public function send(Collection $users, array $channels, string $templateKey, string $subject, array $case, string $event, Model $source): int
    {
        if ($users->isEmpty()) {
            return 0;
        }
        $template = NotificationTemplate::query()->where('key', $templateKey)->where('status', ActiveStatus::Active->value)->first();
        $context = ['tenant' => ['name' => $this->tenants->current()?->name], 'app' => ['name' => config('humiq.name'), 'url' => url('/admin')], 'case' => $case];
        $title = $template === null ? '' : trim($this->renderer->render((string) $template->subject, $context));
        $body = $template === null ? '' : trim($this->renderer->render((string) $template->body, $context));

        return $this->notifier->send($users, $channels, mb_substr($title !== '' ? $title : $subject, 0, 200), $body !== '' ? $body : $subject.'.', $event, $source)->count();
    }
}
