<?php

namespace App\Filament\Support;

use App\Domain\Configuration\Services\SettingFiles;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\CurrentEmployee;
use App\Domain\Organisation\Enums\ActiveStatus;
use App\Domain\Organisation\Models\Company;
use App\Domain\Platform\Services\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The name and logo at the top of the workspace menu (Setup → Core HR → Workspace brand). The organisation's
 * administrator chooses what it shows:
 *
 *   auto          the company when the organisation has only one, otherwise the organisation (the default);
 *   organisation  the organisation's name and logo (Enterprise settings), for everyone;
 *   company       one chosen company, for everyone;
 *   own_company   each person's own company (multi-entity groups): the company of the person's current position; people
 *                 without one (an administrator who is not an employee) see the organisation;
 *   humiq         the HumIQ name, with the organisation's logo in place of the HumIQ mark when there is one (the look
 *                 before this setting existed).
 *
 * A company without a logo of its own shows the organisation's logo, then its initials. Only the name and the logo are
 * shown — never anything the person's access rights would hide — so the company is looked up without access scoping
 * (an employee may not "see" companies in the organisation tree, yet works for one).
 *
 * The logo is served by WorkspaceBrandLogoController from the same resolution: the link names no company, so a person
 * only ever fetches the logo of the brand they are shown.
 */
final class WorkspaceIdentity
{
    public const MODES = ['auto', 'organisation', 'company', 'own_company', 'humiq'];

    private const MEMO = 'humiq.workspace_identity';

    /** Words left out of a monogram (legal forms and fillers). */
    private const MONOGRAM_SKIP = ['the', 'and', 'of', '&', 'pvt', 'pvt.', 'private', 'ltd', 'ltd.', 'limited', 'llp', 'llc', 'inc', 'inc.', 'plc', 'gmbh', 'fz-llc', 'fze', 'co', 'co.', 'corp', 'corp.', 'company'];

    /**
     * What the signed-in person sees, worked out once per request.
     *
     * @return array{kind: 'humiq'|'organisation'|'company', name: string, logo: ?string, initials: string, hint: ?string}
     */
    public static function current(): array
    {
        $request = request();
        if (! $request->attributes->has(self::MEMO)) {
            $request->attributes->set(self::MEMO, self::resolve(auth()->user()));
        }

        return $request->attributes->get(self::MEMO);
    }

    /** Forgets the request's answer (a setting or company changed during the request, e.g. in tests). */
    public static function forget(): void
    {
        request()->attributes->remove(self::MEMO);
    }

    /**
     * The file behind the logo this person is shown (on the documents disk), or null: no logo, or the stored path is not
     * inside the organisation's own folders.
     */
    public static function logoPath(?User $user): ?string
    {
        return self::source($user)['path'];
    }

    /** @return array{kind: 'humiq'|'organisation'|'company', name: string, logo: ?string, initials: string, hint: ?string} */
    private static function resolve(?User $user): array
    {
        $source = self::source($user);
        $logo = $source['path'] === null ? null : route('workspace.brand-logo', ['v' => substr(hash('sha256', $source['path']), 0, 12)]);

        return [
            'kind' => $source['kind'],
            'name' => $source['name'],
            'logo' => $logo,
            'initials' => self::initials($source['name']),
            'hint' => $source['hint'],
        ];
    }

    /** @return array{kind: 'humiq'|'organisation'|'company', name: string, path: ?string, hint: ?string} */
    private static function source(?User $user): array
    {
        $humiq = ['kind' => 'humiq', 'name' => 'HumIQ', 'path' => null, 'hint' => null];
        if ($user === null || app(TenantContext::class)->id() === null) {
            return $humiq;
        }

        try {
            $settings = app(SettingsRepository::class);
            $mode = (string) $settings->get('branding.workspace_identity', 'auto');
            $mode = in_array($mode, self::MODES, true) ? $mode : 'auto';
            $organisationLogo = self::organisationLogoPath();

            if ($mode === 'humiq') {
                return ['path' => $organisationLogo] + $humiq;
            }

            $companies = self::activeCompanies();
            $company = match ($mode) {
                'company' => $companies->firstWhere('id', (int) $settings->get('branding.workspace_company_id')),
                'own_company' => self::ownCompany($user, $companies),
                'auto' => $companies->count() === 1 ? $companies->first() : null,
                default => null,
            };
            // A chosen company that was closed or removed: the automatic choice, so the menu never goes blank.
            if ($company === null && $mode === 'company' && $companies->count() === 1) {
                $company = $companies->first();
            }

            if ($company !== null) {
                $legal = trim((string) $company->legal_name);

                return [
                    'kind' => 'company',
                    'name' => (string) $company->name,
                    'path' => self::companyLogoPath($company) ?? $organisationLogo,
                    'hint' => $legal !== '' && $legal !== $company->name ? $legal : null,
                ];
            }

            $name = (string) ($settings->get('branding.display_name') ?: app(TenantContext::class)->current()?->name ?: 'HumIQ');

            return [
                'kind' => 'organisation',
                'name' => $name,
                'path' => $organisationLogo,
                'hint' => $companies->count() > 1 ? $name.' · '.$companies->count().' companies: '.$companies->pluck('name')->implode(', ') : null,
            ];
        } catch (Throwable $e) {
            // The menu never breaks a page: on any failure it shows HumIQ.
            report($e);

            return $humiq;
        }
    }

    /** @return Collection<int, Company> the organisation's active companies (no access scoping) */
    private static function activeCompanies(): Collection
    {
        return AccessScope::withoutScoping(fn () => Company::query()->where('status', ActiveStatus::Active->value)->currentlyEffective()
            ->orderBy('name')->get(['id', 'name', 'legal_name', 'logo_path']));
    }

    /** The company of the person's current position, if it is one of the active companies. */
    private static function ownCompany(User $user, Collection $companies): ?Company
    {
        $employee = app(CurrentEmployee::class)->of($user)
            ?? AccessScope::withoutScoping(fn () => app(CurrentEmployee::class)->of($user));
        if ($employee === null) {
            return null;
        }
        $companyId = AccessScope::withoutScoping(fn () => EmployeePosition::query()->where('employee_id', $employee->getKey())->currentlyEffective()
            ->orderByDesc('effective_from')->orderByDesc('id')->value('company_id'));

        return $companyId === null ? null : $companies->firstWhere('id', (int) $companyId);
    }

    /** The organisation's logo (Setup → Core HR → Logo), if it is a file in the organisation's settings folder. */
    private static function organisationLogoPath(): ?string
    {
        $path = app(SettingsRepository::class)->get('branding.logo_path');
        $folder = app(SettingFiles::class)->directory().'/';

        return is_string($path) && str_starts_with($path, $folder) && ! str_contains($path, '..') && Storage::disk(SettingFiles::disk())->exists($path) ? $path : null;
    }

    /** The company's own logo (Organisation → Companies → Logo), if it is a file in the organisation's logo folder. */
    private static function companyLogoPath(Company $company): ?string
    {
        $path = $company->logo_path;
        $folder = Company::logoDirectory().'/';

        return is_string($path) && str_starts_with($path, $folder) && ! str_contains($path, '..') && Storage::disk(config('humiq.documents.disk', 'local'))->exists($path) ? $path : null;
    }

    /** Up to two letters for a name without a logo: "Acme Technologies Pvt Ltd" → "AT", "Globex" → "GL". */
    public static function initials(string $name): string
    {
        $words = array_values(array_filter(preg_split('/[\s\-_,.()]+/u', trim($name)) ?: [], fn (string $w) => $w !== '' && ! in_array(mb_strtolower($w), self::MONOGRAM_SKIP, true)));
        if ($words === []) {
            return 'HQ';
        }
        if (count($words) === 1) {
            return mb_strtoupper(mb_substr($words[0], 0, 2));
        }

        return mb_strtoupper(mb_substr($words[0], 0, 1).mb_substr($words[1], 0, 1));
    }
}
