<?php

namespace App\Domain\Letters\Services;

use App\Domain\Letters\Models\LetterSigner;
use App\Domain\Letters\Notifications\LetterCodeMail;
use App\Support\Mail\MailFailures;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Throwable;

/**
 * The one-time code an employee enters to sign (or decline) a letter: six digits e-mailed to the address the letter went to.
 * Only a keyed hash is kept, for ten minutes and five tries; a new code replaces the old one. The mail is sent directly,
 * never queued or logged, so the code is stored nowhere. Limits: humiq.letters.acceptance.
 */
final class LetterCodes
{
    public function __construct(private readonly MailFailures $mail) {}

    /** @return int seconds until another code can be asked for */
    public function send(LetterSigner $signer, string $purpose): int
    {
        $wait = (int) config('humiq.letters.acceptance.otp_resend_seconds', 30);
        [$waitKey, $hourKey] = ["letter-code-wait:{$signer->id}", "letter-code-hour:{$signer->id}"];
        if (RateLimiter::tooManyAttempts($waitKey, 1)) {
            throw new RuntimeException('A code was just sent. Ask for another in '.RateLimiter::availableIn($waitKey).' seconds.');
        }
        if (RateLimiter::tooManyAttempts($hourKey, (int) config('humiq.letters.acceptance.otp_per_hour', 8))) {
            throw new RuntimeException('Too many codes. Try again in an hour.');
        }
        RateLimiter::hit($waitKey, $wait);
        RateLimiter::hit($hourKey, 3600);

        $minutes = (int) config('humiq.letters.acceptance.otp_minutes', 10);
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $signer->forceFill(['otp_hash' => self::hash($signer, $code), 'otp_tries' => 0, 'otp_sent_at' => now(), 'otp_expires_at' => now()->addMinutes($minutes), 'otp_verified_at' => null])->saveQuietly();
        try {
            $this->mail->handled(fn () => Notification::route('mail', $signer->email)->notifyNow(new LetterCodeMail($code, $purpose, $minutes)));
        } catch (Throwable $e) {
            report($e);
            $signer->forceFill(['otp_hash' => null, 'otp_expires_at' => null])->saveQuietly();
            RateLimiter::clear($waitKey);
            throw new RuntimeException('The code could not be e-mailed. Try again, or tell HR.');
        }

        return $wait;
    }

    /** Checks a code. A wrong try is kept even though this throws; a right code works once. */
    public function verify(LetterSigner $signer, string $code): void
    {
        $code = (string) preg_replace('/\D/', '', $code);
        $max = (int) config('humiq.letters.acceptance.otp_tries', 5);
        $problem = DB::transaction(function () use ($signer, $code, $max): ?string {
            $row = LetterSigner::query()->lockForUpdate()->findOrFail($signer->id);
            if ($row->otp_hash === null || $row->otp_expires_at === null || $row->otp_expires_at->lte(now())) {
                return 'Ask for a new code.';
            }
            if ($row->otp_tries >= $max) {
                return 'Too many wrong codes. Ask for a new one.';
            }
            if (! hash_equals((string) $row->otp_hash, self::hash($row, $code))) {
                $row->forceFill(['otp_tries' => $row->otp_tries + 1])->saveQuietly();
                $left = $max - $row->otp_tries;

                return $left > 0 ? "That code is not right. {$left} ".str('try')->plural($left).' left.' : 'Too many wrong codes. Ask for a new one.';
            }
            $row->forceFill(['otp_hash' => null, 'otp_expires_at' => null, 'otp_verified_at' => now()])->saveQuietly();

            return null;
        });
        if ($problem !== null) {
            throw new RuntimeException($problem);
        }
    }

    private static function hash(LetterSigner $signer, string $code): string
    {
        return hash_hmac('sha256', "letter-code|{$signer->id}|{$code}", (string) config('app.key'));
    }
}
