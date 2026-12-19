<?php

namespace App\Domain\Employment\Support;

use App\Domain\Integration\Exceptions\IntegrationRejected;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * RMS integration: the `data` block of a recruitment event, read and checked once (docs/architecture/rms-integration.md
 * §Payload). References are the recruitment system's business codes. Field presence is explicit: a candidate field that is
 * absent or null is "not maintained by the recruitment system" and never clears a HumIQ value; only the fields present
 * with a value are in `$candidate`. A malformed field refuses the event (invalid_payload, naming the field).
 *
 *   candidate {id, first_name, middle_name, last_name, date_of_birth, gender, personal_email, personal_phone},
 *   application_id, requisition_id,
 *   offer {id, status, released_at, accepted_at, expected_joining_date, ctc, variable_pay, joining_bonus, currency, salary_template},
 *   position {company, location, department, designation, grade, level, employment_type, business_unit, division, team,
 *     employee_category, work_mode, cost_centre, shift, codes {the same fields}},
 *   manager {employee_code, email} | null, documents [{type, file_name, url, sha256}], reason? (not-joined reason code),
 *   onboarding {the joiner's own details: OnboardingDetails}
 *
 * offer.ctc is the CTC of one year; offer.variable_pay the part of it that is variable (never more than it);
 * offer.joining_bonus is paid once and is not in it. position.codes are HumIQ's own codes, chosen in the recruitment
 * system from the lists HumIQ gives it (GET …/masters): tried before the names.
 */
final class RecruitmentOffer
{
    /** Every one but `shift` is a column of the planned position; the shift becomes a work schedule on joining day. */
    public const POSITION_FIELDS = ['company', 'location', 'department', 'designation', 'grade', 'level', 'employment_type',
        'business_unit', 'division', 'team', 'employee_category', 'work_mode', 'cost_centre', 'shift'];

    public const CANDIDATE_FIELDS = ['first_name', 'middle_name', 'last_name', 'date_of_birth', 'gender', 'personal_email', 'personal_phone'];

    /** Recruitment-system gender words → HumIQ's genders (config humiq.people.genders keys). */
    private const GENDERS = ['male' => 'male', 'm' => 'male', 'man' => 'male', 'female' => 'female', 'f' => 'female', 'woman' => 'female',
        'non_binary' => 'non_binary', 'non-binary' => 'non_binary', 'nonbinary' => 'non_binary', 'other' => 'non_binary',
        'undisclosed' => 'undisclosed', 'prefer_not_to_say' => 'undisclosed', 'prefer not to say' => 'undisclosed', 'not_disclosed' => 'undisclosed'];

    /**
     * @param  array<string, string>  $candidate  only the fields present with a value
     * @param  array<string, string|null>  $position
     * @param  array{employee_code: ?string, email: ?string}|null  $manager
     * @param  list<array{type: string, file_name: string, url: string, sha256: string}>  $documents
     * @param  list<array{type: string, problem: string}>  $documentProblems
     * @param  array<string, string>  $codes  position field => HumIQ code, only the fields sent with one
     * @param  array<string, mixed>|null  $onboarding  the sections sent with something in them (OnboardingDetails)
     */
    public function __construct(
        public readonly string $candidateReference,
        public readonly string $applicationReference,
        public readonly ?string $offerReference,
        public readonly ?string $requisitionReference,
        public readonly array $candidate,
        public readonly ?string $offerStatus,
        public readonly ?Carbon $releasedAt,
        public readonly ?Carbon $acceptedAt,
        public readonly ?Carbon $expectedJoiningDate,
        public readonly ?string $ctc,
        public readonly ?string $currency,
        public readonly ?string $salaryTemplate,
        public readonly array $position,
        public readonly ?array $manager,
        public readonly array $documents,
        public readonly array $documentProblems,
        public readonly ?string $reason,
        /** candidate.handed_over: {reference, handed_over_at: ?Carbon, preboarding_completed_at: ?Carbon}, null when absent */
        public readonly ?array $handover = null,
        public readonly ?string $variablePay = null,
        public readonly ?string $joiningBonus = null,
        public readonly array $codes = [],
        public readonly ?array $onboarding = null,
    ) {}

    /** The application reference an event is about (the hub stores it at receipt), or null when it has none. */
    public static function subject(array $data): ?string
    {
        return self::text($data['application_id'] ?? null, 191);
    }

    /** @param  array<string, mixed>  $data */
    public static function from(array $data): self
    {
        $candidate = is_array($data['candidate'] ?? null) ? $data['candidate'] : [];
        $offer = is_array($data['offer'] ?? null) ? $data['offer'] : [];
        $position = is_array($data['position'] ?? null) ? $data['position'] : [];

        $candidateRef = self::text($candidate['id'] ?? null, 191) ?? self::refuse('candidate.id is required (the recruitment system\'s candidate code).');
        $applicationRef = self::text($data['application_id'] ?? null, 191) ?? self::refuse('application_id is required (the recruitment system\'s application code).');

        $fields = [];
        foreach (['first_name' => 100, 'middle_name' => 100, 'last_name' => 100] as $field => $max) {
            if (($value = self::text($candidate[$field] ?? null, null)) !== null) {
                mb_strlen($value) <= $max || self::refuse("candidate.{$field} is longer than {$max} characters.");
                $fields[$field] = $value;
            }
        }
        if (($dob = self::text($candidate['date_of_birth'] ?? null, 10)) !== null) {
            $date = self::date($dob) ?? self::refuse('candidate.date_of_birth must be a date (YYYY-MM-DD).');
            $date->lt(now()->startOfDay()) || self::refuse('candidate.date_of_birth must be in the past.');
            $fields['date_of_birth'] = $date->toDateString();
        }
        if (($gender = self::text($candidate['gender'] ?? null, 40)) !== null) {
            $fields['gender'] = self::GENDERS[mb_strtolower($gender)] ?? self::refuse('candidate.gender is not one HumIQ knows (male, female, non_binary, undisclosed).');
        }
        if (($email = self::text($candidate['personal_email'] ?? null, null)) !== null) {
            (mb_strlen($email) <= 255 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) || self::refuse('candidate.personal_email is not a valid e-mail address.');
            $fields['personal_email'] = mb_strtolower($email);
        }
        if (($phone = self::text($candidate['personal_phone'] ?? null, null)) !== null) {
            preg_match('/^\+?[0-9 ()\-.]{6,32}$/', $phone) === 1 || self::refuse('candidate.personal_phone is not a phone number.');
            $fields['personal_phone'] = $phone;
        }

        $places = [];
        $codes = [];
        $sentCodes = is_array($position['codes'] ?? null) ? $position['codes'] : [];
        foreach (self::POSITION_FIELDS as $field) {
            if (($code = self::text($sentCodes[$field] ?? null, 64)) !== null) {
                $codes[$field] = $code;
            }
            $places[$field] = self::text($position[$field] ?? null, 191) ?? $code;
        }

        $manager = null;
        if (is_array($data['manager'] ?? null)) {
            $code = self::text($data['manager']['employee_code'] ?? null, 64);
            $managerEmail = self::text($data['manager']['email'] ?? null, 255);
            $manager = $code === null && $managerEmail === null ? null : ['employee_code' => $code, 'email' => $managerEmail !== null ? mb_strtolower($managerEmail) : null];
        }

        $ctc = self::amount($offer, 'ctc');
        $variablePay = self::amount($offer, 'variable_pay');
        if ($variablePay !== null && $ctc !== null && round((float) $variablePay, 2) > round((float) $ctc, 2)) {
            self::refuse('offer.variable_pay is part of offer.ctc and cannot be more than it.');
        }
        $joiningBonus = self::amount($offer, 'joining_bonus');
        $currency = self::text($offer['currency'] ?? null, 8);
        if ($currency !== null) {
            preg_match('/^[A-Za-z]{3}$/', $currency) === 1 || self::refuse('offer.currency must be a three-letter code.');
            $currency = strtoupper($currency);
        }
        $joining = self::text($offer['expected_joining_date'] ?? null, 32);
        $joiningDate = $joining === null ? null : (self::date($joining) ?? self::refuse('offer.expected_joining_date must be a date (YYYY-MM-DD).'));

        [$documents, $problems] = self::documents($data['documents'] ?? null);
        $reason = self::text($data['reason'] ?? ($data['not_joined_reason'] ?? null), 64);
        $handover = null;
        if (is_array($data['handover'] ?? null)) {
            $handover = ['reference' => self::text($data['handover']['reference'] ?? null, 191),
                'handed_over_at' => self::instant($data['handover']['handed_over_at'] ?? null),
                'preboarding_completed_at' => self::instant($data['handover']['preboarding_completed_at'] ?? null)];
        }

        return new self(
            candidateReference: $candidateRef,
            applicationReference: $applicationRef,
            offerReference: self::text($offer['id'] ?? null, 191),
            requisitionReference: self::text($data['requisition_id'] ?? null, 191),
            candidate: $fields,
            offerStatus: ($status = self::text($offer['status'] ?? null, 16)) !== null ? mb_strtolower($status) : null,
            releasedAt: self::instant($offer['released_at'] ?? null),
            acceptedAt: self::instant($offer['accepted_at'] ?? null),
            expectedJoiningDate: $joiningDate,
            ctc: $ctc,
            currency: $currency,
            salaryTemplate: self::text($offer['salary_template'] ?? null, 191),
            position: $places,
            manager: $manager,
            documents: $documents,
            documentProblems: $problems,
            reason: $reason !== null ? mb_strtolower($reason) : null,
            handover: $handover,
            variablePay: $variablePay,
            joiningBonus: $joiningBonus,
            codes: $codes,
            onboarding: OnboardingDetails::from($data['onboarding'] ?? null),
        );
    }

    /**
     * candidate.handed_over: the formal hand-over the recruitment system made once its own steps (selection, offer acceptance,
     * its preboarding) were complete. Its reference is required; the times default to the event's.
     *
     * @return array{reference: string, handed_over_at: ?Carbon, preboarding_completed_at: ?Carbon}
     */
    public function handOver(): array
    {
        $reference = $this->handover['reference'] ?? null;
        $reference !== null || self::refuse('handover.reference is required (the recruitment system\'s hand-over code).');

        return ['reference' => $reference, 'handed_over_at' => $this->handover['handed_over_at'] ?? null, 'preboarding_completed_at' => $this->handover['preboarding_completed_at'] ?? null];
    }

    /**
     * The same offer with the organisation values the hand-over keeps (the latest each RMS event set, whatever order the
     * events arrived in).
     *
     * @param  array<string, mixed>  $position  the names, and the codes under `codes`
     * @param  array{employee_code: ?string, email: ?string}|null  $manager
     */
    public function withSnapshot(array $position, ?array $manager, ?string $salaryTemplate): self
    {
        return new self($this->candidateReference, $this->applicationReference, $this->offerReference, $this->requisitionReference, $this->candidate,
            $this->offerStatus, $this->releasedAt, $this->acceptedAt, $this->expectedJoiningDate, $this->ctc, $this->currency, $salaryTemplate,
            array_replace(array_fill_keys(self::POSITION_FIELDS, null), array_intersect_key($position, array_flip(self::POSITION_FIELDS))), $manager,
            $this->documents, $this->documentProblems, $this->reason, $this->handover, $this->variablePay, $this->joiningBonus,
            array_intersect_key(array_filter((array) ($position['codes'] ?? []), 'is_string'), array_flip(self::POSITION_FIELDS)), $this->onboarding);
    }

    /** The person attributes a new joiner gets (first name required). @return array<string, string> */
    public function personAttributes(): array
    {
        isset($this->candidate['first_name']) || self::refuse('candidate.first_name is required to create the joiner.');

        return $this->candidate;
    }

    /** What the joiner's offer looked like in the recruitment system, for HR (names, never ids). @return array<string, string|null> */
    public function positionSnapshot(): array
    {
        return $this->position;
    }

    /**
     * Documents are checked one by one: a malformed entry is listed as a problem and never blocks the joiner.
     *
     * Besides the required file_name, url and sha256, an entry may carry the sender's own document id, the MIME type and size it
     * declares, and whether the sender verified it (`verified`): kept for HR as the source's view, never as HumIQ's verification.
     *
     * @return array{0: list<array{type: string, file_name: string, url: string, sha256: string, id?: string, mime_type?: string, size_bytes?: int, source_status?: string}>, 1: list<array{type: string, problem: string}>}
     */
    private static function documents(mixed $list): array
    {
        if (! is_array($list) || ! array_is_list($list)) {
            return [[], []];
        }
        $documents = [];
        $problems = [];
        foreach (array_slice($list, 0, 50) as $item) {
            $type = is_array($item) ? self::text($item['type'] ?? null, 64) : null;
            $type = $type !== null ? mb_strtolower($type) : 'unknown';
            $name = is_array($item) ? self::text($item['file_name'] ?? null, 191) : null;
            $url = is_array($item) ? self::text($item['url'] ?? null, 2048) : null;
            $sha = is_array($item) ? self::text($item['sha256'] ?? null, 64) : null;
            if ($name === null || $url === null || ! str_starts_with(mb_strtolower($url), 'http') || $sha === null || preg_match('/^[a-f0-9]{64}$/', mb_strtolower($sha)) !== 1) {
                $problems[] = ['type' => $type, 'problem' => 'The document entry needs file_name, an http(s) url and a sha256.'];

                continue;
            }
            $size = $item['size_bytes'] ?? null;
            $verified = $item['verified'] ?? null;
            $documents[] = ['type' => $type, 'file_name' => $name, 'url' => $url, 'sha256' => mb_strtolower($sha)] + array_filter([
                'id' => self::text($item['id'] ?? null, 191),
                'mime_type' => ($mime = self::text($item['mime_type'] ?? null, 127)) !== null ? mb_strtolower($mime) : null,
                'size_bytes' => is_int($size) && $size >= 0 ? $size : null,
                'source_status' => is_bool($verified) ? ($verified ? 'verified' : 'unverified') : null,
            ], fn ($v) => $v !== null);
        }

        return [$documents, $problems];
    }

    /** @param  array<string, mixed>  $offer */
    private static function amount(array $offer, string $field): ?string
    {
        $amount = self::text($offer[$field] ?? null, 32);
        $amount === null || (is_numeric($amount) && (float) $amount >= 0 && (float) $amount < 1e13) || self::refuse("offer.{$field} must be a non-negative amount.");

        return $amount;
    }

    private static function text(mixed $value, ?int $limit): ?string
    {
        if (! is_scalar($value) || is_bool($value)) {
            return null;
        }
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }

        return $limit !== null ? mb_substr($text, 0, $limit) : $text;
    }

    private static function date(string $value): ?Carbon
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $value) !== 1) {
            return null;
        }
        try {
            $date = Carbon::createFromFormat('!Y-m-d', substr($value, 0, 10));
        } catch (Throwable) {
            return null;
        }

        return $date !== false && $date->format('Y-m-d') === substr($value, 0, 10) ? $date : null;
    }

    private static function instant(mixed $value): ?Carbon
    {
        try {
            return is_string($value) && trim($value) !== '' ? Carbon::parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function refuse(string $message): never
    {
        throw new IntegrationRejected($message, 'invalid_payload');
    }
}
