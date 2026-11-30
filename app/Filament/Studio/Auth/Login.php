<?php

namespace App\Filament\Studio\Auth;

use Filament\Auth\Pages\Login as BaseLogin;
use Illuminate\Contracts\Support\Htmlable;

/** Website studio sign-in: Filament's own (password, then the authenticator code), titled for the website team. */
class Login extends BaseLogin
{
    public function getHeading(): string|Htmlable|null
    {
        return 'Website studio';
    }

    public function getSubheading(): string|Htmlable|null
    {
        return 'For the website team: pages, blog, SEO and marketing. Workspace accounts sign in at '.url('/admin').'.';
    }
}
