<?php

namespace App\Domain\Assets\Services;

use App\Domain\Assets\Events\AssetEvent;
use App\Domain\Assets\Models\Asset;
use App\Domain\Assets\Models\AssetAssignment;
use App\Domain\Assets\Models\AssetLiability;
use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Employment\Models\Employee;
use App\Domain\Exit\Models\FinalSettlement;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Lifecycle\Services\Timeline;
use App\Support\Money\IndianNumber;
use App\Support\Storage\FileSafety;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Asset loss and damage charges (capability matrix row L): what an employee owes for an asset lost in their custody or
 * returned damaged.
 *
 * - An assigned asset reported lost opens a charge to assess for its custodian (Assets::markLost) — before, the loss
 *   closed the custody row and the asset silently left the exit clearance. Found again, its loss charge closes as waived.
 * - People with `asset.liability`, the employee in their access scope and never their own charge, record a charge for an
 *   asset the employee held (lost or damaged: assessed amount, reason, an optional evidence file), assess or re-assess
 *   one, record its direct recovery (a reference) or waive it (a reason).
 * - Pending and open charges keep the employee's asset clearance open (Exits) and stop the exit from completing; open
 *   ones are deduction lines of the full and final settlement and are recovered when it is approved (FinalSettlements),
 *   which refuses while a charge is still to assess or a line no longer matches its charge.
 *
 * Amounts are kept as typed (to the paisa), like the settlement's manual lines. Every change is audited (reason on the
 * row's audit event) and on the employee's timeline; nothing is deleted.
 */
final class AssetLiabilities
{
    public const PERMISSION = 'asset.liability';

    public const MAX_AMOUNT = 99999999.99;

    /** Where evidence uploads wait on the documents disk before they are checked and moved. */
    public const UPLOAD_DIRECTORY = 'asset-liabilities';

    public function __construct(private readonly Timeline $timeline) {}

    /** asset.liability, the employee in the person's access scope, never the person's own charge. */
    public function mayAct(User $user, int $employeeId): bool
    {
        $scopes = app(AccessScopes::class);

        return $user->isActive() && $user->hasPermission(self::PERMISSION)
            && $scopes->allowsEmployeeId($user, $employeeId, $scopes->moduleFor(AssetLiability::class))
            && (int) Employee::query()->withoutGlobalScope(AccessScope::class)->whereKey($employeeId)->value('user_id') !== (int) $user->id;
    }

    /** The charge still pending or open on the asset, if any. */
    public function liveFor(Asset $asset, bool $lock = false): ?AssetLiability
    {
        return AssetLiability::query()->withoutGlobalScope(AccessScope::class)->where('asset_id', $asset->getKey())->whereIn('status', AssetLiability::UNRESOLVED)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
    }

    /**
     * The employee's charges still to assess or recover (system reads: no access scope), each with its asset.
     *
     * @return Collection<int, AssetLiability>
     */
    public function unresolvedFor(int $employeeId): Collection
    {
        return AssetLiability::query()->withoutGlobalScope(AccessScope::class)->with('asset')->where('employee_id', $employeeId)
            ->whereIn('status', AssetLiability::UNRESOLVED)->orderBy('id')->get();
    }

    /** Assets::markLost: an asset lost in an employee's custody opens a charge to assess (one live charge per asset). */
    public function raiseOnLoss(Asset $asset, Employee $employee, ?AssetAssignment $assignment, ?string $note, ?User $actor = null): AssetLiability
    {
        if (($live = $this->liveFor($asset, lock: true)) !== null) {
            return $live;
        }
        $liability = new AssetLiability([
            'asset_id' => $asset->id, 'employee_id' => $employee->id, 'asset_assignment_id' => $assignment?->id, 'kind' => 'lost', 'status' => 'pending',
            'reason' => self::text($note, 2000), 'open_key' => 'asset:'.$asset->id, 'raised_by' => $actor?->id ?? auth()->id(),
        ]);
        $liability->withAuditReason('Asset reported lost')->save();
        $this->timeline->record($employee, 'assets', "Asset charge to assess: {$asset->name} [{$asset->asset_tag}]", now(), null, $liability);

        return $liability;
    }

    /**
     * Record a charge for an asset the employee held — lost, or returned damaged — with its assessed amount and reason;
     * optionally an evidence file (an upload in the documents disk's `asset-liabilities/` area).
     */
    public function record(Asset $asset, Employee $employee, string $kind, float|int|string|null $amount, ?string $reason, User $actor, ?string $evidenceUpload = null, ?string $evidenceName = null): AssetLiability
    {
        if (! isset(AssetLiability::KINDS[$kind])) {
            throw new RuntimeException('Choose lost or damaged.');
        }
        if (! $this->mayAct($actor, (int) $employee->id)) {
            throw new RuntimeException('You cannot record a charge for this employee.');
        }
        $assignment = AssetAssignment::query()->withoutGlobalScope(AccessScope::class)->where('asset_id', $asset->id)->where('employee_id', $employee->id)
            ->latest('assigned_on')->latest('id')->first() ?? throw new RuntimeException('The employee never held this asset.');
        $amount = self::amount($amount);
        $reason = self::text($reason, 2000) ?? throw new RuntimeException('Give the reason for the charge.');
        $evidence = $evidenceUpload !== null && $evidenceUpload !== '' ? $this->checkedUpload($evidenceUpload, $evidenceName) : null;

        try {
            $liability = DB::transaction(function () use ($asset, $employee, $assignment, $kind, $amount, $reason, $actor, $evidence) {
                if ($this->liveFor($asset, lock: true) !== null) {
                    throw new RuntimeException('A charge for this asset is already open.');
                }
                $liability = new AssetLiability([
                    'asset_id' => $asset->id, 'employee_id' => $employee->id, 'asset_assignment_id' => $assignment->id, 'kind' => $kind, 'status' => 'open',
                    'amount' => $amount, 'reason' => $reason, 'open_key' => 'asset:'.$asset->id, 'raised_by' => $actor->id, 'assessed_by' => $actor->id, 'assessed_at' => now(),
                ]);
                $liability->withAuditReason($reason)->save();
                if ($evidence !== null) {
                    $this->storeEvidence($liability, $evidence, $actor);
                }
                $this->timeline->record($employee, 'assets', "Asset charge recorded: {$asset->name} [{$asset->asset_tag}]", now(), null, $liability);

                return $liability;
            });
        } catch (UniqueConstraintViolationException) {
            throw new RuntimeException('A charge for this asset is already open.');
        }
        AssetEvent::dispatch('asset.liability_recorded', $employee, $liability, ['asset' => $asset->name, 'tag' => $asset->asset_tag, 'reference' => $liability->reference()]);

        return $liability->refresh();
    }

    /** Assess a charge to assess, or change an open charge's amount (until it is recovered or waived). */
    public function assess(AssetLiability $liability, float|int|string|null $amount, ?string $reason, User $actor, ?string $evidenceUpload = null, ?string $evidenceName = null): AssetLiability
    {
        $this->assertActs($actor, $liability);
        $amount = self::amount($amount);
        $reason = self::text($reason, 2000) ?? throw new RuntimeException('Give the reason for the charge.');
        $evidence = $evidenceUpload !== null && $evidenceUpload !== '' ? $this->checkedUpload($evidenceUpload, $evidenceName) : null;

        $locked = DB::transaction(function () use ($liability, $amount, $reason, $actor, $evidence) {
            $locked = $this->lock($liability);
            if (! $locked->isUnresolved()) {
                throw new RuntimeException('This charge is already closed.');
            }
            $locked->withAuditReason($reason)->update(['status' => 'open', 'amount' => $amount, 'reason' => $reason, 'assessed_by' => $actor->id, 'assessed_at' => now()]);
            if ($evidence !== null) {
                $this->storeEvidence($locked, $evidence, $actor);
            }

            return $locked;
        });
        $locked->loadMissing(['asset', 'employee']);
        AssetEvent::dispatch('asset.liability_recorded', $locked->employee, $locked, ['asset' => $locked->asset?->name, 'tag' => $locked->asset?->asset_tag, 'reference' => $locked->reference()]);

        return $locked->refresh();
    }

    /** Waive a charge still to assess or recover (a reason; closed and kept). */
    public function waive(AssetLiability $liability, ?string $reason, User $actor): AssetLiability
    {
        $this->assertActs($actor, $liability);
        $reason = self::text($reason, 1000) ?? throw new RuntimeException('Give the reason for waiving the charge.');

        $locked = DB::transaction(function () use ($liability, $reason, $actor) {
            $locked = $this->lock($liability);
            if (! $locked->isUnresolved()) {
                throw new RuntimeException('This charge is already closed.');
            }
            $locked->withAuditAction(AuditAction::Cancelled)->withAuditReason($reason)
                ->update(['status' => 'waived', 'open_key' => null, 'closed_by' => $actor->id, 'closed_at' => now(), 'closed_note' => $reason]);
            $locked->loadMissing(['asset', 'employee']);
            if ($locked->employee !== null) {
                $this->timeline->record($locked->employee, 'assets', 'Asset charge waived: '.$locked->asset?->name.' ['.$locked->asset?->asset_tag.']', now(), null, $locked);
            }

            return $locked;
        });
        AssetEvent::dispatch('asset.liability_waived', $locked->employee, $locked, ['asset' => $locked->asset?->name, 'tag' => $locked->asset?->asset_tag, 'reference' => $locked->reference()]);

        return $locked->refresh();
    }

    /** The employee paid an assessed charge outside the full and final settlement (a reference). */
    public function markRecovered(AssetLiability $liability, ?string $reference, User $actor): AssetLiability
    {
        $this->assertActs($actor, $liability);
        $reference = self::text($reference, 1000) ?? throw new RuntimeException('Give the payment reference.');

        return DB::transaction(function () use ($liability, $reference, $actor) {
            $locked = $this->lock($liability);
            if ($locked->status !== 'open') {
                throw new RuntimeException($locked->status === 'pending' ? 'Assess the charge first.' : 'This charge is already closed.');
            }
            $locked->withAuditReason('Recovered directly: '.$reference)
                ->update(['status' => 'recovered', 'recovered_via' => 'direct', 'open_key' => null, 'closed_by' => $actor->id, 'closed_at' => now(), 'closed_note' => $reference]);
            $locked->loadMissing(['asset', 'employee']);
            if ($locked->employee !== null) {
                $this->timeline->record($locked->employee, 'assets', 'Asset charge recovered: '.$locked->asset?->name.' ['.$locked->asset?->asset_tag.']', now(), null, $locked);
            }

            return $locked->refresh();
        });
    }

    /** FinalSettlements::approve: the open charges its lines carry are recovered through the approved settlement. */
    public function recoverThroughSettlement(FinalSettlement $settlement, array $liabilityIds, User $approver): int
    {
        $recovered = 0;
        AssetLiability::query()->withoutGlobalScope(AccessScope::class)->whereIn('id', $liabilityIds)->where('status', 'open')->lockForUpdate()->get()
            ->each(function (AssetLiability $liability) use ($settlement, $approver, &$recovered) {
                $liability->withAuditReason('Recovered in the full & final settlement')
                    ->update(['status' => 'recovered', 'recovered_via' => 'settlement', 'final_settlement_id' => $settlement->id, 'open_key' => null, 'closed_by' => $approver->id, 'closed_at' => now()]);
                $recovered++;
            });

        return $recovered;
    }

    /** Assets::found: a lost asset found again — its loss charge (to assess or recover) closes as waived. */
    public function closeOnFound(Asset $asset, ?string $note, ?User $actor = null): void
    {
        AssetLiability::query()->withoutGlobalScope(AccessScope::class)->where('asset_id', $asset->id)->where('kind', 'lost')->whereIn('status', AssetLiability::UNRESOLVED)->lockForUpdate()->get()
            ->each(fn (AssetLiability $liability) => $liability->withAuditAction(AuditAction::Cancelled)->withAuditReason('Asset found')
                ->update(['status' => 'waived', 'open_key' => null, 'closed_by' => $actor?->id ?? auth()->id(), 'closed_at' => now(), 'closed_note' => 'Asset found'.(filled($note) ? ': '.self::text($note, 900) : '')]));
    }

    /** One evidence file on a charge (replaces an earlier one, which is removed from the disk; the change is audited). */
    public function attachEvidence(AssetLiability $liability, string $upload, ?string $originalName, User $actor): AssetLiability
    {
        $this->assertActs($actor, $liability);
        if (! $liability->isUnresolved()) {
            throw new RuntimeException('This charge is already closed.');
        }
        $this->storeEvidence($liability, $this->checkedUpload($upload, $originalName), $actor);

        return $liability->refresh();
    }

    /** @return array{source: string, original: string, extension: string} an upload that passed the document file rules */
    private function checkedUpload(string $upload, ?string $originalName): array
    {
        $disk = Storage::disk(config('humiq.documents.disk', 'local'));
        $source = ltrim(str_replace(['\\', '..'], ['/', ''], $upload), '/');
        if (! str_starts_with($source, self::UPLOAD_DIRECTORY.'/') || ! $disk->exists($source)) {
            throw new RuntimeException('The evidence upload was not found.');
        }
        $original = $originalName ?? basename($source);
        try {
            $extension = FileSafety::assertAllowed($original, (int) $disk->size($source), FileSafety::sniff((string) $disk->get($source)));
        } catch (RuntimeException $e) {
            $disk->delete($source);
            throw $e;
        }

        return ['source' => $source, 'original' => $original, 'extension' => $extension];
    }

    /** @param  array{source: string, original: string, extension: string}  $upload */
    private function storeEvidence(AssetLiability $liability, array $upload, User $actor): void
    {
        $disk = Storage::disk(config('humiq.documents.disk', 'local'));
        $path = "tenants/{$liability->tenant_id}/asset-liabilities/{$liability->id}/".Str::ulid().'.'.$upload['extension'];
        $disk->move($upload['source'], $path);
        $earlier = $liability->getAttributes()['evidence_path'] ?? null;
        $liability->withAuditReason('Evidence attached')->update(['evidence_path' => $path, 'evidence_name' => Str::limit($upload['original'], 250, '')]);
        if (is_string($earlier) && $earlier !== $path) {
            $disk->delete($earlier);
        }
    }

    private function assertActs(User $actor, AssetLiability $liability): void
    {
        if (! $this->mayAct($actor, (int) $liability->employee_id)) {
            throw new RuntimeException('You cannot act on this charge.');
        }
    }

    private function lock(AssetLiability $liability): AssetLiability
    {
        return AssetLiability::query()->withoutGlobalScope(AccessScope::class)->whereKey($liability->getKey())->lockForUpdate()->firstOrFail();
    }

    private static function amount(float|int|string|null $amount): float
    {
        if (! is_numeric($amount)) {
            throw new RuntimeException('Give the amount charged.');
        }
        $value = round((float) $amount, 2);
        if ($value <= 0 || $value > self::MAX_AMOUNT) {
            throw new RuntimeException('The amount charged must be more than 0 and at most '.IndianNumber::format(self::MAX_AMOUNT, 2).'.');
        }

        return $value;
    }

    private static function text(?string $value, int $max): ?string
    {
        $value = trim(strip_tags((string) $value));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
