<?php

namespace App\Domain\Experience\Sources;

use App\Domain\Employment\Models\ContractExtension;
use App\Domain\Employment\Services\ContractExtensions;
use App\Domain\Experience\Contracts\ApprovalSource;
use App\Domain\Experience\Contracts\DescribesApprovalKinds;
use App\Domain\Experience\Support\ApprovalItem;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Workflow\Support\RequestWorkflows;
use App\Filament\Resources\EmployeeContracts\EmployeeContractResource;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Fixed-term contracts: extensions waiting for approval (employee.contract.extension_requires_approval) in the Approval
 * Center, for someone else holding employee.contract_extend with the employee in scope (ContractExtensions::mayDecide),
 * not while a workflow decides them.
 */
final class ContractExtensionApprovalSource implements ApprovalSource, DescribesApprovalKinds
{
    public function types(): array
    {
        return ['contract_extension'];
    }

    public function kindLabels(): array
    {
        return ['contract_extension' => 'Contract extension'];
    }

    public function pending(User $user, ?int $about = null): array
    {
        if (! $user->hasPermission(ContractExtensions::PERMISSION)) {
            return [];
        }
        $extensions = ContractExtension::query()->withoutGlobalScope(AccessScope::class)->with(['employee.person', 'requester', 'contract'])->where('status', 'pending')
            ->when($about !== null, fn ($q) => $q->where('employee_id', $about))->orderBy('id')->limit(200)->get();
        if ($extensions->isEmpty()) {
            return [];
        }
        $inWorkflow = RequestWorkflows::inFlight(new ContractExtension, $extensions->pluck('id'));
        app(AccessScopes::class)->primeEmployeeIds($user, $extensions->pluck('employee_id'));
        $service = app(ContractExtensions::class);

        return $extensions->reject(fn (ContractExtension $e) => in_array((int) $e->id, $inWorkflow, true))
            ->filter(fn (ContractExtension $e) => $service->mayDecide($user, $e))
            ->map(fn (ContractExtension $e) => new ApprovalItem(
                id: 'contract_extension:'.$e->id, type: 'contract_extension', typeLabel: 'Workforce',
                title: 'Extend contract '.($e->contract?->contract_number ?? '').' to '.$e->new_end_date->format('d M Y'),
                subject: $e->employee?->display_name, subjectEmployeeId: $e->employee_id,
                reason: $e->reason, impact: $e->previous_end_date->format('d M Y').' → '.$e->new_end_date->format('d M Y'),
                effectiveOn: $e->effective_from, dueAt: $e->created_at?->copy()->addDays(3), requestedAt: $e->created_at, requestedBy: $e->requester?->name,
                risk: 'normal', riskReason: null, decisions: ['approve', 'reject'], url: EmployeeContractResource::getUrl('edit', ['record' => $e->employee_contract_id]), record: $e,
            ))->values()->all();
    }

    public function decide(ApprovalItem $item, User $user, string $decision, ?string $note): string
    {
        $service = app(ContractExtensions::class);

        return match ($decision) {
            'approve' => tap('Extension approved: the contract now ends on '.$item->record->new_end_date->format('d M Y'), fn () => $service->approve($item->record, $user, $note)),
            'reject' => tap('Extension rejected', fn () => $service->reject($item->record, $user, $note)),
            default => throw new AuthorizationException('Unsupported decision.'),
        };
    }
}
