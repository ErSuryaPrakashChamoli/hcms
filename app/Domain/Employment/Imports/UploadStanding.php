<?php

namespace App\Domain\Employment\Imports;

use App\Domain\Attendance\Imports\AttendanceSheetImports;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Compensation\Support\CycleProgress;
use App\Domain\Employment\Imports\Workbooks\CheckProgress;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Workflow\Enums\InstanceStatus;
use App\Domain\Workflow\Enums\TaskStatus;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Domain\Workflow\Models\WorkflowTask;
use App\Support\Observability\QueueHeartbeat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Owner, 2026-12-16: where an upload stands, in one short line naming who it is with: "With you: columns to match",
 * "Waiting for Priya · HR approval · since 15 Dec, 14:02", "Approved by Ravi on 15 Dec, 14:10 · Next: run it", "Rejected by
 * Ravi: wrong month", "Undone by Asha: 120 day(s) cleared". The viewer is "you". Read on Recent uploads, the upload's
 * own screen and Data import, so the uploader sees whom an upload waits for and what became of it, and why no
 * "Send for approval" is offered (no published workflow, a run still open, or the uploader approves it).
 */
final class UploadStanding
{
    public static function line(EmployeeImport $import, ?User $viewer = null): ?string
    {
        $uploader = self::person($import->uploaded_by, $viewer);

        return match ($import->status) {
            'uploaded' => "With {$uploader}: file to read",
            'inspected' => "With {$uploader}: columns to match",
            'mapped' => "With {$uploader}: rows to check",
            'validated' => self::checked($import, $viewer, $uploader),
            'approved' => 'Approved by '.self::person($import->approved_by, $viewer).self::at($import->approved_at).' · Next: run it',
            'importing' => 'Running',
            'imported' => CycleProgress::importLine($import) ?? 'Imported'.self::at($import->imported_at).': '.self::counts($import).self::afterImport($import),
            'failed' => 'Failed'.($import->error ? ': '.Str::limit((string) $import->error, 80) : '').' · Next: upload a corrected file',
            'discarded' => self::discarded($import, $viewer),
            'undone' => self::undone($import, $viewer),
            default => null,
        };
    }

    /**
     * Owner, 2026-12-16: after a monthly attendance upload is imported: whether its days still wait for a background
     * worker that is not running, and until when it can be undone (or that it is closed).
     */
    private static function afterImport(EmployeeImport $import): string
    {
        if ($import->type !== AttendanceSheetImports::TYPE) {
            return '';
        }
        $waiting = ($import->options['recalc']['how'] ?? null) !== 'web' && ! QueueHeartbeat::inline() && ! QueueHeartbeat::alive()
            && $import->imported_at?->gt(now()->subDays(7));
        $until = AttendanceSheetImports::undoUntil($import);
        $undo = AttendanceSheetImports::closedLine($import)
            ?? ($until !== null ? 'undo open until '.$until->copy()->setTimezone(CheckProgress::zone())->format('j M, H:i') : null);

        return ($waiting ? ' · days not worked out yet (no background worker) · Next: Work out days again' : '').($undo !== null ? ' · '.$undo : '');
    }

    /** A checked upload: whom its approval waits for under the approval rule, or why it waits for nobody. */
    private static function checked(EmployeeImport $import, ?User $viewer, string $uploader): string
    {
        if ((int) $import->review_count > 0) {
            return "With {$uploader}: {$import->review_count} row(s) to decide";
        }
        if (! ImportGovernance::hasRowsToImport($import)) {
            return self::nothingToImport($import);
        }
        $mode = ImportGovernance::modeFor($import);
        if ($mode === 'self') {
            return "Checked · Next: {$uploader} ".($uploader === 'you' ? 'import' : 'imports').' it';
        }
        if ($mode === 'workflow') {
            if (($run = ImportGovernance::openWorkflow($import)) !== null) {
                return self::waitingOn($run, $viewer);
            }
            if (! ImportGovernance::workflowListening()) {
                return 'Waiting for '.self::checkers($import, $viewer).' to approve (Inbox) · no published workflow';
            }
            $send = ' · Next: '.$uploader.' '.($uploader === 'you' ? 'send' : 'sends').' it for approval';
            if (($problems = ImportGovernance::workflowProblems($import)) !== []) {
                $name = (string) array_key_first($problems);

                return 'Workflow "'.$name.'" cannot take it: '.rtrim($problems[$name][0], '.').' · Next: an admin fixes the workflow, then '.$uploader.' '.($uploader === 'you' ? 'send' : 'sends').' it for approval';
            }
            $last = ImportGovernance::latestWorkflow($import);
            if ($last !== null && in_array($last->status, [InstanceStatus::Cancelled, InstanceStatus::Failed], true)) {
                return 'Workflow run '.mb_strtolower($last->status->getLabel()).$send;
            }
            if ($last !== null && $last->status === InstanceStatus::Completed && $last->outcome === 'approved') {
                return 'Approved in its workflow by the uploader'.$send;
            }

            return 'Not sent for approval'.$send;
        }

        return 'Waiting for '.self::checkers($import, $viewer).' to approve (Inbox)';
    }

    /** A checked upload that writes nothing: why, and what to do with it. */
    private static function nothingToImport(EmployeeImport $import): string
    {
        if ((int) $import->error_count > 0) {
            return 'Nothing to import: '.$import->error_count.' row(s) with errors · Next: correct them and upload again';
        }
        // A monthly attendance upload can be taken back, so the same month can go through approval again.
        $again = $import->type === AttendanceSheetImports::TYPE ? '; to load the month again, undo the earlier upload first' : '';

        return 'Nothing new: no row adds or changes anything · Next: discard it'.$again;
    }

    /** An open workflow run: the people (or role) its pending steps are with, or whom it was sent back to. */
    private static function waitingOn(WorkflowInstance $run, ?User $viewer): string
    {
        if ($run->status === InstanceStatus::Returned) {
            return 'Sent back to '.self::person($run->started_by, $viewer).(($note = $run->contextValue('last_note')) ? ': '.Str::limit((string) $note, 60) : '');
        }
        $tasks = WorkflowTask::query()->with(['assignee', 'assigneeRole'])->where('workflow_instance_id', $run->getKey())
            ->where('status', TaskStatus::Pending)->orderBy('id')->get();
        if ($tasks->isEmpty()) {
            return 'With its workflow · '.$run->status->getLabel();
        }
        $who = $tasks->map(fn (WorkflowTask $t) => match (true) {
            $t->assignee !== null => (int) $t->assignee_id === (int) $viewer?->getKey() ? 'you' : $t->assignee->name,
            $t->assigneeRole !== null => 'anyone in '.$t->assigneeRole->name,
            default => 'nobody yet',
        })->unique()->values();
        $run->loadMissing('version');
        $step = $run->version?->node((string) $tasks->first()->node_id)['name'] ?? $tasks->first()->title;

        return 'Waiting for '.self::names($who->all()).($step ? ' · '.Str::limit((string) $step, 40) : '').' · since'.self::at($tasks->first()->created_at, ' ');
    }

    /** Under maker-checker (or workflow approval with no workflow): the approver role's holders, or "another person". */
    private static function checkers(EmployeeImport $import, ?User $viewer): string
    {
        $role = ImportGovernance::approverRole();
        $holders = $role === null ? collect() : (Role::query()->where('slug', $role)->first()?->users()
            ->where('users.id', '!=', (int) $import->uploaded_by)->orderBy('users.name')->limit(4)->get(['users.id', 'users.name']) ?? collect());

        return $holders->isEmpty() ? 'another person'
            : self::names($holders->map(fn (User $u) => (int) $u->getKey() === (int) $viewer?->getKey() ? 'you' : $u->name)->all());
    }

    /** A discarded upload: rejected by its approver (by whom, why), or discarded by someone (the audit trail says who). */
    private static function discarded(EmployeeImport $import, ?User $viewer): string
    {
        $rejected = (array) ($import->options['rejected'] ?? []);
        if ($rejected !== []) {
            return 'Rejected by '.self::person($rejected['by'] ?? null, $viewer).(($rejected['note'] ?? '') !== '' ? ': '.Str::limit((string) $rejected['note'], 60) : '').' · Next: upload a corrected file';
        }
        $run = ImportGovernance::latestWorkflow($import);
        if ($run !== null && $run->status === InstanceStatus::Completed && $run->outcome === 'rejected') {
            $by = WorkflowTask::query()->where('workflow_instance_id', $run->getKey())->whereNotNull('completed_by')->orderByDesc('completed_at')->orderByDesc('id')->value('completed_by');
            $note = $run->contextValue('last_note');

            return 'Rejected by '.self::person($by, $viewer).($note ? ': '.Str::limit((string) $note, 60) : '').' · Next: upload a corrected file';
        }
        $event = AuditEvent::query()->where('entity_type', EmployeeImport::class)->where('entity_id', (string) $import->getKey())
            ->latest('occurred_at')->latest('id')->first(['actor_id', 'actor_name', 'reason', 'occurred_at']);
        $by = $event === null ? null : ((int) $event->actor_id === (int) $viewer?->getKey() && $event->actor_id !== null ? 'you' : $event->actor_name);

        return 'Discarded'.($by ? " by {$by}" : '').($event?->reason ? ': '.Str::limit((string) $event->reason, 60) : '');
    }

    private static function undone(EmployeeImport $import, ?User $viewer): string
    {
        $undo = (array) ($import->options['undo'] ?? []);

        return 'Undone by '.self::person(isset($undo['by']) ? (int) $undo['by'] : null, $viewer).': '.AttendanceSheetImports::undoLine($undo);
    }

    private static function counts(EmployeeImport $import): string
    {
        return implode(', ', array_filter([
            (int) $import->create_count.' added',
            (int) $import->update_count > 0 ? $import->update_count.' updated' : null,
            (int) $import->failure_count > 0 ? $import->failure_count.' failed' : null,
        ]));
    }

    /** "you" for the viewer, else the person's name. */
    private static function person(mixed $id, ?User $viewer): string
    {
        if ($id === null) {
            return 'someone';
        }
        if ((int) $id === (int) $viewer?->getKey()) {
            return 'you';
        }

        return User::query()->whereKey($id)->value('name') ?? 'someone';
    }

    /** @param  list<string>  $names */
    private static function names(array $names): string
    {
        return count($names) <= 3 ? implode(', ', $names) : implode(', ', array_slice($names, 0, 3)).' +'.(count($names) - 3);
    }

    private static function at(mixed $when, string $before = ' on '): string
    {
        return $when === null ? '' : $before.Carbon::parse($when)->setTimezone(CheckProgress::zone())->format('j M, H:i');
    }
}
