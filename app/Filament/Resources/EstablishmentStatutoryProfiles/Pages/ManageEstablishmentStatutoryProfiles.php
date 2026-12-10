<?php

namespace App\Filament\Resources\EstablishmentStatutoryProfiles\Pages;

use App\Domain\Compliance\Models\CompanyStatutoryProfile;
use App\Domain\Compliance\Models\EstablishmentStatutoryProfile;
use App\Domain\Organisation\Models\Company;
use App\Filament\Resources\EstablishmentStatutoryProfiles\EstablishmentStatutoryProfileResource;
use App\Filament\Resources\StatutoryRegistrations\StatutoryRegistrationResource;
use App\Filament\Support\Pages\PeopleManageRecords;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ManageEstablishmentStatutoryProfiles extends PeopleManageRecords
{
    protected static string $resource = EstablishmentStatutoryProfileResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Owner, 2026-12-10: gratuity in or over CTC is chosen here, per company (moved from the older company profile page).
            Action::make('gratuity')->label('Gratuity')->icon(Heroicon::OutlinedBanknotes)->color('gray')
                ->visible(fn () => auth()->user()?->can('create', CompanyStatutoryProfile::class))
                ->modalHeading('Gratuity')->modalSubmitActionLabel('Save')
                ->fillForm(fn () => ['companies' => self::companies()->mapWithKeys(fn (Company $company) => [
                    // 1 / 0: the radio's boolean options are keyed 1 and 0, and validation refuses a bare false.
                    $company->id => (int) (bool) CompanyStatutoryProfile::query()->where('company_id', $company->id)->value('gratuity_in_ctc'),
                ])->all()])
                ->schema(fn () => self::companies()->map(fn (Company $company) => Radio::make("companies.{$company->id}")->label($company->name)
                    ->boolean('Part of CTC', 'Over and above CTC')->inline()->required())->all())
                ->action(fn (array $data) => StatutoryRegistrationResource::attempt(fn () => self::saveGratuity($data['companies'] ?? []), 'Gratuity saved')),
            Action::make('create')->label('New profile')
                ->visible(fn () => auth()->user()?->can('create', EstablishmentStatutoryProfile::class))
                ->schema(EstablishmentStatutoryProfileResource::createFields())
                ->action(function (array $data) {
                    $reason = $data['reason'];
                    $data['settings'] = $data['statute'] === 'EPF' ? ['restrict_to_ceiling' => (bool) ($data['settings']['restrict_to_ceiling'] ?? true)] : null;
                    StatutoryRegistrationResource::attempt(function () use ($data, $reason) {
                        $profile = new EstablishmentStatutoryProfile([...$data, 'created_by' => auth()->id()]);
                        $profile->withAuditReason($reason)->save();
                    }, 'Profile recorded');
                }),
        ];
    }

    /** @return Collection<int, Company> */
    private static function companies(): Collection
    {
        return Company::query()->orderBy('name')->get();
    }

    /**
     * A company without a saved profile already gets "over and above CTC" (CompanyStatutoryProfile::defaults()), so a
     * profile is only created when the company chooses "part of CTC".
     *
     * @param  array<int|string, mixed>  $choices  company id => in CTC
     */
    public static function saveGratuity(array $choices): void
    {
        $companies = Company::query()->whereKey(array_keys($choices))->pluck('id');

        DB::transaction(function () use ($choices, $companies) {
            foreach ($companies as $companyId) {
                $inCtc = (bool) $choices[$companyId];
                $profile = CompanyStatutoryProfile::query()->where('company_id', $companyId)->first();

                if ($profile === null && ! $inCtc) {
                    continue;
                }

                $profile ??= new CompanyStatutoryProfile(CompanyStatutoryProfile::defaults() + ['company_id' => $companyId]);

                if ($profile->exists && $profile->gratuity_in_ctc === $inCtc) {
                    continue;
                }

                $profile->gratuity_in_ctc = $inCtc;
                $profile->save();
            }
        });
    }
}
