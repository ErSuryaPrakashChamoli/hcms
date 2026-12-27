<?php

namespace App\Providers\Filament;

use App\Domain\Identity\Services\MultiFactor;
use App\Filament\Studio\Auth\Login;
use App\Filament\Studio\Auth\Profile;
use App\Filament\Studio\Auth\RequestPasswordReset;
use App\Filament\Studio\Auth\ResetPassword;
use App\Filament\Studio\Pages\WebsiteStudio;
use App\Filament\Support\TenantBranding;
use App\Http\Middleware\EnsureSessionIsValid;
use App\Http\Middleware\EnsureStudioMultiFactor;
use App\Http\Middleware\SetAuditSource;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * The Website studio (/studio): where the website team (SEO, digital marketing, content) edits the public website,
 * and nothing else. It holds one page, the website editor, so no workspace page, setting or organisation's data can be
 * reached from it; the workspace panel refuses website team accounts (User::canAccessPanel). Platform operators can use
 * it too (same session as the workspace).
 *
 * Sign-in: invitation link → choose a password (platform rules) → authenticator app (required unless
 * HUMIQ_WEBSITE_TEAM_MFA_REQUIRED=false, or an operator turned it off for that person) → the editor. "Forgot password" never tells whether an address exists.
 */
class StudioPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('studio')
            ->path('studio')
            ->login(Login::class)
            ->passwordReset(RequestPasswordReset::class, ResetPassword::class)
            ->authPasswordBroker('website_team')
            ->profile(Profile::class, isSimple: false)
            ->multiFactorAuthentication([AppAuthentication::make()->recoverable()->brandName(MultiFactor::authenticatorIssuer('HumIQ Website studio'))], isRequired: fn (): bool => (bool) config('humiq.website.team_mfa_required', true))
            // Per person, so whoever an administrator turned it off for goes straight in (MultiFactor::requiredFor).
            ->multiFactorAuthenticationRequiredMiddlewareName(EnsureStudioMultiFactor::class)
            ->brandName('HumIQ Website studio')
            ->brandLogo(fn () => view('filament.studio.brand'))
            ->brandLogoHeight('1.75rem')
            ->favicon(fn (): string => TenantBranding::favicon())
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->font('Instrument Sans')
            ->serifFont('Instrument Serif')
            ->monoFont('JetBrains Mono')
            ->colors([
                'primary' => [
                    50 => 'oklch(0.975 0.010 290)', 100 => 'oklch(0.955 0.019 292)', 200 => 'oklch(0.905 0.042 290)',
                    300 => 'oklch(0.825 0.080 287)', 400 => 'oklch(0.733 0.123 287)', 500 => 'oklch(0.53 0.175 283)',
                    600 => 'oklch(0.4958 0.1815 281.98)', 700 => 'oklch(0.4306 0.1651 281.57)', 800 => 'oklch(0.370 0.140 281)',
                    900 => 'oklch(0.310 0.110 280)', 950 => 'oklch(0.220 0.075 279)',
                ],
                'gray' => [
                    50 => 'oklch(0.975 0.003 255)', 100 => 'oklch(0.956 0.004 255)', 200 => 'oklch(0.918 0.006 255)',
                    300 => 'oklch(0.865 0.008 255)', 400 => 'oklch(0.712 0.013 255)', 500 => 'oklch(0.520 0.017 255)',
                    600 => 'oklch(0.462 0.018 255)', 700 => 'oklch(0.378 0.017 255)', 800 => 'oklch(0.268 0.012 255)',
                    900 => 'oklch(0.205 0.009 255)', 950 => 'oklch(0.150 0.007 255)',
                ],
                'success' => Color::hex('#0f7a55'),
                'warning' => Color::hex('#9a5309'),
                'danger' => Color::hex('#b42335'),
                'info' => Color::hex('#2a5fbf'),
            ])
            // The colour theme (Themes): the website's, or the member's own from the user menu.
            ->renderHook(PanelsRenderHook::HEAD_START, fn () => TenantBranding::head())
            ->maxContentWidth(Width::Full)
            ->globalSearch(false)
            ->unsavedChangesAlerts()
            ->topNavigation()
            ->pages([WebsiteStudio::class])
            ->homeUrl(fn () => WebsiteStudio::getUrl(panel: 'studio'))
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                SetAuditSource::class.':website_studio',
            ])
            ->authMiddleware([
                EnsureSessionIsValid::class,
                Authenticate::class,
            ], isPersistent: true);
    }
}
