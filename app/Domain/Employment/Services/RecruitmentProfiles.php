<?php

namespace App\Domain\Employment\Services;

use App\Domain\Configuration\Services\OptionLists;
use App\Domain\Employment\Actions\ChangeStatutoryIdentityAction;
use App\Domain\Employment\Exceptions\ProfileChangeRefused;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeeStatutoryDetail;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Support\OnboardingDetails;
use App\Domain\Employment\Support\RecruitmentOffer;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Integration\Models\IntegrationSystem;
use App\Domain\Lifecycle\Services\Timeline;
use App\Domain\People\Actions\ChangeAddressAction;
use App\Domain\People\Actions\ChangeEmergencyContactAction;
use App\Domain\People\Actions\ChangeExperienceAction;
use App\Domain\People\Actions\ChangeFamilyMemberAction;
use App\Domain\People\Actions\ChangeQualificationAction;
use App\Domain\People\Models\Person;
use App\Domain\People\Models\PersonAddress;
use App\Domain\People\Models\PersonEmergencyContact;
use App\Domain\People\Models\PersonExperience;
use App\Domain\People\Models\PersonFamilyMember;
use App\Domain\People\Models\PersonQualification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * RMS integration, contract 1.3: files what the recruitment system collected from the candidate (OnboardingDetails, and the
 * candidate's own name, birth date, gender and contact) on the upcoming joiner's profile, so HR does not type it again.
 * Called by RecruitmentHandOvers inside the hub's transaction; before joining only, never for a returning employee (their
 * profile is HR's: the details are kept on the hand-over for HR to compare).
 *
 * The last values received stay on the hand-over, which is how a real change in the recruitment system is told from HR's
 * correction here:
 * - a single value (personal, statutory, candidate) is written when the recruitment system changed it since it last sent it, or
 *   when nothing is recorded here yet. A value HR corrected stays, however often the old one is sent again;
 * - a list (addresses, family, education, …) follows the recruitment system as a whole while its records here are exactly as
 *   they were filed. Once HR adds, changes, verifies or removes one, the list is HR's and is left alone;
 * - a section or field that is absent never clears anything, and an older event never overwrites a newer one.
 *
 * Nothing received is verified by it: verification stays HumIQ's. Records are written through the same actions as HR's changes
 * (their fileAsSystem()), each audited with the source as the reason; the requirement to have the matching document on file
 * first (HR's forms) does not apply, because the documents of a hand-over arrive after it. What was filed and what was left
 * is on the joiner's timeline, without values.
 */
final class RecruitmentProfiles
{
    /** List sections => the person's record they are filed as, and the one action that writes it. */
    private const RECORDS = [
        'address' => [PersonAddress::class, ChangeAddressAction::class],
        'emergency_contact' => [PersonEmergencyContact::class, ChangeEmergencyContactAction::class],
        'family' => [PersonFamilyMember::class, ChangeFamilyMemberAction::class],
        'education' => [PersonQualification::class, ChangeQualificationAction::class],
        'previous_employment' => [PersonExperience::class, ChangeExperienceAction::class],
    ];

    /** Yes/no columns: a row without an answer is "no" (the columns are never null). */
    private const FLAGS = ['is_dependent', 'is_highest'];

    public function __construct(private readonly Timeline $timeline, private readonly OptionLists $options, private readonly ChangeStatutoryIdentityAction $statutory) {}

    /**
     * Keeps what the event says about the person on the hand-over and files it on their profile.
     *
     * @param  bool  $candidateWins  candidate.updated on a hand-over from before 1.3, where nothing says what was sent before:
     *                               the candidate fields are written as they always were
     * @return array{candidate: list<string>, filed: list<string>, kept: list<string>} candidate fields written; sections written; sections left as they were here
     */
    public function receive(RecruitmentHandOver $handOver, Employee $employee, IntegrationSystem $system, RecruitmentOffer $offer, Carbon $at, bool $candidateWins = false): array
    {
        $before = (array) ($handOver->onboarding ?? []);
        $now = $this->merge($handOver, $offer, $before, $at);
        $candidateWins = $candidateWins && ! isset($before['candidate']);
        $result = ['candidate' => [], 'filed' => [], 'kept' => []];
        $handOver->onboarding = $now === [] ? null : $now;
        if ($handOver->returning) {
            $handOver->save();

            return $result;
        }

        $reason = "Candidate details from {$system->name}";
        $records = (array) ($handOver->onboarding_records ?? []);
        $sent = fn (string $section) => isset($now[$section]) && $now[$section] !== ($before[$section] ?? null);

        $person = Person::query()->findOrFail($employee->person_id);
        if ($sent('candidate')) {
            [$update] = $this->differences($person, $now['candidate'], $candidateWins ? null : ($before['candidate'] ?? []));
            $update === [] || $person->withAuditReason($reason)->update($update);
            $result['candidate'] = array_keys($update);
        }

        if ($sent('personal')) {
            [$update, $left] = $this->differences($person, $now['personal'], $before['personal'] ?? []);
            if (($update['is_fresher'] ?? false) === true && ! $this->clear($employee, 'previous_employment', $records, $reason)) {
                unset($update['is_fresher']); // HR recorded earlier employment here
                $result['kept'][] = 'previous_employment';
            }
            $update === [] || $person->withAuditReason($reason)->update($update);
            $result = $this->note($result, 'personal', $update !== [], $left);
        }

        foreach (array_keys(self::RECORDS) as $section) {
            if ($sent($section)) {
                $filed = $this->list($employee, $section, $now[$section], $records, $reason);
                $result = $this->note($result, $section, $filed, ! $filed);
            }
        }

        if ($sent('statutory')) {
            $detail = EmployeeStatutoryDetail::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)->first();
            [$update, $left] = $this->differences($detail, $now['statutory'], $before['statutory'] ?? []);
            $update === [] || $this->statutory->fileAsSystem($employee, $update, $reason);
            $result = $this->note($result, 'statutory', $update !== [], $left);
        }

        $handOver->onboarding_records = $records === [] ? null : $records;
        $handOver->save();

        if ($result['filed'] !== [] || $result['kept'] !== []) {
            $lines = array_filter([
                $result['filed'] !== [] ? 'Added to the profile: '.implode(', ', OnboardingDetails::labels($result['filed'])).'.' : null,
                $result['kept'] !== [] ? 'Recorded here already and not changed: '.implode(', ', OnboardingDetails::labels($result['kept'])).'. Compare them under "Details from recruitment".' : null,
            ]);
            $this->timeline->record($employee, 'personal', "Details received from {$system->name}", now(), implode("\n", $lines), $handOver,
                ['integration' => $system->code, 'filed' => $result['filed'], 'kept' => $result['kept']]);
        }

        return $result;
    }

    /**
     * What was kept with what this event says on top, section by section: a set of fields keeps the ones the event leaves out, a
     * list is replaced. Stamps the time of every field and section taken (field_versions).
     *
     * @param  array<string, mixed>  $kept
     * @return array<string, mixed>
     */
    private function merge(RecruitmentHandOver $handOver, RecruitmentOffer $offer, array $kept, Carbon $at): array
    {
        $versions = (array) ($handOver->field_versions ?? []);
        $take = function (string $key) use (&$versions, $at): bool {
            if (isset($versions[$key]) && Carbon::parse($versions[$key])->gt($at)) {
                return false;
            }
            $versions[$key] = RecruitmentHandOver::stamp($at);

            return true;
        };
        $candidate = array_filter($offer->candidate, fn (string $field) => $take('candidate.'.$field), ARRAY_FILTER_USE_KEY);
        $sections = array_filter($offer->onboarding ?? [], fn (string $section) => $take('onboarding.'.$section), ARRAY_FILTER_USE_KEY);

        $now = $kept;
        foreach (($candidate !== [] ? ['candidate' => $candidate] : []) + $sections as $section => $value) {
            $now[$section] = isset(self::RECORDS[$section]) ? $value : array_replace((array) ($kept[$section] ?? []), $value);
            isset(self::RECORDS[$section]) || ksort($now[$section]);
        }
        // Fresher and earlier employment exclude each other: the one this event speaks of is the candidate's answer.
        if (($sections['personal']['is_fresher'] ?? false) === true) {
            unset($now['previous_employment']);
        } elseif (isset($sections['previous_employment']) && ($now['personal']['is_fresher'] ?? false) === true) {
            $now['personal']['is_fresher'] = false;
        }
        $handOver->field_versions = $versions;

        return $now;
    }

    /**
     * @param  array<string, mixed>  $sent
     * @param  array<string, mixed>|null  $before  what was sent earlier; null writes every difference
     * @return array{0: array<string, mixed>, 1: bool} the fields to write, and whether another value recorded here was left
     */
    private function differences(?Model $record, array $sent, ?array $before): array
    {
        $update = [];
        $left = false;
        foreach ($sent as $field => $value) {
            $current = $record?->getAttribute($field);
            $current = $current instanceof \DateTimeInterface ? $current->format('Y-m-d') : ($current instanceof \BackedEnum ? $current->value : $current);
            if ((string) $current === (string) (is_bool($value) ? (int) $value : $value) || ($value === false && ! $current)) {
                continue;
            }
            $known = $before !== null && array_key_exists($field, $before);
            if ($before === null || ($known ? $before[$field] !== $value : blank($current) || $current === false)) {
                $update[$field] = $value;
            } elseif (! $known) {
                $left = true;
            }
        }

        return [$update, $left];
    }

    /**
     * Files a list, record by record in the order sent. False when HR has the list in hand.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, array<int|string, string>>  $records  section => record id => fingerprint as filed
     */
    private function list(Employee $employee, string $section, array $rows, array &$records, string $reason): bool
    {
        [$class, $action] = self::RECORDS[$section];
        $existing = $this->asFiled($employee, $section, $records);
        if ($existing === null) {
            return false;
        }
        try {
            app($action)->fileAsSystem($employee, array_map(fn (array $row, int $i) => $this->attributes($section, $row, $i), $rows, array_keys($rows)), $existing, $reason);
        } catch (ProfileChangeRefused) {
            return false; // a nominee or insured family member, or earlier employment of someone HR marked as a fresher
        }
        $records[$section] = $class::query()->where('person_id', $employee->person_id)->orderBy('id')->get()->mapWithKeys(fn (Model $r) => [(int) $r->getKey() => self::fingerprint($r)])->all();

        return true;
    }

    /**
     * Removes the list's records when they are still as they were filed (true also when there are none).
     *
     * @param  array<string, array<int|string, string>>  $records
     */
    private function clear(Employee $employee, string $section, array &$records, string $reason): bool
    {
        $existing = $this->asFiled($employee, $section, $records);
        if ($existing === null) {
            return false;
        }
        app(self::RECORDS[$section][1])->fileAsSystem($employee, [], $existing, $reason);
        unset($records[$section]);

        return true;
    }

    /**
     * The person's records of a section when they are exactly the ones filed from the hand-over, as filed (none for both is
     * the first time); null when HR added, changed or removed any.
     *
     * @param  array<string, array<int|string, string>>  $records
     * @return list<Model>|null
     */
    private function asFiled(Employee $employee, string $section, array $records): ?array
    {
        $filed = (array) ($records[$section] ?? []);
        $existing = self::RECORDS[$section][0]::query()->where('person_id', $employee->person_id)->orderBy('id')->lockForUpdate()->get();
        $same = $existing->count() === count($filed) && $existing->every(fn (Model $r) => ($filed[(int) $r->getKey()] ?? null) === self::fingerprint($r));

        return $same ? array_values($existing->all()) : null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed> every column of the section: what the row leaves out is empty
     */
    private function attributes(string $section, array $row, int $position): array
    {
        $columns = OnboardingDetails::FIELDS[$section];
        $attributes = $row + array_fill_keys(array_intersect($columns, self::FLAGS), false) + array_fill_keys($columns, null);
        if ($section === 'emergency_contact') {
            // Their relation is plain text here: a relationship code is written as its name.
            $attributes['relation'] = $this->options->labels('family_relations')[$attributes['relation'] ?? ''] ?? $attributes['relation'];
            $attributes['priority'] = min($position + 1, 9);
        }
        if ($section === 'education') {
            $attributes += ['qualification_id' => null, 'specialisation_id' => null]; // found again from the names
        }

        return $attributes;
    }

    /** Keyed, so the hand-over never carries a guessable digest of personal data. Empty columns do not count. */
    public static function fingerprint(Model $record): string
    {
        $values = array_filter(array_map(fn ($v) => (string) $v, Arr::except($record->getAttributes(), ['tenant_id', 'person_id', 'created_at', 'updated_at'])), fn (string $v) => $v !== '' && $v !== '0');
        ksort($values);

        return hash_hmac('sha256', (string) json_encode($values), (string) config('app.key'));
    }

    /**
     * @param  array{candidate: list<string>, filed: list<string>, kept: list<string>}  $result
     * @return array{candidate: list<string>, filed: list<string>, kept: list<string>}
     */
    private function note(array $result, string $section, bool $filed, bool $kept): array
    {
        if ($filed) {
            $result['filed'][] = $section;
        }
        if ($kept && ! in_array($section, $result['kept'], true)) {
            $result['kept'][] = $section;
        }

        return $result;
    }
}
