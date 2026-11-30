<?php

namespace App\Filament\Studio\Auth;

use App\Domain\Website\Services\WebsiteTeam;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\PasswordResetResponse;
use Filament\Auth\Pages\PasswordReset\ResetPassword as BaseResetPassword;
use Filament\Notifications\Notification;

/**
 * Website studio: choosing a password from an invitation or a reset link (WebsiteTeam::reset). Any invalid link gets
 * the same message; the platform password rules apply and every other session of the member ends.
 */
class ResetPassword extends BaseResetPassword
{
    public function resetPassword(): ?PasswordResetResponse
    {
        try {
            $this->rateLimit(2);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return null;
        }
        if ($this->isResetPasswordRateLimited($this->email)) {
            return null;
        }

        $data = $this->form->getState();
        if (! app(WebsiteTeam::class)->reset((string) $this->email, (string) $this->token, (string) $data['password'])) {
            Notification::make()->danger()->title(WebsiteTeam::INVALID)->send();

            return null;
        }

        Notification::make()->success()->title('Your password is set. Sign in with it now.')->send();

        return app(PasswordResetResponse::class);
    }
}
