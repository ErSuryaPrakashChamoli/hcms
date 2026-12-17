<?php

/*
 * External learning certificates, end to end (launch review pack J14, 2026-12-17): an employee records a credential
 * earned outside HumIQ, someone else with the certificates right verifies it, and the holder can never verify their own.
 * Until now only the code existed (capability matrix: "untested parts of complete rows").
 */

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Learning\Models\LearningCertificate;
use App\Domain\Learning\Services\Certificates;
use App\Filament\Resources\LearningCertificates\Pages\ListLearningCertificates;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Performance/PerformanceTestHelpers.php';
require_once __DIR__.'/LearningTestHelpers.php';

/** A Credly badge id is a UUID: 36 characters, stored as EXT-<id>. */
const CREDLY_BADGE = '3f6c1c0e-8d2a-4b51-9f7e-2a9d5c4e7b10';

beforeEach(function () {
    $this->travelTo('2026-12-17 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->holder = activeEmployee(null, ['learning.learn']);
    $this->verifier = activeEmployee(null, ['learning.certificates', 'learning.view']);
    $this->course = publishedCourse(['code' => 'AWS-SAA', 'title' => 'AWS Solutions Architect'], false);
    $this->record = fn (array $overrides = []) => array_merge(['employee_id' => $this->holder->id, 'course_id' => $this->course->id,
        'number' => CREDLY_BADGE, 'issuer' => 'Amazon Web Services', 'issued_on' => '2026-11-02', 'expires_on' => '2029-11-02',
        'credential_url' => 'https://www.credly.com/badges/'.CREDLY_BADGE], $overrides);
});

it('records an employee\'s own external certificate, unverified, with its document stored privately and audited', function () {
    $this->actingAs($this->holder->user);
    $pdf = '%PDF-1.4 AWS certificate of '.$this->holder->person->full_name;

    Livewire::test(ListLearningCertificates::class)
        ->callAction('recordExternal', ($this->record)(['file' => UploadedFile::fake()->createWithContent('aws-saa.pdf', $pdf)]))
        ->assertHasNoActionErrors()
        ->assertNotified('Recorded — awaiting verification');

    $certificate = LearningCertificate::query()->sole();
    expect($certificate->number)->toBe('EXT-'.CREDLY_BADGE)
        ->and($certificate->is_external)->toBeTrue()
        ->and($certificate->verification_status)->toBe('unverified')
        ->and($certificate->status)->toBe('valid')
        ->and($certificate->issuer)->toBe('Amazon Web Services')
        ->and($certificate->expires_on->toDateString())->toBe('2029-11-02')
        ->and($certificate->document_path)->not->toBeNull()
        ->and(Storage::disk(Certificates::disk())->get($certificate->document_path))->toBe($pdf)
        ->and($certificate->document_sha256)->toBe(hash('sha256', $pdf));

    $events = AuditEvent::query()->where('entity_id', $certificate->id)->pluck('metadata')->map(fn ($m) => $m['event'] ?? null)->all();
    expect($events)->toContain('external_certificate_recorded')->toContain('certificate_document_attached');
});

it('lets only someone else with the certificates right verify it, and keeps the note in the audit trail', function () {
    $certificate = app(Certificates::class)->recordExternal($this->holder, ($this->record)(), null, null, $this->holder->user);

    // The holder has no certificates right: no Verify button, and the service refuses.
    $this->actingAs($this->holder->user);
    Livewire::test(ListLearningCertificates::class)->assertActionHidden(TestAction::make('verify')->table($certificate));
    expect(fn () => app(Certificates::class)->verify($certificate, $this->holder->user))->toThrow(RuntimeException::class, 'Verifying certificates needs');

    // A holder who has the right still cannot verify their own.
    $hr = activeEmployee(null, ['learning.certificates', 'learning.view']);
    $own = app(Certificates::class)->recordExternal($hr, ($this->record)(['employee_id' => $hr->id, 'number' => 'HR-OWN-1']), null, null, $hr->user);
    expect(fn () => app(Certificates::class)->verify($own, $hr->user))->toThrow(RuntimeException::class, 'cannot verify their own');

    $this->actingAs($this->verifier->user);
    Livewire::test(ListLearningCertificates::class)
        ->callAction(TestAction::make('verify')->table($certificate), ['note' => 'Checked on Credly'])
        ->assertHasNoActionErrors()
        ->assertNotified('Verified')
        ->assertActionHidden(TestAction::make('verify')->table($certificate->refresh()));

    expect($certificate->verification_status)->toBe('verified')
        ->and(AuditEvent::query()->where('entity_id', $certificate->id)->where('reason', 'Checked on Credly')->exists())->toBeTrue();
});

it('refuses to verify a revoked certificate', function () {
    $certificate = app(Certificates::class)->recordExternal($this->holder, ($this->record)(), null, null, $this->holder->user);
    app(Certificates::class)->revoke($certificate, 'Issued in error', $this->verifier->user);

    expect(fn () => app(Certificates::class)->verify($certificate->refresh(), $this->verifier->user))->toThrow(RuntimeException::class, 'revoked')
        ->and($certificate->refresh()->verification_status)->toBe('unverified');
});

it('keeps a learner to their own certificates', function () {
    $colleague = activeEmployee(null, ['learning.learn']);
    $theirs = app(Certificates::class)->recordExternal($colleague, ($this->record)(['employee_id' => $colleague->id, 'number' => 'THEIRS']), null, null, $colleague->user);

    $this->actingAs($this->holder->user);
    Livewire::test(ListLearningCertificates::class)
        ->assertCanNotSeeTableRecords([$theirs])
        ->callAction('recordExternal', ($this->record)(['employee_id' => $colleague->id, 'number' => 'NOT-MINE']));

    expect(LearningCertificate::query()->where('number', 'EXT-NOT-MINE')->exists())->toBeFalse();
});

it('keeps another organisation out', function () {
    $certificate = app(Certificates::class)->recordExternal($this->holder, ($this->record)(), null, null, $this->holder->user);

    $other = provisionTenant('Other organisation');
    actAsTenant($other);
    $outsider = activeEmployee(null, ['learning.certificates', 'learning.view']);
    $this->actingAs($outsider->user);

    expect(LearningCertificate::query()->whereKey($certificate->id)->exists())->toBeFalse();
    Livewire::test(ListLearningCertificates::class)->assertCountTableRecords(0);
});

it('refuses an expiry before the issue date and records a lapsed credential as expired', function () {
    expect(fn () => app(Certificates::class)->recordExternal($this->holder, ($this->record)(['expires_on' => '2026-10-01']), null, null, $this->holder->user))
        ->toThrow(RuntimeException::class, 'cannot expire before it is issued');

    $lapsed = app(Certificates::class)->recordExternal($this->holder, ($this->record)(['number' => 'OLD-1', 'issued_on' => '2023-01-10', 'expires_on' => '2026-01-10']), null, null, $this->holder->user);
    expect($lapsed->status)->toBe('expired')->and($lapsed->verification_status)->toBe('unverified');
});
