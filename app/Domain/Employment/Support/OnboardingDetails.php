<?php

namespace App\Domain\Employment\Support;

use App\Domain\Configuration\Services\OptionLists;
use App\Domain\Employment\Actions\ChangeStatutoryIdentityAction;
use App\Domain\Integration\Exceptions\IntegrationRejected;
use App\Domain\Onboarding\Support\ProfileSections;
use App\Domain\People\Actions\ChangeAddressAction;
use App\Domain\People\Actions\ChangeEmergencyContactAction;
use App\Domain\People\Actions\ChangeExperienceAction;
use App\Domain\People\Actions\ChangeFamilyMemberAction;
use App\Domain\People\Actions\ChangeQualificationAction;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Hand-over contract 1.3 (docs/api/rms-handover-contract.md §4a): the `onboarding` block of a recruitment event — what the
 * recruitment system collected from the candidate before handing over — read and checked once, under the same rules as
 * HR's own forms (the rules() of the profile actions). Its sections are HumIQ's profile sections (ProfileSections).
 *
 *   personal {salutation, marital_status, nationality, blood_group, is_fresher}, address [], emergency_contact [], family [],
 *   education [], previous_employment [], statutory {pan, aadhaar_reference, uan, pf_number, esic_number}
 *
 * A section, field or list that is absent, null or empty is "not maintained by the recruitment system" and is left out of the
 * result, so it never clears anything. A malformed value refuses the event (invalid_payload) naming where it is
 * (`onboarding.family.0.relation`, rows counted from 0), never the value. Anything else in the block is ignored: bank details
 * are not part of the contract, and whether the sender verified something is not HumIQ's verification.
 */
final class OnboardingDetails
{
    /** In the order they are filed and shown. */
    public const SECTIONS = ['personal', 'address', 'emergency_contact', 'family', 'education', 'previous_employment', 'statutory'];

    /** Sections that are one set of fields; the others are lists of rows. */
    public const SINGLE = ['personal', 'statutory'];

    public const FIELDS = [
        'personal' => ['salutation', 'marital_status', 'nationality', 'blood_group', 'is_fresher'],
        'address' => ['type', 'address_line_1', 'address_line_2', 'city', 'state_code', 'postal_code', 'country_code'],
        'emergency_contact' => ['name', 'relation', 'phone', 'alternate_phone', 'email'],
        'family' => ['name', 'relation', 'date_of_birth', 'gender', 'phone', 'is_dependent', 'occupation'],
        'education' => ['qualification', 'specialisation', 'institution', 'board_or_university', 'year_started', 'year_of_completion', 'grade_or_score', 'mode', 'is_highest'],
        'previous_employment' => ['employer', 'designation', 'from_date', 'to_date', 'location', 'reason_for_leaving'],
        'statutory' => ChangeStatutoryIdentityAction::FIELDS,
    ];

    public const MAX_ROWS = 20;

    private const DATES = ['date_of_birth', 'from_date', 'to_date'];

    /** @return array<string, mixed>|null only the sections with something in them; null when there are none */
    public static function from(mixed $block): ?array
    {
        if ($block === null) {
            return null;
        }
        is_array($block) || self::refuse('onboarding', 'must be an object');
        $out = [];
        foreach (self::SECTIONS as $section) {
            $value = $block[$section] ?? null;
            if ($value === null || $value === []) {
                continue;
            }
            is_array($value) || self::refuse("onboarding.{$section}", 'must be '.(in_array($section, self::SINGLE, true) ? 'an object' : 'a list'));
            $read = in_array($section, self::SINGLE, true) ? self::row($section, $value, "onboarding.{$section}") : self::rows($section, $value);
            if ($read !== []) {
                $out[$section] = $read;
            }
        }
        if (($out['personal']['is_fresher'] ?? false) === true && isset($out['previous_employment'])) {
            self::refuse('onboarding.previous_employment', 'must be empty for a fresher (onboarding.personal.is_fresher is true)');
        }

        return $out === [] ? null : $out;
    }

    /**
     * @param  list<string>  $sections
     * @return list<string> their names as HR knows them
     */
    public static function labels(array $sections): array
    {
        return array_map(fn (string $section) => ProfileSections::label($section), $sections);
    }

    /**
     * @param  array<array-key, mixed>  $list
     * @return list<array<string, mixed>>
     */
    private static function rows(string $section, array $list): array
    {
        array_is_list($list) || self::refuse("onboarding.{$section}", 'must be a list');
        count($list) <= self::MAX_ROWS || self::refuse("onboarding.{$section}", 'has more than '.self::MAX_ROWS.' rows');
        $rows = [];
        foreach ($list as $i => $item) {
            is_array($item) || self::refuse("onboarding.{$section}.{$i}", 'must be an object');
            $row = self::row($section, $item, "onboarding.{$section}.{$i}");
            if ($section === 'education' && isset($row['year_started'], $row['year_of_completion']) && $row['year_started'] > $row['year_of_completion']) {
                self::refuse("onboarding.education.{$i}.year_started", 'is after the year of completion');
            }
            $rows[] = $row;
        }
        if ($section === 'education') {
            // One highest qualification per person: the first one marked.
            $first = array_key_first(array_filter($rows, fn (array $r) => $r['is_highest'] ?? false));
            $rows = array_map(fn (array $r, int $i) => array_key_exists('is_highest', $r) ? ['is_highest' => $i === $first] + $r : $r, $rows, array_keys($rows));
        }

        return $rows;
    }

    /**
     * @param  array<array-key, mixed>  $item
     * @return array<string, mixed> only the fields given
     */
    private static function row(string $section, array $item, string $path): array
    {
        $row = [];
        foreach (self::FIELDS[$section] as $field) {
            $value = $item[$field] ?? null;
            $value === null || is_scalar($value) || self::refuse("{$path}.{$field}", 'must be a single value');
            $value = is_string($value) ? trim($value) : $value;
            if ($value !== null && $value !== '') {
                $row[$field] = is_float($value) ? (string) $value : $value;
            }
        }
        if ($section === 'statutory') {
            // As people write them: ABCDE1234F, 1234 5678 9012.
            $row = array_map(fn ($v) => strtoupper(preg_replace('/\s+/', '', (string) $v) ?? ''), $row);
            $row = isset($row['aadhaar_reference']) ? ['aadhaar_reference' => str_replace('-', '', $row['aadhaar_reference'])] + $row : $row;
        }
        if (isset($row['country_code'])) {
            $row['country_code'] = strtoupper((string) $row['country_code']);
        }

        foreach (Validator::make($row, self::rules($section))->errors()->messages() as $field => $messages) {
            self::refuse("{$path}.{$field}", self::problem((string) $field, $messages[0]));
        }

        foreach ($row as $field => $value) {
            $row[$field] = match (true) {
                in_array($field, ['is_fresher', 'is_dependent', 'is_highest'], true) => filter_var($value, FILTER_VALIDATE_BOOLEAN),
                in_array($field, ['year_started', 'year_of_completion'], true) => (int) $value,
                in_array($field, self::DATES, true) => substr((string) $value, 0, 10),
                default => (string) $value,
            };
        }
        ksort($row);

        return $row;
    }

    /** @return array<string, mixed> the rules HR's own forms use for these fields */
    private static function rules(string $section): array
    {
        $lists = app(OptionLists::class);
        $rules = match ($section) {
            'personal' => [
                'salutation' => ['nullable', Rule::in(array_keys($lists->labels('salutations')))],
                'marital_status' => ['nullable', Rule::in(array_keys((array) config('humiq.people.marital_statuses', [])))],
                'nationality' => ['nullable', 'string', 'max:64'],
                'blood_group' => ['nullable', Rule::in((array) config('humiq.people.blood_groups', []))],
                'is_fresher' => ['nullable', 'boolean'],
            ],
            'address' => app(ChangeAddressAction::class)->rules(),
            'emergency_contact' => app(ChangeEmergencyContactAction::class)->rules(),
            'family' => app(ChangeFamilyMemberAction::class)->rules(),
            'education' => app(ChangeQualificationAction::class)->rules(),
            'previous_employment' => app(ChangeExperienceAction::class)->rules(),
            'statutory' => ChangeStatutoryIdentityAction::rules(),
        };
        $rules = array_intersect_key($rules, array_flip(self::FIELDS[$section]));
        foreach (array_intersect(self::DATES, array_keys($rules)) as $field) {
            $rules[$field] = ['bail', 'date_format:Y-m-d', ...$rules[$field]];
        }

        return $rules;
    }

    /** The validator's sentence about the field, never repeating what was sent. */
    private static function problem(string $field, string $message): string
    {
        $named = preg_replace('/^The '.preg_quote(str_replace('_', ' ', $field), '/').'( field)? /i', '', $message) ?? $message;

        return rtrim(mb_substr($named, 0, 160), '.');
    }

    private static function refuse(string $path, string $problem): never
    {
        throw new IntegrationRejected("{$path} {$problem}.", 'invalid_payload');
    }
}
