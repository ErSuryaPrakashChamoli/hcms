<?php

use App\Domain\Analytics\Services\DatasetRegistry;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Documents\Models\DocumentType;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Documents\Scopes\RestrictedDocumentScope;
use App\Domain\Documents\Services\DocumentAccess;
use App\Domain\Documents\Services\DocumentRules;
use App\Domain\Documents\Services\Documents;
use App\Domain\Documents\Services\EmployeeDocumentDownloads;
use App\Domain\Experience\Services\CommandSearch;
use App\Domain\Experience\Services\Employee360Folders;
use App\Domain\Identity\Models\User;
use App\Domain\Integration\Services\ApiKeys;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Notifications\Models\NotificationRule;
use App\Domain\Notifications\Models\NotificationTemplate;
use App\Filament\Pages\MyHr;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Filament\Resources\Employees\RelationManagers\DocumentsRelationManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Performance/PerformanceTestHelpers.php';

/*
 | Documents governance (capability matrix row G): a document type can be restricted to the roles allowed to see its
 | documents. Outside that set a document of the type is never listed, counted, searched, zipped, served or returned by
 | the API, and a direct attempt on it is refused and audited. The employee follows "Employee can view" (on by default).
 */

/** @return list<string> the file names inside a zip's bytes */
function docGovZipNames(string $bytes): array
{
    $path = tempnam(sys_get_temp_dir(), 'docgov');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive;
    $zip->open($path);
    $names = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i))->sort()->values()->all();
    $zip->close();
    @unlink($path);

    return $names;
}

/** @return list<string> the titles of the Documents group of a command search */
function docGovSearch(User $user, string $q): array
{
    $group = collect(app(CommandSearch::class)->search($user, $q))->firstWhere('key', 'documents');

    return collect($group['items'] ?? [])->pluck('title')->all();
}

beforeEach(function () {
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local']);
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    // The Tenant Super Admin and an HR reader are outside the restricted types' roles; occupational health is inside.
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->outsider = tenantUser($this->tenant, ['document.view', 'employee.view']);
    $this->health = tenantUser($this->tenant, ['document.view', 'employee.view', 'document.legal_hold']);
    $this->actingAs($this->hr);
    $this->employee = activeEmployee(null, ['document.own', 'employee.self', 'task.view']);
    $role = $this->health->roles()->firstOrFail();
    $this->medical = DocumentType::query()->create(['name' => 'Occupational health record', 'code' => 'MED_FIT', 'category' => 'medical', 'status' => 'active',
        'access_restricted' => true, 'access_role_ids' => [(string) $role->id]]);
    $this->disciplinary = DocumentType::query()->create(['name' => 'Disciplinary record', 'code' => 'DISCIPLINE', 'category' => 'company', 'status' => 'active',
        'access_restricted' => true, 'access_role_ids' => [$role->id], 'employee_can_view' => false]);
    $pdf = fn (string $name) => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n%governance\n");
    // Filed by the Tenant Super Admin, who cannot see them afterwards.
    $this->fit = app(Documents::class)->store($this->employee, $pdf('fitness.pdf'), $this->medical, 'Fitness 2026');
    $this->warning = app(Documents::class)->store($this->employee, $pdf('warning.pdf'), $this->disciplinary, 'Written warning');
    $this->pan = app(Documents::class)->store($this->employee, $pdf('pan.pdf'), DocumentType::query()->where('code', 'PAN')->firstOrFail());
});

it('stores the restricted type\'s roles and refuses a restricted type without one', function () {
    expect($this->medical->fresh()->access_role_ids)->toBe([$this->health->roles()->value('roles.id')])
        ->and(fn () => DocumentType::query()->create(['name' => 'BGV report', 'code' => 'BGV_REPORT', 'category' => 'other', 'status' => 'active', 'access_restricted' => true, 'access_role_ids' => []]))
        ->toThrow(RuntimeException::class, 'at least one role')
        ->and(fn () => $this->medical->update(['access_role_ids' => [999999]]))->toThrow(RuntimeException::class, 'at least one role');

    $this->pan->type->update(['access_role_ids' => [1]]);
    expect($this->pan->type->fresh()->access_role_ids)->toBeNull();
    // The change is in the type's audit trail.
    expect($this->medical->auditEvents()->where('action', 'CREATE')->first()->fieldChanges->pluck('field')->all())->toContain('access_restricted', 'access_role_ids');
});

it('files every version also when the uploader may not see the type, and keeps the joining checks whole', function () {
    $v2 = app(Documents::class)->store($this->employee, UploadedFile::fake()->createWithContent('fitness-2.pdf', "%PDF-1.4\n%v2\n"), $this->medical, 'Fitness 2027');

    expect($v2->version)->toBe(2)
        ->and(EmployeeDocument::query()->withoutGlobalScope(RestrictedDocumentScope::class)->find($this->fit->id)->status)->toBe('archived');
    // Business rules see every document: the type is on file even for someone who may not see it.
    $this->medical->update(['mandatory_for_employee' => true]);
    $this->actingAs($this->outsider);
    expect(app(DocumentRules::class)->missing($this->employee)->pluck('code')->all())->not->toContain('MED_FIT');
});

it('leaves restricted documents out of the documents list, the counts and the reports for readers outside the roles', function () {
    foreach ([$this->outsider, $this->hr] as $reader) {
        $this->actingAs($reader);
        Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $this->employee, 'pageClass' => ViewEmployee::class])
            ->assertCanSeeTableRecords([$this->pan])->assertCanNotSeeTableRecords([$this->fit, $this->warning])
            ->assertDontSee('Fitness 2026')->assertDontSee('Written warning');
        expect(EmployeeDocument::query()->pluck('id')->all())->toBe([$this->pan->id])
            ->and(EmployeeDocument::query()->where('status', 'pending')->count())->toBe(1)
            ->and(app(DatasetRegistry::class)->get('employee_documents')->query()->pluck('employee_documents.id')->all())->toBe([$this->pan->id])
            ->and($reader->can('view', $this->fit))->toBeFalse()
            ->and($reader->can('verify', $this->fit))->toBeFalse()
            ->and($reader->can('delete', $this->fit))->toBeFalse();
    }

    $this->actingAs($this->health);
    Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $this->employee, 'pageClass' => ViewEmployee::class])
        ->assertCanSeeTableRecords([$this->pan, $this->fit, $this->warning]);
    expect(EmployeeDocument::query()->count())->toBe(3)->and($this->health->can('view', $this->fit))->toBeTrue();
});

it('shows neither the restricted documents nor their types on the Employee 360 of a reader outside the roles', function () {
    $this->actingAs($this->outsider);
    $folder = app(Employee360Folders::class)->documents($this->outsider, $this->employee);
    $types = collect($folder['categories'])->flatMap(fn (array $c) => $c['types']);
    expect($folder['summary']['documents'])->toBe(1)
        ->and($types->flatMap(fn (array $t) => array_column($t['documents'], 'title'))->all())->toBe(['PAN card'])
        ->and($types->pluck('name')->all())->not->toContain('Occupational health record')->not->toContain('Disciplinary record');
    Livewire::test(ViewEmployee::class, ['record' => $this->employee->id])
        ->mountAction('documents360')->assertMountedActionModalSee(['PAN card'])->assertMountedActionModalDontSee(['Fitness 2026', 'Written warning', 'Occupational health record']);
    $this->get(EmployeeResource::getUrl('view', ['record' => $this->employee]))->assertOk()->assertDontSee('Fitness 2026')->assertDontSee('Written warning');

    $this->actingAs($this->health);
    $folder = app(Employee360Folders::class)->documents($this->health, $this->employee);
    expect($folder['summary']['documents'])->toBe(3);
});

it('shows the employee their own restricted document unless the type is hidden from employees', function () {
    $user = $this->employee->user;
    $this->actingAs($user);

    $this->get(MyHr::getUrl(['tab' => 'documents']))->assertOk()->assertSee('Fitness 2026')->assertDontSee('Written warning');
    expect(EmployeeDocument::query()->pluck('id')->sort()->values()->all())->toBe(collect([$this->fit->id, $this->pan->id])->sort()->values()->all())
        ->and($user->can('view', $this->fit))->toBeTrue()
        ->and($user->can('view', $this->warning))->toBeFalse();
    $own = app(Employee360Folders::class)->documents($user, $this->employee);
    expect(collect($own['categories'])->flatMap(fn (array $c) => collect($c['types'])->flatMap(fn (array $t) => array_column($t['documents'], 'title')))->sort()->values()->all())
        ->toBe(['Fitness 2026', 'PAN card']);
});

it('refuses and audits a signed link to a restricted document outside its roles, and serves it inside them', function () {
    $url = app(Documents::class)->downloadUrl($this->fit);

    $this->actingAs($this->outsider);
    $this->get($url)->assertForbidden();
    $denied = AuditEvent::query()->where('action', 'DOCUMENT_ACCESS_DENIED')->where('entity_id', (string) $this->fit->id)->sole();
    expect($denied->actor_id)->toBe($this->outsider->id)->and($denied->module)->toBe('documents')->and($denied->metadata['purpose'])->toBe('download')
        ->and(AuditEvent::query()->where('action', 'DOWNLOAD')->where('entity_id', (string) $this->fit->id)->exists())->toBeFalse();

    $this->actingAs($this->hr);
    $this->get(URL::temporarySignedRoute('documents.download', now()->addMinutes(10), ['document' => $this->fit->id, 'purpose' => 'preview']))->assertForbidden();
    expect(AuditEvent::query()->where('action', 'DOCUMENT_ACCESS_DENIED')->where('entity_id', (string) $this->fit->id)->where('actor_id', $this->hr->id)->value('metadata')['purpose'])->toBe('preview');

    $this->actingAs($this->health);
    $this->get($url)->assertOk()->assertDownload('fitness.pdf');
    expect(AuditEvent::query()->where('action', 'DOWNLOAD')->where('entity_id', (string) $this->fit->id)->where('actor_id', $this->health->id)->exists())->toBeTrue();

    // The employee: their own medical certificate, never the disciplinary record kept from employees.
    $this->actingAs($this->employee->user);
    $this->get($url)->assertOk();
    $this->get(app(Documents::class)->downloadUrl($this->warning))->assertForbidden();
    expect(AuditEvent::query()->where('action', 'DOCUMENT_ACCESS_DENIED')->where('entity_id', (string) $this->warning->id)->where('actor_id', $this->employee->user->id)->exists())->toBeTrue();

    // A platform operator who entered the organisation holds none of its roles.
    expect(app(DocumentAccess::class)->allows(platformAdmin(), $this->fit))->toBeFalse();
});

it('never puts a restricted document in a zip outside its roles, and audits an attempt to', function () {
    $this->actingAs($this->outsider);
    $download = app(EmployeeDocumentDownloads::class)->request($this->outsider, $this->employee);
    expect($download->total)->toBe(1);
    $download->refresh();
    expect($download->status)->toBe('ready')->and($download->included)->toBe(1)
        ->and(docGovZipNames(app(EmployeeDocumentDownloads::class)->fetch($download, $this->outsider)['content']))->toBe(['PAN card.pdf']);

    // Handed the restricted documents directly: nothing goes in, and each attempt is audited.
    $all = EmployeeDocument::query()->withoutGlobalScope(RestrictedDocumentScope::class)->whereKey([$this->fit->id, $this->warning->id])->get();
    expect(app(Documents::class)->bundle($this->outsider, $this->employee, $all))->toBeNull()
        ->and(AuditEvent::query()->where('action', 'DOCUMENT_ACCESS_DENIED')->where('actor_id', $this->outsider->id)->pluck('entity_id')->sort()->values()->all())
        ->toBe(collect([$this->fit->id, $this->warning->id])->map(fn ($id) => (string) $id)->sort()->values()->all());

    // The employee's own "Download all": their medical certificate, never the record kept from employees.
    $this->actingAs($this->employee->user);
    $response = $this->get(route('me.documents.zip'))->assertOk();
    expect(docGovZipNames((string) file_get_contents($response->baseResponse->getFile()->getPathname())))->toBe(['Fitness 2026.pdf', 'PAN card.pdf']);
});

it('finds restricted documents in search only for their roles and their own employee', function () {
    $this->actingAs($this->outsider);
    expect(docGovSearch($this->outsider, 'Fitness'))->toBe([])->and(docGovSearch($this->outsider, 'Written'))->toBe([]);
    $this->actingAs($this->hr);
    expect(docGovSearch($this->hr, 'Fitness'))->toBe([]);
    $this->actingAs($this->health);
    expect(docGovSearch($this->health, 'Fitness'))->toBe(['Fitness 2026'])->and(docGovSearch($this->health, 'Written'))->toBe(['Written warning']);
    $this->actingAs($this->employee->user);
    expect(docGovSearch($this->employee->user, 'Fitness'))->toBe(['Fitness 2026'])->and(docGovSearch($this->employee->user, 'Written'))->toBe([]);
});

it('never returns a restricted document through the read API', function () {
    $key = app(ApiKeys::class)->issue('reader', ['documents.read', 'employees.read'])['plaintext'];
    actAsTenant(null);
    auth()->logout();

    $data = $this->withHeader('X-Api-Key', $key)->getJson('/api/v1/documents')->assertOk()->json('data');
    expect(collect($data)->pluck('id')->all())->toBe([$this->pan->id])
        ->and(json_encode($data))->not->toContain('Fitness 2026')->not->toContain('Written warning');
});

it('tells only the people a restricted document is open to when a notification rule names others', function () {
    $template = NotificationTemplate::create(['key' => 'doc', 'name' => 'Document', 'subject' => '{{ document.title }} for {{ employee.name }}', 'body' => 'x']);
    foreach (['document.uploaded', 'document.rejected'] as $event) {
        NotificationRule::create(['name' => $event, 'event' => $event, 'channels' => ['in_app'], 'notification_template_id' => $template->id,
            'audience' => [['type' => 'user', 'user_id' => $this->outsider->id], ['type' => 'user', 'user_id' => $this->health->id]]]);
    }
    $told = fn (string $event) => NotificationDelivery::query()->where('event', $event)->pluck('user_id')->sort()->values()->all();

    $exam = app(Documents::class)->store($this->employee, UploadedFile::fake()->createWithContent('exam.pdf', "%PDF-1.4\n%exam\n"), $this->medical, 'Eye test');
    app(Documents::class)->store($this->employee, UploadedFile::fake()->createWithContent('pan-2.pdf', "%PDF-1.4\n%pan2\n"), $this->pan->type, 'PAN card');
    expect(NotificationDelivery::query()->where('event', 'document.uploaded')->where('user_id', $this->outsider->id)->pluck('subject')->all())
        ->toBe(['PAN card for '.$this->employee->person->display_name])
        ->and(NotificationDelivery::query()->where('event', 'document.uploaded')->where('user_id', $this->health->id)->count())->toBe(2);

    $this->actingAs($this->health);
    app(Documents::class)->review($exam, false, 'Unreadable');
    expect($told('document.rejected'))->toBe([$this->health->id]);
});
