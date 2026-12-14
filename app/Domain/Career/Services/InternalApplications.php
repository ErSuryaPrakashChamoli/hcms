<?php

namespace App\Domain\Career\Services;

use App\Domain\Career\Events\CareerEvent;
use App\Domain\Career\Models\InternalApplication;
use App\Domain\Career\Models\InternalOpening;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Employment\Models\TransferRequest;
use App\Domain\Employment\Services\TransferRequests;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Applications to internal openings (capability matrix row J):
 * - an employee (career.self) applies to an opening that takes applications today, is visible to them and whose rules
 *   they meet (InternalOpeningEligibility), with an optional note; one live application per opening;
 * - the people who run the opening (InternalMobilityAccess) move it applied → shortlisted → interview → selected, or
 *   reject it with a reason; never the applicant, who may withdraw until a transfer is started;
 * - a selection hands over to the existing transfer request (TransferRequests::request, needs employee.position and a
 *   second person's approval there) with the opening's role and organisation as the change. Nothing here moves anyone.
 * Notifications (in-app): HR who published and the hiring manager on a new application or a withdrawal; the applicant on
 * every move; the applicant's manager on applying, only while career.internal_openings.manager_informed is on.
 */
final class InternalApplications
{
    public function __construct(
        private readonly InternalMobilityAccess $access,
        private readonly InternalOpeningEligibility $eligibility,
        private readonly TransferRequests $transfers,
    ) {}

    public function apply(InternalOpening $opening, ?string $note, User $actor): InternalApplication
    {
        $me = $this->access->me($actor);
        if ($me === null || ! $actor->hasPermission('career.self')) {
            throw new RuntimeException('Only employees apply for internal openings.');
        }
        $note = filled($note) ? trim((string) $note) : null;
        if ($note !== null && mb_strlen($note) > 2000) {
            throw new RuntimeException('Keep the note under 2,000 characters.');
        }

        return DB::transaction(function () use ($opening, $note, $me) {
            $locked = InternalOpening::query()->withoutGlobalScope(AccessScope::class)->lockForUpdate()->findOrFail($opening->id);
            if (! $locked->takesApplicationsOn(now())) {
                throw new RuntimeException('This opening is not taking applications.');
            }
            $employee = Employee::query()->withoutGlobalScope(AccessScope::class)->findOrFail($me->id);
            if (! $this->eligibility->eligible($locked, $employee)) {
                throw new RuntimeException('You are not eligible for this opening.');
            }
            if (InternalApplication::query()->withoutGlobalScope(AccessScope::class)->where('active_key', $locked->id.':'.$employee->id)->exists()) {
                throw new RuntimeException('You have already applied for this opening.');
            }
            $informed = $this->access->managerInformed();
            try {
                $application = InternalApplication::query()->create([
                    'internal_opening_id' => $locked->id, 'employee_id' => $employee->id, 'note' => $note, 'status' => 'applied',
                    'manager_informed' => $informed, 'applied_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                throw new RuntimeException('You have already applied for this opening.');
            }

            $context = ['title' => $locked->title];
            CareerEvent::dispatch('career.application.submitted', null, $application, $context, $this->runners($locked, $employee->id), $this->publisher($locked, $employee));
            if ($informed) {
                $managers = array_values(array_diff($this->access->managersOf($employee->id), [(int) $locked->hiring_manager_id]));
                if ($managers !== []) {
                    CareerEvent::dispatch('career.application.manager_informed', null, $application, $context + ['name' => $employee->loadMissing('person')->person?->full_name ?: $employee->employee_code], $managers, []);
                }
            }

            return $application;
        });
    }

    public function withdraw(InternalApplication $application, ?string $note, User $actor): InternalApplication
    {
        if ((int) $this->access->me($actor)?->id !== (int) $application->employee_id) {
            throw new RuntimeException('Only the employee withdraws their application.');
        }

        return DB::transaction(function () use ($application, $note, $actor) {
            $locked = $this->lock($application);
            if (! $locked->isLive()) {
                throw new RuntimeException('This application is already closed.');
            }
            if ($locked->transfer_request_id !== null) {
                throw new RuntimeException('A transfer was already started; ask HR to cancel it.');
            }
            $locked->withAuditReason($note ?: 'Withdrawn by the employee')->update(['status' => 'withdrawn', 'status_changed_by' => $actor->id, 'status_changed_at' => now(), 'status_note' => $note]);
            $opening = InternalOpening::query()->withoutGlobalScope(AccessScope::class)->findOrFail($locked->internal_opening_id);
            $employee = Employee::query()->withoutGlobalScope(AccessScope::class)->findOrFail($locked->employee_id);
            CareerEvent::dispatch('career.application.withdrawn', null, $locked, ['title' => $opening->title], $this->runners($opening, (int) $locked->employee_id), $this->publisher($opening, $employee));
            $application->setRawAttributes($locked->getAttributes(), true);

            return $application;
        });
    }

    /** shortlisted, interview, selected or rejected (with a reason), by whoever runs the opening. */
    public function move(InternalApplication $application, string $to, ?string $note, User $actor): InternalApplication
    {
        if (! in_array($to, InternalApplication::DECISIONS, true)) {
            throw new RuntimeException('Choose shortlisted, interview, selected or rejected.');
        }
        if (! $this->access->mayDecide($actor, $application)) {
            throw new RuntimeException('Only the people who run this opening move applications on, never about themselves.');
        }
        $note = filled($note) ? trim((string) $note) : null;
        if ($to === 'rejected' && $note === null) {
            throw new RuntimeException('Say why the application is rejected.');
        }

        return DB::transaction(function () use ($application, $to, $note, $actor) {
            $locked = $this->lock($application);
            if (! in_array($to, InternalApplication::TRANSITIONS[$locked->status] ?? [], true)) {
                throw new RuntimeException('An application cannot move from '.InternalApplication::STATUSES[$locked->status].' to '.InternalApplication::STATUSES[$to].'.');
            }
            $locked->withAuditReason($note ?: InternalApplication::STATUSES[$to])->update(['status' => $to, 'status_changed_by' => $actor->id, 'status_changed_at' => now(), 'status_note' => $note]);
            $opening = InternalOpening::query()->withoutGlobalScope(AccessScope::class)->findOrFail($locked->internal_opening_id);
            CareerEvent::dispatch('career.application.status_changed', null, $locked, ['title' => $opening->title, 'status' => InternalApplication::STATUSES[$to]], [(int) $locked->employee_id], []);
            $application->setRawAttributes($locked->getAttributes(), true);

            return $application;
        });
    }

    /**
     * Hand a selection over to the transfer request: the opening's role and organisation where they differ from the
     * employee's current position. TransferRequests applies its own rules (employee.position, transfer policy, one
     * waiting request) and someone else approves it there. $reportToHiringManager also names the hiring manager as the new
     * line manager.
     */
    public function startTransfer(InternalApplication $application, string $effectiveDate, ?int $reasonId, ?string $note, User $actor, bool $reportToHiringManager = false): TransferRequest
    {
        if (! $this->access->mayDecide($actor, $application)) {
            throw new RuntimeException('Only the people who run this opening start the transfer.');
        }

        return DB::transaction(function () use ($application, $effectiveDate, $reasonId, $note, $actor, $reportToHiringManager) {
            $locked = $this->lock($application);
            if ($locked->status !== 'selected') {
                throw new RuntimeException('Only a selected application starts a transfer.');
            }
            if ($locked->transfer_request_id !== null) {
                throw new RuntimeException('A transfer was already started for this application.');
            }
            $opening = InternalOpening::query()->withoutGlobalScope(AccessScope::class)->findOrFail($locked->internal_opening_id);
            $employee = Employee::query()->withoutGlobalScope(AccessScope::class)->findOrFail($locked->employee_id);
            $newManager = $reportToHiringManager && $opening->hiring_manager_id !== null && (int) $opening->hiring_manager_id !== (int) $employee->id
                && ! in_array((int) $opening->hiring_manager_id, $this->access->managersOf((int) $employee->id), true) ? (int) $opening->hiring_manager_id : null;
            $request = $this->transfers->request($employee, $effectiveDate, $this->changes($opening, $employee), $newManager, $reasonId, $note ?: 'Selected for the internal opening '.$opening->title, $actor);
            $locked->withAuditReason('Transfer requested')->update(['transfer_request_id' => $request->id]);
            $application->setRawAttributes($locked->getAttributes(), true);

            return $request;
        });
    }

    /**
     * The opening's organisation where it differs from the employee's current position.
     *
     * @return array<string, int>
     */
    public function changes(InternalOpening $opening, Employee $employee): array
    {
        $current = EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)->effectiveOn()
            ->orderByDesc('effective_from')->orderByDesc('id')->first();
        $changes = [];
        foreach (InternalOpening::DIMENSIONS as $column) {
            $target = $opening->getAttribute($column);
            if ($target !== null && (int) $target !== (int) $current?->getAttribute($column)) {
                $changes[$column] = (int) $target;
            }
        }

        return $changes;
    }

    /** @return list<int> the hiring manager (employee id), never the applicant */
    private function runners(InternalOpening $opening, int $employeeId): array
    {
        return $opening->hiring_manager_id !== null && (int) $opening->hiring_manager_id !== $employeeId ? [(int) $opening->hiring_manager_id] : [];
    }

    /** @return list<int> the user who published the opening (else created it), never the applicant */
    private function publisher(InternalOpening $opening, Employee $employee): array
    {
        $user = (int) ($opening->published_by ?? $opening->created_by);

        return $user > 0 && $user !== (int) $employee->user_id ? [$user] : [];
    }

    private function lock(InternalApplication $application): InternalApplication
    {
        return InternalApplication::query()->withoutGlobalScope(AccessScope::class)->lockForUpdate()->findOrFail($application->id);
    }
}
