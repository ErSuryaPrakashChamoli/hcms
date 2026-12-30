<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Documents\Events\DocumentExpiring;
use App\Domain\Documents\Models\DocumentType;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Documents\Services\Documents;
use App\Domain\Documents\Services\EmployeeDocumentDownloads;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Organisation\Models\Company;
use App\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Filament\Resources\Employees\RelationManagers\DocumentsRelationManager;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    $this->employee = Employee::factory()->create();
    $this->pan = DocumentType::query()->where('code', 'PAN')->first();
    $this->documents = app(Documents::class);
});

it('stores files privately, versions per type and archives the previous version', function () {
    $v1 = $this->documents->store($this->employee, UploadedFile::fake()->create('pan.pdf', 120, 'application/pdf'), $this->pan, null, null, null, 'Onboarding');
    $v2 = $this->documents->store($this->employee, UploadedFile::fake()->create('pan-new.pdf', 80, 'application/pdf'), $this->pan);

    Storage::disk('local')->assertExists($v1->path);
    expect($v1->path)->toStartWith("tenants/{$this->tenant->id}/employees/{$this->employee->id}/")
        ->and($v1->title)->toBe('PAN card')
        ->and($v1->version)->toBe(1)
        ->and($v2->version)->toBe(2)
        ->and($v1->fresh()->status)->toBe('archived')
        ->and($v2->status)->toBe('pending')
        ->and($v1->auditEvents()->where('action', 'CREATE')->value('reason'))->toBe('Onboarding')
        ->and($v1->auditEvents()->where('action', 'CREATE')->first()->fieldChanges->pluck('field')->all())->not->toContain('path');
});

it('verifies or rejects with a timeline entry', function () {
    $doc = $this->documents->store($this->employee, UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'), $this->pan);

    // Phase 12: the uploader does not verify their own upload; a second person does.
    expect(fn () => $this->documents->review($doc, true, 'Mine'))->toThrow(RuntimeException::class, 'uploaded a document cannot verify it');
    $verifier = tenantUser($this->tenant, ['document.view', 'document.verify']);
    $this->documents->review($doc, true, 'Matches', $verifier);
    expect($doc->fresh()->status)->toBe('verified')
        ->and($doc->fresh()->verified_by)->toBe($verifier->id)
        ->and($this->employee->timelineEntries()->where('category', 'document')->value('title'))->toBe('PAN card verified');

    $other = $this->documents->store($this->employee, UploadedFile::fake()->create('b.pdf', 10, 'application/pdf'), null, 'Random');
    $this->documents->review($other, false, 'Blurry', $verifier);
    expect($other->fresh()->status)->toBe('rejected')->and($other->fresh()->review_note)->toBe('Blurry');
});

it('serves downloads only through valid signed links to authorised users, auditing sensitive access', function () {
    $doc = $this->documents->store($this->employee, UploadedFile::fake()->create('pan.pdf', 10, 'application/pdf'), $this->pan);
    $url = $this->documents->downloadUrl($doc);

    $this->get(route('documents.download', ['document' => $doc]))->assertForbidden();
    $this->get($url)->assertOk()->assertDownload('pan.pdf');

    expect(AuditEvent::query()->where('action', 'DOWNLOAD')->where('entity_type', EmployeeDocument::class)->where('entity_id', (string) $doc->id)->exists())->toBeTrue();

    $this->actingAs(tenantUser($this->tenant, ['employee.view']));
    $this->get($url)->assertForbidden();

    $this->travel(11)->minutes();
    $this->actingAs($this->hr);
    $this->get($url)->assertForbidden();
});

it('shows a PDF or a picture on the page instead of saving it, with the same checks; a Word file is still a download', function () {
    $pdf = $this->documents->store($this->employee, UploadedFile::fake()->createWithContent('pan.pdf', '%PDF-1.4 pan'), $this->pan);
    $picture = $this->documents->store($this->employee, UploadedFile::fake()->image('photo.png'), null, 'Photo');
    $word = $this->documents->store($this->employee, UploadedFile::fake()->create('letter.docx', 10, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'), null, 'Letter');
    $audited = fn (EmployeeDocument $d) => AuditEvent::query()->whereIn('action', ['VIEW', 'DOWNLOAD'])->where('entity_type', EmployeeDocument::class)->where('entity_id', (string) $d->id)->pluck('action')
        ->map(fn ($a) => $a instanceof BackedEnum ? $a->value : $a)->all();

    $shown = $this->get($this->documents->previewUrl($pdf))->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    expect($shown->headers->get('Content-Disposition'))->toStartWith('inline')->and($audited($pdf))->toBe(['VIEW']);
    expect($this->get($this->documents->previewUrl($picture))->assertOk()->assertHeader('Content-Type', 'image/png')->headers->get('Content-Disposition'))->toStartWith('inline');
    $this->get($this->documents->previewUrl($word))->assertOk()->assertDownload('letter.docx');
    expect($audited($word))->toBe(['DOWNLOAD']);

    // The purpose is part of the signature: a preview link cannot be turned into anything else.
    $this->get(str_replace('purpose=preview', 'purpose=other', $this->documents->previewUrl($pdf)))->assertForbidden();
    $this->actingAs(tenantUser($this->tenant, ['employee.view']));
    $this->get($this->documents->previewUrl($pdf))->assertForbidden();
});

it('downloads every current document of an employee as one zip at once, for a reader within their access only', function () {
    $this->documents->store($this->employee, UploadedFile::fake()->createWithContent('old.pdf', '%PDF-1.4 old'), $this->pan);
    $this->documents->store($this->employee, UploadedFile::fake()->createWithContent('new.pdf', '%PDF-1.4 new'), $this->pan);
    $this->documents->store($this->employee, UploadedFile::fake()->createWithContent('degree.pdf', '%PDF-1.4 degree'), null, 'Degree');
    $url = EmployeeDocumentDownloads::allUrl($this->employee);

    $response = $this->get($url)->assertOk()->assertDownload();
    $zip = new ZipArchive;
    $zip->open($response->baseResponse->getFile()->getPathname());
    $names = array_map(fn (int $i) => $zip->getNameIndex($i), range(0, $zip->numFiles - 1));
    $zip->close();
    expect($names)->toEqualCanonicalizing(['PAN card (v2).pdf', 'Degree.pdf'])
        ->and(AuditEvent::query()->where('action', 'DOWNLOAD')->where('metadata->purpose', EmployeeDocumentDownloads::PURPOSE)->count())->toBe(2);

    $this->get(route('employees.documents.all', ['employee' => $this->employee]))->assertForbidden(); // unsigned
    $this->actingAs(tenantUser($this->tenant, ['employee.view']));
    $this->get($url)->assertForbidden();
    $elsewhere = tenantUser($this->tenant, ['employee.view', 'document.view']);
    app(AccessScopes::class)->assign($elsewhere, ['company' => [Company::factory()->create()->id]], 'Elsewhere');
    $this->actingAs($elsewhere->fresh());
    $this->get($url)->assertNotFound();
});

it('opens a document over the page and offers "Download all" on the employee\'s Documents list', function () {
    $list = fn () => Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $this->employee, 'pageClass' => ViewEmployee::class]);
    $list()->assertActionHidden(TestAction::make('downloadAll')->table());
    $doc = $this->documents->store($this->employee, UploadedFile::fake()->createWithContent('pan.pdf', '%PDF-1.4 pan'), $this->pan);

    $list()->mountAction(TestAction::make('viewDocument')->table($doc))->assertMountedActionModalSeeHtml('<iframe')->assertNotDispatched(DocumentsRelationManager::SHOW);
    $list()->callAction(TestAction::make('downloadAll')->table())->assertRedirectContains('/employees/'.$this->employee->id.'/documents/download-all');
});

it('does not audit views of non-sensitive documents', function () {
    $doc = $this->documents->store($this->employee, UploadedFile::fake()->create('cert.pdf', 10, 'application/pdf'), DocumentType::query()->where('code', 'DEGREE')->first());
    $this->get($this->documents->downloadUrl($doc))->assertOk();

    expect(AuditEvent::query()->where('action', 'VIEW')->where('entity_id', (string) $doc->id)->exists())->toBeFalse();
});

it('finds expiring documents and the reminder sweep announces them', function () {
    Event::fake([DocumentExpiring::class]);
    $soon = $this->documents->store($this->employee, UploadedFile::fake()->create('p.pdf', 10, 'application/pdf'), DocumentType::query()->where('code', 'PASSPORT')->first(), null, now()->addDays(10)->toDateString());
    $this->documents->store($this->employee, UploadedFile::fake()->create('q.pdf', 10, 'application/pdf'), DocumentType::query()->where('code', 'DEGREE')->first(), null, now()->addYears(3)->toDateString());

    expect($this->documents->expiringWithin(30)->pluck('id')->all())->toBe([$soon->id]);

    $this->artisan('humiq:lifecycle:reminders', ['--tenant' => $this->tenant->slug])->assertSuccessful();
    Event::assertDispatched(DocumentExpiring::class, fn ($e) => $e->document->id === $soon->id);
});

it('deletes the file with the record', function () {
    $doc = $this->documents->store($this->employee, UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'), null, 'X');
    $path = $doc->path;

    $this->documents->delete($doc, 'Wrong upload');

    Storage::disk('local')->assertMissing($path);
    expect(EmployeeDocument::query()->find($doc->id))->toBeNull();
});
