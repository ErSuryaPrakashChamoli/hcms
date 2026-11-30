<?php

namespace App\Filament\Studio\Auth;

use App\Domain\Website\Services\WebsiteTeam;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset as BaseRequestPasswordReset;
use Filament\Notifications\Notification;
use Illuminate\Support\Timebox;

/**
 * Website studio: "Forgot password". The same answer, in the same time, whether or not the address belongs to a website
 * team member (no account enumeration). Only members get a link (WebsiteTeam::requestReset); workspace accounts reset
 * their password on the workspace sign-in page.
 */
class RequestPasswordReset extends BaseRequestPasswordReset
{
    public function request(): void
    {
        try {
            $this->rateLimit(2);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return;
        }

        $email = (string) ($this->form->getState()['email'] ?? '');
        app(Timebox::class)->call(fn () => app(WebsiteTeam::class)->requestReset($email), (int) config('auth.timebox_duration', 200_000));

        Notification::make()->success()->title('If that address is on the website team, we have sent it a link to choose a new password.')->send();
        $this->form->fill();
    }
}
