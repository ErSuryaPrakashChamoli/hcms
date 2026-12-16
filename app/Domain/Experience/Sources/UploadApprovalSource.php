<?php

namespace App\Domain\Experience\Sources;

use App\Domain\Attendance\Imports\AttendanceSheetImports;
use App\Domain\Employment\Imports\EmployeeImport;
use App\Domain\Employment\Imports\ImportGovernance;
use App\Domain\Employment\Imports\ImportTypes;
use App\Domain\Employment\Imports\UploadStanding;
use App\Domain\Experience\Contracts\ApprovalSource;
use App\Domain\Experience\Contracts\DescribesApprovalKinds;
use App\Domain\Experience\Support\ApprovalItem;
use App\Domain\Identity\Models\User;
use App\Filament\Pages\RecentUploads;
use App\Filament\Support\ImportActions;
use Illuminate\Auth\Access\AuthorizationException;
use RuntimeException;
use Throwable;

/**
 * Owner, 2026-12-16: checked uploads waiting for a person (maker-checker, or workflow approval with no published
 * workflow) in the approver's Inbox. Approve writes the data at once (ImportGovernance::runApproved); Reject discards the
 * upload with the approver's note, which its uploader is sent. Under a workflow the run's own task is the Inbox item.
 * Listed only for people the approval rule lets decide, never the uploader; the upload's service checks again.
 */
final class UploadApprovalSource implements ApprovalSource, DescribesApprovalKinds
{
    public function types(): array
    {
        return ['data_upload'];
    }

    public function kindLabels(): array
    {
        return ['data_upload' => 'Data upload'];
    }

    public function pending(User $user, ?int $about = null): array
    {
        // An upload is about no one employee, so it is not listed on a person's workspace.
        if ($about !== null || (ImportTypes::allowedTypes($user) === [] && ImportGovernance::approverRole() === null)) {
            return [];
        }

        return EmployeeImport::query()->with('uploader')->where('status', 'validated')->whereNull('parent_id')
            ->where('review_count', 0)->where('uploaded_by', '!=', $user->getKey())
            ->orderBy('updated_at')->limit(100)->get()
            ->filter(fn (EmployeeImport $import) => ImportGovernance::approvesByHand($import, $user))
            ->map(fn (EmployeeImport $import) => new ApprovalItem(
                id: 'data_upload:'.$import->getKey(), type: 'data_upload', typeLabel: 'Data upload',
                title: ImportTypes::label((string) $import->type).' · '.$import->original_name,
                subject: null, subjectEmployeeId: null, reason: null,
                impact: $this->impact($import),
                effectiveOn: null, dueAt: null, requestedAt: $import->updated_at, requestedBy: $import->uploader?->name,
                risk: 'normal', riskReason: null,
                decisions: ['approve', 'reject'], url: $this->url($import), record: $import,
                facts: array_values(array_filter([
                    $import->row_count.' row(s) in the file',
                    (int) $import->error_count > 0 ? $import->error_count.' with errors, left out' : null,
                    (int) $import->skip_count > 0 ? $import->skip_count.' already in, skipped' : null,
                ])),
                decisionLabels: ['approve' => 'Approve and import'],
            ))->values()->all();
    }

    public function decide(ApprovalItem $item, User $user, string $decision, ?string $note): string
    {
        $import = $item->record;
        if (! $import instanceof EmployeeImport) {
            throw new AuthorizationException('Unsupported item.');
        }
        $import->refresh();
        if (! ImportGovernance::approvesByHand($import, $user)) {
            throw new AuthorizationException('This upload is no longer waiting for your decision.');
        }

        return match ($decision) {
            'approve' => $this->approve($import, $user, $note),
            'reject' => tap('Upload rejected: '.($import->uploader?->name ?? 'the uploader').' is told why', fn () => ImportGovernance::reject($import, $user, (string) $note)),
            default => throw new AuthorizationException('Unsupported decision.'),
        };
    }

    /** Approve, then write the data straight away; the outcome is said in one line. */
    private function approve(EmployeeImport $import, User $user, ?string $note): string
    {
        ImportTypes::service((string) $import->type)->approve($import, $user, filled($note) ? $note : 'Approved in the Inbox');
        try {
            $done = ImportGovernance::runApproved($import->refresh(), $user);
        } catch (RuntimeException $e) {
            return 'Approved; not imported yet: '.$e->getMessage();
        }

        return match ($done->status) {
            'imported' => 'Approved and imported'.(($line = UploadStanding::line($done, $user)) ? ' · '.$line : ''),
            'failed' => 'Approved; the import failed: '.$done->error,
            default => 'Approved: importing now',
        };
    }

    /** What approving does, in the upload's own words. */
    private function impact(EmployeeImport $import): string
    {
        $add = (int) $import->create_count;
        $change = (int) $import->update_count;
        if ($import->type === AttendanceSheetImports::TYPE) {
            return 'Marks '.ImportActions::monthLabel($import).' attendance for '.($add + $change).' employee(s)';
        }
        if ($import->isWorkbook()) {
            return 'Runs every worksheet of the workbook';
        }

        return implode(', ', array_filter([$add > 0 ? "adds {$add}" : null, $change > 0 ? "updates {$change}" : null])).' record(s)';
    }

    private function url(EmployeeImport $import): ?string
    {
        try {
            return RecentUploads::urlFor($import);
        } catch (Throwable) {
            return null;
        }
    }
}
