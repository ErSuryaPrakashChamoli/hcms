<?php

namespace App\Domain\Employment\Services;

use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Support\RecruitmentOffer;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Integration\Exceptions\IntegrationRejected;
use App\Domain\Integration\Models\IntegrationSystem;
use App\Domain\Integration\Services\IntegrationMappings;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Resolution\MasterResolver;
use App\Domain\Organisation\Resolution\ResolutionSession;
use App\Domain\Organisation\Resolution\ResolutionStatus;
use Illuminate\Database\Eloquent\Model;

/**
 * RMS integration: turns the organisation values a recruitment system sends (names as shown there, or codes) into HumIQ
 * records, for one hand-over. For every value, in this order:
 *
 *  1. the HumIQ code the recruitment system sent with it (contract 1.2: chosen there from the lists RecruitmentCatalogue
 *     gives it), when that record exists and applies to the company; a code that no longer does falls back to the name;
 *  2. an explicit mapping saved for this integration (IntegrationMappings: "Business Development" → Sales), checked
 *     against the hire's company (a mapped record that does not apply to the company is asked again);
 *  3. HumIQ's own names and codes through MasterResolver (code, exact name, mappings people confirmed), only among the
 *     records that apply to the company;
 *  4. otherwise a question for HR ("needs review"): map it to an existing record (saved for every later event), or leave
 *     an optional value blank for this event. Nothing is ever created from a recruitment value.
 *
 * The company must be one the connection may hire into (else the event is refused, 403 company_not_permitted); a
 * connection with exactly one company uses it when the value is blank or unknown. The manager is an employee found by
 * employee code, then work e-mail, then a mapping. A salary template or a shift that does not resolve is only noted (pay and
 * the work schedule are HR's decision, never a reason to hold a joiner).
 */
final class RecruitmentMasters
{
    /** Dimension (IntegrationMappings / LinkableEntities alias) => [MasterResolver key, position column]. */
    public const DIMENSIONS = [
        'location' => ['location', 'location_id'],
        'department' => ['department', 'department_id'],
        'designation' => ['designation', 'designation_id'],
        'grade' => ['grade', 'grade_id'],
        'level' => ['level', 'level_id'],
        'employment_type' => ['employment_type', 'employment_type_id'],
        // Contract 1.3: the rest of the planned position.
        'business_unit' => ['business_unit', 'business_unit_id'],
        'division' => ['division', 'division_id'],
        'team' => ['team', 'team_id'],
        'employee_category' => ['employee_category', 'employee_category_id'],
        'work_mode' => ['work_mode', 'work_mode_id'],
        'cost_centre' => ['cost_centre', 'cost_centre_id'],
    ];

    /** The dimensions a salary structure version says it applies to (contract 1.2): its other conditions are named, not listed. */
    public const STRUCTURE_DIMENSIONS = ['location', 'department', 'designation', 'grade', 'level', 'employment_type'];

    public function __construct(private readonly MasterResolver $resolver, private readonly IntegrationMappings $mappings) {}

    /**
     * @param  array<string, scalar>  $answers  the event's review answers (skip.<dimension> = leave blank, manager = none)
     * @return array{position: array<string, int>, manager_id: ?int, salary_structure_id: ?int, shift_id: ?int, questions: list<array<string, mixed>>, notes: list<string>}
     */
    public function resolve(IntegrationSystem $system, RecruitmentOffer $offer, array $answers = []): array
    {
        $session = $this->resolver->session(null, 'integration:'.$system->id);
        $questions = [];
        $notes = [];

        $companyId = $this->company($system, $session, $offer->position['company'] ?? null, $offer->codes['company'] ?? null, $questions, $answers);
        $position = $companyId !== null ? ['company_id' => $companyId] : [];

        foreach (self::DIMENSIONS as $dimension => [$master, $column]) {
            $value = $offer->position[$dimension] ?? null;
            if ($value === null || $companyId === null) {
                continue;
            }
            if (($answers['skip.'.$dimension] ?? null) == 1) {
                $notes[] = ucfirst(str_replace('_', ' ', $dimension))." '{$value}' was left blank by HR.";

                continue;
            }
            $id = $this->byCode($session, $master, $offer->codes[$dimension] ?? null, $companyId)
                ?? $this->dimension($system, $session, $dimension, $master, $value, $companyId, $questions);
            if ($id !== null) {
                $position[$column] = $id;
            }
        }

        $managerId = $this->manager($system, $offer->manager, $answers, $questions);
        $structureId = $this->structure($system, $session, $offer->salaryTemplate, $companyId, $notes);
        $shiftId = $this->shift($system, $session, $offer->position['shift'] ?? null, $offer->codes['shift'] ?? null, $companyId, $notes);

        return ['position' => $position, 'manager_id' => $managerId, 'salary_structure_id' => $structureId, 'shift_id' => $shiftId, 'questions' => $questions, 'notes' => $notes];
    }

    /**
     * @param  list<array<string, mixed>>  $questions
     * @param  array<string, scalar>  $answers  company = the company HR chose for an offer that named none
     */
    private function company(IntegrationSystem $system, ResolutionSession $session, ?string $value, ?string $code, array &$questions, array $answers = []): ?int
    {
        $permitted = $system->permittedCompanyIds();
        if ($permitted === []) {
            throw new IntegrationRejected('This connection has no companies to hire into. Choose them on the connection page.', 'company_not_permitted', 403);
        }
        $id = $this->byCode($session, 'company', $code, null);
        if ($id === null && $value !== null) {
            $mapped = $this->mappings->mapped($system, 'company', $value);
            $id = $mapped instanceof Company ? (int) $mapped->getKey() : null;
            if ($id === null) {
                $resolution = $session->resolve('company', $value);
                $id = $resolution->ok() && $resolution->id > 0 ? (int) $resolution->id : null;
            }
        }
        if ($id !== null) {
            if (! in_array($id, $permitted, true)) {
                throw new IntegrationRejected("This connection may not hire into company '{$value}'.", 'company_not_permitted', 403);
            }

            return $id;
        }
        if (count($permitted) === 1) {
            return $permitted[0];
        }
        if ($value === null && isset($answers['company']) && in_array((int) $answers['company'], $permitted, true)) {
            return (int) $answers['company'];
        }
        $questions[] = ['key' => 'map.company', 'kind' => 'mapping', 'dimension' => 'company', 'value' => $value ?? '(blank)', 'status' => 'unmatched',
            'candidates' => $permitted, 'message' => $value === null ? 'Choose the company to hire into.' : "Company '{$value}' is not known here."];

        return null;
    }

    /** The record with this HumIQ code, when there is one that applies to the company. */
    private function byCode(ResolutionSession $session, string $master, ?string $code, ?int $companyId): ?int
    {
        if ($code === null) {
            return null;
        }
        $resolution = $session->resolve($master, code: $code, companyId: $companyId);

        return $resolution->ok() && $resolution->id > 0 ? (int) $resolution->id : null;
    }

    /** @param  list<array<string, mixed>>  $questions */
    private function dimension(IntegrationSystem $system, ResolutionSession $session, string $dimension, string $master, string $value, int $companyId, array &$questions): ?int
    {
        $label = $session->companyName($companyId);
        $mapped = $this->mappings->mapped($system, $dimension, $value);
        if ($mapped !== null) {
            $code = $mapped->getAttribute('code');
            $check = $code !== null ? $session->resolve($master, code: (string) $code, companyId: $companyId) : null;
            if ($check === null || ($check->ok() && (int) $check->id === (int) $mapped->getKey())) {
                return (int) $mapped->getKey();
            }
            $questions[] = ['key' => "map.{$dimension}", 'kind' => 'mapping', 'dimension' => $dimension, 'value' => $value, 'status' => ResolutionStatus::NotApplicable->value,
                'company_id' => $companyId, 'candidates' => [], 'optional' => true,
                'message' => ucfirst(str_replace('_', ' ', $dimension))." '{$value}' is mapped to a record that does not apply to {$label}."];

            return null;
        }
        $resolution = $session->resolve($master, $value, $companyId);
        if ($resolution->ok() && $resolution->id > 0) {
            return (int) $resolution->id;
        }
        $questions[] = ['key' => "map.{$dimension}", 'kind' => 'mapping', 'dimension' => $dimension, 'value' => $value, 'status' => $resolution->status->value,
            'company_id' => $companyId, 'candidates' => array_values(array_filter(array_map(fn ($c) => $c->id ?? null, $resolution->candidates))), 'optional' => true,
            'message' => ($resolution->error() ?? ucfirst(str_replace('_', ' ', $dimension))." '{$value}' is not known here.")];

        return null;
    }

    /**
     * @param  array{employee_code: ?string, email: ?string}|null  $manager
     * @param  array<string, scalar>  $answers
     * @param  list<array<string, mixed>>  $questions
     */
    private function manager(IntegrationSystem $system, ?array $manager, array $answers, array &$questions): ?int
    {
        if ($manager === null || ($answers['manager'] ?? null) === 'none') {
            return null;
        }
        $employed = fn (?Employee $e) => $e !== null && $e->lifecycle_state !== null && $e->lifecycle_state->isEmployed() ? (int) $e->getKey() : null;
        $found = AccessScope::withoutScoping(function () use ($manager, $employed) {
            if ($manager['employee_code'] !== null) {
                $byCode = Employee::query()->whereRaw('LOWER(employee_code) = ?', [mb_strtolower($manager['employee_code'])])->first();
                if (($id = $employed($byCode)) !== null) {
                    return $id;
                }
            }
            if ($manager['email'] !== null) {
                $byEmail = Employee::query()->whereRaw('LOWER(work_email) = ?', [$manager['email']])->whereNotIn('lifecycle_state', [LifecycleState::Exited->value, LifecycleState::Alumni->value, LifecycleState::NotJoined->value])->get();
                if ($byEmail->count() === 1 && ($id = $employed($byEmail->first())) !== null) {
                    return $id;
                }
            }

            return null;
        });
        if ($found !== null) {
            return $found;
        }
        $value = $manager['employee_code'] ?? $manager['email'];
        $mapped = $this->mappings->mapped($system, 'employee', (string) $value);
        if ($mapped instanceof Employee && ($id = $employed($mapped)) !== null) {
            return $id;
        }
        $questions[] = ['key' => 'map.employee', 'kind' => 'mapping', 'dimension' => 'employee', 'value' => (string) $value, 'status' => 'unmatched', 'candidates' => [], 'optional' => true,
            'message' => "The reporting manager '{$value}' is not an employee here."];

        return null;
    }

    /** @param  list<string>  $notes */
    private function structure(IntegrationSystem $system, ResolutionSession $session, ?string $template, ?int $companyId, array &$notes): ?int
    {
        if ($template === null) {
            return null;
        }
        $mapped = $this->mappings->mapped($system, 'salary_structure', $template);
        if ($mapped instanceof Model) {
            return (int) $mapped->getKey();
        }
        $resolution = $session->resolve('salary_structure', $template, $companyId);
        if ($resolution->ok() && $resolution->id > 0) {
            return (int) $resolution->id;
        }
        $notes[] = "Salary template '{$template}' is not a salary structure here; HR chooses one when drafting the salary.";

        return null;
    }

    /** @param  list<string>  $notes */
    private function shift(IntegrationSystem $system, ResolutionSession $session, ?string $value, ?string $code, ?int $companyId, array &$notes): ?int
    {
        if ($value === null) {
            return null;
        }
        $id = $this->byCode($session, 'shift', $code, $companyId);
        if ($id !== null) {
            return $id;
        }
        $mapped = $this->mappings->mapped($system, 'shift', $value);
        if ($mapped instanceof Model) {
            return (int) $mapped->getKey();
        }
        $resolution = $session->resolve('shift', $value, $companyId);
        if ($resolution->ok() && $resolution->id > 0) {
            return (int) $resolution->id;
        }
        $notes[] = "Shift '{$value}' is not a shift here; HR assigns their work schedule.";

        return null;
    }
}
