<?php

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Letters\Models\Letter;
use App\Domain\Letters\Models\LetterSignatory;
use App\Domain\Letters\Models\LetterTemplate;
use App\Domain\Letters\Services\Letters;
use App\Domain\Organisation\Enums\ActiveStatus;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Designation;
use App\Filament\Resources\Letters\LetterResource;
use App\Filament\Resources\Letters\Pages\ListLetters;
use App\Filament\Resources\Letters\Pages\ViewLetter;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';

/*
| Launch closure, journey 3 (2026-12-17): HR generates the default Appointment letter — the starter template every
| organisation gets at provisioning — for a salaried employee from Letters → Generate letter. The letter carries the
| employee's details, the CTC in figures and words and the salary annexure, with no variable left unfilled; it needs
| approval by someone other than the requester; issuing files it in the employee's documents; each step is audited;
| the employee sees and downloads their own issued letter, a colleague never does.
*/

beforeEach(function () {
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local']);
    $this->travelTo('2026-09-21 09:00:00');
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    Filament::getPanel('admin')->boot();
    $this->company = payrollCompany();
    $this->company->update(['name' => 'Acme India', 'legal_name' => 'Acme India Private Limited']);
    $this->employee = salariedEmployee(600000, ['document.own', 'employee.self']);
    $this->employee->person->update(['first_name' => 'Asha', 'last_name' => 'Rao']);
    $this->employee->currentPosition->update([
        'designation_id' => Designation::query()->create(['name' => 'Senior Accountant', 'code' => 'SR-ACC'])->id,
        'department_id' => Department::query()->create(['name' => 'Finance', 'code' => 'FIN', 'company_id' => $this->company->id])->id,
    ]);
    $image = imagecreatetruecolor(120, 40);
    ob_start();
    imagepng($image);
    $path = Letters::directory('signatures').'/sign.png';
    Storage::disk('local')->put($path, (string) ob_get_clean());
    $this->signatory = LetterSignatory::create(['name' => 'Neha Kapoor', 'designation' => 'Head of HR', 'signature_disk' => 'local', 'signature_path' => $path, 'is_default' => true]);
    $this->template = LetterTemplate::query()->where('code', 'APPOINTMENT')->sole();
});

it('generates the default Appointment letter from Generate letter, filled with the employee, the CTC and the annexure', function () {
    expect($this->template->type)->toBe('appointment')->and($this->template->status)->toBe(ActiveStatus::Active)->and($this->template->requires_approval)->toBeTrue();

    Livewire::test(ListLetters::class)
        ->callAction('generate', ['employee_id' => $this->employee->id, 'template_id' => $this->template->id])
        ->assertHasNoActionErrors();

    $letter = Letter::query()->where('employee_id', $this->employee->id)->sole();
    expect($letter->status)->toBe('pending_approval')->and($letter->type)->toBe('appointment')->and((int) $letter->requested_by)->toBe($this->hr->id)
        ->and($letter->subject)->toBe('Appointment letter – Asha Rao')
        ->and((int) $letter->letter_signatory_id)->toBe($this->signatory->id);

    $body = $letter->body;
    expect($body)->toContain('Dear Asha,')
        ->toContain('<strong>Senior Accountant</strong>')
        ->toContain('in the Finance department of Acme India Private Limited')
        ->toContain('<strong>01 Jan 2025</strong>')
        ->toContain('600,000.00')->toContain('Six lakh rupees only')
        ->toContain('Annexure: salary structure')->toContain('<table')->toContain('Basic')->toContain('House rent allowance')->toContain('Cost to company (CTC)')
        ->toContain('Neha Kapoor')->toContain('Head of HR')->toContain('<img')
        ->not->toContain('{{')->not->toContain('}}');

    // The printable page: company header, number and date, the subject, and the verification footer.
    $page = app(Letters::class)->html($letter);
    expect($page)->toStartWith('<!doctype html>')->toContain('<strong>Acme India Private Limited</strong>')->toContain($letter->number)
        ->toContain('21 Sep 2026')->toContain('<h2>Appointment letter – Asha Rao</h2>')->toContain('can be verified against reference '.$letter->number);

    // Two CREATE rows, as every audited model: the field changes, and the named one carrying the template.
    $created = AuditEvent::query()->where('entity_type', Letter::class)->where('entity_id', (string) $letter->id)->where('action', 'CREATE')->get()
        ->filter(fn (AuditEvent $e) => ($e->metadata['template'] ?? null) !== null)->sole();
    expect((int) $created->actor_id)->toBe($this->hr->id)->and($created->metadata['template'])->toBe('APPOINTMENT');
});

it('needs someone else to approve it, files the issued letter in the employee\'s documents, and audits each step', function () {
    $letter = app(Letters::class)->generate($this->template, $this->employee, [], $this->hr);

    expect(fn () => app(Letters::class)->approve($letter, $this->hr))->toThrow(RuntimeException::class, 'cannot approve it')
        ->and(fn () => app(Letters::class)->issue($letter))->toThrow(RuntimeException::class, 'Only an approved letter');
    // The requester is not even offered Approve (hands-on journey 3, 2026-12-17: the button showed and only the service
    // refused); someone else with the permission is.
    Livewire::test(ViewLetter::class, ['record' => $letter->getRouteKey()])->assertActionHidden('approve')->assertActionVisible('reject');

    $approver = tenantUser($this->tenant, ['letter.issue', 'letter.view', 'employee.view']);
    $this->actingAs($approver);
    Livewire::test(ViewLetter::class, ['record' => $letter->getRouteKey()])->assertActionVisible('approve');
    Livewire::test(ViewLetter::class, ['record' => $letter->getRouteKey()])->callAction('approve', ['note' => 'Terms match the offer'])->assertHasNoActionErrors();
    Livewire::test(ViewLetter::class, ['record' => $letter->getRouteKey()])->callAction('issue')->assertHasNoActionErrors();

    $letter->refresh();
    expect($letter->status)->toBe('issued')->and((int) $letter->approved_by)->toBe($approver->id)->and($letter->review_note)->toBe('Terms match the offer');
    $document = EmployeeDocument::query()->findOrFail($letter->document_id);
    expect((int) $document->employee_id)->toBe($this->employee->id)->and($document->type->code)->toBe('LETTER_APPOINTMENT')
        ->and(Storage::disk($document->disk ?? 'local')->get($document->path))->toBe(app(Letters::class)->html($letter));

    // Each step is audited by the person who took it: the request (with the template), the approval, the issue (with the
    // document). The model's own field-change events sit beside these named ones.
    $events = AuditEvent::query()->where('entity_type', Letter::class)->where('entity_id', (string) $letter->id)->orderBy('id')->get()->values();
    $requested = $events->search(fn (AuditEvent $e) => $e->action === AuditAction::Create && ($e->metadata['template'] ?? null) === 'APPOINTMENT');
    $approved = $events->search(fn (AuditEvent $e) => $e->action === AuditAction::Approved);
    $issued = $events->search(fn (AuditEvent $e) => $e->action === AuditAction::Update && ($e->metadata['document_id'] ?? null) === $document->id);
    expect($requested)->toBeInt()->and($approved)->toBeInt()->and($issued)->toBeInt()
        ->and($requested < $approved && $approved < $issued)->toBeTrue()
        ->and((int) $events[$requested]->actor_id)->toBe($this->hr->id)
        ->and((int) $events[$approved]->actor_id)->toBe($approver->id)
        ->and((int) $events[$issued]->actor_id)->toBe($approver->id);

    // The employee sees and downloads their own issued letter (audited); a colleague never sees it.
    $own = $this->employee->user;
    $this->actingAs($own);
    expect(LetterResource::getEloquentQuery()->pluck('id')->all())->toBe([$letter->id]);
    $file = app(Letters::class)->download($letter, $own);
    expect($file['mime'])->toBe('text/html')->and($file['content'])->toContain('Dear Asha,')
        ->and(AuditEvent::query()->where('entity_type', Letter::class)->where('entity_id', (string) $letter->id)->where('action', 'DOWNLOAD')->where('actor_id', $own->id)->exists())->toBeTrue();

    $colleague = salariedEmployee(400000, ['document.own', 'employee.self']);
    $this->actingAs($colleague->user);
    expect(LetterResource::getEloquentQuery()->pluck('id')->all())->toBe([]);
});

it('escapes what the employee record holds, so a name cannot inject markup into the letter', function () {
    $this->employee->person->update(['first_name' => 'Asha<script>alert(1)</script>']);
    $letter = app(Letters::class)->generate($this->template, $this->employee->fresh(), [], $this->hr);

    expect($letter->body)->not->toContain('<script>alert(1)</script>')->toContain('Asha&lt;script&gt;');
});
