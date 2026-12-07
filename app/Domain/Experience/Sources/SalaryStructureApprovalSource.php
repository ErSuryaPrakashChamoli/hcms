<?php

namespace App\Domain\Experience\Sources;

use App\Domain\Compensation\Models\SalaryStructureVersion;
use App\Domain\Compensation\Services\CompensationStructures;
use App\Domain\Experience\Contracts\ApprovalSource;
use App\Domain\Experience\Contracts\DescribesApprovalKinds;
use App\Domain\Experience\Support\ApprovalItem;
use App\Domain\Identity\Models\User;
use App\Filament\Resources\SalaryStructures\SalaryStructureResource;
use Illuminate\Auth\Access\AuthorizationException;
use Throwable;

/**
 * Salary structure versions sent for approval (Phase 11 §6), in My work and the Approval Center. Listed for people with
 * compensation.approve who did not prepare the version; CompensationStructures checks the same again when deciding.
 * Approve makes the version active (or scheduled for its start date); "Return to draft" sends it back with a note.
 */
final class SalaryStructureApprovalSource implements ApprovalSource, DescribesApprovalKinds
{
    public function types(): array
    {
        return ['salary_structure'];
    }

    public function kindLabels(): array
    {
        return ['salary_structure' => 'Salary structure'];
    }

    public function pending(User $user, ?int $about = null): array
    {
        // A structure is about no one employee, so it is not listed on a person's workspace.
        if ($about !== null || ! $user->hasPermission('compensation.approve')) {
            return [];
        }

        return SalaryStructureVersion::query()->with(['structure', 'preparer', 'company'])->withCount('components')
            ->where('status', 'pending_approval')
            ->where(fn ($q) => $q->whereNull('prepared_by')->orWhere('prepared_by', '!=', $user->id))
            ->orderBy('submitted_at')->limit(100)->get()
            ->map(function (SalaryStructureVersion $v) {
                $late = $v->effective_from !== null && $v->effective_from->lt(now()->startOfDay());

                return new ApprovalItem(
                    id: 'salary_structure:'.$v->id, type: 'salary_structure', typeLabel: 'Compensation',
                    title: ($v->structure?->name ?? 'Salary structure').' · version '.$v->version,
                    subject: null, subjectEmployeeId: null, reason: $v->change_note,
                    impact: $v->effective_from !== null ? 'From '.$v->effective_from->format('j M Y') : null,
                    effectiveOn: $v->effective_from, dueAt: null, requestedAt: $v->submitted_at ?? $v->created_at, requestedBy: $v->preparer?->name,
                    risk: $late ? 'high' : 'normal', riskReason: $late ? 'Start date already passed' : null,
                    decisions: ['approve', 'reject'], url: $this->url($v), record: $v,
                    facts: array_values(array_filter([
                        $v->components_count.' component(s)',
                        $v->company?->name,
                    ])),
                    decisionLabels: ['reject' => 'Return to draft'],
                );
            })->values()->all();
    }

    public function decide(ApprovalItem $item, User $user, string $decision, ?string $note): string
    {
        $record = $item->record;
        if (! $record instanceof SalaryStructureVersion) {
            throw new AuthorizationException('Unsupported item.');
        }
        $structures = app(CompensationStructures::class);

        return match ($decision) {
            'approve' => tap('Salary structure approved', fn () => $structures->approve($record, $user, $note)),
            'reject' => tap('Returned to draft', fn () => $structures->returnToDraft($record, $user, (string) $note)),
            default => throw new AuthorizationException('Unsupported decision.'),
        };
    }

    private function url(SalaryStructureVersion $version): ?string
    {
        try {
            return SalaryStructureResource::getUrl('edit', ['record' => $version->salary_structure_id]);
        } catch (Throwable) {
            return null;
        }
    }
}
