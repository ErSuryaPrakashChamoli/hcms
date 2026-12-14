<?php

namespace App\Domain\Documents\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Documents\Models\DocumentType;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Documents\Scopes\RestrictedDocumentScope;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Offboarding\Services\LegalHolds;
use App\Domain\Platform\Services\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Documents governance: retention of employees' documents (live employees and leavers alike), per document type.
 *
 * - A type may carry one rule: keep its documents N months after their expiry date, after a newer version replaced them
 *   (archived, with a later version of the type), or after upload; then archive them, or delete their file. A type
 *   without a rule keeps its documents forever, as before.
 * - Off by default: the daily run (humiq:documents:retention) acts only while documents.retention.enabled is on; a preview
 *   lists what is due either way.
 * - A document on legal hold is never touched (hold/release are audited, with a reason). Deleting a file also re-reads the
 *   organisation's legal holds (SaaS.9) under the exit lock immediately before it deletes, like the retention purge.
 * - Deleting a file keeps the document's record (title, type, dates, checksum, who uploaded and verified it) and its audit
 *   trail; the record is archived and marked file_deleted_at, and nothing serves it any more.
 * - Every action is one audit event on the document (DOCUMENT_RETENTION_ARCHIVED, DOCUMENT_FILE_DELETED, with the rule as
 *   the reason), inside one BULK_OPERATION per organisation run.
 */
final class DocumentRetention
{
    public const SETTING = 'documents.retention.enabled';

    /** The most documents the console preview lists per type. */
    public const LIST_LIMIT = 200;

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly AuditRecorder $audit,
        private readonly TenantContext $tenants,
    ) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->get(self::SETTING, false);
    }

    /** @return Collection<int, DocumentType> the types that have a retention rule */
    public function ruledTypes(): Collection
    {
        return DocumentType::query()->whereNotNull('retention_basis')->whereNotNull('retention_action')->where('retention_months', '>', 0)->orderBy('name')->get()->toBase();
    }

    /** Every document of the type the rule has reached today and has not acted on yet, legal holds included. */
    public function reached(DocumentType $type, ?CarbonInterface $today = null): Builder
    {
        $today = CarbonImmutable::parse(($today ?? now())->toDateString());
        $cutoff = $today->subMonthsNoOverflow((int) $type->retention_months);
        $before = $cutoff->addDay()->startOfDay();
        $query = EmployeeDocument::query()->withoutGlobalScopes([AccessScope::class, RestrictedDocumentScope::class])->where('document_type_id', $type->id)
            ->when($type->retention_action === 'delete_file', fn (Builder $q) => $q->whereNull('file_deleted_at'), fn (Builder $q) => $q->where('status', '!=', 'archived'));

        return match ($type->retention_basis) {
            'expiry' => $query->whereNotNull('expires_on')->whereDate('expires_on', '<=', $cutoff->toDateString()),
            'upload' => $query->where('created_at', '<', $before),
            'superseded' => $query->where('status', 'archived')->whereExists(fn ($newer) => $newer->selectRaw('1')->from('employee_documents as newer')
                ->whereColumn('newer.tenant_id', 'employee_documents.tenant_id')->whereColumn('newer.employee_id', 'employee_documents.employee_id')
                ->whereColumn('newer.document_type_id', 'employee_documents.document_type_id')->whereColumn('newer.version', '>', 'employee_documents.version')
                ->where('newer.created_at', '<', $before)),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /** What the rule would act on today: the reached documents not on legal hold. */
    public function due(DocumentType $type, ?CarbonInterface $today = null): Builder
    {
        return $this->reached($type, $today)->whereNull('legal_hold_at');
    }

    /**
     * Counts per ruled type, never names (the preview is open to people who manage document types, who may not be allowed
     * to see a restricted type's documents).
     *
     * @return list<array{type: DocumentType, rule: string, due: int, held: int}>
     */
    public function preview(?CarbonInterface $today = null): array
    {
        return $this->ruledTypes()->map(fn (DocumentType $type) => [
            'type' => $type,
            'rule' => (string) $type->retentionSummary(),
            'due' => $this->due($type, $today)->count(),
            'held' => $this->reached($type, $today)->whereNotNull('legal_hold_at')->count(),
        ])->values()->all();
    }

    /**
     * Apply every rule of the bound organisation (the daily run). $dryRun lists and changes nothing. Off (the setting) =
     * nothing is changed, whatever $dryRun says.
     *
     * @param  (callable(string): void)|null  $line  receives one line per type and, when $list (default: on a dry run), per document due
     * @return array{archived: int, files_deleted: int, held: int, skipped: int, failed: int, organisation_hold: bool}
     */
    public function run(bool $dryRun = false, ?callable $line = null, ?CarbonInterface $today = null, ?bool $list = null): array
    {
        $list ??= $dryRun;
        $out = ['archived' => 0, 'files_deleted' => 0, 'held' => 0, 'skipped' => 0, 'failed' => 0, 'organisation_hold' => false];
        $line ??= fn (string $text) => null;
        $types = $this->ruledTypes();
        $due = [];
        foreach ($types as $type) {
            $count = $this->due($type, $today)->count();
            $held = $this->reached($type, $today)->whereNotNull('legal_hold_at')->count();
            $out['held'] += $held;
            $line(sprintf('%s (%s): %s — %d due, %d on legal hold', $type->name, $type->code, $type->retentionSummary(), $count, $held));
            if ($count > 0) {
                $due[] = $type;
            }
            if ($list && $count > 0) {
                $this->due($type, $today)->with('employee:id,employee_code')->orderBy('id')->limit(self::LIST_LIMIT)->get()
                    ->each(fn (EmployeeDocument $d) => $line(sprintf('  #%d %s v%d %s', $d->id, (string) $d->employee?->employee_code, $d->version, $this->basisDate($type, $d))));
                if ($count > self::LIST_LIMIT) {
                    $line('  … and '.($count - self::LIST_LIMIT).' more');
                }
            }
        }
        if ($dryRun || $due === [] || ! $this->enabled()) {
            return $out;
        }

        $this->audit->operation('documents', 'Document retention', function () use ($due, $today, &$out) {
            foreach ($due as $type) {
                $reason = 'Retention: '.$type->retentionSummary();
                $this->due($type, $today)->select('employee_documents.id')->chunkById(200, function ($chunk) use ($type, $reason, $today, &$out) {
                    foreach ($chunk as $row) {
                        if ($out['organisation_hold'] && $type->retention_action === 'delete_file') {
                            return false;
                        }
                        $result = rescue(fn () => $this->apply((int) $row->id, $type, $reason, $today), 'failed', report: true);
                        match ($result) {
                            'archived' => $out['archived']++,
                            'deleted' => $out['files_deleted']++,
                            'organisation_hold' => $out['organisation_hold'] = true,
                            'failed' => $out['failed']++,
                            default => $out['skipped']++,
                        };
                    }

                    return true;
                }, 'employee_documents.id', 'id');
            }

            return ['succeeded' => $out['archived'] + $out['files_deleted'], 'failed' => $out['failed']];
        }, entityType: EmployeeDocument::class);

        return $out;
    }

    /**
     * Documents governance: a legal hold on one document (document.legal_hold, with a reason). It stops retention and
     * deletion of the document until it is released; the document stays visible exactly as before.
     */
    public function hold(EmployeeDocument $document, string $reason, ?User $actor = null): EmployeeDocument
    {
        $actor ??= auth()->user();
        $this->assertMayHold($document, $actor);
        $reason = $this->reason($reason);
        if ($document->legal_hold_at !== null) {
            throw new RuntimeException('This document is already on legal hold.');
        }
        $document->forceFill(['legal_hold_at' => now(), 'legal_hold_by' => $actor?->getKey(), 'legal_hold_reason' => $reason])->saveQuietly(); // audited below, with the actor
        $this->audit->record(AuditAction::DocumentLegalHoldPlaced, 'documents', $document, [['field' => 'legal_hold_reason', 'before' => null, 'after' => $reason]], $reason,
            metadata: ['employee_id' => $document->employee_id], actor: $actor);

        return $document;
    }

    public function release(EmployeeDocument $document, string $reason, ?User $actor = null): EmployeeDocument
    {
        $actor ??= auth()->user();
        $this->assertMayHold($document, $actor);
        $reason = $this->reason($reason);
        if ($document->legal_hold_at === null) {
            throw new RuntimeException('This document is not on legal hold.');
        }
        $was = $document->legal_hold_reason;
        $document->forceFill(['legal_hold_at' => null, 'legal_hold_by' => null, 'legal_hold_reason' => null])->saveQuietly(); // audited below, with the actor
        $this->audit->record(AuditAction::DocumentLegalHoldReleased, 'documents', $document, [['field' => 'legal_hold_reason', 'before' => $was, 'after' => null]], $reason,
            metadata: ['employee_id' => $document->employee_id], actor: $actor);

        return $document;
    }

    /** One document, re-read under a row lock: still due, still not held. Returns archived, deleted, skipped or organisation_hold. */
    private function apply(int $id, DocumentType $type, string $reason, ?CarbonInterface $today): string
    {
        return DB::transaction(function () use ($id, $type, $reason, $today) {
            // SaaS.9 invariant 91: immediately before a file is deleted, the organisation's legal holds are re-read under the
            // exit lock; a hold on the documents category stops every further deletion of this run.
            $tenantId = (int) $this->tenants->id();
            if ($type->retention_action === 'delete_file' && LegalHolds::heldUnderLock($tenantId, 'documents') !== []) {
                return 'organisation_hold';
            }
            $document = $this->due($type, $today)->whereKey($id)->lockForUpdate()->first();
            if ($document === null) {
                return 'skipped';
            }
            if ($type->retention_action === 'archive') {
                $document->withAuditAction(AuditAction::DocumentRetentionArchived)->withAuditReason($reason)->update(['status' => 'archived']);

                return 'archived';
            }
            $document->withAuditAction(AuditAction::DocumentFileDeleted)->withAuditReason($reason)->update(['status' => 'archived', 'file_deleted_at' => now()]);
            $disk = Storage::disk($document->disk);
            if ($disk->exists($document->path) && ! $disk->delete($document->path)) {
                throw new RuntimeException("The file of document #{$document->id} could not be deleted.");
            }

            return 'deleted';
        });
    }

    private function basisDate(DocumentType $type, EmployeeDocument $document): string
    {
        return match ($type->retention_basis) {
            'expiry' => 'expired '.$document->expires_on?->toDateString(),
            'upload' => 'uploaded '.$document->created_at?->toDateString(),
            default => 'replaced by a newer version',
        };
    }

    private function assertMayHold(EmployeeDocument $document, ?User $actor): void
    {
        if ($actor === null || ! $actor->can('legalHold', $document)) {
            throw new RuntimeException('You cannot place or release a legal hold on this document.');
        }
    }

    private function reason(string $reason): string
    {
        $reason = trim(strip_tags($reason));
        if (mb_strlen($reason) < 3) {
            throw new RuntimeException('Give the reason for the legal hold.');
        }

        return mb_substr($reason, 0, 500);
    }
}
