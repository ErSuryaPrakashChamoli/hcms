<?php

namespace App\Domain\Letters\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Identity\Models\User;
use App\Domain\Letters\Models\Letter;
use App\Domain\Letters\Models\LetterSigner;
use App\Domain\Letters\Models\LetterSigningRequest;
use App\Support\Tenancy\TenantContext;
use GdImage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * A letter sent to an employee to read, accept and sign, of any type and at any time (before joining to after leaving, with
 * or without a sign-in). They open the signed link e-mailed to them (EmployeeLetterController), agree to the consent
 * statement, draw or type their signature and enter the one-time code sent to the same address. Only an appointment letter
 * can be declined (AppointmentAcceptance). Their signed copy is a PDF that opens with their password.
 */
final class LetterAcceptance
{
    public const ROUTE = 'letters.employee';

    public function __construct(private readonly LetterSigning $signing, private readonly LetterCodes $codes, private readonly SignedLetterPdf $pdf,
        private readonly Letters $letters, private readonly AuditRecorder $audit) {}

    public static function canBeDeclined(Letter $letter): bool
    {
        return in_array($letter->type, (array) config('humiq.letters.acceptance.decline_types', []), true);
    }

    /** @return array{version: string, text: string} */
    public static function consentFor(Letter $letter): array
    {
        return ['version' => (string) config('humiq.letters.acceptance.consent_version'),
            'text' => (string) config('humiq.letters.acceptance.'.(self::canBeDeclined($letter) ? 'accept_consent' : 'consent'))];
    }

    /** The employee's private link. Signed over its path only, so it works whichever address the site is opened on. */
    public static function link(LetterSigner $signer, ?string $part = null): string
    {
        return url(URL::signedRoute(self::ROUTE, array_filter(['tenant' => $signer->tenant_id, 'signer' => $signer->id, 'part' => $part]), absolute: false));
    }

    /** @return array{label: string, url: string} */
    public function mailLink(LetterSigner $signer): array
    {
        $step = $this->signing->employeeStep($signer->id);
        if ($step === null || ! $this->signing->mayAct($step)) {
            throw new RuntimeException('The letter is no longer waiting for the employee; it is not sent.');
        }

        return ['label' => 'Read and sign', 'url' => self::link($signer)];
    }

    /** E-mails a one-time code. @return array{sent_to: string, wait: int} */
    public function sendCode(LetterSigner $signer): array
    {
        $this->mustBeOpen($signer);
        $wait = $this->codes->send($signer, "letter {$signer->request->letter->number}");

        return ['sent_to' => self::masked((string) $signer->email), 'wait' => $wait];
    }

    /** @param  string|null  $drawn  the drawn signature as a PNG data URI; null when the typed name is the signature */
    public function accept(LetterSigner $signer, ?User $user, string $name, bool $consent, ?string $drawn, string $code, ?string $ip, ?string $userAgent): LetterSigningRequest
    {
        $this->mustBeOpen($signer);
        // Everything the person can correct is checked before the code is used up.
        if (! $consent) {
            throw new RuntimeException('Confirm that you have read and understood the letter.');
        }
        if (! LetterSigning::sameName($name, (string) $signer->name)) {
            throw new RuntimeException("Type your full name as {$signer->name}.");
        }
        $image = $drawn !== null ? self::signatureImage($drawn) : null;
        $this->codes->verify($signer, $code);

        $signature = ['kind' => $image !== null ? 'drawn' : 'typed', 'disk' => null, 'path' => null];
        if ($image !== null) {
            $signature = ['kind' => 'drawn', 'disk' => (string) config('humiq.documents.disk'), 'path' => Letters::directory('signatures-drawn').'/'.Str::ulid().'.png'];
            Storage::disk($signature['disk'])->put($signature['path'], $image);
        }
        try {
            return $this->signing->sign($signer, $user, $name, true, $ip, $userAgent, $signature);
        } catch (Throwable $e) {
            if ($signature['path'] !== null) {
                rescue(fn () => Storage::disk($signature['disk'])->delete($signature['path']), null, false);
            }
            throw $e;
        }
    }

    public function decline(LetterSigner $signer, ?User $user, string $reason, string $code, ?string $ip, ?string $userAgent): LetterSigningRequest
    {
        $this->mustBeOpen($signer);
        if (! self::canBeDeclined($signer->request->letter)) {
            throw new RuntimeException('This letter cannot be declined.');
        }
        $length = mb_strlen(trim($reason));
        if ($length < 3 || $length > 500) {
            throw new RuntimeException('Say why you do not accept (3 to 500 characters).');
        }
        $this->codes->verify($signer, $code);

        return $this->signing->decline($signer, $user, $reason, $ip, $userAgent);
    }

    /**
     * The employee's own signed copy: a PDF that opens with their password. Not after the letter is revoked.
     *
     * @return array{content: string, name: string, mime: string}
     */
    public function signedCopy(LetterSigner $signer): array
    {
        $step = $this->signing->employeeStep($signer->id) ?? throw new RuntimeException('This letter is not available.');
        if ($step->request->letter->status !== 'issued') {
            throw new RuntimeException('The letter is no longer issued.');
        }

        return ['content' => $this->pdf->protect($this->signing->signedContent($step->request), SignedLetterPdf::passwordFor((int) $step->request->employee_id)),
            'name' => Str::slug($step->request->letter->number).'-signed.pdf', 'mime' => 'application/pdf'];
    }

    /** The letter as issued (a Word letter's own file), for the employee to read in full. @return array{content: string, name: string, mime: string} */
    public function letterFile(LetterSigner $signer, ?User $user): array
    {
        $this->mustBeOpen($signer);
        $this->audit->record(AuditAction::Download, 'letters', $signer->request->letter, [], null, actor: $user, metadata: ['esign' => 'signer_download', 'request_id' => $signer->letter_signing_request_id]);

        return $this->letters->file($signer->request->letter);
    }

    /** "a••••@example.com" */
    public static function masked(string $email): string
    {
        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($name, 0, 1).'••••@'.$domain;
    }

    private function mustBeOpen(LetterSigner $signer): void
    {
        if (! $this->signing->mayAct($signer)) {
            throw new RuntimeException($signer->request?->isPastExpiry() ? 'This link has expired. Ask HR to send the letter again.' : 'This letter is not waiting for your signature.');
        }
        if ((int) $signer->tenant_id !== app(TenantContext::class)->id()) {
            throw new RuntimeException('This letter is not available.');
        }
    }

    /** The drawn signature read as an image and written again as a plain PNG on white, so nothing else in the upload is kept. */
    private static function signatureImage(string $dataUri): string
    {
        $max = (int) config('humiq.letters.acceptance.signature_max_bytes', 400000);
        $prefix = 'data:image/png;base64,';
        $bytes = str_starts_with($dataUri, $prefix) && strlen($dataUri) <= $max * 2 ? base64_decode(substr($dataUri, strlen($prefix)), true) : false;
        $size = $bytes !== false && strlen($bytes) <= $max ? @getimagesizefromstring($bytes) : false;
        if ($size === false || $size[2] !== IMAGETYPE_PNG || $size[0] < 20 || $size[1] < 20 || $size[0] > 2400 || $size[1] > 1200) {
            throw new RuntimeException('Sign in the box again.');
        }
        $drawn = @imagecreatefromstring($bytes);
        if (! $drawn instanceof GdImage) {
            throw new RuntimeException('Sign in the box again.');
        }
        $page = imagecreatetruecolor($size[0], $size[1]);
        imagefill($page, 0, 0, imagecolorallocate($page, 255, 255, 255));
        imagecopy($page, $drawn, 0, 0, 0, 0, $size[0], $size[1]);
        // Averaged down, a blank box is pure white; a stroke leaves a mark.
        $small = imagescale($page, 60, 30, IMG_BICUBIC_FIXED);
        $marked = 0;
        for ($x = 0; $x < 60; $x++) {
            for ($y = 0; $y < 30; $y++) {
                $marked += (imagecolorat($small, $x, $y) & 0xFF) < 245 ? 1 : 0;
            }
        }
        if ($marked < 3) {
            throw new RuntimeException('Sign the letter first.');
        }
        ob_start();
        imagepng($page);

        return (string) ob_get_clean();
    }
}
