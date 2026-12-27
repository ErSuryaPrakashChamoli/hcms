<?php

namespace App\Providers\Filament;

use App\Domain\Experience\Contracts\MySpaceItem;
use App\Domain\Experience\Services\ExperienceNavigation;
use App\Domain\Experience\Services\ExperiencePreferences;
use App\Domain\Experience\Services\MySpace as MySpaceRegistry;
use App\Domain\Identity\Services\MultiFactor;
use App\Domain\Platform\Services\PlatformTenantAccess;
use App\Filament\Auth\AcceptInvitation;
use App\Filament\Auth\ChangeExpiredPassword;
use App\Filament\Auth\ConfirmMultiFactorAuthentication;
use App\Filament\Auth\ConfirmPayPassword;
use App\Filament\Auth\EditProfile;
use App\Filament\Auth\Login;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Auth\ResetPassword;
use App\Filament\Pages\Home;
use App\Filament\Pages\MyCareer;
use App\Filament\Pages\MyCompensation;
use App\Filament\Pages\MyDay;
use App\Filament\Pages\MyHr;
use App\Filament\Pages\MyLearning;
use App\Filament\Pages\MyProfile;
use App\Filament\Pages\MySpace;
use App\Filament\Pages\Preferences;
use App\Filament\Signup\SignupApplicationPage;
use App\Filament\Signup\SignupConfirm;
use App\Filament\Signup\SignupStart;
use App\Filament\Support\HumIqText;
use App\Filament\Support\HumIqUi;
use App\Filament\Support\Pages\PeopleCreateRecord;
use App\Filament\Support\Pages\PeopleEditRecord;
use App\Filament\Support\TenantBranding;
use App\Filament\Widgets\PeopleControlCentre;
use App\Filament\Widgets\TenantOverview;
use App\Http\Middleware\EnforceAccountSecurity;
use App\Http\Middleware\EnforceSecurityPolicy;
use App\Http\Middleware\EnsureSessionIsValid;
use App\Http\Middleware\HoldForAppointmentLetter;
use App\Http\Middleware\LimitPreJoinerPages;
use App\Http\Middleware\ResolveTenant;
use App\Http\Middleware\SetAuditSource;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Pages\SetUpRequiredMultiFactorAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationGroup;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Tables\View\TablesRenderHook;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Livewire\Livewire;

/**
 * The HumIQ workspace (blueprint §6, §102). Experience Transformation: Filament keeps forms, tables,
 * resources, authorisation and actions; the HumIQ presentation layer (theme, nine-section role-adaptive
 * navigation, command center, drawers, home) sits on top through the theme and render hooks.
 */
class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            // SaaS.2: identity lifecycle. Password sign-in with the MFA challenge; silent, non-enumerating password
            // reset; e-mail verification pages (required per request by EnforceAccountSecurity); the person's own
            // account security page; invitation acceptance (guest); MFA set-up and challenge (signed in).
            ->login(Login::class)
            ->passwordReset(RequestPasswordReset::class, ResetPassword::class)
            ->emailVerification(isRequired: false)
            ->profile(EditProfile::class, isSimple: false)
            ->routes(function (): void {
                Route::get('invitation/{token}', AcceptInvitation::class)->middleware('throttle:30,1')->name('auth.invitation.accept');
                // SaaS.10: self-service signup (guest). Off unless HUMIQ_PUBLIC_SIGNUP_ENABLED: then each page shows a notice
                // and every action is refused.
                Route::get('signup', SignupStart::class)->middleware('throttle:60,1')->name('signup.start');
                Route::get('signup/confirm/{token}', SignupConfirm::class)->middleware('throttle:30,1')->where('token', '[A-Za-z0-9]{64}')->name('signup.confirm');
                Route::get('signup/application', SignupApplicationPage::class)->middleware('throttle:60,1')->name('signup.application');
            })
            ->authenticatedRoutes(function (): void {
                Route::prefix('multi-factor-authentication')->name('auth.multi-factor-authentication.')->group(function (): void {
                    Route::get('set-up', SetUpRequiredMultiFactorAuthentication::class)->name('set-up-required');
                    Route::get('verify', ConfirmMultiFactorAuthentication::class)->name('challenge');
                });
                // HROne setup parity: an expired password is replaced here before anything else (EnforceAccountSecurity).
                Route::get('password/expired', ChangeExpiredPassword::class)->name('auth.password-expired');
                // HROne parity MS-9: the password asked again before the employee's own pay pages (when the organisation asks).
                Route::get('pay/confirm-password', ConfirmPayPassword::class)->middleware('throttle:30,1')->name('auth.confirm-pay-password');
            })
            ->livewireComponents([SetUpRequiredMultiFactorAuthentication::class, ConfirmMultiFactorAuthentication::class, ChangeExpiredPassword::class, ConfirmPayPassword::class, AcceptInvitation::class,
                SignupStart::class, SignupConfirm::class, SignupApplicationPage::class])
            ->brandName('HumIQ')
            ->brandLogo(fn () => view('filament.shell.brand'))
            ->brandLogoHeight('1.75rem')
            // The public website's published icon; until there is one, public/favicon.ico.
            ->favicon(fn (): string => TenantBranding::favicon())
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->font('Instrument Sans')
            ->serifFont('Instrument Serif')
            ->monoFont('JetBrains Mono')
            // UX.18: loaded with the page, not lazily. The lazy request was in flight on every page load, and leaving the
            // page cut it short, which Firefox and WebKit reported as an uncaught "[object Object]" (Livewire rejects
            // an aborted call with a plain object). Measured cost: firefox-repro.mjs and perf-measure.php.
            ->databaseNotifications(isLazy: false)
            ->colors([
                // Hand-tuned so Filament's 600 (buttons, active states) is exactly the HumIQ iris #574bc4 and 700
                // its hover #463ba6; generated palettes are too saturated for an elegant interface.
                'primary' => [
                    50 => 'oklch(0.975 0.010 290)', 100 => 'oklch(0.955 0.019 292)', 200 => 'oklch(0.905 0.042 290)',
                    300 => 'oklch(0.825 0.080 287)', 400 => 'oklch(0.733 0.123 287)', 500 => 'oklch(0.53 0.175 283)',
                    600 => 'oklch(0.4958 0.1815 281.98)', 700 => 'oklch(0.4306 0.1651 281.57)', 800 => 'oklch(0.370 0.140 281)',
                    900 => 'oklch(0.310 0.110 280)', 950 => 'oklch(0.220 0.075 279)',
                ],
                // UX.15.4: a cool, almost colourless neutral (matches the --pos-n-* ramp). Neutral is the default for
                // normal information; indigo is kept for identity, selection and primary action.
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
            ->spa(hasPrefetching: true)
            ->spaUrlExceptions(['*/download*', '*/attachment*', '*/attachments/*', '*/sso/*', '*/exit-tenant'])
            ->sidebarCollapsibleOnDesktop()
            ->sidebarWidth('16rem')
            ->maxContentWidth(Width::Full)
            ->globalSearch(false)
            ->unsavedChangesAlerts()
            ->navigation(fn (NavigationBuilder $builder): NavigationBuilder => auth()->user() === null
                ? $builder
                : $builder->items(app(ExperienceNavigation::class)->items(auth()->user())))
            // HROne setup parity CA-2: the organisation's theme rule (switcher off: the device setting applies).
            ->renderHook(PanelsRenderHook::HEAD_START, fn () => TenantBranding::head())
            ->themeSwitcher(fn () => TenantBranding::mayChangeTheme(auth()->user()))
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('filament.shell.head-end'))
            ->renderHook(PanelsRenderHook::BODY_START, fn () => view('filament.shell.body-start'))
            ->renderHook(PanelsRenderHook::GLOBAL_SEARCH_BEFORE, fn () => view('filament.shell.command-trigger'))
            ->renderHook(PanelsRenderHook::USER_MENU_BEFORE, fn () => view('filament.shell.quick-launch'))
            ->renderHook(PanelsRenderHook::TOPBAR_LOGO_AFTER, fn () => view('filament.shell.rail-toggle'))
            ->renderHook(PanelsRenderHook::SIDEBAR_NAV_END, fn () => view('filament.shell.sidebar-personal'))
            ->renderHook(PanelsRenderHook::SIDEBAR_FOOTER, fn () => view('filament.shell.rail-footer'))
            // Appointment letters not accepted: a red alert on every page of the people who issue letters, until it is settled.
            ->renderHook(PanelsRenderHook::CONTENT_BEFORE, fn () => view('filament.letters.refusal-alert'))
            ->renderHook(PanelsRenderHook::PAGE_START, fn () => view('filament.shell.space-bar'))
            ->renderHook(PanelsRenderHook::BODY_END, fn () => view('filament.shell.body-end'))
            // UX.15 closure: the HumIQ module experience. Lists get their context and lens above the table; record
            // forms get the review step. Both render inside the page component, from the page's own state.
            // On a module's own page the area bar names it, so the header's buttons sit in the table's toolbar, between the
            // search and the filters (CSS hides them in the header once they are there).
            ->renderHook(TablesRenderHook::TOOLBAR_SEARCH_AFTER, fn () => ($page = Livewire::current()) instanceof Page && auth()->user() !== null && app(ExperienceNavigation::class)->onAreaLanding(auth()->user())
                ? view('filament.shell.toolbar-actions', ['actions' => $page->getCachedHeaderActions()])
                : '')
            ->renderHook(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE, fn () => ($page = Livewire::current()) !== null && method_exists($page, 'moduleContextView') ? $page->moduleContextView() : '')
            // A record form followed as a wizard has the review as its last step instead.
            ->renderHook(PanelsRenderHook::PAGE_END, fn () => (($page = Livewire::current()) instanceof PeopleEditRecord || $page instanceof PeopleCreateRecord) && ! $page->isFormWizard()
                ? view('filament.shell.form-review', ['mode' => $page instanceof PeopleCreateRecord ? 'create' : 'edit', 'createLabel' => 'Create '.HumIqText::inline((string) $page::getResource()::getTitleCaseModelLabel())])
                : '')
            // HROne setup parity CA-2: the organisation's colour is read lazily, once the tenant is known.
            ->bootUsing(function (): void {
                HumIqUi::register();
                TenantBranding::register();
            })
            ->navigationGroups([
                NavigationGroup::make('Me'),
                NavigationGroup::make('Analytics'),
                NavigationGroup::make('People'),
                NavigationGroup::make('Organisation'),
                NavigationGroup::make('People Setup'),
                NavigationGroup::make('Access'),
                NavigationGroup::make('Customisation'),
                NavigationGroup::make('Attendance'),
                NavigationGroup::make('Leave'),
                NavigationGroup::make('Payroll'),
                NavigationGroup::make('Compliance'),
                NavigationGroup::make('Performance'),
                NavigationGroup::make('Learning'),
                NavigationGroup::make('Talent'),
                NavigationGroup::make('Workforce'),
                NavigationGroup::make('Compensation'),
                NavigationGroup::make('Assets'),
                NavigationGroup::make('Service Desk'),
                NavigationGroup::make('Expense & travel'),
                NavigationGroup::make('Grievances'),
                NavigationGroup::make('Knowledge'),
                NavigationGroup::make('Exit'),
                NavigationGroup::make('Letters'),
                NavigationGroup::make('Alumni'),
                NavigationGroup::make('Workflows'),
                NavigationGroup::make('Policies'),
                NavigationGroup::make('Engagement'),
                NavigationGroup::make('Communication'),
                NavigationGroup::make('Configuration'),
                NavigationGroup::make('Integrations'),
                NavigationGroup::make('Audit'),
                NavigationGroup::make('Enterprise'),
                NavigationGroup::make('Platform'),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Home::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
                PeopleControlCentre::class,
                TenantOverview::class,
            ])
            ->userMenuItems([
                // HROne parity MS-1: the person's My space favourites first (at most twelve, each still under its page's own
                // access rule; none by default, so the menu starts exactly as before).
                ...collect(range(0, ExperiencePreferences::MAX_PINNED - 1))->map(fn (int $i) => Action::make('myspace-favourite-'.$i)
                    ->label(fn () => (self::mySpaceFavourite($i)['item'] ?? null)?->label() ?? '')
                    ->icon(fn () => (self::mySpaceFavourite($i)['item'] ?? null)?->icon() ?? 'heroicon-o-heart')
                    ->visible(fn () => self::mySpaceFavourite($i) !== null)
                    ->url(fn () => self::mySpaceFavourite($i)['url'] ?? null))->all(),
                // UX: personal pages live under the avatar ("You"), not in the primary navigation.
                ...collect([
                    // HROne parity MS-2: "My profile" opens the self profile by section; the Employee 360 stays for HR and managers.
                    ['my-profile', 'My profile', 'heroicon-o-identification', fn () => MyProfile::canAccess() ? MyProfile::getUrl() : null],
                    ['my-hr', 'My HR', 'heroicon-o-sparkles', fn () => MyHr::canAccess() ? MyHr::getUrl() : null],
                    ['my-day', 'My day', 'heroicon-o-sun', fn () => MyDay::canAccess() ? MyDay::getUrl() : null],
                    ['my-career', 'My career', 'heroicon-o-arrow-trending-up', fn () => MyCareer::canAccess() ? MyCareer::getUrl() : null],
                    ['my-learning', 'My learning', 'heroicon-o-academic-cap', fn () => MyLearning::canAccess() ? MyLearning::getUrl() : null],
                    ['my-compensation', 'My compensation', 'heroicon-o-banknotes', fn () => MyCompensation::canAccess() ? MyCompensation::getUrl() : null],
                    // HROne parity MS-1: every self page in one place ("View all" of HROne's My space).
                    ['my-space', 'My space', 'heroicon-o-squares-2x2', fn () => MySpace::canAccess() ? MySpace::getUrl() : null],
                    ['preferences', 'Preferences', 'heroicon-o-adjustments-horizontal', fn () => Preferences::canAccess() ? Preferences::getUrl() : null],
                ])->map(fn (array $i) => Action::make($i[0])->label($i[1])->icon($i[2])
                    ->visible(fn () => rescue(fn () => auth()->check() && app(TenantContext::class)->has() && $i[3]() !== null, false, false))
                    ->url(fn () => rescue($i[3], null, false)))->all(),
                Action::make('exit-tenant')
                    ->label('Exit tenant')
                    ->icon('heroicon-o-arrow-left-start-on-rectangle')
                    ->visible(fn () => auth()->user()?->isPlatformAdmin() && session()->has(PlatformTenantAccess::SESSION_KEY))
                    ->url(fn () => route('admin.exit-tenant'))
                    ->postToUrl(),
            ])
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
                SetAuditSource::class.':admin_control_centre',
            ])
            // Phase 14: persistent, so /livewire/update requests also bind the tenant and enforce the
            // tenant security policy (IP allow-list, idle timeout), not only full page loads.
            // SaaS.2: EnsureSessionIsValid runs first, so a session of a suspended tenant, an inactive account or an
            // ended epoch is signed out (not merely refused with a 403 that reactivation would undo).
            ->authMiddleware([
                EnsureSessionIsValid::class,
                Authenticate::class,
                ResolveTenant::class,
                EnforceSecurityPolicy::class,
                EnforceAccountSecurity::class,
                // Until an appointment letter sent to the person is accepted, nothing else opens.
                HoldForAppointmentLetter::class,
                // HCM programme: before joining day, only the pre-boarding pages.
                LimitPreJoinerPages::class,
            ], isPersistent: true)
            // SaaS.2: "required" is decided per request (tenant policy, or the platform policy for operators) by
            // EnforceAccountSecurity. Filament's own flag is evaluated once when routes are registered, with no
            // tenant bound, which is why the tenant setting never took effect.
            ->multiFactorAuthentication([AppAuthentication::make()->recoverable()->brandName(MultiFactor::authenticatorIssuer('HumIQ'))]);
    }

    /**
     * HROne parity MS-1: the signed-in person's n-th My space favourite they may still open (null: none, outside a tenant,
     * without My space, or on any failure — the avatar menu never breaks a page).
     *
     * @return array{item: MySpaceItem, url: string}|null
     */
    private static function mySpaceFavourite(int $index): ?array
    {
        return rescue(fn () => auth()->check() && app(TenantContext::class)->has() && MySpace::canAccess()
            ? (app(MySpaceRegistry::class)->favourites(auth()->user())[$index] ?? null) : null, null, false);
    }
}
