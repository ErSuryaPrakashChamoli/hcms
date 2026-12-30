<?php

namespace App\Domain\Documents\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Documents\Events\DocumentReviewed;
use App\Domain\Documents\Models\DocumentType;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Documents\Scopes\RestrictedDocumentScope;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Letters\Services\SignedLetterPdf;
use App\Domain\Lifecycle\Services\Timeline;
use App\Domain\Notifications\Services\NotificationContext;
use App\Domain\Notifications\Services\NotificationEngine;
use App\Support\Storage\FileSafety;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Document management core (§39, §83): private storage, versions per type, verification,
 * audited access, temporary signed download links.
 */
final class Documents
{
    /** HROne parity MS-2: the most "Download all" puts in one ZIP (sum of the files' sizes). */
    public const BUNDLE_MAX_BYTES = 200 * 1024 * 1024;

    public function __construct(
        private readonly AuditRecorder $audit,
        private readonly Timeline $timeline,
        private readonly NotificationEngine $notifications,
        private readonly NotificationContext $context,
    ) {}

    /**
     * $generatedBySystem is for files HumIQ itself produced (issued letters); every other file is a
     * user upload and passes the server-side file safety checks.
     *
     * $supersede: the new version archives the employee's earlier documents of the type (off for a second file of the
     * same type in one bulk upload, such as an ID's front and back). $notify: the `document.uploaded` notification (off
     * when a bulk upload asks for it).
     *
     * Employee intake: every file gets its SHA-256 (sha256), so a copy can be proved to be the one received. $origin names
     * where a file came from when HumIQ did not receive it from a person (['source' => 'rms', 'reference' => the sender's
     * document id]); a document from elsewhere is still pending until HR verifies it here.
     *
     * @param  array{source?: string, reference?: ?string}  $origin
     */
    public function store(Employee $employee, UploadedFile $file, ?DocumentType $type = null, ?string $title = null, ?string $expiresOn = null, ?string $issuedOn = null, ?string $reason = null, bool $generatedBySystem = false, ?string $uploadComment = null, bool $supersede = true, bool $notify = true, array $origin = []): EmployeeDocument
    {
        $disk = config('humiq.documents.disk');
        $tenantId = $employee->tenant_id;
        // Production readiness closure: extension allowlist, size limit and content sniffing on the server.
        $extension = $generatedBySystem ? strtolower($file->getClientOriginalExtension())
            : FileSafety::assertAllowed($file->getClientOriginalName(), (int) $file->getSize(), FileSafety::sniffFile((string) $file->getRealPath()) ?? $file->getMimeType());
        $sha256 = is_string($real = $file->getRealPath()) && is_file($real) ? hash_file('sha256', $real) : null;
        $path = $file->storeAs("tenants/{$tenantId}/employees/{$employee->id}", Str::ulid().'.'.$extension, $disk);

        // Documents governance: versions count every document of the type, also those the uploader may not see (restricted).
        $version = $type
            ? (int) EmployeeDocument::query()->withoutGlobalScope(RestrictedDocumentScope::class)->where('employee_id', $employee->id)->where('document_type_id', $type->id)->max('version') + 1
            : 1;

        $document = new EmployeeDocument([
            'employee_id' => $employee->id,
            'document_type_id' => $type?->id,
            'title' => $title ?: ($type?->name ?? pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)),
            'disk' => $disk,
            'path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getClientMimeType(),
            'size_bytes' => $file->getSize() ?: 0,
            'sha256' => $sha256 ?: null,
            'source' => isset($origin['source']) ? mb_substr((string) $origin['source'], 0, 32) : null,
            'source_reference' => isset($origin['reference']) ? mb_substr((string) $origin['reference'], 0, 191) : null,
            'version' => $version,
            'status' => 'pending',
            'issued_on' => $issuedOn,
            'expires_on' => $expiresOn,
            'uploaded_by' => auth()->id(),
            // HROne parity MS-3 (22.2.9 #5): the uploader's own comment (My HR upload, a document attached to a profile change).
            'upload_comment' => filled($uploadComment) ? mb_substr(trim(strip_tags($uploadComment)), 0, 500) : null,
        ]);
        $document->withAuditReason($reason)->save();

        if ($version > 1 && $supersede) {
            EmployeeDocument::query()->withoutGlobalScope(RestrictedDocumentScope::class)->where('employee_id', $employee->id)->where('document_type_id', $type->id)
                ->where('version', '<', $version)->where('status', '!=', 'archived')
                ->get()->each(fn (EmployeeDocument $old) => $old->withAuditReason("Superseded by v{$version}")->update(['status' => 'archived']));
        }

        if ($notify) {
            $this->notifications->fire('document.uploaded', $this->context->build($employee, ['document' => $this->vars($document)]), $document, app(DocumentAccess::class)->notificationFilter($document));
        }

        return $document;
    }

    /**
     * HROne parity WO-14 ("Share letters / documents"): a ready-made file the organisation shares with the employee. The
     * same server-side file checks as any upload; stored as the organisation's own document — verified on sharing (nobody
     * verifies what HR itself shared), its own version of the type, never replacing (archiving) the employee's earlier
     * documents of that type — and no `document.uploaded` notification (DocumentShares tells the employee). Unpublishing
     * archives it (DocumentShares::unpublishItem); the file is kept.
     */
    public function share(Employee $employee, UploadedFile $file, DocumentType $type, string $title, ?string $reason = null, ?string $originalName = null): EmployeeDocument
    {
        $disk = config('humiq.documents.disk');
        $name = $originalName ?? $file->getClientOriginalName();
        $sniffed = FileSafety::sniffFile((string) $file->getRealPath());
        $extension = FileSafety::assertAllowed($name, (int) $file->getSize(), $sniffed ?? $file->getMimeType());
        $path = $file->storeAs("tenants/{$employee->tenant_id}/employees/{$employee->id}", Str::ulid().'.'.$extension, $disk);

        $document = new EmployeeDocument([
            'employee_id' => $employee->id,
            'document_type_id' => $type->id,
            'title' => mb_substr(trim($title), 0, 255),
            'disk' => $disk,
            'path' => $path,
            'original_name' => mb_substr($name, 0, 255),
            'mime_type' => $sniffed ?? $file->getClientMimeType(),
            'size_bytes' => $file->getSize() ?: 0,
            'version' => (int) EmployeeDocument::query()->withoutGlobalScope(RestrictedDocumentScope::class)->where('employee_id', $employee->id)->where('document_type_id', $type->id)->max('version') + 1,
            'status' => 'verified',
            'issued_on' => now()->toDateString(),
            'uploaded_by' => auth()->id(),
            'verified_at' => now(),
            'review_note' => 'Shared by the organisation',
        ]);
        $document->withAuditReason($reason)->save();

        return $document;
    }

    public function review(EmployeeDocument $document, bool $verified, ?string $note = null, ?User $actor = null): EmployeeDocument
    {
        $actor ??= auth()->user();
        // Phase 12: separation of duties — whoever uploaded a document does not verify it.
        if ($actor !== null && $document->uploaded_by !== null && (int) $document->uploaded_by === (int) $actor->id) {
            throw new RuntimeException('The person who uploaded a document cannot verify it.');
        }
        $document->loadMissing(['employee', 'type']);
        $document->withAuditReason($note)->update([
            'status' => $verified ? 'verified' : 'rejected',
            'verified_by' => $actor?->id,
            'verified_at' => now(),
            'review_note' => $note,
        ]);

        $this->audit->record($verified ? AuditAction::Approved : AuditAction::Rejected, 'documents', $document, reason: $note, actor: $actor);

        if ($verified) {
            $this->timeline->record($document->employee, 'document', "{$document->title} verified", now(), $note, $document);
        }

        $this->notifications->fire($verified ? 'document.verified' : 'document.rejected', $this->context->build($document->employee, ['document' => $this->vars($document)]), $document,
            app(DocumentAccess::class)->notificationFilter($document));
        DocumentReviewed::dispatch($document, $verified);

        return $document;
    }

    /** Authorised, audited access: returns a short-lived signed URL (§83). */
    public function downloadUrl(EmployeeDocument $document, int $minutes = 10): string
    {
        return URL::temporarySignedRoute('documents.download', now()->addMinutes($minutes), ['document' => $document->id]);
    }

    /**
     * Owner, 2026-12-30: the document shown on the page, to be read beside the person's details, instead of saved first.
     * The same signed route and checks as a download; the link lasts longer because the page stays open while HR compares.
     */
    public function previewUrl(EmployeeDocument $document, int $minutes = 60): string
    {
        return URL::temporarySignedRoute('documents.download', now()->addMinutes($minutes), ['document' => $document->id, 'purpose' => 'preview']);
    }

    /** The content type a browser shows by itself, from the stored file's checked extension; null for a file it can only save (Word). */
    public static function shownAs(EmployeeDocument $document): ?string
    {
        return match (strtolower(pathinfo((string) $document->path, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            default => null,
        };
    }

    /** A letter signed in HumIQ (source esign) reaches the employee it is about as a PDF that opens with their password. */
    public function opensWithPassword(EmployeeDocument $document, ?User $viewer): bool
    {
        return $document->source === 'esign' && $viewer !== null
            && Employee::query()->withoutGlobalScope(AccessScope::class)->whereKey($document->employee_id)->where('user_id', $viewer->getKey())->exists();
    }

    public function withPassword(EmployeeDocument $document): string
    {
        return app(SignedLetterPdf::class)->protect((string) Storage::disk($document->disk)->get($document->path), SignedLetterPdf::passwordFor((int) $document->employee_id));
    }

    public function recordAccess(EmployeeDocument $document, string $purpose = 'download'): void
    {
        // Phase 14: every download is audited; previews only for sensitive documents.
        if ($purpose !== 'download' && ! $document->isSensitive()) {
            return;
        }

        $this->audit->record($purpose === 'download' ? AuditAction::Download : AuditAction::View, 'documents', $document, metadata: ['purpose' => $purpose, 'employee_id' => $document->employee_id, 'sensitive' => $document->isSensitive()], reason: $purpose);
    }

    /**
     * HROne parity MS-2 ("Download all"): one ZIP of the given documents, built on the fly in a temporary file that the
     * caller sends and removes. Each document is checked again (the viewer may open it, it belongs to $employee and is
     * current) and each file put in the ZIP is one DOWNLOAD audit entry (purpose download_all; HROne parity WO-4: another
     * purpose, with extra audit metadata, for a prepared download). Null when nothing can be included; refused above
     * BUNDLE_MAX_BYTES.
     *
     * @param  iterable<EmployeeDocument>  $documents
     * @param  array<string, mixed>  $metadata
     * @return array{path: string, count: int}|null
     */
    public function bundle(User $viewer, Employee $employee, iterable $documents, string $purpose = 'download_all', array $metadata = []): ?array
    {
        // Documents governance: a document of a restricted type the viewer may not open is left out and the attempt audited
        // (the policy refuses it too; this also covers a platform operator, whom the policy never asks). A file retention
        // deleted is left out.
        $access = app(DocumentAccess::class);
        $chosen = collect($documents)->filter(function (EmployeeDocument $d) use ($employee, $viewer, $access, $purpose) {
            if ((int) $d->employee_id !== (int) $employee->getKey() || $d->status === 'archived' || $d->file_deleted_at !== null) {
                return false;
            }
            if (! $access->allows($viewer, $d)) {
                $access->recordDenied($viewer, $d, $purpose);

                return false;
            }

            return $viewer->can('view', $d);
        })->values();
        if ($chosen->isEmpty()) {
            return null;
        }
        if ((int) $chosen->sum('size_bytes') > self::BUNDLE_MAX_BYTES) {
            throw new RuntimeException('These documents are too large to download together. Download them one at a time.');
        }
        $path = (string) tempnam(sys_get_temp_dir(), 'humiq-documents-');
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The download could not be prepared.');
        }
        $names = [];
        $count = 0;
        foreach ($chosen as $document) {
            $disk = Storage::disk($document->disk);
            if (! $disk->exists($document->path)) {
                continue;
            }
            $extension = strtolower(pathinfo((string) ($document->original_name ?: $document->path), PATHINFO_EXTENSION));
            $base = trim(preg_replace('~[\\/:*?"<>|\x00-\x1F]+~', '-', (string) $document->title) ?? '', ' .-') ?: 'Document';
            $name = $base.($document->version > 1 ? " (v{$document->version})" : '').($extension !== '' ? '.'.$extension : '');
            for ($i = 2; isset($names[strtolower($name)]); $i++) {
                $name = $base." ({$i})".($extension !== '' ? '.'.$extension : '');
            }
            $names[strtolower($name)] = true;
            // A file on a local disk is read by ZipArchive when the archive is written (not held in memory).
            if ($this->opensWithPassword($document, $viewer)) {
                $zip->addFromString($name, $this->withPassword($document));
            } else {
                $local = rescue(fn () => $disk->path($document->path), null, false);
                is_string($local) && is_file($local) ? $zip->addFile($local, $name) : $zip->addFromString($name, (string) $disk->get($document->path));
            }
            $this->audit->record(AuditAction::Download, 'documents', $document, reason: $purpose,
                metadata: ['purpose' => $purpose, 'employee_id' => $document->employee_id, 'sensitive' => $document->isSensitive()] + $metadata, actor: $viewer);
            $count++;
        }
        $zip->close();
        if ($count === 0) {
            @unlink($path);

            return null;
        }

        return ['path' => $path, 'count' => $count];
    }

    public function delete(EmployeeDocument $document, ?string $reason = null): void
    {
        // Documents governance: a document on legal hold is never deleted (release the hold first).
        if ($document->legal_hold_at !== null) {
            throw new RuntimeException('This document is on legal hold and cannot be deleted.');
        }
        Storage::disk($document->disk)->delete($document->path);
        $document->withAuditReason($reason)->delete();
    }

    /**
     * Documents expiring within $days, or within their type's own alert days (HROne setup parity CA-4: a document type may
     * set expiry_alert_days; without it the organisation's window applies).
     *
     * @return Collection<int, EmployeeDocument>
     */
    public function expiringWithin(int $days)
    {
        $longest = max($days, (int) DocumentType::query()->max('expiry_alert_days'));

        return EmployeeDocument::query()
            ->with(['employee.person', 'type'])
            ->whereIn('status', ['pending', 'verified'])
            ->whereNotNull('expires_on')
            ->whereBetween('expires_on', [now()->toDateString(), now()->addDays($longest)->toDateString()])
            ->get()
            ->filter(fn (EmployeeDocument $document) => $document->expires_on->lte(now()->addDays($document->type?->expiry_alert_days ?? $days)->endOfDay()))
            ->values();
    }

    /** @return array<string, mixed> */
    public function vars(EmployeeDocument $document): array
    {
        return ['id' => $document->id, 'title' => $document->title, 'type' => $document->type?->name, 'status' => $document->status, 'expires_on' => $document->expires_on, 'version' => $document->version];
    }
}
