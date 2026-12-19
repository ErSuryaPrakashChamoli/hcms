<?php

namespace App\Domain\Employment\Services;

use App\Domain\Attendance\Models\Shift;
use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Compensation\Models\SalaryStructureVersion;
use App\Domain\Configuration\Applicability\EntityApplicability;
use App\Domain\Configuration\Services\OptionLists;
use App\Domain\Employment\Requirements\EmploymentRequirements;
use App\Domain\Employment\Requirements\PositionRequirements;
use App\Domain\Employment\Support\OnboardingDetails;
use App\Domain\Employment\Support\RecruitmentOffer;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Integration\Models\IntegrationMapping;
use App\Domain\Integration\Models\IntegrationSystem;
use App\Domain\Integration\Support\LinkableEntities;
use App\Domain\Organisation\Models\Company;
use App\Domain\People\Models\Qualification;
use App\Domain\Platform\Services\SettingsRepository;
use App\Support\Geography\Countries;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Hand-over contract 1.2 (docs/api/rms-handover-contract.md §7a): the records a recruitment system may choose for a hire,
 * so it sends HumIQ's own codes (RecruitmentOffer: position.codes, offer.salary_template) instead of names HumIQ has to
 * match. Only what the connection may use: its permitted companies and the active records that apply to at least one of them.
 *
 * Every record carries its code, its name, the companies it applies to (null = all of them) and the values already mapped
 * to it for this connection (IntegrationMapping), so the recruitment system recognises its own names.
 *
 * Salary structures are those HR would assign from a yearly CTC: active, with an approved version in force or to come that
 * splits a CTC (not one that works the CTC out from component amounts) and is not only for the employees it names. Each
 * version says from when to when, in which currency and for which codes it applies (`applies_to`); `other_conditions` names
 * the other details (business unit, team, …) it is also narrowed by, which HR checks. No component, formula, parameter or
 * amount is given out.
 *
 * Contract 1.3: also the rest of the planned position, the shifts in use (with their timings) and `onboarding` — which of
 * the joiner's own details HumIQ needs before they may join, which position fields a hire must name, and the values its
 * lists take — so the recruitment system can complete a candidate before handing them over.
 */
final class RecruitmentCatalogue
{
    private const PER_LIST = 5000;

    public function __construct(private readonly EntityApplicability $applicability, private readonly LinkableEntities $entities, private readonly PositionRequirements $requirements,
        private readonly SettingsRepository $settings, private readonly OptionLists $options) {}

    /** @return array<string, array<array-key, mixed>> company, each RecruitmentMasters dimension, shift, salary_structure, onboarding */
    public function for(IntegrationSystem $system): array
    {
        return AccessScope::withoutScoping(function () use ($system) {
            $companies = Company::query()->whereKey($system->permittedCompanyIds())->where('status', 'active')->orderBy('name')->get();
            $codes = $companies->pluck('code', 'id')->map(fn ($code) => (string) $code)->all();
            $aliases = $this->aliases($system);
            $lists = ['company' => $companies->map(fn (Company $c) => ['code' => (string) $c->code, 'name' => (string) $c->name, 'legal_name' => $c->legal_name,
                'aliases' => $aliases['company'][$c->id] ?? []])->values()->all()];

            foreach (array_keys(RecruitmentMasters::DIMENSIONS) as $dimension) {
                $lists[$dimension] = $this->entities->classFor($dimension)::query()->where('status', 'active')->orderBy('name')->limit(self::PER_LIST)->get()
                    ->map(fn (Model $record) => $this->entry($record, $codes, $aliases[$dimension] ?? []))->filter()->values()->all();
            }
            $lists['shift'] = $this->shifts($codes, $aliases['shift'] ?? []);
            $lists['salary_structure'] = $this->structures($codes, $aliases['salary_structure'] ?? []);
            $lists['onboarding'] = ['required' => $this->requiredSections(), 'required_position' => $this->requiredPosition(array_keys($codes)), 'options' => $this->optionValues()];

            return $lists;
        });
    }

    /**
     * @param  array<int, string>  $companies  permitted company id => code
     * @param  array<int, list<string>>  $aliases
     * @return array<string, mixed>|null null when it applies to none of the permitted companies
     */
    private function entry(Model $record, array $companies, array $aliases): ?array
    {
        $applies = $this->companies($record, $companies);

        return $applies === [] ? null : ['code' => (string) $record->getAttribute('code'), 'name' => (string) $record->getAttribute('name'),
            'companies' => $applies, 'aliases' => $aliases[(int) $record->getKey()] ?? []];
    }

    /**
     * The shifts in use. A shift reaches the joiner as a work schedule on the day they join.
     *
     * @param  array<int, string>  $companies
     * @param  array<int, list<string>>  $aliases
     * @return list<array<string, mixed>>
     */
    private function shifts(array $companies, array $aliases): array
    {
        $time = fn (?string $value) => $value !== null ? substr($value, 0, 5) : null;

        return Shift::query()->where('status', 'active')->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', today()->toDateString()))
            ->orderBy('name')->limit(self::PER_LIST)->get()
            ->map(function (Shift $shift) use ($companies, $aliases, $time) {
                $entry = $this->entry($shift, $companies, $aliases);

                return $entry === null ? null : $entry + ['type' => (string) $shift->type, 'start_time' => $time($shift->start_time), 'end_time' => $time($shift->end_time),
                    'full_day_minutes' => (int) $shift->full_day_minutes];
            })->filter()->values()->all();
    }

    /** @return list<string> the joiner's details HumIQ needs before they may join (JoiningReadiness); the bank account is collected here */
    private function requiredSections(): array
    {
        return array_values(array_intersect(OnboardingDetails::SECTIONS, array_map('strval', (array) $this->settings->get(JoiningReadiness::SETTING_SECTIONS, []))));
    }

    /**
     * @param  list<int>  $companyIds
     * @return list<string> the position fields the employment data requirements ask for on a hire into any of the companies
     */
    private function requiredPosition(array $companyIds): array
    {
        $columns = [];
        foreach ($companyIds as $id) {
            $version = $this->requirements->policyFor(['company_id' => $id]);
            $settings = $version !== null ? EmploymentRequirements::normalise((array) $version->settings) : null;
            if ($settings !== null && $settings['required_mode'] !== EmploymentRequirements::OFF) {
                $columns = [...$columns, ...$settings['required_on_hire']];
            }
        }

        return array_keys(array_filter(RecruitmentMasters::DIMENSIONS, fn (array $d) => in_array($d[1], $columns, true)));
    }

    /** @return array<string, array<array-key, string>> the values the fields of `onboarding` and candidate.gender take */
    private function optionValues(): array
    {
        return [
            'salutation' => $this->options->options('salutations'),
            'gender' => (array) config('humiq.people.genders', []),
            'marital_status' => (array) config('humiq.people.marital_statuses', []),
            'family_relation' => $this->options->options('family_relations'),
            'qualification_mode' => $this->options->options('qualification_modes'),
            'state' => (array) config('humiq.compliance.states', []),
            'country' => Countries::all(),
            'blood_group' => array_values((array) config('humiq.people.blood_groups', [])),
            'qualification' => Qualification::query()->where('status', 'active')->orderBy('name')->limit(self::PER_LIST)->pluck('name')->map(fn ($name) => (string) $name)->all(),
        ];
    }

    /**
     * @param  array<int, string>  $companies
     * @return list<string>|null the permitted companies it applies to, null for all of them
     */
    private function companies(Model $record, array $companies): ?array
    {
        $reach = $this->applicability->reach($record);

        return $reach === null || array_diff(array_keys($companies), $reach) === [] ? null : array_values(array_intersect_key($companies, array_flip($reach)));
    }

    /**
     * @param  array<int, string>  $companies
     * @param  array<int, list<string>>  $aliases
     * @return list<array<string, mixed>>
     */
    private function structures(array $companies, array $aliases): array
    {
        $versions = SalaryStructureVersion::query()->whereIn('status', SalaryStructureVersion::APPROVED)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', today()->toDateString()))
            ->orderBy('effective_from')->get()
            ->filter(fn (SalaryStructureVersion $v) => $v->formulaOptions()['ctc_mode'] === 'ctc'
                && ($v->company_id === null || isset($companies[(int) $v->company_id]))
                && ! ($v->restrictions() === [] && $v->employeeIds() !== []));
        $dimensionCodes = $this->codesFor($versions);

        return SalaryStructure::query()->where('status', 'active')->whereKey($versions->pluck('salary_structure_id')->unique()->all())->orderBy('name')->limit(self::PER_LIST)->get()
            ->map(function (SalaryStructure $structure) use ($versions, $companies, $aliases, $dimensionCodes) {
                $entry = $this->entry($structure, $companies, $aliases);

                return $entry === null ? null : $entry + ['versions' => $versions->where('salary_structure_id', $structure->id)
                    ->map(fn (SalaryStructureVersion $v) => $this->version($v, $companies, $dimensionCodes))->values()->all()];
            })->filter()->values()->all();
    }

    /**
     * @param  array<int, string>  $companies
     * @param  array<string, array<int, string>>  $dimensionCodes
     * @return array<string, mixed>
     */
    private function version(SalaryStructureVersion $version, array $companies, array $dimensionCodes): array
    {
        $appliesTo = [];
        $other = [];
        $dimensions = self::structureDimensions();
        foreach ($version->restrictions() as $column => $ids) {
            $dimension = $dimensions[$column] ?? null;
            if ($dimension === null) {
                $other[] = SalaryStructureVersion::dimensions()[$column];

                continue;
            }
            $appliesTo[$dimension] = array_values(array_intersect_key($dimensionCodes[$dimension] ?? [], array_flip($ids)));
        }

        return ['effective_from' => $version->effective_from->toDateString(), 'effective_to' => $version->effective_to?->toDateString(), 'currency' => (string) $version->currency,
            'company' => $version->company_id !== null ? $companies[(int) $version->company_id] : null,
            'applies_to' => (object) $appliesTo, 'other_conditions' => $other];
    }

    /**
     * The codes of every record the versions are narrowed to, read once per dimension.
     *
     * @param  Collection<int, SalaryStructureVersion>  $versions
     * @return array<string, array<int, string>>
     */
    private function codesFor(Collection $versions): array
    {
        $codes = [];
        foreach (self::structureDimensions() as $column => $dimension) {
            $ids = $versions->flatMap(fn (SalaryStructureVersion $v) => $v->restrictions()[$column] ?? [])->unique()->values()->all();
            $codes[$dimension] = $ids === [] ? [] : $this->entities->classFor($dimension)::query()->whereKey($ids)->pluck('code', 'id')->map(fn ($code) => (string) $code)->all();
        }

        return $codes;
    }

    /** @return array<string, string> position column => dimension, of what a version says it applies to */
    private static function structureDimensions(): array
    {
        return array_column(array_map(fn (string $d) => [$d, RecruitmentMasters::DIMENSIONS[$d][1]], RecruitmentMasters::STRUCTURE_DIMENSIONS), 0, 1);
    }

    /** @return array<string, array<int, list<string>>> dimension => record id => the recruitment system's own values for it */
    private function aliases(IntegrationSystem $system): array
    {
        $aliases = [];
        IntegrationMapping::query()->where('integration_system_id', $system->id)->where('status', 'active')
            ->whereIn('dimension', [...RecruitmentOffer::POSITION_FIELDS, 'salary_structure'])->orderBy('id')->get(['dimension', 'external_value', 'humiq_id'])
            ->each(function (IntegrationMapping $mapping) use (&$aliases) {
                $aliases[$mapping->dimension][(int) $mapping->humiq_id][] = (string) $mapping->external_value;
            });

        return $aliases;
    }
}
