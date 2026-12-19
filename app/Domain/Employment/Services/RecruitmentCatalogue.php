<?php

namespace App\Domain\Employment\Services;

use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Compensation\Models\SalaryStructureVersion;
use App\Domain\Configuration\Applicability\EntityApplicability;
use App\Domain\Employment\Support\RecruitmentOffer;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Integration\Models\IntegrationMapping;
use App\Domain\Integration\Models\IntegrationSystem;
use App\Domain\Integration\Support\LinkableEntities;
use App\Domain\Organisation\Models\Company;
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
 * the HumIQ-only details (business unit, team, …) it is also narrowed by, which a recruitment system cannot send. No
 * component, formula, parameter or amount is given out.
 */
final class RecruitmentCatalogue
{
    private const PER_LIST = 5000;

    public function __construct(private readonly EntityApplicability $applicability, private readonly LinkableEntities $entities) {}

    /** @return array<string, list<array<string, mixed>>> company, each RecruitmentMasters dimension, salary_structure */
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
            $lists['salary_structure'] = $this->structures($codes, $aliases['salary_structure'] ?? []);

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
        $columns = array_column(RecruitmentMasters::DIMENSIONS, 1);
        foreach ($version->restrictions() as $column => $ids) {
            $at = array_search($column, $columns, true);
            if ($at === false) {
                $other[] = SalaryStructureVersion::dimensions()[$column];

                continue;
            }
            $dimension = array_keys(RecruitmentMasters::DIMENSIONS)[$at];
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
        foreach (RecruitmentMasters::DIMENSIONS as $dimension => [, $column]) {
            $ids = $versions->flatMap(fn (SalaryStructureVersion $v) => $v->restrictions()[$column] ?? [])->unique()->values()->all();
            $codes[$dimension] = $ids === [] ? [] : $this->entities->classFor($dimension)::query()->whereKey($ids)->pluck('code', 'id')->map(fn ($code) => (string) $code)->all();
        }

        return $codes;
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
