<?php

namespace App\Domain\Letters\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\SessionSecurity;
use App\Domain\Letters\Models\LetterSigner;
use App\Domain\Letters\Models\LetterSigningRequest;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Notifications\Services\Notifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * An appointment letter must be accepted (owner, 2026-12-27):
 *
 * - From the moment it is sent until it is signed, the employee opens nothing else in HumIQ (holding(), HoldForAppointmentLetter).
 * - Not accepting it takes their access away at once: the sign-in is suspended and every session ended, and everyone who
 *   issues letters gets a red alert by notice and e-mail (refused()). The alert stays on their screens and in their task
 *   inbox until it is settled (unresolved()).
 * - Only HR gives the access back (restore()), which sends the letter again when it is not accepted yet, so the employee
 *   still accepts it before opening anything. However else a sign-in is turned on again, the hold stays.
 */
final class AppointmentAcceptance
{
    /** Employees who are gone: nothing is left to settle. */
    private const GONE = [LifecycleState::Exited, LifecycleState::Alumni, LifecycleState::NotJoined];

    public function __construct(private readonly AuditRecorder $audit, private readonly SessionSecurity $sessions, private readonly Notifier $notifier) {}

    /** The letter this person must accept before using HumIQ, if any (not accepted yet, declined or expired). */
    public function holding(User $user): ?LetterSigningRequest
    {
        if ($user->tenant_id === null) {
            return null;
        }
        $request = self::requests()->where('acceptance_required', true)->where('status', '!=', LetterSigningRequest::CANCELLED)
            ->whereIn('employee_id', Employee::query()->withoutGlobalScope(AccessScope::class)->where('user_id', $user->getKey())->select('id'))
            ->whereHas('letter', fn (Builder $q) => $q->withoutGlobalScope(AccessScope::class)->where('status', 'issued'))
            ->with(['signers', 'letter' => fn ($q) => $q->withoutGlobalScope(AccessScope::class)])
            ->latest('id')->first();
        if ($request === null || $request->isCompleted()) {
            return null;
        }
        // While people of the organisation still sign first (or one of them declined), nothing waits for the employee.
        $company = $request->signers->first(fn (LetterSigner $s) => ! $s->isEmployee() && $s->status !== LetterSigner::SIGNED);

        return $company === null ? $request : null;
    }

    /** The employee did not accept: access off, HR alerted. Runs inside LetterSigning's transaction. */
    public function refused(LetterSigningRequest $request, LetterSigner $signer): void
    {
        $user = $this->userOf($request);
        $before = null;
        if ($user !== null) {
            if ($user->status !== UserStatus::Suspended) {
                $before = $user->status->value;
                $user->forceFill(['status' => UserStatus::Suspended])->withAuditReason("Appointment letter {$request->letter->number} not accepted")->save();
            }
            $this->sessions->revokeUser($user, "Appointment letter {$request->letter->number} not accepted", $user, 'appointment_letter');
        }
        $request->forceFill(['access_withdrawn_at' => now(), 'access_status_before' => $before])->save();
        $this->audit->record(AuditAction::StatusChange, 'letters', $request->letter, [], $signer->decline_reason, actor: $user, metadata: ['esign' => 'access_withdrawn', 'request_id' => $request->id, 'user_id' => $user?->id]);

        $title = "RED ALERT: {$signer->name} did not accept the appointment letter";
        $body = "{$signer->name} did not accept appointment letter {$request->letter->number}.\n\nReason: {$signer->decline_reason}\n\n"
            .($user !== null ? 'Their access to HumIQ is off until you give it back.' : 'They have no sign-in.');
        $team = User::forCurrentTenant()->where('status', UserStatus::Active)->get()->filter(fn (User $u) => (int) $u->id !== (int) $user?->id && ($u->hasPermission('letter.issue') || (int) $u->id === (int) $request->started_by));
        rescue(fn () => $this->notifier->send($team, ['in_app', 'email'], $title, $body, 'letter.not_accepted', $request), null, true);
    }

    /** Gives the access back and, when the letter is not accepted yet, sends it again. */
    public function restore(LetterSigningRequest $request, User $actor, string $reason): LetterSigningRequest
    {
        if (! $actor->hasPermission('letter.issue')) {
            throw new RuntimeException('You cannot give this access back.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw new RuntimeException('Say why the access is given back (3 to 500 characters).');
        }

        return DB::transaction(function () use ($request, $actor, $reason) {
            $locked = self::requests()->with(['signers', 'letter' => fn ($q) => $q->withoutGlobalScope(AccessScope::class)])->lockForUpdate()->findOrFail($request->id);
            if (! $locked->accessIsWithdrawn()) {
                throw new RuntimeException('The access is not off.');
            }
            $user = $this->userOf($locked);
            if ($user !== null && (int) $user->id === (int) $actor->id) {
                throw new RuntimeException('Someone else gives your access back.');
            }
            $later = self::requests()->where('employee_id', $locked->employee_id)->where('acceptance_required', true)->where('id', '>', $locked->id)
                ->whereIn('status', [LetterSigningRequest::PENDING, LetterSigningRequest::COMPLETED])
                ->whereHas('letter', fn (Builder $q) => $q->withoutGlobalScope(AccessScope::class)->where('status', 'issued'))->exists();
            if (! $later) {
                if ($locked->letter->status !== 'issued') {
                    throw new RuntimeException('Send the new appointment letter first.');
                }
                $kind = $locked->signers->first(fn (LetterSigner $s) => $s->isEmployee())?->email_kind ?? 'auto';
                app(LetterSigning::class)->start($locked->letter, $actor, [], true, sendTo: $kind === 'signin' ? 'auto' : $kind, sendAgain: true);
            }
            // Only what the refusal turned off comes back; a sign-in turned off by the employee's status stays off.
            $before = UserStatus::tryFrom((string) $locked->access_status_before);
            if ($user !== null && $before !== null && $user->status === UserStatus::Suspended && ! ($user->getAttributes()['disabled_by_rule'] ?? false)) {
                $user->forceFill(['status' => $before])->withAuditReason($reason)->save();
            }
            $locked->forceFill(['access_restored_at' => now(), 'access_restored_by' => $actor->id])->save();
            $this->audit->record(AuditAction::StatusChange, 'letters', $locked->letter, [], $reason, actor: $actor, metadata: ['esign' => 'access_restored', 'request_id' => $locked->id, 'user_id' => $user?->id]);

            return $locked;
        });
    }

    /**
     * Refusals still to settle, for people who issue letters, within their access.
     *
     * @return Collection<int, LetterSigningRequest>
     */
    public function unresolved(User $viewer, int $limit = 20): Collection
    {
        if ($viewer->tenant_id === null || ! $viewer->hasPermission('letter.issue')) {
            return collect();
        }

        return LetterSigningRequest::query()->whereNotNull('access_withdrawn_at')->whereNull('access_restored_at')
            ->whereHas('employee', fn (Builder $q) => $q->whereNotIn('lifecycle_state', array_map(fn (LifecycleState $s) => $s->value, self::GONE)))
            ->with(['letter', 'signers'])->orderBy('access_withdrawn_at')->limit($limit)->get()->filter(fn (LetterSigningRequest $r) => $r->letter !== null)->values();
    }

    private function userOf(LetterSigningRequest $request): ?User
    {
        $id = Employee::query()->withoutGlobalScope(AccessScope::class)->whereKey($request->employee_id)->value('user_id');

        return $id !== null ? User::forCurrentTenant()->find($id) : null;
    }

    private static function requests(): Builder
    {
        return LetterSigningRequest::query()->withoutGlobalScope(AccessScope::class);
    }
}
