<?php

namespace App\Domain\Exit\Services;

use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Services\RecruitmentHandOvers;
use App\Domain\Enterprise\Services\Webhooks;
use App\Domain\Exit\Events\ExitEvent;
use App\Domain\Exit\Models\ExitCase;
use App\Domain\Exit\Models\RecruitmentSeparationRequest;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Integration\Exceptions\IntegrationRejected;
use App\Domain\Integration\Models\InboundEvent;
use App\Domain\Integration\Models\IntegrationSystem;
use App\Domain\Notifications\Services\Notifier;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * RMS contract 1.4 (owner, 2026-12-22): separations of people a recruitment system handed over, raised either side, told to
 * both sides.
 *
 * From the recruitment system (RecruitmentEventHandler, inside the hub's transaction):
 * - separation.raised: the person has left. Kept as a request for HR (Approval Center → "Separation from recruitment"),
 *   told to HR in HumIQ and by e-mail. Approved, the exit opens through Exits with no notice and the last working day RMS
 *   gave, the sign-in ends at once, the clearance starts and the full and final settlement follows as for any exit; HR
 *   completes the exit as usual. An exit HR opens themselves for that employee meanwhile approves the request too.
 *   Refused when HumIQ has no employee for the application or the person is not employed here (handover.rejected).
 * - separation.withdrawn: the recruitment system takes it back while HR has not decided (refused once approved: the exit is
 *   then withdrawn in HumIQ).
 *
 * To the recruitment system (exitEvent(), every exit of an employee it handed over, whoever opened it): the
 * employee.separation_* webhooks, to its own endpoint only, with HumIQ's exit number, the RMS reference when the exit
 * answers its request, the type, status and last working day — never the free-text reason or HR's notes, except the reason
 * HR gives for turning a request down, which is written for the recruitment system.
 */
final class RecruitmentSeparations
{
    public const INBOUND = ['separation.raised', 'separation.withdrawn'];

    public const WEBHOOKS = ['employee.separation_started', 'employee.separation_rejected', 'employee.separation_withdrawn', 'employee.separation_date_changed', 'employee.separation_completed'];

    /** HumIQ exit events → the webhook the recruitment system hears. */
    private const EXIT_WEBHOOKS = [
        'exit.initiated' => 'employee.separation_started',
        'exit.withdrawn' => 'employee.separation_withdrawn',
        'exit.last_working_day_changed' => 'employee.separation_date_changed',
        'exit.completed' => 'employee.separation_completed',
    ];

    private const CHANNELS = ['in_app', 'email'];

    public function __construct(
        private readonly Exits $exits,
        private readonly SeparationDesk $desk,
        private readonly Webhooks $webhooks,
        private readonly Notifier $notifier,
        private readonly AccessScopes $scopes,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> stored as the event's result (references and outcome only)
     */
    public function apply(InboundEvent $event, IntegrationSystem $system, array $data): array
    {
        return AccessScope::withoutScoping(fn () => match ($event->event_type) {
            'separation.raised' => $this->raised($event, $system, $data),
            'separation.withdrawn' => $this->withdrawn($event, $system, $data),
            default => throw new IntegrationRejected("No separation handling for [{$event->event_type}] events.", 'unsupported_event_type'),
        });
    }

    public function mayDecide(User $user, RecruitmentSeparationRequest $request): bool
    {
        if (! $user->isActive() || ! $user->hasPermission('exit.manage')) {
            return false;
        }
        if ((int) Employee::query()->withoutGlobalScope(AccessScope::class)->whereKey($request->employee_id)->value('user_id') === (int) $user->id) {
            return false;
        }

        return $this->scopes->allows($user, $request);
    }

    /**
     * HR approves: the exit opens with no notice on the last working day the recruitment system gave (or the one HR sets), the
     * sign-in ends at once when that day has come, and the clearance starts. The recruitment system hears
     * employee.separation_started from the exit itself (exitEvent()).
     */
    public function approve(RecruitmentSeparationRequest $request, User $actor, ?string $note = null, CarbonInterface|string|null $lastWorkingDay = null, ?string $type = null): RecruitmentSeparationRequest
    {
        if (! $this->mayDecide($actor, $request)) {
            throw new RuntimeException('You cannot decide this request.');
        }
        $note = trim(strip_tags((string) $note));

        return DB::transaction(function () use ($request, $actor, $note, $lastWorkingDay, $type) {
            $locked = $this->lock($request);
            $employee = Employee::query()->withoutGlobalScope(AccessScope::class)->findOrFail($locked->employee_id);
            $system = $locked->system()->first();
            $lwd = Carbon::parse($lastWorkingDay ?? $locked->last_working_day)->startOfDay();
            $type = $type ?? $locked->exit_type;

            $case = $this->exits->initiate($employee, $type, 'Left, as '.($system?->name ?? 'the recruitment system').' recorded ('.$locked->rms_reference.')', $lwd, $lwd, 0, $actor,
                ['notes' => $locked->remarks !== null ? mb_substr('From recruitment: '.$locked->remarks, 0, 2000) : null]);

            // exitEvent() approved and linked the request when the exit opened; the decision note is HR's own.
            $locked->refresh()->forceFill(['decided_by' => $actor->id, 'decision_note' => $note !== '' ? mb_substr($note, 0, 1000) : null])->save();

            if ($case->type === 'resignation' && $this->desk->requiresAcceptance() && $case->resignation_accepted_at === null) {
                $this->exits->acceptResignation($case, $actor, 'Separation approved from recruitment ('.$locked->rms_reference.')');
            }
            if ($case->last_working_day->lte(today())) {
                $this->exits->endAccess($case->refresh(), 'Separation approved from recruitment ('.$locked->rms_reference.', last working day '.$case->last_working_day->toDateString().')');
            }

            return $locked->refresh();
        });
    }

    /** HR turns the request down: the recruitment system is sent the reason. */
    public function reject(RecruitmentSeparationRequest $request, User $actor, ?string $note): RecruitmentSeparationRequest
    {
        $note = trim(strip_tags((string) $note));
        if ($note === '') {
            throw new RuntimeException('Give the reason: the recruitment system is told why.');
        }
        if (! $this->mayDecide($actor, $request)) {
            throw new RuntimeException('You cannot decide this request.');
        }

        return DB::transaction(function () use ($request, $actor, $note) {
            $locked = $this->lock($request);
            $locked->withAuditReason($note)->update(['status' => 'rejected', 'open_key' => null, 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => mb_substr($note, 0, 1000)]);
            $employee = Employee::query()->withoutGlobalScope(AccessScope::class)->findOrFail($locked->employee_id);
            $this->publish('employee.separation_rejected', $employee, (int) $locked->integration_system_id, [
                'exit_number' => null, 'rms_reference' => $locked->rms_reference, 'origin' => 'rms', 'type' => $locked->exit_type, 'type_label' => config("humiq.exit.types.{$locked->exit_type}"),
                'status' => 'rejected', 'last_working_day' => $locked->last_working_day->toDateString(), 'raised_by' => null, 'note' => mb_substr($note, 0, 500),
            ]);

            return $locked;
        });
    }

    /**
     * Every exit of an employee a recruitment system handed over goes back to it (WebhookEventBridge's ExitEvent listener).
     * When the exit opens, a request waiting for that employee is approved with it.
     */
    public function exitEvent(ExitEvent $event): void
    {
        $webhook = self::EXIT_WEBHOOKS[$event->name] ?? null;
        $case = $event->subject;
        $employee = $event->employee;
        if ($webhook === null || ! $case instanceof ExitCase || $employee === null) {
            return;
        }
        $handOver = RecruitmentHandOver::forEmployee($employee);
        if ($handOver === null) {
            return;
        }

        $request = RecruitmentSeparationRequest::query()->withoutGlobalScope(AccessScope::class)->where('exit_case_id', $case->id)->first();
        if ($event->name === 'exit.initiated' && $request === null) {
            $request = RecruitmentSeparationRequest::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)
                ->where('integration_system_id', $handOver->integration_system_id)->where('status', 'pending')->lockForUpdate()->first();
            $request?->withAuditReason('Exit '.$case->number.' opened')->update(['status' => 'approved', 'open_key' => null, 'exit_case_id' => $case->id,
                'decided_by' => $case->initiated_by, 'decided_at' => now()]);
        }

        $this->publish($webhook, $employee, (int) $handOver->integration_system_id, [
            'exit_number' => $case->number,
            'rms_reference' => $request?->rms_reference,
            'origin' => $request !== null ? 'rms' : 'humiq',
            'type' => $case->type,
            'type_label' => config("humiq.exit.types.{$case->type}"),
            'status' => $case->status,
            'last_working_day' => $case->last_working_day?->toDateString(),
            'previous_last_working_day' => $event->name === 'exit.last_working_day_changed' ? ($event->context['previous'] ?? null) : null,
            'raised_by' => $event->name === 'exit.initiated' && $request === null ? User::query()->whereKey($case->initiated_by)->value('name') : null,
            'note' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function raised(InboundEvent $event, IntegrationSystem $system, array $data): array
    {
        [$application, $separation, $reference] = $this->references($data);
        app(RecruitmentHandOvers::class)->assertTurn($event, $system, $application);

        $existing = RecruitmentSeparationRequest::query()->where('integration_system_id', $system->id)->where('rms_reference', $reference)->first();
        if ($existing !== null) {
            return ['outcome' => 'already_received', 'separation' => $reference, 'status' => $existing->status];
        }

        $handOver = RecruitmentHandOver::query()->where('integration_system_id', $system->id)->where('application_reference', $application)->lockForUpdate()->first();
        $employee = $handOver?->employee_id !== null ? Employee::query()->with('person')->lockForUpdate()->find($handOver->employee_id) : null;
        if ($employee === null) {
            throw new IntegrationRejected("HumIQ has no employee for application {$application}: only a person handed over and joined can be separated.", 'unknown_employee');
        }
        $code = self::text(data_get($data, 'employee.employee_code'), 64);
        if ($code !== null && $code !== $employee->employee_code) {
            throw new IntegrationRejected("Application {$application} is employee {$employee->employee_code} here, not {$code}.", 'employee_mismatch', 409);
        }

        $lastDay = self::date($separation['last_working_day'] ?? null) ?? throw new IntegrationRejected('separation.last_working_day must be a date (YYYY-MM-DD).', 'invalid_payload');
        $type = self::text($separation['exit_type'] ?? null, 32);
        $type = $type !== null && array_key_exists($type, (array) config('humiq.exit.types')) ? $type : 'other';
        $open = ExitCase::query()->where('employee_id', $employee->id)->whereIn('status', ExitCase::OPEN)->latest('id')->first();

        if ($open === null && (! $employee->lifecycle_state->isEmployed())) {
            throw new IntegrationRejected("{$employee->employee_code} is not employed here ({$employee->lifecycle_state->value}): no exit can be opened.", 'not_employed', 409);
        }
        if (RecruitmentSeparationRequest::query()->where('employee_id', $employee->id)->where('status', 'pending')->exists()) {
            throw new IntegrationRejected("A separation of {$employee->employee_code} already waits for HR.", 'separation_pending', 409);
        }

        $raisedBy = is_array($separation['raised_by'] ?? null) ? $separation['raised_by'] : [];
        $request = RecruitmentSeparationRequest::create([
            'integration_system_id' => $system->id, 'inbound_event_id' => $event->id, 'employee_id' => $employee->id, 'recruitment_hand_over_id' => $handOver->id,
            'rms_reference' => $reference, 'application_reference' => $application,
            'status' => $open !== null ? 'approved' : 'pending', 'open_key' => $open !== null ? null : 'employee:'.$employee->id,
            'exit_type' => $type, 'rms_reason' => self::text($separation['reason'] ?? null, 40), 'rms_reason_label' => self::text($separation['reason_label'] ?? null, 100),
            'remarks' => self::text($separation['remarks'] ?? null, 2000), 'joined_on' => self::date($separation['joined_on'] ?? null), 'last_working_day' => $lastDay,
            'days_served' => is_numeric($separation['days_served'] ?? null) ? max(0, (int) $separation['days_served']) : null,
            'alert' => in_array($separation['alert'] ?? null, array_keys(RecruitmentSeparationRequest::ALERTS), true) ? $separation['alert'] : null,
            'raised_by_name' => self::text($raisedBy['name'] ?? null, 150), 'raised_by_email' => self::text($raisedBy['email'] ?? null, 191),
            'raised_at' => self::time($separation['raised_at'] ?? null) ?? $event->occurredAt(),
            'exit_case_id' => $open?->id, 'decided_at' => $open !== null ? now() : null,
            'decision_note' => $open !== null ? "Exit {$open->number} was already open here." : null,
        ]);

        if ($open !== null) {
            // HumIQ already runs an exit for the person: the recruitment system hears of it as the answer to its request.
            $this->publish('employee.separation_started', $employee, (int) $system->id, [
                'exit_number' => $open->number, 'rms_reference' => $reference, 'origin' => 'humiq', 'type' => $open->type, 'type_label' => config("humiq.exit.types.{$open->type}"),
                'status' => $open->status, 'last_working_day' => $open->last_working_day?->toDateString(), 'previous_last_working_day' => null,
                'raised_by' => User::query()->whereKey($open->initiated_by)->value('name'), 'note' => null,
            ]);

            return ['outcome' => 'exit_already_open', 'separation' => $reference, 'exit' => $open->number];
        }

        $this->tellHr($request, $employee, $system, 'received');

        return ['outcome' => 'waiting_for_hr', 'separation' => $reference, 'request' => $request->id];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withdrawn(InboundEvent $event, IntegrationSystem $system, array $data): array
    {
        [$application, $separation, $reference] = $this->references($data);
        app(RecruitmentHandOvers::class)->assertTurn($event, $system, $application);

        $request = RecruitmentSeparationRequest::query()->where('integration_system_id', $system->id)->where('rms_reference', $reference)->lockForUpdate()->first();
        if ($request === null || in_array($request->status, ['withdrawn', 'rejected'], true)) {
            return ['outcome' => $request === null ? 'unknown_separation' : 'already_'.$request->status, 'separation' => $reference];
        }
        if ($request->status === 'approved') {
            $number = $request->exitCase()->value('number');
            throw new IntegrationRejected("HR has already opened exit {$number} for this separation: it can only be withdrawn in HumIQ.", 'already_approved', 409);
        }

        $why = self::text($separation['withdrawal_reason'] ?? null, 500);
        $request->withAuditReason('Withdrawn by recruitment')->update(['status' => 'withdrawn', 'open_key' => null, 'withdrawn_at' => self::time($separation['withdrawn_at'] ?? null) ?? now(), 'withdrawal_reason' => $why]);
        $employee = Employee::query()->with('person')->find($request->employee_id);
        if ($employee !== null) {
            $this->tellHr($request, $employee, $system, 'withdrawn');
        }

        return ['outcome' => 'withdrawn', 'separation' => $reference];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: string, 1: array<string, mixed>, 2: string}
     */
    private function references(array $data): array
    {
        $application = self::text($data['application_id'] ?? null, 191) ?? throw new IntegrationRejected('application_id is required.', 'invalid_payload');
        $separation = is_array($data['separation'] ?? null) ? $data['separation'] : throw new IntegrationRejected('separation is required.', 'invalid_payload');
        $reference = self::text($separation['reference'] ?? null, 64) ?? throw new IntegrationRejected('separation.reference is required (the recruitment system\'s separation code).', 'invalid_payload');

        return [$application, $separation, $reference];
    }

    private function lock(RecruitmentSeparationRequest $request): RecruitmentSeparationRequest
    {
        $locked = RecruitmentSeparationRequest::query()->withoutGlobalScope(AccessScope::class)->whereKey($request->getKey())->lockForUpdate()->firstOrFail();
        if (! $locked->isPending()) {
            throw new RuntimeException('This request is no longer waiting.');
        }

        return $locked;
    }

    /**
     * @param  array<string, mixed>  $separation
     */
    private function publish(string $webhook, Employee $employee, int $systemId, array $separation): void
    {
        $this->webhooks->publish($webhook, ['employee_id' => $employee->id, 'employee_code' => $employee->employee_code]
            + RecruitmentHandOvers::webhookContext($employee) + ['separation' => $separation], $employee, $systemId);
    }

    /**
     * HR who may decide it (exit.manage, the employee in their scope, never the employee themself), in HumIQ and by e-mail.
     * One that cannot be stored never holds up the event.
     *
     * @param  'received'|'withdrawn'  $what
     */
    private function tellHr(RecruitmentSeparationRequest $request, Employee $employee, IntegrationSystem $system, string $what): void
    {
        $name = (string) ($employee->person?->display_name ?? $employee->employee_code);
        $subject = $what === 'received'
            ? ($request->alert !== null && $request->alert !== 'normal' ? $request->alertLabel().': ' : '')."{$name} has left, says {$system->name}"
            : "Separation withdrawn by {$system->name}: {$name}";
        $body = $what === 'received' ? $this->receivedBody($request, $employee, $system, $name)
            : "{$system->name} withdrew separation {$request->rms_reference} of {$name} ({$employee->employee_code})".($request->withdrawal_reason ? ": {$request->withdrawal_reason}" : '.').' Nothing was changed here.';

        try {
            DB::transaction(function () use ($request, $employee, $subject, $body, $what) {
                /** @var Collection<int, User> $users */
                $users = User::query()->forCurrentTenant()->orderBy('id')->get()
                    ->filter(fn (User $u) => $u->isActive() && $u->hasPermission('exit.manage') && (int) $u->id !== (int) $employee->user_id && $this->scopes->allows($u, $request))->values();
                if ($users->isNotEmpty()) {
                    $this->notifier->send($users, self::CHANNELS, $subject, $body, 'exit.recruitment_separation_'.$what, $request);
                }
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function receivedBody(RecruitmentSeparationRequest $request, Employee $employee, IntegrationSystem $system, string $name): string
    {
        $lines = ["{$system->name} recorded that {$name} ({$employee->employee_code}) has left."];
        if ($request->joined_on !== null) {
            $lines[] = 'Joined on '.$request->joined_on->format('d M Y').'; last working day '.$request->last_working_day->format('d M Y')
                .($request->days_served !== null ? " ({$request->days_served} days)" : '').'.';
        } else {
            $lines[] = 'Last working day '.$request->last_working_day->format('d M Y').'.';
        }
        $lines[] = 'Why: '.($request->rms_reason_label ?? 'not given').' → exit type '.config("humiq.exit.types.{$request->exit_type}").'.';
        if ($request->raised_by_name !== null) {
            $lines[] = 'Raised by '.$request->raised_by_name.($request->raised_by_email !== null ? " ({$request->raised_by_email})" : '').'.';
        }
        if ($request->remarks !== null) {
            $lines[] = "Remarks: {$request->remarks}";
        }
        $lines[] = '';
        $lines[] = 'Approve it or turn it down in the Approval Center ("Separation from recruitment"). Approved, the exit opens with no notice period, the sign-in ends at once, and the clearance and the full and final settlement follow. Turned down, the reason you give is sent back to recruitment.';

        return implode("\n", $lines);
    }

    private static function text(mixed $value, int $max): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? mb_substr(trim((string) $value), 0, $max) : null;
    }

    private static function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        $date = Carbon::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }

    private static function time(mixed $value): ?Carbon
    {
        try {
            return is_string($value) && $value !== '' ? Carbon::parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
