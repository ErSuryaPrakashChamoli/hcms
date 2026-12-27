<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Documents\Services\Documents;
use App\Domain\Employment\Models\Employee;
use App\Domain\Experience\BulkOperations\SendLettersOperation;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Letters\Models\Letter;
use App\Domain\Letters\Models\LetterSignatory;
use App\Domain\Letters\Models\LetterSigner;
use App\Domain\Letters\Models\LetterSigningRequest;
use App\Domain\Letters\Models\LetterTemplate;
use App\Domain\Letters\Notifications\LetterCodeMail;
use App\Domain\Letters\Services\AppointmentAcceptance;
use App\Domain\Letters\Services\LetterAcceptance;
use App\Domain\Letters\Services\LetterAuthority;
use App\Domain\Letters\Services\Letters;
use App\Domain\Letters\Services\LetterSigning;
use App\Domain\Letters\Services\SignedLetterPdf;
use App\Domain\Letters\Support\LetterRefusalTaskSource;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Filament\Pages\SignLetter;
use App\Filament\Resources\Letters\LetterResource;
use App\Filament\Resources\Letters\Pages\ViewLetter;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

require_once __DIR__.'/../../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../../Performance/PerformanceTestHelpers.php';

/*
| Letters sent to employees (owner, 2026-12-27): the letter comes by e-mail; the employee reads it, agrees, signs and enters
| the one-time code from the same e-mail; their signed copy opens with a password and HR keeps the signed copy. Only an
| appointment letter can be declined: access goes at once, HR gets a red alert, and only HR gives access back — after which
| the letter must still be accepted before anything else opens.
*/

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    Storage::fake('local');
    Notification::fake([LetterCodeMail::class]);
    config(['humiq.documents.disk' => 'local', 'humiq.letters.esign.driver' => 'humiq']);
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['letter.issue', 'letter.view', 'employee.view', 'document.view', 'task.view'], ['name' => 'Hema HR']);
    $this->actingAs($this->hr);
    $this->employee = activeEmployee(null, ['document.own', 'employee.self', 'task.view']);
    $this->user = User::query()->findOrFail($this->employee->user_id);
    $this->signing = app(LetterSigning::class);
});

function acceptanceLetter(Employee $employee, User $issuer, string $type, bool $issue = true): Letter
{
    $template = LetterTemplate::create(['name' => $type.' '.Str::random(4), 'code' => 'ACC_'.strtoupper(Str::random(6)), 'type' => $type, 'format' => LetterTemplate::HTML,
        'subject' => 'Letter for {{ employee.name }}', 'body' => '<p>Dear {{ employee.first_name }}, these are the terms.</p>', 'requires_approval' => false]);
    $letter = app(Letters::class)->generate($template, $employee, [], $issuer);

    return $issue ? app(Letters::class)->issue($letter, $issuer) : $letter;
}

function employeeStepOf(LetterSigningRequest $request): LetterSigner
{
    return LetterSigner::query()->where('letter_signing_request_id', $request->id)->where('kind', LetterSigner::EMPLOYEE)->sole();
}

/** A signature somebody drew, as the page sends it. */
function drawnSignature(bool $blank = false): string
{
    $image = imagecreatetruecolor(600, 170);
    imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
    if (! $blank) {
        imagesetthickness($image, 5);
        imageline($image, 40, 140, 300, 30, imagecolorallocate($image, 20, 33, 61));
        imageline($image, 300, 30, 540, 120, imagecolorallocate($image, 20, 33, 61));
    }
    ob_start();
    imagepng($image);

    return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
}

/** The browser of the employee opening their e-mail: signed out, no tenant bound. */
function asLinkVisitor(): void
{
    auth()->logout();
    app('auth')->forgetGuards();
    actAsTenant(null);
}

/** Asks for a code on the letter's page and returns the one that was e-mailed. */
function requestCode($test, string $link): string
{
    $test->travel(31)->seconds();
    $test->postJson($link, ['do' => 'code'])->assertOk();
    $code = null;
    Notification::assertSentOnDemand(LetterCodeMail::class, function (LetterCodeMail $mail, array $channels, object $to) use (&$code) {
        preg_match('/\*\*(\d{6})\*\*/', implode(' ', $mail->toMail($to)->introLines), $m);
        $code = $m[1];

        return true;
    });

    return $code;
}

it('sends a letter by e-mail, takes consent, signature and one-time code, and keeps the signed copy for both sides', function () {
    $letter = acceptanceLetter($this->employee, $this->hr, 'increment', issue: false);
    $request = $this->signing->send($letter, $this->hr);
    $step = employeeStepOf($request);
    $link = LetterAcceptance::link($step);

    // The approved letter was issued on the way; the link is only in the e-mail, never on the delivery log.
    $delivery = NotificationDelivery::query()->where('event', LetterSigner::MAIL_LINK)->sole();
    $mail = collect(Mail::mailer()->getSymfonyTransport()->messages())->last()->getOriginalMessage();
    expect($letter->refresh()->status)->toBe('issued')->and($request->acceptance_required)->toBeFalse()
        ->and($step->email)->toBe($this->user->email)->and($delivery->recipient)->toBe($this->user->email)->and($delivery->status)->toBe('sent')
        ->and($delivery->body)->not->toContain('/letters/for/')
        ->and(html_entity_decode($mail->getHtmlBody()))->toContain(parse_url($link, PHP_URL_PATH))
        // Only through the link: a signature needs the code.
        ->and(fn () => $this->signing->sign($step, $this->user, $step->name, true))->toThrow(RuntimeException::class, 'code sent to your e-mail');

    asLinkVisitor();
    $this->get($link)->assertOk()->assertSee('these are the terms')->assertSee('I have read and understood')->assertDontSee('I do not accept');
    $this->get(str_replace('signature=', 'signature=0', $link))->assertForbidden();

    $code = requestCode($this, $link);
    $answer = ['do' => 'accept', 'name' => $step->name, 'consent' => true, 'signature_kind' => 'drawn', 'signature' => drawnSignature(), 'code' => $code];
    $this->postJson($link, ['consent' => false] + $answer)->assertStatus(422)->assertJsonPath('message', 'Confirm that you have read and understood the letter.');
    $this->postJson($link, ['name' => 'Somebody Else'] + $answer)->assertStatus(422);
    $this->postJson($link, ['signature' => drawnSignature(blank: true)] + $answer)->assertStatus(422)->assertJsonPath('message', 'Sign the letter first.');
    $this->postJson($link, ['signature' => 'data:image/png;base64,'.base64_encode('<svg onload=alert(1)>')] + $answer)->assertStatus(422);
    $this->postJson($link, ['code' => $code === '000000' ? '111111' : '000000'] + $answer)->assertStatus(422)->assertJsonPath('message', 'That code is not right. 4 tries left.');
    $this->postJson($link, ['do' => 'decline', 'reason' => 'I do not like it', 'code' => $code])->assertStatus(422)->assertJsonPath('message', 'This letter cannot be declined.');
    $this->postJson($link, $answer)->assertOk()->assertJsonPath('done', 'completed');
    $this->postJson($link, $answer)->assertStatus(422);

    actAsTenant($this->tenant);
    $request->refresh();
    $step->refresh();
    $signed = Storage::disk('local')->get($request->signed_file_path);
    expect($step->signature_kind)->toBe('drawn')->and($step->signature_path)->toStartWith("tenants/{$this->tenant->id}/letters/")->and($step->otp_verified_at)->not->toBeNull()
        ->and($step->otp_hash)->toBeNull()->and($step->consent_text)->toBe(config('humiq.letters.acceptance.consent'))
        ->and($signed)->toStartWith('%PDF-')->and($signed)->not->toContain('/Encrypt')
        ->and($request->certificate['signers'][0]['signature'])->toBe('Drawn by the signer')->and($request->certificate['signers'][0]['code_verified_at'])->not->toBeNull();
    $actors = AuditEvent::query()->withoutGlobalScopes()->where('entity_type', Letter::class)->where('entity_id', (string) $letter->id)->get()->filter(fn ($e) => ($e->metadata['esign'] ?? null) === 'signed');
    expect($actors->pluck('actor_id')->map(fn ($id) => (int) $id)->all())->toBe([$this->user->id]);

    // HR has the file as signed; the employee's opens with their password: by e-mail, from the link and in their documents.
    expect($this->signing->downloadSigned($request, $this->hr)['content'])->toBe($signed)
        ->and($this->signing->downloadSigned($request, $this->user)['content'])->toContain('/Encrypt');
    $copyMail = collect(Mail::mailer()->getSymfonyTransport()->messages())->last()->getOriginalMessage();
    expect($copyMail->getAttachments())->toHaveCount(1)->and($copyMail->getAttachments()[0]->getBody())->toContain('/Encrypt')
        ->and($copyMail->getHtmlBody())->toContain('It opens with a password')->not->toContain(SignedLetterPdf::passwordFor($this->employee->id));
    $document = EmployeeDocument::query()->findOrFail($request->signed_document_id);
    $url = app(Documents::class)->downloadUrl($document);
    expect($this->actingAs($this->user)->get($url)->assertOk()->streamedContent())->toContain('/Encrypt')
        ->and($this->actingAs($this->hr)->get($url)->assertOk()->streamedContent())->toBe($signed);

    asLinkVisitor();
    $this->get($link)->assertOk()->assertSee('Download signed copy')->assertDontSee('these are the terms');
    expect($this->get(LetterAcceptance::link($step, 'copy'))->assertOk()->getContent())->toContain('/Encrypt');

    // Signed once by the employee: it is not sent to them again.
    actAsTenant($this->tenant);
    $this->actingAs($this->hr);
    expect(fn () => $this->signing->send($letter->fresh(), $this->hr))->toThrow(RuntimeException::class, 'already signed');
});

it('sends every type of letter, to someone without a sign-in too, and only an appointment letter can be declined', function () {
    $this->employee->forceFill(['user_id' => null])->save();
    $this->employee->person->forceFill(['personal_email' => 'left@example.org'])->save();
    $this->employee->forceFill(['work_email' => null])->save();
    expect(fn () => $this->signing->send(acceptanceLetter($this->employee, $this->hr, 'relieving'), $this->hr))->toThrow(RuntimeException::class, 'sensitive personal data');
    $hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($hr);

    $links = [];
    foreach (array_diff(array_keys(config('humiq.letters.types')), ['fnf_statement']) as $type) {
        $step = employeeStepOf($this->signing->send(acceptanceLetter($this->employee, $hr, $type), $hr));
        expect($step->email)->toBe('left@example.org')->and($step->user_id)->toBeNull();
        $links[$type] = LetterAcceptance::link($step);
    }
    asLinkVisitor();
    foreach ($links as $type => $link) {
        $page = $this->get($link)->assertOk();
        $type === 'appointment' ? $page->assertSee('I do not accept') : $page->assertDontSee('I do not accept');
    }
    $code = requestCode($this, $links['relieving']);
    actAsTenant($this->tenant);
    $name = $this->employee->person->full_name;
    actAsTenant(null);
    $this->postJson($links['relieving'], ['do' => 'accept', 'name' => $name, 'consent' => true, 'signature_kind' => 'typed', 'code' => $code])->assertOk()->assertJsonPath('done', 'completed');
});

it('limits the one-time code: five tries, ten minutes, one at a time', function () {
    $step = employeeStepOf($this->signing->send(acceptanceLetter($this->employee, $this->hr, 'offer'), $this->hr));
    $link = LetterAcceptance::link($step);
    asLinkVisitor();
    $answer = fn (string $code) => ['do' => 'accept', 'name' => $step->name, 'consent' => true, 'signature_kind' => 'typed', 'code' => $code];

    $code = requestCode($this, $link);
    $this->postJson($link, ['do' => 'code'])->assertStatus(422);
    $wrong = $code === '000000' ? '111111' : '000000';
    foreach (range(1, 5) as $i) {
        $this->postJson($link, $answer($wrong))->assertStatus(422);
    }
    $this->postJson($link, $answer($code))->assertStatus(422)->assertJsonPath('message', 'Too many wrong codes. Ask for a new one.');

    $code = requestCode($this, $link);
    $this->travel(11)->minutes();
    $this->postJson($link, $answer($code))->assertStatus(422)->assertJsonPath('message', 'Ask for a new code.');
});

it('takes access away when an appointment letter is not accepted, alerts HR, and holds the employee to the letter after HR gives it back', function () {
    $letter = acceptanceLetter($this->employee, $this->hr, 'appointment');
    // Nothing is held before the letter is sent; from then on nothing else opens.
    $this->actingAs($this->user)->get('/admin/my-hr')->assertOk();
    $request = $this->signing->send($letter, $this->hr);
    $step = employeeStepOf($request);
    $link = LetterAcceptance::link($step);
    $this->actingAs($this->user)->get('/admin/my-hr')->assertRedirect(route('letters.accept-first'));
    $this->get(route('me.documents.zip'))->assertRedirect(route('letters.accept-first'));
    $this->get(route('letters.accept-first'))->assertOk()->assertSee('Accept your appointment letter to continue')->assertSee($link);
    $this->actingAs($this->hr)->get(route('letters.accept-first'))->assertRedirect('/admin');

    asLinkVisitor();
    $this->get($link)->assertOk()->assertSee('I do not accept')->assertSee('and I accept them');
    $code = requestCode($this, $link);
    $this->postJson($link, ['do' => 'decline', 'reason' => 'x', 'code' => $code])->assertStatus(422);
    $this->postJson($link, ['do' => 'decline', 'reason' => 'The notice period is too long', 'code' => $code])->assertOk()->assertJsonPath('done', 'declined');
    $this->get($link)->assertOk()->assertSee('You did not accept this letter');

    actAsTenant($this->tenant);
    $request->refresh();
    $user = $this->user->fresh();
    $alerts = NotificationDelivery::query()->where('event', 'letter.not_accepted')->where('user_id', $this->hr->id)->get();
    expect($request->accessIsWithdrawn())->toBeTrue()->and($request->access_status_before)->toBe('active')
        ->and($user->status)->toBe(UserStatus::Suspended)->and($user->session_epoch)->toBeGreaterThan((int) $this->user->session_epoch)
        ->and($alerts->pluck('channel')->sort()->values()->all())->toBe(['email', 'in_app'])
        ->and($alerts->first()->subject)->toStartWith('RED ALERT')->and($alerts->first()->body)->toContain('The notice period is too long')
        ->and(app(LetterRefusalTaskSource::class)->tasksFor($this->hr, null))->toHaveCount(1)
        ->and(app(LetterRefusalTaskSource::class)->tasksFor($user, $this->employee))->toHaveCount(0);
    $this->actingAs($user)->get('/admin/my-hr')->assertRedirect('/admin/login');
    $this->actingAs($this->hr)->get(LetterResource::getUrl('index'))->assertOk()->assertSee('Appointment letter not accepted')->assertSee('The notice period is too long');

    // Turning the sign-in on some other way does not open anything.
    $user->forceFill(['status' => UserStatus::Active])->save();
    $this->actingAs($user->fresh())->get('/admin/my-hr')->assertRedirect(route('letters.accept-first'));
    $this->get(route('letters.accept-first'))->assertOk()->assertSee('Ask HR to send');
    $user->forceFill(['status' => UserStatus::Suspended])->save();

    // Only HR gives it back, with a reason; the letter goes out again and is accepted first.
    expect(fn () => app(AppointmentAcceptance::class)->restore($request, tenantUser($this->tenant, ['letter.view']), 'Agreed'))->toThrow(RuntimeException::class, 'cannot give this access back');
    $this->actingAs($this->hr);
    Filament::getPanel('admin')->boot();
    Livewire::test(ViewLetter::class, ['record' => $letter->id])->assertActionVisible('restoreAccess')->assertActionHidden('esign')
        ->callAction('restoreAccess', data: ['reason' => 'Notice period explained'])->assertNotified('Access given back')->assertActionHidden('restoreAccess');
    $again = LetterSigningRequest::query()->latest('id')->first();
    expect($again->id)->not->toBe($request->id)->and($again->isOpen())->toBeTrue()->and($user->fresh()->status)->toBe(UserStatus::Active)
        ->and(app(AppointmentAcceptance::class)->unresolved($this->hr))->toHaveCount(0);
    $this->actingAs($user->fresh())->get('/admin/my-hr')->assertRedirect(route('letters.accept-first'));

    $newLink = LetterAcceptance::link(employeeStepOf($again));
    asLinkVisitor();
    $code = requestCode($this, $newLink);
    $this->postJson($newLink, ['do' => 'accept', 'name' => $step->name, 'consent' => true, 'signature_kind' => 'typed', 'code' => $code])->assertOk();
    actAsTenant($this->tenant);
    $this->actingAs($user->fresh())->get('/admin/my-hr')->assertOk();
});

it('sends a new appointment letter to the sign-in e-mail of somebody whose access is off, and gives the access back', function () {
    $this->employee->forceFill(['work_email' => null])->save();
    $this->employee->person->forceFill(['personal_email' => null])->save();
    $first = acceptanceLetter($this->employee, $this->hr, 'appointment');
    $request = $this->signing->send($first, $this->hr);
    $link = LetterAcceptance::link(employeeStepOf($request));
    asLinkVisitor();
    $code = requestCode($this, $link);
    $this->postJson($link, ['do' => 'decline', 'reason' => 'The pay is not as agreed', 'code' => $code])->assertOk();
    actAsTenant($this->tenant);
    $this->actingAs($this->hr);
    expect($this->user->fresh()->status)->toBe(UserStatus::Suspended);

    app(Letters::class)->revoke($first, $this->hr, 'Pay corrected');
    expect(fn () => app(AppointmentAcceptance::class)->restore($request->fresh(), $this->hr, 'Pay corrected'))->toThrow(RuntimeException::class, 'Send the new appointment letter first.');
    $new = $this->signing->send(acceptanceLetter($this->employee, $this->hr, 'appointment'), $this->hr);
    expect(employeeStepOf($new)->email)->toBe($this->user->email);
    app(AppointmentAcceptance::class)->restore($request->fresh(), $this->hr, 'Pay corrected');
    expect($this->user->fresh()->status)->toBe(UserStatus::Active)->and(LetterSigningRequest::query()->count())->toBe(2)
        ->and(app(AppointmentAcceptance::class)->holding($this->user->fresh())?->id)->toBe($new->id);
});

it('keeps the hold when the appointment letter expires, and lifts it when HR cancels or revokes', function () {
    $letter = acceptanceLetter($this->employee, $this->hr, 'appointment');
    $acceptance = app(AppointmentAcceptance::class);
    $director = tenantUser($this->tenant, ['task.view'], ['name' => 'Dana Director']);

    $request = $this->signing->start($letter, $this->hr, [$director->id], true, 3);
    // While the organisation still signs, nothing waits for the employee.
    expect($acceptance->holding($this->user))->toBeNull()->and(NotificationDelivery::query()->where('event', LetterSigner::MAIL_LINK)->count())->toBe(0);
    $this->signing->sign($request->signers->firstWhere('position', 1), $director, 'Dana Director', true);
    expect($acceptance->holding($this->user)?->id)->toBe($request->id)->and(NotificationDelivery::query()->where('event', LetterSigner::MAIL_LINK)->count())->toBe(1);
    $this->signing->remind($request->refresh(), $this->hr);
    expect(NotificationDelivery::query()->where('event', LetterSigner::MAIL_LINK)->count())->toBe(2);

    $this->travel(4)->days();
    $this->signing->expireDue();
    expect($request->refresh()->status)->toBe('expired')->and($acceptance->holding($this->user)?->id)->toBe($request->id);

    $second = $this->signing->start($letter, $this->hr, [], true);
    $this->signing->cancel($second, $this->hr, 'Wrong letter');
    app(Letters::class)->revoke($letter, $this->hr, 'Wrong letter');
    expect($acceptance->holding($this->user))->toBeNull();
});

it('keeps a link to its organisation and its letter, and sends an employee from the workspace to their letter', function () {
    $letter = acceptanceLetter($this->employee, $this->hr, 'offer');
    $request = $this->signing->start($letter, $this->hr, [], true);
    $step = employeeStepOf($request);
    $this->actingAs($this->user)->get(SignLetter::getUrl(['signer' => $step->id]))->assertRedirect(LetterAcceptance::link($step));

    $other = provisionTenant('Other Org');
    $foreign = tap($step->replicate(), fn (LetterSigner $s) => $s->forceFill(['id' => $step->id, 'tenant_id' => $other->id]));
    asLinkVisitor();
    $this->get(LetterAcceptance::link($foreign))->assertNotFound()->assertDontSee('these are the terms');

    actAsTenant($this->tenant);
    app(Letters::class)->revoke($letter, $this->hr, 'Issued to the wrong person');
    asLinkVisitor();
    $this->get(LetterAcceptance::link($step))->assertNotFound()->assertSee('not available');
});

it('sends chosen letters in bulk and leaves out those already sent', function () {
    $operation = app(SendLettersOperation::class);
    $approved = acceptanceLetter($this->employee, $this->hr, 'appreciation', issue: false);
    expect($operation->refusal($approved, $this->hr))->toBeNull();
    $operation->handle($approved, $operation->prepare(['expires_in_days' => 7], $this->hr), $this->hr);
    expect($approved->refresh()->status)->toBe('issued')->and(LetterSigningRequest::query()->sole()->letter_id)->toBe($approved->id)
        ->and($operation->refusal($approved->fresh(), $this->hr))->toBe('Already out for signing.');
});

it('sends a letter under the signing authority chosen, with or without a signature, and keeps it as it was sent', function () {
    preg_match('/base64,(.+)$/', drawnSignature(), $picture);
    $path = "tenants/{$this->tenant->id}/letters/signatures/ceo.png";
    Storage::disk('local')->put($path, base64_decode($picture[1]));
    $ceo = LetterSignatory::create(['name' => 'Meera Shah', 'designation' => 'Chief Executive Officer', 'signature_disk' => 'local', 'signature_path' => $path]);
    $head = LetterSignatory::create(['name' => 'Vikram Rao', 'designation' => 'Head of HR', 'is_default' => true]);

    // The letter's text names nobody, so the authority shows under it, for the employee and on the signed copy.
    $letter = acceptanceLetter($this->employee, $this->hr, 'appointment', issue: false);
    $request = $this->signing->send($letter, $this->hr, signatory: $ceo);
    expect($request->signatory_name)->toBe('Meera Shah')->and($request->signatory_signature_path)->toContain('/letters/signatures-sent/');
    // Later changes to the authority do not reach a letter already sent.
    Storage::disk('local')->delete($path);
    $ceo->update(['name' => 'Someone Else', 'signature_path' => null]);

    $step = employeeStepOf($request);
    $link = LetterAcceptance::link($step);
    asLinkVisitor();
    $this->get($link)->assertOk()->assertSee('Meera Shah')->assertSee('Chief Executive Officer')->assertSee('Signature of Meera Shah')->assertDontSee('Someone Else');
    $code = requestCode($this, $link);
    $this->postJson($link, ['do' => 'accept', 'name' => $step->name, 'consent' => true, 'signature_kind' => 'typed', 'code' => $code])->assertOk();
    actAsTenant($this->tenant);
    expect($request->refresh()->certificate['authority'])->toBe('Meera Shah · Chief Executive Officer')->and($request->status)->toBe('completed');

    // No signature on file: the name and designation go. Nobody chosen: the default signs.
    $this->actingAs($this->hr);
    $second = $this->signing->send(acceptanceLetter($this->employee, $this->hr, 'increment'), $this->hr);
    expect($second->signatory_name)->toBe('Vikram Rao')->and($second->signatory_signature_path)->toBeNull();
    $link = LetterAcceptance::link(employeeStepOf($second));
    asLinkVisitor();
    $this->get($link)->assertOk()->assertSee('Vikram Rao')->assertSee('Head of HR')->assertDontSee('Signature of');
});

it('keeps the authority a letter names in its text, and changes it by generating the letter again', function () {
    $head = LetterSignatory::create(['name' => 'Vikram Rao', 'designation' => 'Head of HR', 'is_default' => true]);
    $ceo = LetterSignatory::create(['name' => 'Meera Shah', 'designation' => 'Chief Executive Officer']);
    $template = LetterTemplate::create(['name' => 'Named', 'code' => 'ACC_NAMED', 'type' => 'appointment', 'format' => LetterTemplate::HTML, 'subject' => 'Letter',
        'body' => '<p>Terms.</p><p>{{ signatory.name }}, {{ signatory.designation }}</p>', 'requires_approval' => false]);
    $letter = app(Letters::class)->generate($template, $this->employee, [], $this->hr);
    expect(fn () => $this->signing->send($letter, $this->hr, signatory: $ceo))->toThrow(RuntimeException::class, 'names Vikram Rao')
        ->and($letter->refresh()->status)->toBe('approved');

    $new = app(Letters::class)->supersede($letter, $this->hr, 'The CEO signs', signatory: $ceo);
    $request = $this->signing->send($new, $this->hr);
    expect($new->body)->toContain('Meera Shah')->and($request->signatory_name)->toBe('Meera Shah')
        ->and(LetterAuthority::under($request))->toBeNull();
});

it('chooses the signing authority while sending, and adds a new one there with letter.manage only', function () {
    LetterSignatory::create(['name' => 'Vikram Rao', 'designation' => 'Head of HR', 'is_default' => true]);
    $letter = acceptanceLetter($this->employee, $this->hr, 'appointment', issue: false);
    $admin = tenantUser($this->tenant, ['*']);
    $this->actingAs($admin);
    Filament::getPanel('admin')->boot();
    $select = TestAction::make('createOption')->schemaComponent('letter_signatory_id');
    Livewire::test(ViewLetter::class, ['record' => $letter->id])->mountAction('esign')
        ->callAction($select, ['name' => 'Meera Shah', 'designation' => 'Chief Executive Officer'])->assertHasNoFormErrors()
        ->callMountedAction()->assertNotified('Letter sent');
    $request = LetterSigningRequest::query()->sole();
    expect($request->signatory_name)->toBe('Meera Shah')->and(LetterSignatory::query()->where('is_default', true)->value('name'))->toBe('Vikram Rao');

    $other = acceptanceLetter($this->employee, $admin, 'increment', issue: false);
    $this->actingAs(tenantUser($this->tenant, ['letter.issue', 'letter.view', 'employee.view']));
    Livewire::test(ViewLetter::class, ['record' => $other->id])->mountAction('esign')->assertActionHidden($select);
});
