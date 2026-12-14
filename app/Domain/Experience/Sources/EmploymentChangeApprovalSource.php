<?php

namespace App\Domain\Experience\Sources;

use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmploymentChangeRequest;
use App\Domain\Employment\Services\EmploymentChangeAccess;
use App\Domain\Employment\Services\EmploymentChanges;
use App\Domain\Experience\Contracts\ApprovalSource;
use App\Domain\Experience\Contracts\DescribesApprovalKinds;
use App\Domain\Experience\Support\ApprovalItem;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Workflow\Support\RequestWorkflows;
use App\Filament\Resources\Employees\EmployeeResource;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * HCM programme (capability row B): promotions and manager changes waiting for approval in the Approval Center, for
 * someone else holding employee.position with the employee (and the new manager) in scope (EmploymentChanges::mayDecide),
 * not while a workflow decides them.
 */
final class EmploymentChangeApprovalSource implements ApprovalSource, DescribesApprovalKinds
{
    public function types(): array
    {
        return array_keys(EmploymentChangeRequest::KINDS);
    }

    public function kindLabels(): array
    {
        return EmploymentChangeRequest::KINDS;
    }

    public function pending(User $user, ?int $about = null): array
    {
        if (! $user->hasPermission(EmploymentChangeAccess::HR_PERMISSION)) {
            return [];
        }
        $requests = EmploymentChangeRequest::query()->withoutGlobalScope(AccessScope::class)->with('requester')->where('status', 'pending')
            ->when($about !== null, fn ($q) => $q->where('employee_id', $about))->orderBy('id')->limit(200)->get();
        if ($requests->isEmpty()) {
            return [];
        }
        $inWorkflow = RequestWorkflows::inFlight(new EmploymentChangeRequest, $requests->pluck('id'));
        $people = Employee::query()->withoutGlobalScope(AccessScope::class)->with('person')
            ->whereKey($requests->pluck('employee_id')->merge($requests->pluck('new_manager_id'))->filter()->unique()->all())->get()->keyBy('id');
        app(AccessScopes::class)->primeEmployeeIds($user, $requests->pluck('employee_id'));
        $service = app(EmploymentChanges::class);

        return $requests->reject(fn (EmploymentChangeRequest $r) => in_array((int) $r->id, $inWorkflow, true))
            ->filter(fn (EmploymentChangeRequest $r) => $people->has($r->employee_id)
                && $service->mayDecide($user, $r, $people->get($r->employee_id), $r->new_manager_id !== null ? $people->get($r->new_manager_id) : null))
            ->map(fn (EmploymentChangeRequest $r) => new ApprovalItem(
                id: $r->kind.':'.$r->id, type: (string) $r->kind, typeLabel: 'Workforce',
                title: $r->kindLabel().' from '.$r->effective_date->format('d M Y'),
                subject: $people->get($r->employee_id)?->display_name, subjectEmployeeId: $r->employee_id,
                reason: $r->reason, impact: $r->summary(), effectiveOn: $r->effective_date, dueAt: $r->created_at?->copy()->addDays(3),
                requestedAt: $r->created_at, requestedBy: $r->requester?->name.' ('.(EmploymentChangeRequest::INITIATORS[$r->initiated_as] ?? $r->initiated_as).')',
                risk: 'normal', riskReason: null, decisions: ['approve', 'reject'], url: EmployeeResource::getUrl('view', ['record' => $r->employee_id]), record: $r,
            ))->values()->all();
    }

    public function decide(ApprovalItem $item, User $user, string $decision, ?string $note): string
    {
        $service = app(EmploymentChanges::class);

        return match ($decision) {
            'approve' => tap($item->record->kindLabel().' approved and applied', fn () => $service->approve($item->record, $user, $note)),
            'reject' => tap($item->record->kindLabel().' rejected', fn () => $service->reject($item->record, $user, $note)),
            default => throw new AuthorizationException('Unsupported decision.'),
        };
    }
}
