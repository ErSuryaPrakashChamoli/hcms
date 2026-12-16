<?php

namespace App\Domain\Employment\Imports;

use App\Domain\Compensation\Imports\SalaryImports;
use App\Domain\Employment\Events\ImportEvent;
use App\Domain\Employment\Imports\Workbooks\WorkbookImports;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Workflow\Enums\InstanceStatus;
use App\Domain\Workflow\Listeners\WorkflowTrigger;
use App\Domain\Workflow\Models\Workflow;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Domain\Workflow\Services\WorkflowDefinition;
use App\Domain\Workflow\Services\WorkflowEngine;
use App\Domain\Workflow\Support\StartConditions;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/**
 * HROne setup parity P2 (Data import → Import approval). Who approves an upload follows `imports.approval_mode` for the
 * upload types in `imports.approval_types` (empty = every type):
 *   - self (default, as before): whoever may work on the upload approves it (bank and salary uploads: their uploader);
 *   - other_person (maker-checker): someone other than the uploader who may work on that upload type (and holds
 *     `imports.approver_role` when one is set) approves; for bank and salary uploads that checker may open the upload
 *     once it is validated;
 *   - workflow: validating the upload raises `import.validated`, which starts the workflows listening for it (subject:
 *     the upload); ImportWorkflowBridge approves and runs, or discards, it when the run ends. While a run is open nobody
 *     approves by hand; with no run, maker-checker applies.
 * Owner, 2026-12-16: the people an upload type names as approvers do not upload it (uploadRefusal, on the model); an
 * upload waiting for a person is in their Inbox (UploadApprovalSource); approving writes the data at once; an upload
 * that writes nothing asks nobody.
 * The rule is enforced on the model (every upload service's approve() goes through it), so no screen or path skips it.
 */
final class ImportGovernance
{
    public const MODES = [
        'self' => 'The person working on the upload approves it (bank and salary uploads: their uploader)',
        'other_person' => 'Another person approves it (maker-checker)',
        'workflow' => 'A workflow approves it',
    ];

    /** Statuses in which the uploader is still preparing the file (a checker has nothing to look at yet). */
    private const MAKER_STATES = ['uploaded', 'inspected', 'mapped'];

    /** The approval mode that applies to an upload type. */
    public static function mode(string $type): string
    {
        $settings = app(SettingsRepository::class);
        $mode = (string) ($settings->get('imports.approval_mode', 'self') ?? 'self');
        $types = array_values(array_filter((array) $settings->get('imports.approval_types', [])));
        if (! array_key_exists($mode, self::MODES) || ($types !== [] && ! in_array($type, $types, true))) {
            return 'self';
        }

        return $mode;
    }

    /**
     * The approval mode of one upload. A master upload (workbook) takes the strictest mode of its own type and of every
     * worksheet type it holds (workflow > maker-checker > self), so putting bank details or pay in a workbook never
     * loosens their approval rule.
     */
    public static function modeFor(EmployeeImport $import): string
    {
        $mode = self::mode((string) $import->type);
        if (! $import->isWorkbook()) {
            return $mode;
        }
        $rank = ['self' => 0, 'other_person' => 1, 'workflow' => 2];
        foreach (WorkbookImports::types($import) as $type) {
            $sheet = self::mode($type);
            if ($rank[$sheet] > $rank[$mode]) {
                $mode = $sheet;
            }
        }

        return $mode;
    }

    /** Whether someone other than the uploader approves uploads of this type. */
    public static function checkedByAnother(string $type): bool
    {
        return self::mode($type) !== 'self';
    }

    /** The workflow run deciding the upload (running, waiting or sent back), if any. */
    public static function openWorkflow(EmployeeImport $import): ?WorkflowInstance
    {
        return WorkflowInstance::query()->where('subject_type', $import->getMorphClass())->where('subject_id', $import->getKey())
            ->whereIn('status', InstanceStatus::inFlight())->latest('id')->first();
    }

    public static function latestWorkflow(EmployeeImport $import): ?WorkflowInstance
    {
        return WorkflowInstance::query()->where('subject_type', $import->getMorphClass())->where('subject_id', $import->getKey())->latest('id')->first();
    }

    /** Why the user may not approve the upload now, or null when the approval rule allows it. */
    public static function refusal(EmployeeImport $import, ?User $user): ?string
    {
        // A worksheet of a master upload is approved by the workbook's run, once the workbook itself was approved.
        if ($import->isSheet()) {
            return EmployeeImport::query()->whereKey($import->parent_id)->value('status') === 'importing'
                ? null : 'This worksheet is approved and run with its master upload.';
        }
        $mode = self::modeFor($import);
        if ($mode === 'self') {
            return null;
        }
        if ($mode === 'workflow' && ($run = self::openWorkflow($import)) !== null) {
            return "This upload is approved through its workflow (run #{$run->id}); it is waiting there.";
        }
        if ($user === null || (int) $user->getKey() === (int) $import->uploaded_by) {
            return 'Another person approves this upload (maker-checker): the uploader cannot approve it.';
        }
        $role = self::approverRole();
        if ($role !== null && ! in_array($role, $user->roleSlugs(), true)) {
            $name = Role::query()->where('slug', $role)->value('name') ?? $role;

            return "Only holders of the {$name} role approve uploads.";
        }

        return null;
    }

    public static function assertMayApprove(EmployeeImport $import, ?User $user): void
    {
        if (($why = self::refusal($import, $user)) !== null) {
            throw new RuntimeException($why);
        }
    }

    /**
     * Bank details and salary uploads are seen by their uploader only; under maker-checker or workflow approval the
     * checker (someone allowed to make such an upload) also sees one that left the uploader's preparation.
     */
    public static function checkerMaySee(User $user, EmployeeImport $import): bool
    {
        return self::modeFor($import) !== 'self' && ! in_array($import->status, self::MAKER_STATES, true)
            && ImportTypes::allowed($user, (string) $import->type);
    }

    /** @return list<string> statuses a checker may see uploads in (for list queries) */
    public static function checkerStates(): array
    {
        return array_values(array_diff(EmployeeImport::STATUSES, self::MAKER_STATES));
    }

    /** Narrow a list of one uploader-only type (bank details, salaries) to the user's own uploads and those they check. */
    public static function ownOrChecked(Builder $query, string $type, ?User $user): Builder
    {
        $checker = $user !== null && self::checkedByAnother($type) && ImportTypes::allowed($user, $type);

        return $query->where(fn (Builder $q) => $q->where('uploaded_by', $user?->getKey() ?? 0)
            ->when($checker, fn (Builder $q) => $q->orWhereIn('status', self::checkerStates())));
    }

    /** Whether this user may run the approval step now (button visibility; the services check again). */
    public static function mayApproveNow(EmployeeImport $import, ?User $user): bool
    {
        if ($import->status !== 'validated' || self::refusal($import, $user) !== null) {
            return false;
        }

        return match ($import->type) {
            BankAccountImports::TYPE, SalaryImports::TYPE => self::checkedByAnother((string) $import->type)
                ? ImportTypes::allowed($user, (string) $import->type) : (int) $import->uploaded_by === (int) $user?->getKey(),
            default => true,
        };
    }

    /** What the approval step waits for, for the upload screens; null when nothing is waiting. */
    public static function waitingFor(EmployeeImport $import, ?User $user): ?string
    {
        if ($import->status !== 'validated' || self::modeFor($import) === 'self') {
            return null;
        }
        // The checker who may approve by hand is not told to wait for "another person".
        if (self::openWorkflow($import) === null && (int) $import->uploaded_by !== (int) $user?->getKey()) {
            return null;
        }

        // Owner, 2026-12-16: whom it waits for, by name (UploadStanding).
        return UploadStanding::line($import, $user);
    }

    public static function approvalLabel(EmployeeImport $import): string
    {
        return match (self::modeFor($import)) {
            'other_person' => 'Maker-checker',
            'workflow' => 'Workflow',
            default => 'Uploader',
        };
    }

    public static function workflowStatus(EmployeeImport $import): ?string
    {
        $run = self::latestWorkflow($import);
        if ($run === null) {
            return null;
        }

        return $run->status === InstanceStatus::Completed ? 'Completed: '.($run->outcome ?? 'done') : $run->status->getLabel();
    }

    /**
     * Owner, 2026-12-15: an upload under workflow approval that no workflow is deciding (checked before the workflow was
     * published or the setting switched on, or its run ended without deciding it: cancelled, failed, or approved by its
     * own uploader) is sent to its workflow by hand, by its uploader or anyone who may work on that upload type.
     */
    public static function maySendForApproval(EmployeeImport $import, ?User $user): bool
    {
        return $user !== null && $import->status === 'validated' && ! $import->isSheet() && self::hasRowsToImport($import)
            && self::modeFor($import) === 'workflow' && self::openWorkflow($import) === null && self::workflowListening()
            && ((int) $import->uploaded_by === (int) $user->getKey() || ImportTypes::allowed($user, (string) $import->type));
    }

    /** A checked upload with something to write and no row left to decide (a master upload counts its worksheets later). */
    public static function hasRowsToImport(EmployeeImport $import): bool
    {
        return (int) self::attribute($import, 'review_count') === 0 && self::writesSomething($import);
    }

    /** Whether a checked upload would add or change anything (an upload of rows already in writes nothing). */
    public static function writesSomething(EmployeeImport $import): bool
    {
        return $import->isWorkbook() || (int) self::attribute($import, 'create_count') + (int) self::attribute($import, 'update_count') > 0;
    }

    /**
     * Owner, 2026-12-16: a checked upload no workflow decides (maker-checker, or workflow approval with no published
     * workflow) waits for a person: it is listed in the Inbox of those who may approve it (UploadApprovalSource).
     */
    public static function waitsForPerson(EmployeeImport $import): bool
    {
        if ($import->status !== 'validated' || $import->isSheet() || ! self::hasRowsToImport($import)) {
            return false;
        }

        return match (self::modeFor($import)) {
            'other_person' => true,
            'workflow' => self::openWorkflow($import) === null && ! self::workflowListening(),
            default => false,
        };
    }

    /** Whether the user is one of the people who approve this upload by hand (Inbox, upload screens). */
    public static function approvesByHand(EmployeeImport $import, User $user): bool
    {
        if (! self::waitsForPerson($import) || ! self::mayApproveNow($import, $user)) {
            return false;
        }

        // With no approver role set, a checker is someone else who may work on that upload type.
        return self::approverRole() !== null || ImportTypes::allowed($user, (string) $import->type);
    }

    /**
     * Owner, 2026-12-16: an approver rejects a checked upload: it is discarded with their note, kept on the upload (who,
     * when, why) and sent to its uploader, who uploads a corrected file.
     */
    public static function reject(EmployeeImport $import, User $by, string $note, ?string $auditReason = null): EmployeeImport
    {
        if (trim($note) === '') {
            throw new RuntimeException('Add a reason so the uploader knows what to correct.');
        }
        $import->options = array_merge($import->options ?? [], ['rejected' => ['by' => (int) $by->getKey(), 'at' => now()->toIso8601String(), 'note' => mb_substr(trim($note), 0, 500)]]);
        ImportTypes::service((string) $import->type)->discard($import, $auditReason ?? 'Rejected: '.trim($note));
        ImportEvent::dispatch('import.rejected', $import->refresh(), self::eventContext($import) + ['by' => $by->name, 'note' => trim($note)], [(int) $import->uploaded_by]);

        return $import;
    }

    /** Whether an active, published workflow starts on "Data upload validated" (without one, maker-checker applies). */
    public static function workflowListening(): bool
    {
        return self::listening()->exists();
    }

    /**
     * Owner, 2026-12-16: why no published upload workflow can take an upload, by workflow name, or empty when one can
     * or none listens: "Start only when" conditions that never hold for an upload (StartConditions: Company is …), a
     * flow that skips its approval step (WorkflowDefinition::validate: Start → End, End → HR Approval), and, given the
     * upload, conditions or companies that leave it out (WorkflowTrigger::leavesOut, as starting it decides).
     *
     * @return array<string, list<string>>
     */
    public static function workflowProblems(?EmployeeImport $import = null): array
    {
        $problems = [];
        foreach (self::listening()->with('published')->orderBy('id')->get() as $workflow) {
            $errors = [
                ...StartConditions::problems((array) ($workflow->start_conditions ?? []), 'import.validated'),
                ...app(WorkflowDefinition::class)->validate($workflow->published?->definition ?? [], 'import.validated'),
            ];
            if ($errors === [] && $import !== null) {
                $errors = match (app(WorkflowTrigger::class)->leavesOut($workflow, $import, self::eventContext($import))) {
                    'start_conditions' => ['its Start only when conditions leave this upload out.'],
                    'applies_to' => ['its Applies to leaves this upload out.'],
                    default => [],
                };
            }
            if ($errors === []) {
                return [];
            }
            $problems[$workflow->name] = $errors;
        }

        return $problems;
    }

    /** @return Builder<Workflow> the active, published workflows that start on "Data upload validated" */
    private static function listening(): Builder
    {
        return Workflow::query()->where('trigger_event', 'import.validated')->where('status', 'active')->whereHas('published')
            ->where(fn (Builder $q) => $q->whereNull('subject_type')->orWhere('subject_type', EmployeeImport::class));
    }

    /**
     * Owner, 2026-12-16: the people named to approve this upload: the people and roles the published upload workflows'
     * approval steps name (fallbacks too) under workflow approval, else the approver role's holders. Relative approvers
     * (a line manager) name nobody in advance; under "the person working on it approves" nobody is named.
     *
     * @return list<int>
     */
    public static function approverIds(EmployeeImport $import): array
    {
        $mode = self::modeFor($import);
        if ($mode === 'self') {
            return [];
        }
        $userIds = [];
        $roleIds = [];
        $workflows = $mode === 'workflow' ? self::listening()->with('published')->get() : collect();
        foreach ($workflows as $workflow) {
            foreach ($workflow->published?->nodes() ?? [] as $node) {
                if (($node['type'] ?? null) !== 'approval') {
                    continue;
                }
                $config = (array) ($node['config'] ?? []);
                foreach ([$config['approver'] ?? null, $config['fallback'] ?? null, ...array_values((array) ($config['approvers'] ?? []))] as $spec) {
                    match ($spec['type'] ?? null) {
                        'user' => $userIds[] = (int) ($spec['user_id'] ?? 0),
                        'role' => $roleIds[] = (int) ($spec['role_id'] ?? 0),
                        default => null,
                    };
                }
            }
        }
        if ($workflows->isEmpty() && ($slug = self::approverRole()) !== null) {
            $roleIds[] = (int) Role::query()->where('slug', $slug)->value('id');
        }
        $roleIds = array_values(array_filter($roleIds));
        $holders = $roleIds === [] ? [] : User::query()->forCurrentTenant()->whereHas('roles', fn (Builder $q) => $q->whereKey($roleIds))->pluck('id')->all();

        return array_values(array_unique(array_filter(array_map('intval', [...$userIds, ...$holders]))));
    }

    /** The same, before a file is chosen: whether this person may upload this type at all (Data import, upload screens). */
    public static function uploadRefusalFor(string $type, ?User $user): ?string
    {
        if ($user === null) {
            return null;
        }

        return self::uploadRefusal(new EmployeeImport(['type' => $type, 'source' => 'ui', 'uploaded_by' => $user->getKey()]));
    }

    /** Owner, 2026-12-16: an approver of an upload type does not upload it; another person uploads, they approve. */
    public static function uploadRefusal(EmployeeImport $import): ?string
    {
        if ($import->isSheet() || $import->source !== 'ui' || $import->uploaded_by === null
            || ! in_array((int) $import->uploaded_by, self::approverIds($import), true)) {
            return null;
        }

        $label = ImportTypes::label((string) $import->type);

        return 'You approve '.$label.(preg_match('/(upload|import)$/i', $label) ? 's' : ' uploads').', so you cannot upload them: another person uploads, you approve.';
    }

    /**
     * Owner, 2026-12-16: an approved upload goes into the system at once (a master upload starts its worksheets), run as
     * its uploader while they may still work on it (bank and salary uploads are run by their uploader only), else by the
     * approver.
     */
    public static function runApproved(EmployeeImport $import, User $approver): EmployeeImport
    {
        $uploader = User::query()->find($import->uploaded_by);
        $runner = $uploader !== null && $uploader->isActive() && ImportTypes::allowed($uploader, (string) $import->type) ? $uploader : $approver;
        $service = ImportTypes::service((string) $import->type);

        return $service instanceof WorkbookImports ? $service->start($import, $runner) : $service->run($import, $runner);
    }

    /** Start the workflows on "Data upload validated" for the upload now, as checking it does; the run started. */
    public static function sendForApproval(EmployeeImport $import, User $user): WorkflowInstance
    {
        if (! self::maySendForApproval($import, $user)) {
            throw new RuntimeException(self::openWorkflow($import) !== null ? 'This upload is already with its workflow.' : 'This upload cannot be sent for approval.');
        }
        if (($problems = self::workflowProblems($import)) !== []) {
            $name = (string) array_key_first($problems);
            throw new RuntimeException('Workflow "'.$name.'" cannot approve it: '.$problems[$name][0].' Fix the workflow, then send again.');
        }
        $before = (int) self::latestWorkflow($import)?->getKey();
        ImportEvent::dispatch('import.validated', $import, self::eventContext($import) + ['sent_by' => (int) $user->getKey()], self::checkerIds($import), true);
        if (($run = self::openWorkflow($import)) !== null) {
            return $run;
        }
        // Owner, 2026-12-16: say why nobody has it, never "no published workflow" when one is published.
        $last = self::latestWorkflow($import);
        throw new RuntimeException(match (true) {
            $last === null || (int) $last->getKey() === $before => 'No published workflow took this upload: its start conditions or companies leave it out.',
            $last->status === InstanceStatus::Failed => 'The workflow run failed: '.$last->error,
            default => 'Workflow "'.Workflow::query()->whereKey($last->workflow_id)->value('name').'" ended without asking anyone to approve it: check its flow.',
        });
    }

    /** `imports.approver_role`: the role slug a checker must hold (blank = anyone who may work on the upload type). */
    public static function approverRole(): ?string
    {
        $role = app(SettingsRepository::class)->get('imports.approver_role');

        return is_string($role) && $role !== '' ? $role : null;
    }

    // ---- model hooks (EmployeeImport::booted) ----------------------------------------------------------------

    /** Before an upload is kept: an approver of its type does not upload it (every screen and path). */
    public static function creating(EmployeeImport $import): void
    {
        if (($why = self::uploadRefusal($import)) !== null) {
            throw new RuntimeException($why);
        }
    }

    /** Before an upload is saved: the approval rule, and the time a run starts. */
    public static function updating(EmployeeImport $import): void
    {
        if (! $import->isDirty('status')) {
            return;
        }
        // A worksheet of an approved or running master upload is not dropped on its own: that would change what was approved.
        if ($import->isSheet() && $import->status === 'discarded'
            && in_array(EmployeeImport::query()->whereKey($import->parent_id)->value('status'), ['approved', 'importing', 'imported', 'failed'], true)) {
            throw new RuntimeException('This worksheet belongs to a master upload that is approved or has run; it cannot be discarded on its own.');
        }
        if ($import->status === 'approved') {
            self::assertMayApprove($import, $import->approved_by ? User::query()->find($import->approved_by) : null);
        }
        if ($import->status === 'importing' && (self::attribute($import, 'run_started_at') === null)) {
            $import->run_started_at = now();
        }
    }

    /** After an upload is saved: its events, and an open approval workflow cancelled when the upload changed under it. */
    public static function updated(EmployeeImport $import): void
    {
        // Worksheets of a master upload raise no events of their own: the workbook's events stand for them.
        if (! $import->wasChanged('status') || $import->isSheet()) {
            return;
        }
        $from = (string) $import->getOriginal('status');
        if (! in_array($import->status, ['validated', 'approved', 'imported'], true) && $from !== 'validated') {
            return;
        }
        $context = self::eventContext($import);

        if ($from === 'validated' && in_array($import->status, ['inspected', 'mapped', 'discarded'], true) && ($run = self::openWorkflow($import)) !== null) {
            app(WorkflowEngine::class)->cancel($run, $import->status === 'discarded' ? 'The upload was discarded.' : 'The upload changed after validation; it is approved again once validated.');
        }

        match ($import->status) {
            // Owner, 2026-12-16: an upload that writes nothing (every row already in) asks nobody to approve it.
            'validated' => ImportEvent::dispatch('import.validated', $import, $context, self::modeFor($import) !== 'self' && self::writesSomething($import) ? self::checkerIds($import) : [],
                self::modeFor($import) === 'workflow' && self::writesSomething($import) && self::openWorkflow($import) === null && self::workflowProblems($import) === []),
            'approved' => ImportEvent::dispatch('import.approved', $import, $context + ['by' => User::query()->find($import->approved_by)?->name], (int) $import->approved_by !== (int) $import->uploaded_by ? [(int) $import->uploaded_by] : []),
            // Owner, 2026-12-16: the uploader hears the data is in when someone else approved it.
            'imported' => ImportEvent::dispatch('import.completed', $import, $context + ['failed' => (int) self::attribute($import, 'failure_count')],
                self::attribute($import, 'approved_by') !== null && (int) self::attribute($import, 'approved_by') !== (int) $import->uploaded_by ? [(int) $import->uploaded_by] : []),
            default => null,
        };
    }

    /** @return array<string, mixed> what an upload event carries: type, file name and counts, never row data */
    private static function eventContext(EmployeeImport $import): array
    {
        return ['type' => $import->type, 'type_label' => ImportTypes::label((string) $import->type), 'file' => $import->original_name, 'rows' => (int) self::attribute($import, 'row_count'),
            'create' => (int) self::attribute($import, 'create_count'), 'update' => (int) self::attribute($import, 'update_count'), 'errors' => (int) self::attribute($import, 'error_count')];
    }

    /** An attribute a freshly created upload may not carry yet (strict mode refuses reading a missing one). */
    private static function attribute(EmployeeImport $import, string $key): mixed
    {
        return $import->getAttributes()[$key] ?? null;
    }

    /** @return list<int> who hears that an upload waits for a checker: the approver role's holders, never the uploader */
    private static function checkerIds(EmployeeImport $import): array
    {
        $role = self::approverRole();
        if ($role === null) {
            return [];
        }

        return Role::query()->where('slug', $role)->first()?->users()->pluck('users.id')->map(fn ($id) => (int) $id)
            ->reject(fn (int $id) => $id === (int) $import->uploaded_by)->values()->all() ?? [];
    }
}
