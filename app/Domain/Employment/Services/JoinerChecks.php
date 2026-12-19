<?php

namespace App\Domain\Employment\Services;

use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\JoinerCheck;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Support\OnboardingDetails;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Lifecycle\Services\Timeline;
use App\Domain\Onboarding\Support\ProfileSections;
use App\Domain\Platform\Services\SettingsRepository;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Owner, 2026-12-19: HR checks everything a recruitment system handed over before the person becomes an employee, and corrects
 * what is wrong on the spot (Upcoming joiners → Check details). Each section with something in it is confirmed on its own;
 * the documents count as checked once each is verified or rejected. "Mark as joined" is refused until all are
 * (JoiningReadiness, key `checked`).
 *
 * A check holds for what the person checking saw: it keeps a fingerprint of the section, so any later change — a new hand-over,
 * the joiner's own edit, HR's — asks for that section again. It applies to joiners a recruitment system handed over; a returning
 * employee is compared and re-employed by hand, and everyone else was entered by HR in the first place.
 */
final class JoinerChecks
{
    public const SETTING = 'employee.joining.require_checked_details';

    public const DOCUMENTS = 'documents';

    /** In the order they are shown. */
    public const SECTIONS = ['employment', ...OnboardingDetails::SECTIONS, self::DOCUMENTS];

    public function __construct(private readonly JoinerRecord $record, private readonly SettingsRepository $settings, private readonly AccessScopes $scopes, private readonly Timeline $timeline) {}

    public static function label(string $section): string
    {
        return match ($section) {
            'employment' => 'Employment details',
            self::DOCUMENTS => 'Documents',
            'statutory' => 'KYC and statutory details',
            default => ProfileSections::label($section),
        };
    }

    /** Whether this joiner's details are HR's to check: handed over by a recruitment system, and not joined yet. */
    public function applies(Employee $employee): bool
    {
        $handOver = in_array($employee->lifecycle_state, JoiningReadiness::FROM, true) ? RecruitmentHandOver::forEmployee($employee) : null;

        return $handOver !== null && ! $handOver->returning;
    }

    /** Whether joining waits for the check. */
    public function required(Employee $employee): bool
    {
        return (bool) $this->settings->get(self::SETTING, true) && $this->applies($employee);
    }

    /**
     * Every section with where its check stands: checked; changed (since it was checked); open; empty (nothing recorded, so
     * nothing to check).
     *
     * @return array<string, array{label: string, state: string, fingerprint: ?string, check: ?JoinerCheck, pending: int}>
     */
    public function sections(Employee $employee): array
    {
        $checks = JoinerCheck::query()->with('checker')->where('employee_id', $employee->id)->get()->keyBy('section');
        $sections = [];
        foreach (self::SECTIONS as $section) {
            if ($section === self::DOCUMENTS) {
                $pending = $this->record->documentsToVerify($employee);
                $sections[$section] = ['label' => self::label($section), 'state' => $pending > 0 ? 'open' : 'checked', 'fingerprint' => null, 'check' => null, 'pending' => $pending];

                continue;
            }
            $now = $this->record->fingerprint($employee, $section);
            $check = $checks->get($section);
            $sections[$section] = ['label' => self::label($section), 'fingerprint' => $now, 'check' => $check, 'pending' => 0, 'state' => match (true) {
                $now === null => 'empty',
                $check === null => 'open',
                hash_equals((string) $check->fingerprint, $now) => 'checked',
                default => 'changed',
            }];
        }

        return $sections;
    }

    /** @return list<string> the names of the sections still to check */
    public function open(Employee $employee): array
    {
        return array_values(array_map(fn (array $s) => $s['label'], array_filter($this->sections($employee), fn (array $s) => in_array($s['state'], ['open', 'changed'], true))));
    }

    /** Why $actor may not confirm this section (null = may). */
    public function refusal(User $actor, Employee $employee, string $section): ?string
    {
        return match (true) {
            ! $this->applies($employee) => 'These details are checked for an upcoming joiner a recruitment system handed over.',
            ! $actor->hasPermission('employee.lifecycle') || ! $actor->hasPermission('employee.view') => 'You cannot check joining details (needs the lifecycle right).',
            ! $this->scopes->allows($actor, $employee) => 'This employee is outside your access.',
            $section === 'statutory' && ! $actor->hasPermission('employee.sensitive.view') => 'Someone who may see statutory numbers checks this section.',
            ! in_array($section, self::SECTIONS, true) || $section === self::DOCUMENTS => 'Documents are verified or rejected one by one.',
            default => null,
        };
    }

    /**
     * Confirms sections as correct.
     *
     * @param  array<string, string>  $seen  section => its fingerprint when the person looked at it
     * @return list<string> the names of the sections confirmed
     */
    public function confirm(Employee $employee, array $seen, User $actor): array
    {
        foreach (array_keys($seen) as $section) {
            if (($refusal = $this->refusal($actor, $employee, (string) $section)) !== null) {
                throw new RuntimeException($refusal);
            }
        }

        return DB::transaction(function () use ($employee, $seen, $actor) {
            // One change of this person at a time, as profile changes do: two people checking at once, or a correction in between.
            Employee::query()->withoutGlobalScope(AccessScope::class)->whereKey($employee->getKey())->lockForUpdate()->firstOrFail(['id']);
            $labels = [];
            foreach ($seen as $section => $fingerprint) {
                $now = $this->record->fingerprint($employee, $section);
                if ($now === null) {
                    continue;
                }
                if (! hash_equals($now, (string) $fingerprint)) {
                    throw new RuntimeException(self::label($section).' changed while you were looking at it. Check it again.');
                }
                JoinerCheck::query()->updateOrCreate(['employee_id' => $employee->id, 'section' => $section],
                    ['fingerprint' => $now, 'checked_by' => $actor->id, 'checked_at' => now()]);
                $labels[] = self::label($section);
            }
            if ($labels !== []) {
                $this->timeline->record($employee, 'lifecycle', 'Joining details checked', now(), implode(', ', $labels).'.', null, ['sections' => array_keys($seen)]);
            }

            return $labels;
        });
    }
}
