<?php

namespace App\Domain\Employment\Services;

use App\Domain\Employment\Events\EmploymentEvent;
use App\Domain\Employment\Models\ContractExtension;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeeContract;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Letters\Models\LetterTemplate;
use App\Domain\Letters\Support\PolicyLetters;
use App\Domain\Lifecycle\Services\Timeline;
use App\Domain\Notifications\Services\Notifier;
use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Workflow\Support\RequestWorkflows;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Fixed-term contracts: extending a contract's end date (a direct fixed-term contract is an EmployeeContract without an
 * agency; agency contracts extend the same way).
 *
 * - "Extend contract" needs employee.contract_extend for the employee (ProfileChangeGuard: permission and organisation
 *   scope), a reason, and a new end date after the current one that does not run into a later contract of the employee.
 * - employee.contract.extension_requires_approval off (the default): the end date moves at once. On: the extension waits
 *   (one per contract) and raises `employee.contract_extension_requested`; a workflow running on "Contract extension"
 *   (or on any record, started by that trigger) decides it (RequestWorkflows, ContractExtensionWorkflowBridge), else
 *   someone else holding employee.contract_extend in scope decides it in the Approval Center — never the requester or
 *   the employee.
 * - Approving moves the contract's end date (audited before → after), keeps the extension as the record of the extended
 *   period, writes the timeline, and drafts a letter from the chosen contract letter template (never blocks: a missing
 *   template or a generation error leaves the extension in force without a letter).
 * Nothing here ends employment: HR decides what happens when a contract ends.
 */
final class ContractExtensions
{
    public const PERMISSION = 'employee.contract_extend';

    public function __construct(
        private readonly ProfileChangeGuard $guard,
        private readonly AccessScopes $scopes,
        private readonly Timeline $timeline,
        private readonly SettingsRepository $settings,
        private readonly Notifier $notifier,
    ) {}

    public function requiresApproval(): bool
    {
        return (bool) $this->settings->get('employee.contract.extension_requires_approval', false);
    }

    /** Whether the user may extend this contract (the screens ask; extend() checks again). */
    public function mayExtend(User $user, EmployeeContract $contract): bool
    {
        return $user->isActive() && $user->hasPermission(self::PERMISSION) && $contract->end_date !== null && $this->scopes->allows($user, $contract);
    }

    public function extend(EmployeeContract $contract, CarbonInterface|string $newEndDate, string $reason, User $by, ?int $letterTemplateId = null): ContractExtension
    {
        $employee = Employee::query()->withoutGlobalScope(AccessScope::class)->findOrFail($contract->employee_id);
        $this->guard->authorize($by, $employee, self::PERMISSION);
        $reason = trim(strip_tags($reason));
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new RuntimeException('Give the reason for the extension (up to 500 characters).');
        }
        try {
            $newEnd = Carbon::parse($newEndDate)->startOfDay();
        } catch (Throwable) {
            throw new RuntimeException('Give the new end date.');
        }
        if ($letterTemplateId !== null && ! LetterTemplate::query()->where('status', 'active')->where('type', 'contract')->whereKey($letterTemplateId)->exists()) {
            throw new RuntimeException('Choose an active contract letter template.');
        }
        $pending = $this->requiresApproval();

        try {
            $extension = DB::transaction(function () use ($contract, $employee, $newEnd, $reason, $by, $letterTemplateId, $pending) {
                $locked = EmployeeContract::query()->withoutGlobalScope(AccessScope::class)->whereKey($contract->getKey())->lockForUpdate()->firstOrFail();
                $this->checkExtension($locked, $employee, $newEnd);
                if (ContractExtension::query()->withoutGlobalScope(AccessScope::class)->where('employee_contract_id', $locked->id)->where('status', 'pending')->exists()) {
                    throw new RuntimeException('An extension of this contract is already waiting for approval.');
                }
                $extension = new ContractExtension([
                    'employee_contract_id' => $locked->id, 'employee_id' => $employee->id, 'previous_end_date' => $locked->end_date, 'new_end_date' => $newEnd,
                    'effective_from' => $locked->end_date->copy()->addDay(), 'effective_to' => $newEnd, 'reason' => $reason,
                    'status' => 'pending', 'open_key' => $pending ? 'contract:'.$locked->id : null, 'letter_template_id' => $letterTemplateId, 'requested_by' => $by->id,
                ]);
                $extension->withAuditReason($reason)->save();
                if ($pending) {
                    EmploymentEvent::dispatch('employee.contract_extension_requested', $employee, $extension, $this->context($extension, $locked));

                    return $extension;
                }

                return $this->applyLocked($extension, $locked, $employee, $by, $reason);
            });
        } catch (UniqueConstraintViolationException) {
            throw new RuntimeException('An extension of this contract is already waiting for approval.');
        }

        if ($extension->status === 'approved') {
            $this->draftLetter($extension, $by);
        }

        return $extension->refresh();
    }

    /** Someone else holding employee.contract_extend, with the employee in scope; never the requester or the employee. */
    public function mayDecide(User $user, ContractExtension $extension): bool
    {
        if (! $user->isActive() || ! $user->hasPermission(self::PERMISSION) || (int) $extension->requested_by === (int) $user->id) {
            return false;
        }
        if ((int) Employee::query()->withoutGlobalScope(AccessScope::class)->whereKey($extension->employee_id)->value('user_id') === (int) $user->id) {
            return false;
        }

        return $this->scopes->allows($user, $extension);
    }

    public function approve(ContractExtension $extension, User $actor, ?string $note = null, bool $viaWorkflow = false): ContractExtension
    {
        return $this->decide($extension, $actor, 'approved', $note, $viaWorkflow);
    }

    public function reject(ContractExtension $extension, User $actor, ?string $note, bool $viaWorkflow = false): ContractExtension
    {
        if (trim(strip_tags((string) $note)) === '') {
            throw new RuntimeException('Give the reason for rejecting the extension.');
        }

        return $this->decide($extension, $actor, 'rejected', $note, $viaWorkflow);
    }

    /** The requester calls off their own extension while it waits. */
    public function cancel(ContractExtension $extension, User $actor): ContractExtension
    {
        if ((int) $extension->requested_by !== (int) $actor->id) {
            throw new RuntimeException('Only the person who asked for the extension can call it off.');
        }

        return DB::transaction(function () use ($extension) {
            $locked = ContractExtension::query()->withoutGlobalScope(AccessScope::class)->whereKey($extension->getKey())->lockForUpdate()->firstOrFail();
            if (! $locked->isPending()) {
                throw new RuntimeException('This extension is no longer waiting.');
            }
            $locked->withAuditReason('Called off by the requester')->update(['status' => 'cancelled', 'open_key' => null, 'decided_at' => now(), 'decision_note' => 'Called off by the requester.']);

            return $locked;
        });
    }

    private function decide(ContractExtension $extension, User $actor, string $status, ?string $note, bool $viaWorkflow): ContractExtension
    {
        if (! $viaWorkflow) {
            if (RequestWorkflows::inFlight(new ContractExtension, [$extension->getKey()]) !== []) {
                throw new RuntimeException('An approval workflow decides this extension.');
            }
            if (! $this->mayDecide($actor, $extension)) {
                throw new RuntimeException('You cannot decide this extension.');
            }
        }
        $note = trim(strip_tags((string) $note));

        $decided = DB::transaction(function () use ($extension, $actor, $status, $note) {
            $locked = ContractExtension::query()->withoutGlobalScope(AccessScope::class)->whereKey($extension->getKey())->lockForUpdate()->firstOrFail();
            if (! $locked->isPending()) {
                throw new RuntimeException('This extension is no longer waiting.');
            }
            $employee = Employee::query()->withoutGlobalScope(AccessScope::class)->findOrFail($locked->employee_id);
            if ($status === 'rejected') {
                $locked->withAuditReason($note !== '' ? $note : 'Rejected')
                    ->update(['status' => 'rejected', 'open_key' => null, 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $note !== '' ? mb_substr($note, 0, 1000) : null]);
                EmploymentEvent::dispatch('employee.contract_extension_rejected', $employee, $locked, $this->context($locked, $locked->contract()->withoutGlobalScope(AccessScope::class)->first()));

                return $locked;
            }
            $contract = EmployeeContract::query()->withoutGlobalScope(AccessScope::class)->whereKey($locked->employee_contract_id)->lockForUpdate()->firstOrFail();
            if ($contract->end_date === null || ! $contract->end_date->isSameDay($locked->previous_end_date)) {
                throw new RuntimeException('The contract\'s end date changed after the extension was asked for: ask again.');
            }
            $this->checkExtension($contract, $employee, $locked->new_end_date->copy(), $locked);

            return $this->applyLocked($locked, $contract, $employee, $actor, $note !== '' ? $note : $locked->reason, $note);
        });

        if ($decided->status === 'approved') {
            $this->draftLetter($decided, $actor);
        }
        if ($decided->requested_by !== null && (int) $decided->requested_by !== (int) $actor->id) {
            $requester = User::query()->find($decided->requested_by);
            if ($requester !== null) {
                $what = $decided->status === 'approved' ? 'approved' : 'rejected';
                $this->notifier->send([$requester], ['in_app'], "Contract extension {$what}",
                    "{$decided->reference()}: to ".$decided->new_end_date->format('d M Y').($decided->decision_note ? " — {$decided->decision_note}" : ''), "employee.contract_extension_{$what}", $decided);
            }
        }

        return $decided->refresh();
    }

    /** The checks an extension must pass when asked for and again when approved (the contract row locked). */
    private function checkExtension(EmployeeContract $contract, Employee $employee, CarbonInterface $newEnd, ?ContractExtension $ignore = null): void
    {
        if ($contract->end_date === null) {
            throw new RuntimeException('An open-ended contract has no end date to extend.');
        }
        if (! $newEnd->gt($contract->end_date)) {
            throw new RuntimeException('The new end date must be after the current one ('.$contract->end_date->format('d M Y').').');
        }
        if (! ($employee->lifecycle_state?->isEmployed() ?? false)) {
            throw new RuntimeException('Only the contract of someone still employed can be extended.');
        }
        $later = EmployeeContract::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)->whereKeyNot($contract->id)
            ->whereDate('start_date', '>', $contract->end_date->toDateString())->whereDate('start_date', '<=', $newEnd->toDateString())->orderBy('start_date')->first();
        if ($later !== null) {
            throw new RuntimeException("Contract {$later->contract_number} starts on ".$later->start_date->format('d M Y').': the extension cannot run into it.');
        }
    }

    /** Move the contract's end date (audited), close the extension as approved, write the timeline and raise the event. */
    private function applyLocked(ContractExtension $extension, EmployeeContract $contract, Employee $employee, User $actor, string $reason, ?string $note = null): ContractExtension
    {
        $from = $contract->end_date->copy();
        $contract->withAuditReason("Extended ({$extension->reference()}): {$reason}")->update(['end_date' => $extension->new_end_date]);
        $extension->withAuditReason($reason)->update(['status' => 'approved', 'open_key' => null, 'decided_by' => $actor->id, 'decided_at' => now(),
            'decision_note' => filled($note) ? mb_substr((string) $note, 0, 1000) : null]);
        $this->timeline->record($employee, 'contract', 'Contract extended', $extension->effective_from,
            "{$contract->contract_number}: ".$from->format('j M Y').' → '.$extension->new_end_date->format('j M Y').' — '.$extension->reason, $extension, ['operation' => 'extended']);
        EmploymentEvent::dispatch('employee.contract_extended', $employee, $extension, $this->context($extension, $contract));

        return $extension;
    }

    private function draftLetter(ContractExtension $extension, User $actor): void
    {
        if ($extension->letter_template_id === null || $extension->letter_id !== null) {
            return;
        }
        $employee = Employee::query()->withoutGlobalScope(AccessScope::class)->find($extension->employee_id);
        $contract = $extension->contract()->withoutGlobalScope(AccessScope::class)->first();
        if ($employee === null || $contract === null) {
            return;
        }
        $letter = PolicyLetters::draft($extension->letter_template_id, $employee, $actor, $extension, null, ['contract' => [
            'number' => $contract->contract_number, 'start_date' => $contract->start_date->format('d M Y'), 'previous_end_date' => $extension->previous_end_date->format('d M Y'),
            'end_date' => $extension->new_end_date->format('d M Y'), 'extension_reason' => $extension->reason,
        ]]);
        if ($letter !== null) {
            $extension->withAuditReason('Contract letter drafted')->update(['letter_id' => $letter->id]);
        }
    }

    /** @return array<string, mixed> references and dates only (notification rules and workflows read them) */
    private function context(ContractExtension $extension, ?EmployeeContract $contract): array
    {
        return ['reference' => $extension->reference(), 'contract_number' => $contract?->contract_number, 'previous_end_date' => $extension->previous_end_date?->toDateString(),
            'new_end_date' => $extension->new_end_date?->toDateString()];
    }
}
