<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Documents\Models\DocumentType;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Documents\Services\DocumentRetention;
use App\Domain\Documents\Services\Documents;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Offboarding\Services\LegalHolds;
use App\Domain\Platform\Services\SettingsRepository;
use App\Filament\Resources\DocumentTypes\Pages\ManageDocumentTypes;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 | Documents governance (capability matrix row G): retention of employees' documents per document type — N months after
 | expiry, after a newer version, or after upload, then archive or delete the file (record and audit trail kept). Off by
 | default (no rule = keep forever; the daily run acts only with documents.retention.enabled). A legal hold on a document,
 | or the organisation's own legal hold (SaaS.9), stops it.
 */

beforeEach(function () {
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local']);
    $this->travelTo('2026-12-14 09:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    $this->employee = Employee::factory()->create();
    $this->type = fn (string $code, array $rule) => DocumentType::query()->create(['name' => ucfirst(strtolower($code)), 'code' => $code, 'category' => 'other', 'status' => 'active'] + $rule);
    $this->file = fn (string $name = 'scan.pdf') => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n%retention\n");
    $this->filedOn = function (string $date, DocumentType $type, ?string $expires = null, string $name = 'scan.pdf', ?Employee $for = null) {
        $this->travelTo($date.' 10:00:00');
        $document = app(Documents::class)->store($for ?? $this->employee, ($this->file)($name), $type, null, $expires);
        $this->travelTo('2026-12-14 09:00:00');

        return $document;
    };
    $this->retention = app(DocumentRetention::class);
    $this->on = fn () => app(SettingsRepository::class)->set(DocumentRetention::SETTING, true, 'Retention test');
});

it('keeps everything while off and without rules, and only previews', function () {
    $visa = ($this->type)('VISA_COPY', ['requires_expiry' => true, 'retention_basis' => 'expiry', 'retention_months' => 12, 'retention_action' => 'archive']);
    $expired = ($this->filedOn)('2024-01-10', $visa, '2025-01-31');
    $untyped = app(Documents::class)->store($this->employee, ($this->file)(), null, 'Old note');

    expect(config('humiq.settings')[DocumentRetention::SETTING])->toBeFalse()
        ->and($this->retention->preview())->toHaveCount(1)
        ->and($this->retention->preview()[0]['due'])->toBe(1);
    $this->artisan('humiq:documents:retention', ['--tenant' => $this->tenant->slug])->expectsOutputToContain('off (preview only)')->assertSuccessful();
    expect($expired->fresh()->status)->toBe('pending')->and($untyped->fresh()->status)->toBe('pending')
        ->and(AuditEvent::query()->where('action', 'DOCUMENT_RETENTION_ARCHIVED')->exists())->toBeFalse();

    // Switched on, a dry run lists the document and still changes nothing.
    ($this->on)();
    $this->artisan('humiq:documents:retention', ['--tenant' => $this->tenant->slug, '--dry-run' => true])
        ->expectsOutputToContain('1 due')->expectsOutputToContain('#'.$expired->id)->assertSuccessful();
    expect($expired->fresh()->status)->toBe('pending');
});

it('archives documents the given months after their expiry, once, with an audit event each', function () {
    ($this->on)();
    $visa = ($this->type)('VISA_COPY', ['requires_expiry' => true, 'retention_basis' => 'expiry', 'retention_months' => 12, 'retention_action' => 'archive']);
    // Three people's visas (a second one of the same person would replace, and so archive, the first).
    $due = ($this->filedOn)('2024-01-10', $visa, '2025-12-14');
    $notYet = ($this->filedOn)('2024-02-10', $visa, '2025-12-15', 'scan.pdf', Employee::factory()->create());
    $current = ($this->filedOn)('2024-03-10', $visa, '2027-01-01', 'scan.pdf', Employee::factory()->create());

    $this->artisan('humiq:documents:retention', ['--tenant' => $this->tenant->slug])->expectsOutputToContain('archived 1, files deleted 0')->assertSuccessful();
    expect($due->fresh()->status)->toBe('archived')->and($notYet->fresh()->status)->toBe('pending')->and($current->fresh()->status)->toBe('pending');
    $event = AuditEvent::query()->where('action', 'DOCUMENT_RETENTION_ARCHIVED')->sole();
    expect($event->entity_id)->toBe((string) $due->id)->and($event->reason)->toBe('Retention: Archive 12 months after expiry')
        ->and($event->operation_id)->not->toBeNull()
        ->and(AuditEvent::query()->where('action', 'BULK_OPERATION')->where('operation_id', $event->operation_id)->exists())->toBeTrue();

    $this->artisan('humiq:documents:retention', ['--tenant' => $this->tenant->slug])->assertSuccessful();
    expect(AuditEvent::query()->where('action', 'DOCUMENT_RETENTION_ARCHIVED')->count())->toBe(1);
});

it('deletes the file after upload but keeps the record, its metadata and its audit trail', function () {
    ($this->on)();
    $scan = ($this->type)('PAY_SCAN', ['retention_basis' => 'upload', 'retention_months' => 24, 'retention_action' => 'delete_file']);
    $old = ($this->filedOn)('2024-12-01', $scan, null, 'old-scan.pdf');
    $recent = ($this->filedOn)('2025-01-01', $scan, null, 'recent-scan.pdf');
    $path = $old->path;

    $result = $this->retention->run();

    expect($result['files_deleted'])->toBe(1)->and($result['archived'])->toBe(0);
    Storage::disk('local')->assertMissing($path);
    Storage::disk('local')->assertExists($recent->path);
    $kept = EmployeeDocument::query()->find($old->id);
    expect($kept)->not->toBeNull()
        ->and($kept->status)->toBe('archived')->and($kept->file_deleted_at)->not->toBeNull()
        ->and($kept->original_name)->toBe('old-scan.pdf')->and($kept->sha256)->toBe($old->sha256)->and($kept->title)->toBe('Pay_scan')
        ->and($kept->auditEvents()->where('action', 'CREATE')->exists())->toBeTrue()
        ->and($kept->auditEvents()->where('action', 'DOCUMENT_FILE_DELETED')->value('reason'))->toBe('Retention: Delete file 24 months after upload')
        ->and($recent->fresh()->file_deleted_at)->toBeNull();

    // Nothing serves it any more; a "Download all" leaves it out.
    $this->get(app(Documents::class)->downloadUrl($kept))->assertNotFound();
    expect(app(Documents::class)->bundle($this->hr, $this->employee, [$kept]))->toBeNull();
});

it('deletes a replaced version\'s file the given months after the newer version', function () {
    ($this->on)();
    $certificate = ($this->type)('CERT', ['retention_basis' => 'superseded', 'retention_months' => 6, 'retention_action' => 'delete_file']);
    $v1 = ($this->filedOn)('2025-01-10', $certificate, null, 'v1.pdf');
    $v2 = ($this->filedOn)('2026-06-01', $certificate, null, 'v2.pdf');
    $v3 = ($this->filedOn)('2026-09-01', $certificate, null, 'v3.pdf');

    expect($v1->fresh()->status)->toBe('archived')->and($v2->fresh()->status)->toBe('archived');
    expect($this->retention->run()['files_deleted'])->toBe(1);
    expect($v1->fresh()->file_deleted_at)->not->toBeNull()
        ->and($v2->fresh()->file_deleted_at)->toBeNull()   // replaced on 1 Sep 2026: not 6 months yet
        ->and($v3->fresh()->file_deleted_at)->toBeNull()->and($v3->fresh()->status)->toBe('pending');
});

it('refuses rules that cannot work', function () {
    expect(fn () => ($this->type)('BAD1', ['retention_basis' => 'superseded', 'retention_months' => 6, 'retention_action' => 'archive']))->toThrow(RuntimeException::class, 'delete its file')
        ->and(fn () => ($this->type)('BAD2', ['retention_basis' => 'expiry', 'retention_months' => 0, 'retention_action' => 'archive']))->toThrow(RuntimeException::class, 'retention rule')
        ->and(fn () => ($this->type)('BAD3', ['retention_basis' => 'forever', 'retention_months' => 6, 'retention_action' => 'archive']))->toThrow(RuntimeException::class, 'retention rule');
    $none = ($this->type)('NONE', ['retention_months' => 6, 'retention_action' => 'archive']);
    expect($none->retention_months)->toBeNull()->and($none->retention_action)->toBeNull()->and($none->hasRetentionRule())->toBeFalse();
});

it('never touches a document on legal hold; placing and releasing need the right and a reason, and are audited', function () {
    ($this->on)();
    $scan = ($this->type)('PAY_SCAN', ['retention_basis' => 'upload', 'retention_months' => 24, 'retention_action' => 'delete_file']);
    $old = ($this->filedOn)('2024-01-01', $scan);
    $keeper = tenantUser($this->tenant, ['document.view', 'document.legal_hold']);
    $reader = tenantUser($this->tenant, ['document.view', 'document.delete']);

    expect(fn () => $this->retention->hold($old, 'Claim filed by the employee', $reader))->toThrow(RuntimeException::class, 'cannot place')
        ->and(fn () => $this->retention->hold($old, '', $keeper))->toThrow(RuntimeException::class, 'reason');
    $this->retention->hold($old, 'Claim filed by the employee', $keeper);
    expect($old->fresh()->legal_hold_by)->toBe($keeper->id)
        ->and(AuditEvent::query()->where('action', 'DOCUMENT_LEGAL_HOLD_PLACED')->where('entity_id', (string) $old->id)->value('reason'))->toBe('Claim filed by the employee');

    $result = $this->retention->run();
    expect($result['files_deleted'])->toBe(0)->and($result['held'])->toBe(1)->and($this->retention->preview()[0]['held'])->toBe(1);
    Storage::disk('local')->assertExists($old->path);
    expect($reader->can('delete', $old->fresh()))->toBeFalse()
        ->and(fn () => app(Documents::class)->delete($old->fresh(), 'Tidy up'))->toThrow(RuntimeException::class, 'legal hold');

    $this->retention->release($old->fresh(), 'Claim settled', $keeper);
    expect(AuditEvent::query()->where('action', 'DOCUMENT_LEGAL_HOLD_RELEASED')->where('entity_id', (string) $old->id)->value('reason'))->toBe('Claim settled')
        ->and($this->retention->run()['files_deleted'])->toBe(1);
    Storage::disk('local')->assertMissing($old->path);
});

it('deletes no file while an organisation legal hold covers documents', function () {
    ($this->on)();
    $scan = ($this->type)('PAY_SCAN', ['retention_basis' => 'upload', 'retention_months' => 24, 'retention_action' => 'delete_file']);
    $old = ($this->filedOn)('2024-01-01', $scan);
    app(LegalHolds::class)->place($this->tenant, ['documents'], 'Regulator enquiry (fictional)', null, null, User::factory()->platformAdmin()->create());
    actAsTenant($this->tenant);

    $result = $this->retention->run();
    expect($result['organisation_hold'])->toBeTrue()->and($result['files_deleted'])->toBe(0)->and($old->fresh()->file_deleted_at)->toBeNull();
    Storage::disk('local')->assertExists($old->path);
});

it('lets document type managers set the rules and see what is due, counts only', function () {
    $visa = ($this->type)('VISA_COPY', ['requires_expiry' => true]);
    ($this->filedOn)('2024-01-10', $visa, '2025-01-31', 'secret-visa-scan.pdf');

    Livewire::test(ManageDocumentTypes::class)
        ->callTableAction('edit', $visa, data: ['retention_basis' => 'expiry', 'retention_months' => 12, 'retention_action' => 'archive'])
        ->assertHasNoTableActionErrors();
    expect($visa->fresh()->retentionSummary())->toBe('Archive 12 months after expiry');

    Livewire::test(ManageDocumentTypes::class)->mountAction('retentionPreview')
        ->assertMountedActionModalSee(['Visa_copy', 'Archive 12 months after expiry'])->assertMountedActionModalDontSee(['secret-visa-scan.pdf']);
});
