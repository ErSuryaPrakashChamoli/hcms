<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Letters\Contracts\LetterSignatureProvider;
use App\Domain\Letters\Models\Letter;
use App\Domain\Letters\Models\LetterSigner;
use App\Domain\Letters\Models\LetterSigningRequest;
use App\Domain\Letters\Models\LetterTemplate;
use App\Domain\Letters\Services\LetterAcceptance;
use App\Domain\Letters\Services\Letters;
use App\Domain\Letters\Services\LetterSigning;
use App\Domain\Letters\Support\ESign\HumiqSignatureDriver;
use App\Domain\Letters\Support\LetterSigningTaskSource;
use App\Filament\Pages\MyHr;
use App\Filament\Pages\SignLetter;
use App\Filament\Resources\Letters\LetterResource;
use App\Filament\Resources\Letters\Pages\ViewLetter;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

require_once __DIR__.'/../../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../../Performance/PerformanceTestHelpers.php';

/*
| Documents and letters — e-signature with the built-in HumIQ e-sign: an issued letter goes to the people who sign for the
| organisation, in order, then to the employee; each signs on their own step with their typed name and consent; the letter's
| hash is checked before every signature; the last signature makes the signed PDF with its evidence certificate as a new
| file. Declines, cancellation, revocation and expiry close a request; only the signer signs, only letter issuers send or
| cancel, and tenants never see each other's requests.
*/

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local', 'humiq.letters.esign.driver' => 'humiq']);
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['letter.issue', 'letter.view', 'employee.view', 'document.view'], ['name' => 'Hema HR']);
    $this->actingAs($this->hr);
    $this->employee = activeEmployee(null, ['document.own', 'employee.self', 'task.view']);
    $this->employeeUser = User::query()->findOrFail($this->employee->user_id);
    $this->director = tenantUser($this->tenant, ['task.view'], ['name' => 'Dana Director']);
    $this->letter = esignIssuedLetter($this->employee, $this->hr);
    $this->signing = app(LetterSigning::class);
});

function esignIssuedLetter(Employee $employee, User $issuer): Letter
{
    $template = LetterTemplate::create(['name' => 'Offer '.Str::random(4), 'code' => 'ESIGN_'.strtoupper(Str::random(5)), 'type' => 'offer', 'format' => LetterTemplate::HTML,
        'subject' => 'Offer for {{ employee.name }}', 'body' => '<p>Dear {{ employee.first_name }}, welcome aboard.</p>', 'requires_approval' => false]);
    $letters = app(Letters::class);

    return $letters->issue($letters->generate($template, $employee, [], $issuer), $issuer);
}

/** @return list<string> the e-sign steps audited on a letter */
function esignAudited(Letter $letter): array
{
    return AuditEvent::query()->withoutGlobalScopes()->where('entity_type', Letter::class)->where('entity_id', (string) $letter->id)->get()
        ->map(fn (AuditEvent $e) => $e->metadata['esign'] ?? null)->filter()->sort()->values()->all();
}

function esignSigner(LetterSigningRequest $request, int $position): LetterSigner
{
    return LetterSigner::query()->where('letter_signing_request_id', $request->id)->where('position', $position)->firstOrFail();
}

it('signs in order, company first and then the employee, and keeps the signed PDF as a new file beside the untouched issued letter', function () {
    expect(app(LetterSignatureProvider::class))->toBeInstanceOf(HumiqSignatureDriver::class)->and($this->signing->available())->toBeTrue();
    $issued = EmployeeDocument::query()->findOrFail($this->letter->document_id);
    $issuedBytes = Storage::disk('local')->get($issued->path);

    $request = $this->signing->start($this->letter, $this->hr, [$this->director->id], true, 7);

    expect($request->status)->toBe('pending')->and($request->driver)->toBe('humiq')
        ->and($request->document_sha256)->toBe(hash('sha256', app(Letters::class)->file($this->letter)['content']))->toBe($issued->sha256)
        ->and($request->expires_at->toDateTimeString())->toBe('2026-09-28 09:00:00')
        ->and($request->signers->map(fn (LetterSigner $s) => [$s->position, $s->kind, $s->user_id])->all())->toBe([[1, 'user', $this->director->id], [2, 'employee', $this->employeeUser->id]]);

    $director = esignSigner($request, 1);
    $employee = esignSigner($request, 2);
    $tasks = app(LetterSigningTaskSource::class);
    expect($tasks->tasksFor($this->director, null))->toHaveCount(1)
        ->and($tasks->tasksFor($this->director, null)->first()->url)->toBe(SignLetter::getUrl(['signer' => $director->id]))
        ->and($tasks->tasksFor($this->employeeUser, $this->employee))->toHaveCount(0)
        // Only the signer whose turn it is signs; the typed name and the consent are required.
        ->and(fn () => $this->signing->sign($employee, $this->employeeUser, $employee->name, true))->toThrow(RuntimeException::class, 'not your turn')
        ->and(fn () => $this->signing->sign($director, $this->director, 'Someone Else', true))->toThrow(RuntimeException::class, 'Type your full name as Dana Director')
        ->and(fn () => $this->signing->sign($director, $this->director, 'Dana Director', false))->toThrow(RuntimeException::class, 'Agree to sign');

    $this->signing->sign($director, $this->director, '  dana   director ', true, '203.0.113.9', 'PestBrowser/1.0');
    expect($director->refresh()->status)->toBe('signed')
        ->and($director->ip)->toBe('203.0.113.9')->and($director->user_agent)->toBe('PestBrowser/1.0')
        ->and($director->consent_version)->toBe(config('humiq.letters.esign.consent_version'))->and($director->consent_text)->toBe(config('humiq.letters.esign.consent'))
        ->and($director->document_sha256)->toBe($request->document_sha256)
        ->and($tasks->tasksFor($this->director, null))->toHaveCount(0)
        ->and($tasks->tasksFor($this->employeeUser, $this->employee))->toHaveCount(1)
        ->and(fn () => $this->signing->sign($director, $this->director, 'Dana Director', true))->toThrow(RuntimeException::class, 'already signed');

    // The employee's signature comes with the one-time code from their e-mail (LetterAcceptanceTest covers the page).
    $employee->forceFill(['otp_verified_at' => now()])->saveQuietly();
    $this->signing->sign($employee, $this->employeeUser, $employee->name, true, '198.51.100.7', 'EmployeePhone/2.0', ['kind' => 'typed', 'disk' => null, 'path' => null]);
    $request->refresh();

    $signedBytes = Storage::disk('local')->get($request->signed_file_path);
    $copy = EmployeeDocument::query()->findOrFail($request->signed_document_id);
    expect($request->status)->toBe('completed')->and($request->open_letter_id)->toBeNull()->and($request->completed_at)->not->toBeNull()
        ->and($request->signed_file_path)->toStartWith("tenants/{$this->tenant->id}/letters/signed/")
        ->and(str_starts_with($signedBytes, '%PDF-'))->toBeTrue()
        ->and($request->signed_sha256)->toBe(hash('sha256', $signedBytes))
        // The employee's copy is a new document of the letter's type, beside (not replacing) the issued one.
        ->and($copy->id)->not->toBe($issued->id)->and($copy->sha256)->toBe($request->signed_sha256)->and($copy->source)->toBe('esign')
        ->and($copy->document_type_id)->toBe($issued->document_type_id)->and($copy->version)->toBe($issued->version + 1)
        ->and($copy->title)->toEndWith('(signed)')
        ->and($issued->refresh()->status)->not->toBe('archived')
        ->and(Storage::disk('local')->get($issued->path))->toBe($issuedBytes)->and($issued->sha256)->toBe($request->document_sha256)
        ->and($this->letter->refresh()->status)->toBe('issued')->and($this->letter->document_id)->toBe($issued->id)
        // The evidence certificate names every signer with their time, IP, browser and consent.
        ->and($request->certificate['document_sha256'])->toBe($request->document_sha256)
        ->and(collect($request->certificate['signers'])->map(fn (array $s) => [$s['name'], $s['role'], $s['ip'], $s['user_agent'], $s['consent_version']])->all())->toBe([
            ['Dana Director', 'For the company', '203.0.113.9', 'PestBrowser/1.0', config('humiq.letters.esign.consent_version')],
            [$employee->name, 'Employee', '198.51.100.7', 'EmployeePhone/2.0', config('humiq.letters.acceptance.consent_version')],
        ])
        ->and(esignAudited($this->letter))->toBe(['completed', 'signed', 'signed', 'started']);

    // The signed copy downloads for the employee and HR, checked against its hash and audited.
    $file = $this->signing->downloadSigned($request, $this->employeeUser);
    expect($file['mime'])->toBe('application/pdf')->and($file['content'])->toContain('/Encrypt')
        ->and($this->signing->downloadSigned($request, $this->hr)['content'])->toBe($signedBytes)
        ->and(fn () => $this->signing->downloadSigned($request, tenantUser($this->tenant, ['task.view'])))->toThrow(RuntimeException::class, 'cannot download');
    Storage::disk('local')->put($request->signed_file_path, $signedBytes.'tampered');
    expect(fn () => $this->signing->downloadSigned($request, $this->hr))->toThrow(RuntimeException::class, 'no longer matches');
});

it('refuses a signature once the letter has changed since it was sent, and records the refusal', function () {
    $request = $this->signing->start($this->letter, $this->hr, [$this->director->id], false);
    DB::table('letters')->where('id', $this->letter->id)->update(['body' => '<p>Dear employee, your salary is halved.</p>']);
    $director = esignSigner($request, 1);

    expect(fn () => $this->signing->sign($director, $this->director, 'Dana Director', true))->toThrow(RuntimeException::class, 'has changed since it was sent')
        ->and($director->refresh()->status)->toBe('pending')
        ->and($request->refresh()->status)->toBe('pending')
        ->and(esignAudited($this->letter))->toBe(['signature_refused', 'started']);
});

it('closes the request when a signer declines, after which the letter can be sent again', function () {
    $request = $this->signing->start($this->letter, $this->hr, [$this->director->id], true);
    $director = esignSigner($request, 1);

    expect(fn () => $this->signing->decline($director, $this->director, 'no'))->toThrow(RuntimeException::class, 'Say why');
    $this->signing->decline($director, $this->director, 'The joining date is wrong');

    expect($request->refresh()->status)->toBe('declined')->and($request->close_reason)->toBe('The joining date is wrong')->and($request->open_letter_id)->toBeNull()
        ->and($director->refresh()->status)->toBe('declined')
        ->and(fn () => $this->signing->sign(esignSigner($request, 2), $this->employeeUser, 'x', true))->toThrow(RuntimeException::class, 'declined')
        ->and(esignAudited($this->letter))->toBe(['declined', 'started']);

    expect($this->signing->start($this->letter, $this->hr, [], true)->status)->toBe('pending');
});

it('allows one open request per issued letter, and only letters that are issued', function () {
    $this->signing->start($this->letter, $this->hr, [$this->director->id], false);
    expect(fn () => $this->signing->start($this->letter, $this->hr, [$this->director->id], false))->toThrow(RuntimeException::class, 'already out for signing')
        ->and(fn () => $this->signing->start($this->letter, $this->hr, [], false))->toThrow(RuntimeException::class, 'Choose who signs')
        ->and(fn () => $this->signing->start($this->letter, $this->hr, [$this->director->id, $this->director->id], false))->toThrow(RuntimeException::class, 'Each person signs once')
        ->and(fn () => $this->signing->start($this->letter, $this->hr, [$this->employeeUser->id], true))->toThrow(RuntimeException::class, 'signs as the employee')
        ->and(fn () => $this->signing->start($this->letter, $this->hr, [$this->director->id], false, 0))->toThrow(RuntimeException::class, 'expire within');

    $template = LetterTemplate::create(['name' => 'Needs approval', 'code' => 'ESIGN_APPROVAL', 'type' => 'offer', 'format' => LetterTemplate::HTML, 'subject' => 'Offer',
        'body' => '<p>Dear {{ employee.first_name }}</p>', 'requires_approval' => true]);
    $draft = app(Letters::class)->generate($template, $this->employee, [], $this->hr);
    expect(fn () => $this->signing->start($draft, $this->hr, [$this->director->id], false))->toThrow(RuntimeException::class, 'Only an issued letter');
});

it('cancels an open request when its letter is revoked, and archives a revoked letter\'s signed copy', function () {
    $open = $this->signing->start($this->letter, $this->hr, [$this->director->id], true);
    app(Letters::class)->revoke($this->letter, $this->hr, 'Issued to the wrong person');

    expect($open->refresh()->status)->toBe('cancelled')->and($open->close_reason)->toBe('Letter revoked: Issued to the wrong person')->and($open->open_letter_id)->toBeNull()
        ->and(fn () => $this->signing->sign(esignSigner($open, 1), $this->director, 'Dana Director', true))->toThrow(RuntimeException::class, 'cancelled')
        ->and(esignAudited($this->letter))->toBe(['cancelled', 'started']);

    $second = esignIssuedLetter($this->employee, $this->hr);
    $signed = $this->signing->start($second, $this->hr, [$this->director->id], false);
    $this->signing->sign(esignSigner($signed, 1), $this->director, 'Dana Director', true);
    $copy = EmployeeDocument::query()->findOrFail($signed->refresh()->signed_document_id);
    expect($copy->status)->not->toBe('archived');

    app(Letters::class)->revoke($second, $this->hr, 'Replaced');
    expect($copy->refresh()->status)->toBe('archived')->and($signed->refresh()->status)->toBe('completed')
        ->and(fn () => $this->signing->downloadSigned($signed, $this->employeeUser))->toThrow(RuntimeException::class, 'cannot download');
});

it('lets only people who issue letters send and cancel e-signing', function () {
    $clerk = tenantUser($this->tenant, ['letter.view']);
    expect(fn () => $this->signing->start($this->letter, $clerk, [$this->director->id], false))->toThrow(RuntimeException::class, 'cannot send letters');

    $request = $this->signing->start($this->letter, $this->hr, [$this->director->id], false);
    expect(fn () => $this->signing->cancel($request, $clerk, 'Not needed'))->toThrow(RuntimeException::class, 'cannot cancel')
        ->and($this->signing->cancel($request, $this->hr, 'Sent by mistake')->status)->toBe('cancelled')
        ->and(fn () => $this->signing->cancel($request->refresh(), $this->hr, 'Again'))->toThrow(RuntimeException::class, 'Only a request waiting');
});

it('expires requests past their expiry, from the hourly command and when someone tries to sign late', function () {
    $scheduled = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'humiq:letters:esign-expire'));
    expect($scheduled)->not->toBeNull();

    $request = $this->signing->start($this->letter, $this->hr, [$this->director->id], false, 3);
    $this->travel(2)->days();
    Artisan::call('humiq:letters:esign-expire', ['--tenant' => $this->tenant->id]);
    expect($request->refresh()->status)->toBe('pending');

    $this->travel(2)->days();
    Artisan::call('humiq:letters:esign-expire', ['--tenant' => $this->tenant->id]);
    Artisan::call('humiq:letters:esign-expire', ['--tenant' => $this->tenant->id]);
    actAsTenant($this->tenant);
    expect($request->refresh()->status)->toBe('expired')->and($request->open_letter_id)->toBeNull()
        ->and(esignAudited($this->letter))->toBe(['expired', 'started']);

    // A request past its expiry that the hourly run has not reached yet expires when someone tries to sign it.
    $late = $this->signing->start($this->letter, $this->hr, [$this->director->id], false, 1);
    $this->travel(25)->hours();
    expect(fn () => $this->signing->sign(esignSigner($late, 1), $this->director, 'Dana Director', true))->toThrow(RuntimeException::class, 'expired')
        ->and($late->refresh()->status)->toBe('expired');
});

it('keeps each signing step to its signer, and every tenant to itself', function () {
    $request = $this->signing->start($this->letter, $this->hr, [$this->director->id], true);
    $director = esignSigner($request, 1);
    $colleague = tenantUser($this->tenant, ['*']);

    expect($this->signing->stepFor($director->id, $this->director)?->id)->toBe($director->id)
        ->and($this->signing->stepFor($director->id, $colleague))->toBeNull()
        ->and(fn () => $this->signing->sign($director, $colleague, 'Dana Director', true))->toThrow(RuntimeException::class, 'not yours to sign');

    $this->actingAs($colleague)->get(SignLetter::getUrl(['signer' => $director->id]))->assertNotFound();

    $other = provisionTenant('Other Org');
    $stranger = tenantUser($other, ['*']);
    actAsTenant($other);
    expect($this->signing->stepFor($director->id, $stranger))->toBeNull()
        ->and(LetterSigningRequest::query()->count())->toBe(0)
        ->and(fn () => $this->signing->sign($director, $stranger, 'Dana Director', true))->toThrow(RuntimeException::class, 'not yours to sign')
        ->and(app(LetterSigningTaskSource::class)->tasksFor($stranger, null))->toHaveCount(0);
    $this->actingAs($stranger)->get(SignLetter::getUrl(['signer' => $director->id]))->assertNotFound();

    actAsTenant($this->tenant);
    expect($director->refresh()->status)->toBe('pending');
});

it('sends for e-signature from the letter page as a wizard, and signs from the signer\'s page and My HR', function () {
    Filament::getPanel('admin')->boot();

    Livewire::test(ViewLetter::class, ['record' => $this->letter->id])
        ->assertActionVisible('esign')->assertActionHidden('esignCancel')->assertActionHidden('esignDownload')
        ->callAction('esign', data: ['signer_ids' => [$this->director->id], 'employee_signs' => true, 'expires_in_days' => 5])
        ->assertNotified('Letter sent');
    $request = LetterSigningRequest::query()->sole();
    expect($request->signers()->count())->toBe(2)->and($request->expires_at->toDateString())->toBe('2026-09-26');

    $this->get(LetterResource::getUrl('view', ['record' => $this->letter]))->assertOk()->assertSee('Waiting for signatures')->assertSee('Dana Director');
    Livewire::test(ViewLetter::class, ['record' => $this->letter->id])->assertActionHidden('esign')->assertActionVisible('esignCancel');

    $director = esignSigner($request, 1);
    $this->actingAs($this->director);
    $this->get(SignLetter::getUrl(['signer' => $director->id]))->assertOk()->assertSee($this->letter->number)->assertSee('Your turn to sign');
    Livewire::withQueryParams(['signer' => $director->id])->test(SignLetter::class)
        ->assertActionVisible('sign')->assertActionVisible('decline')
        ->callAction('sign', data: ['typed_name' => 'Dana Director', 'consent' => true])->assertNotified('Signed')
        ->assertActionHidden('sign');
    expect($director->refresh()->status)->toBe('signed')->and($director->ip)->not->toBeNull();

    $employee = esignSigner($request, 2);
    $this->actingAs($this->employeeUser);
    $this->get(MyHr::getUrl(['tab' => 'documents']))->assertOk()->assertSee('Waiting for your signature');
    Livewire::withQueryParams(['signer' => $employee->id])->test(SignLetter::class)->assertRedirect(LetterAcceptance::link($employee));
    $employee->forceFill(['otp_verified_at' => now()])->saveQuietly();
    $this->signing->sign($employee, $this->employeeUser, $employee->name, true, signature: ['kind' => 'typed', 'disk' => null, 'path' => null]);
    expect($request->refresh()->status)->toBe('completed');

    $this->actingAs($this->hr);
    Livewire::test(ViewLetter::class, ['record' => $this->letter->id])->assertActionVisible('esignDownload')->assertActionHidden('esign')
        ->callAction('esignDownload')->assertFileDownloaded(Str::slug($this->letter->number).'-signed.pdf');
});

it('switches e-signing off with the none driver', function () {
    config(['humiq.letters.esign.driver' => 'none']);

    expect($this->signing->available())->toBeFalse()
        ->and(fn () => $this->signing->start($this->letter, $this->hr, [$this->director->id], false))->toThrow(RuntimeException::class, 'not set up');
    Livewire::test(ViewLetter::class, ['record' => $this->letter->id])->assertActionHidden('esign');
});
