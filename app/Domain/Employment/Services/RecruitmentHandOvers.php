<?php

namespace App\Domain\Employment\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Configuration\Applicability\ApplicabilityRefusedException;
use App\Domain\Employment\Actions\ChangeManagerAction;
use App\Domain\Employment\Actions\CreatePreEmployeeAction;
use App\Domain\Employment\Events\EmploymentEvent;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Requirements\EmploymentRequirementsException;
use App\Domain\Employment\Support\RecruitmentOffer;
use App\Domain\Enterprise\Services\Webhooks;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Integration\Exceptions\IntegrationNeedsReview;
use App\Domain\Integration\Exceptions\IntegrationRejected;
use App\Domain\Integration\Models\ExternalReference;
use App\Domain\Integration\Models\InboundEvent;
use App\Domain\Integration\Models\IntegrationSystem;
use App\Domain\Integration\Services\ExternalReferences;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Services\Timeline;
use App\Domain\People\Models\Person;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use RuntimeException;

/**
 * RMS integration (docs/architecture/rms-integration.md): what HumIQ does with each event a recruitment system sends through
 * the Integration Hub. One hand-over (RecruitmentHandOver) per recruitment application; every change goes through HumIQ's
 * own services (CreatePreEmployeeAction, UpcomingJoiners, ChangeManagerAction, ExternalReferences), so the rules HR works
 * under apply to the integration too. Runs inside the hub's transaction: a refusal or a question leaves nothing behind.
 *
 * - offer.released: the hand-over is kept; the joiner (person + employee in preboarding, code from the company's series)
 *   is created at once, or on acceptance when the connection says so. The offer is recorded as released, not accepted.
 * - offer.accepted: the acceptance is recorded once (creates the joiner when the connection waits for acceptance).
 * - offer.revised: position, manager and joining date follow on the upcoming joiner (never a second employee).
 * - candidate.handed_over: the formal hand-over; creates the joiner whatever the connection waits for, or brings them up to
 *   date, and tells HR with everything received (RecruitmentHandOverNotices).
 *   Someone who has joined keeps everything HumIQ has; only the offer letter they signed and their proofs are still taken
 *   from it, for HR to verify (RMS owner, 2026-12-30: RecruitmentDocuments::AFTER_JOINING).
 * - offer.withdrawn / offer.declined: the upcoming joiner is marked as not joining with the matching reason; someone who has
 *   joined is never touched (refused, already_joined).
 * - joining.date_changed: through UpcomingJoiners::changeJoiningDate (onboarding moves with it).
 * - a joining date is taken as sent, past, today's or to come: the recruitment system may hand somebody over days after they
 *   joined (owner, 2026-12-26). HR then marks them as joined with that date.
 * - candidate.updated: the person's name, date of birth, gender, personal e-mail and phone, before joining only; a field the
 *   recruitment system leaves out or sends empty never clears a HumIQ value.
 * - `onboarding` (contract 1.3: the candidate's personal, address, family, education, earlier employment and statutory
 *   details) is filed on the upcoming joiner's profile with any of these but joining.date_changed (RecruitmentProfiles).
 * - The shift is a note for HR until the joining day, when it becomes their work schedule (RecruitmentSchedules).
 *
 * Order: an event waits while an earlier event of the same application is unfinished, and each field keeps the time of the
 * RMS event that last set it, so an older event never overwrites a newer value. Values HumIQ cannot place (an unmapped
 * department, a possible returning employee or duplicate, a missing joining date) park the event for HR ("needs review")
 * with the questions; HR answers, maps or closes it on the connection page.
 */
final class RecruitmentHandOvers
{
    public const EVENT_TYPES = ['offer.released', 'offer.accepted', 'offer.revised', 'offer.withdrawn', 'offer.declined', 'joining.date_changed', 'candidate.updated',
        // Employee intake: the recruitment system's formal hand-over of a selected candidate once its own steps are complete.
        'candidate.handed_over',
        // Contract 1.4: a person it handed over has left, or that is taken back (RecruitmentSeparations, not handle()).
        'separation.raised', 'separation.withdrawn'];

    /** Offer fields each event type records on the hand-over (the rest of its payload is RMS's current view, not a change). */
    private const OBSERVES = [
        'offer.released' => ['offer', 'position'],
        'offer.accepted' => ['offer', 'position'],
        'offer.revised' => ['offer', 'position'],
        'offer.withdrawn' => ['status'],
        'offer.declined' => ['status'],
        'joining.date_changed' => ['date'],
        'candidate.updated' => [],
        'candidate.handed_over' => ['offer', 'position', 'handover'],
    ];

    /** Pre-joining position columns a revision may correct on the planned hire row. */
    private const POSITION_COLUMNS = ['company_id', 'location_id', 'department_id', 'designation_id', 'grade_id', 'level_id', 'employment_type_id',
        'business_unit_id', 'division_id', 'team_id', 'employee_category_id', 'work_mode_id', 'cost_centre_id'];

    /** What HR drafts the joiner's salary from: a change after the joiner exists is put on their timeline (never the amounts). */
    private const PAY_FIELDS = ['offered_ctc', 'offered_variable_pay', 'offered_joining_bonus', 'offer_currency', 'salary_template'];

    public function __construct(
        private readonly RecruitmentMasters $masters,
        private readonly CreatePreEmployeeAction $create,
        private readonly UpcomingJoiners $joiners,
        private readonly ReturningEmployees $returning,
        private readonly ExternalReferences $references,
        private readonly ChangeManagerAction $managers,
        private readonly Timeline $timeline,
        private readonly AuditRecorder $audit,
        private readonly RecruitmentDocuments $documents,
        private readonly RecruitmentProfiles $profiles,
        private readonly RecruitmentHandOverNotices $notices,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> stored as the event's result (references and outcome, never personal data)
     */
    public function apply(InboundEvent $event, IntegrationSystem $system, array $data): array
    {
        // A system process: it sees every hand-over and employee, whoever's reprocess triggered it (as in a queue worker).
        return AccessScope::withoutScoping(fn () => $this->handle($event, $system, $data));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function handle(InboundEvent $event, IntegrationSystem $system, array $data): array
    {
        $offer = RecruitmentOffer::from($data);
        $this->assertTurn($event, $system, $offer->applicationReference);
        $at = $event->occurredAt();
        $answers = (array) ($event->review_answers ?? []);

        $handOver = RecruitmentHandOver::query()->where('integration_system_id', $system->id)->where('application_reference', $offer->applicationReference)->lockForUpdate()->first();
        if ($handOver !== null && $handOver->candidate_reference !== $offer->candidateReference) {
            throw new IntegrationRejected("Application {$offer->applicationReference} belongs to another candidate here.", 'candidate_mismatch', 409);
        }

        return match ($event->event_type) {
            'offer.released' => $this->released($event, $system, $offer, $handOver, $at, $answers),
            'offer.accepted' => $this->accepted($event, $system, $offer, $handOver, $at, $answers),
            'offer.revised' => $this->revised($event, $system, $offer, $handOver, $at, $answers),
            'offer.withdrawn', 'offer.declined' => $this->closed($event, $system, $offer, $handOver, $at),
            'joining.date_changed' => $this->dateChanged($event, $system, $offer, $handOver, $at),
            'candidate.updated' => $this->candidateUpdated($event, $system, $offer, $handOver, $at),
            'candidate.handed_over' => $this->handedOver($event, $system, $offer, $handOver, $at, $answers),
            default => throw new IntegrationRejected("No recruitment handling for [{$event->event_type}] events.", 'unsupported_event_type'),
        };
    }

    /**
     * What a webhook about this employee carries back to the recruitment system that handed them over (empty for anyone
     * else): the source, the integration and the RMS references.
     *
     * @return array<string, mixed>
     */
    public static function webhookContext(Employee|int $employee): array
    {
        $handOver = RecruitmentHandOver::forEmployee($employee);
        if ($handOver === null) {
            return [];
        }
        $refs = $handOver->references();

        return array_filter([
            'source' => 'rms',
            'integration' => $handOver->system()->value('code'),
            'external_references' => $refs,
            'external_reference' => $refs['offer'] ?? $refs['application'] ?? null,
            'returning' => $handOver->returning ? true : null,
        ], fn ($v) => $v !== null && $v !== []);
    }

    private function released(InboundEvent $event, IntegrationSystem $system, RecruitmentOffer $offer, ?RecruitmentHandOver $handOver, Carbon $at, array $answers): array
    {
        if ($this->closedSince($handOver, $at)) {
            return $this->stale($handOver, 'A later event closed this application.');
        }
        [$handOver, $changed] = $this->observe($event, $system, $offer, $handOver, $at);
        if ($handOver->employee_id !== null) {
            return $this->syncExisting($event, $system, $offer, $handOver, $changed, $at, $answers, false);
        }
        $this->reopen($handOver, $at);
        if ($system->createsJoinerOnHandOver()) {
            return $this->result($handOver, ['waiting_for' => 'candidate.handed_over']);
        }
        if ($system->createsJoinerOnAcceptance()) {
            return $this->result($handOver, ['waiting_for' => 'offer.accepted']);
        }

        return $this->createJoiner($event, $system, $offer, $handOver, $at, $answers);
    }

    private function accepted(InboundEvent $event, IntegrationSystem $system, RecruitmentOffer $offer, ?RecruitmentHandOver $handOver, Carbon $at, array $answers): array
    {
        if ($this->closedSince($handOver, $at)) {
            return $this->stale($handOver, 'A later event closed this application.');
        }
        [$handOver, $changed] = $this->observe($event, $system, $offer, $handOver, $at, 'accepted');
        if ($handOver->offer_accepted_at === null) {
            $handOver->offer_accepted_at = $offer->acceptedAt ?? $at;
            $handOver->save();
        }
        if ($handOver->employee_id !== null) {
            return $this->syncExisting($event, $system, $offer, $handOver, $changed, $at, $answers, true);
        }
        $this->reopen($handOver, $at);
        if ($system->createsJoinerOnHandOver()) {
            return $this->result($handOver, ['waiting_for' => 'candidate.handed_over']);
        }

        return $this->createJoiner($event, $system, $offer, $handOver, $at, $answers);
    }

    /**
     * Employee intake: the recruitment system formally hands the selected candidate over (its selection, offer acceptance and
     * own preboarding are complete). The hand-over reference and times are recorded; the joiner is created now whatever the
     * connection's trigger (an earlier trigger already made them: their details are brought up to date, as on acceptance).
     * HumIQ's own checks still decide whether they may join (JoiningReadiness): a hand-over is never an employee by itself.
     */
    private function handedOver(InboundEvent $event, IntegrationSystem $system, RecruitmentOffer $offer, ?RecruitmentHandOver $handOver, Carbon $at, array $answers): array
    {
        $offer->handOver(); // refuses a hand-over without its reference before anything is recorded
        if ($this->closedSince($handOver, $at)) {
            return $this->stale($handOver, 'A later event closed this application.');
        }
        [$handOver, $changed] = $this->observe($event, $system, $offer, $handOver, $at, 'accepted');
        if ($handOver->offer_accepted_at === null) {
            $handOver->offer_accepted_at = $offer->acceptedAt ?? $at;
            $handOver->save();
        }
        if ($handOver->employee_id !== null) {
            return $this->syncExisting($event, $system, $offer, $handOver, $changed, $at, $answers, true);
        }
        $this->reopen($handOver, $at);

        return $this->createJoiner($event, $system, $offer, $handOver, $at, $answers);
    }

    private function revised(InboundEvent $event, IntegrationSystem $system, RecruitmentOffer $offer, ?RecruitmentHandOver $handOver, Carbon $at, array $answers): array
    {
        if ($this->closedSince($handOver, $at)) {
            return $this->stale($handOver, 'A later event closed this application.');
        }
        [$handOver, $changed] = $this->observe($event, $system, $offer, $handOver, $at);
        if ($handOver->employee_id === null) {
            // A revision never creates anyone: the revised offer is kept for when the joiner is created.
            return $this->result($handOver, ['changed' => $changed]);
        }

        return $this->syncExisting($event, $system, $offer, $handOver, $changed, $at, $answers, false);
    }

    private function closed(InboundEvent $event, IntegrationSystem $system, RecruitmentOffer $offer, ?RecruitmentHandOver $handOver, Carbon $at): array
    {
        $withdrawn = $event->event_type === 'offer.withdrawn';
        if ($handOver !== null && ($handOver->versionOf('status')?->gt($at) ?? false)) {
            return $this->stale($handOver, 'A later event already changed this application.');
        }
        [$handOver] = $this->observe($event, $system, $offer, $handOver, $at, $withdrawn ? 'withdrawn' : 'declined');
        [$code, $note] = $this->notJoiningReason($system, $offer, $withdrawn);

        if ($handOver->employee_id === null) {
            $this->setStatus($handOver, 'closed', $at, $code);

            return $this->result($handOver);
        }
        $employee = $this->employee($handOver);
        $state = $employee->lifecycle_state;
        if ($handOver->returning && in_array($state, [LifecycleState::Exited, LifecycleState::Alumni], true)) {
            // A returning employee was never re-employed: only the hand-over closes.
            $this->setStatus($handOver, 'closed', $at, $code);

            return $this->result($handOver, ['employee_id' => (int) $employee->id]);
        }
        if ($state === LifecycleState::NotJoined) {
            $this->setStatus($handOver, 'not_joined', $at, $handOver->not_joined_reason ?? $code);

            return $this->result($handOver, ['employee_id' => (int) $employee->id, 'unchanged' => true]);
        }
        if (! $state->isPreJoining()) {
            throw new IntegrationRejected("{$employee->employee_code} has already joined ({$state->getLabel()}); a joined employee is never closed from the recruitment system.", 'already_joined', 409);
        }
        try {
            $this->joiners->markNotJoining($employee, $code, $note, null);
        } catch (RuntimeException $e) {
            throw new IntegrationRejected($e->getMessage(), 'unprocessable');
        }
        $this->setStatus($handOver->refresh(), 'not_joined', $at, $code);

        return $this->result($handOver, ['employee_id' => (int) $employee->id, 'employee_code' => $employee->employee_code, 'not_joined_reason' => $code]);
    }

    private function dateChanged(InboundEvent $event, IntegrationSystem $system, RecruitmentOffer $offer, ?RecruitmentHandOver $handOver, Carbon $at): array
    {
        if ($offer->expectedJoiningDate === null) {
            throw new IntegrationRejected('offer.expected_joining_date is required for joining.date_changed.', 'invalid_payload');
        }
        [$handOver, $changed] = $this->observe($event, $system, $offer, $handOver, $at);
        if (! in_array('expected_joining_date', $changed, true) || $handOver->employee_id === null) {
            return $this->result($handOver, ['changed' => $changed]);
        }
        $employee = $this->employee($handOver);
        if ($handOver->returning && in_array($employee->lifecycle_state, [LifecycleState::Exited, LifecycleState::Alumni], true)) {
            return $this->result($handOver, ['employee_id' => (int) $employee->id, 'changed' => $changed]);
        }
        $this->assertBeforeJoining($employee);
        $moved = $this->applyJoiningDate($employee, $offer->expectedJoiningDate, $system);

        return $this->result($handOver, ['employee_id' => (int) $employee->id, 'employee_code' => $employee->employee_code, 'changed' => $moved ? ['expected_joining_date'] : []]);
    }

    private function candidateUpdated(InboundEvent $event, IntegrationSystem $system, RecruitmentOffer $offer, ?RecruitmentHandOver $handOver, Carbon $at): array
    {
        if ($handOver === null) {
            return ['entity' => 'recruitment_hand_over', 'status' => 'unknown_application', 'note' => 'No offer was handed over for this application yet; the details arrive with the offer.'];
        }
        if ($handOver->employee_id === null) {
            return $this->result($handOver, ['note' => 'No joiner yet; the details arrive with the offer.']);
        }
        $employee = $this->employee($handOver);
        $state = $employee->lifecycle_state;
        if ($state === LifecycleState::NotJoined || ($handOver->returning && ! in_array($state, [LifecycleState::Exited, LifecycleState::Alumni], true))) {
            // A closed joiner's record (and a rejoined employee's) keeps the details HumIQ holds.
            return $this->result($handOver, ['employee_id' => (int) $employee->id, 'changed' => []]);
        }
        $handOver->returning || $this->assertBeforeJoining($employee);

        $handOver->last_inbound_event_id = $event->id;
        // An earlier employee's record is never changed: the details are kept beside it for HR to compare.
        $received = $this->profiles->receive($handOver, $employee, $system, $offer, $at, candidateWins: true);

        return $this->result($handOver, ['employee_id' => (int) $employee->id, 'changed' => $received['candidate']] + $this->details($received));
    }

    /**
     * A new joiner for the hand-over, or the earlier employee it belongs to. Parks the event for HR when something needs a
     * person's decision.
     */
    private function createJoiner(InboundEvent $event, IntegrationSystem $system, RecruitmentOffer $offer, RecruitmentHandOver $handOver, Carbon $at, array $answers): array
    {
        $person = $offer->personAttributes();
        $questions = [];
        $returningAnswer = (string) ($answers['returning'] ?? '');
        $skipPersonIds = [];

        // 1. The candidate HumIQ already knows from this connection.
        $known = $this->references->resolve($system, 'candidate', $offer->candidateReference);
        if ($known instanceof Person) {
            $earlier = AccessScope::withoutScoping(fn () => Employee::query()->where('person_id', $known->id)->first());
            $state = $earlier?->lifecycle_state;
            if ($earlier === null || $state === LifecycleState::NotJoined) {
                $skipPersonIds[] = (int) $known->id; // the earlier joiner did not join: a fresh joiner record, the old one stays as it was
            } elseif ($state->isPreJoining()) {
                throw new IntegrationRejected("This candidate is already an upcoming joiner ({$earlier->employee_code}) from another application.", 'candidate_already_upcoming', 409);
            } elseif (in_array($state, [LifecycleState::Exited, LifecycleState::Alumni], true)) {
                if ($returningAnswer === '' && ! $this->returning->rehireBlocked($earlier)) {
                    return $this->linkReturning($event, $system, $offer, $handOver, $earlier, $at, $answers, 'known_candidate');
                }
                if ($returningAnswer === '') {
                    $questions[] = $this->returningQuestion([$this->matchRow($earlier, ['candidate reference'], true)]);
                }
            } else {
                throw new IntegrationRejected("This candidate is already employed here ({$earlier->employee_code}).", 'candidate_already_employed', 409);
            }
        }

        // 2. HR chose to link an earlier employee.
        if (str_starts_with($returningAnswer, 'link:')) {
            $target = AccessScope::withoutScoping(fn () => Employee::query()->find((int) substr($returningAnswer, 5)))
                ?? throw new IntegrationRejected('The employee chosen to link was not found.', 'not_found', 404);

            return $this->linkReturning($event, $system, $offer, $handOver, $target, $at, $answers, 'hr_confirmed');
        }

        // 3. Anyone on record with the same details: HR decides (an e-mail or phone alone does not prove who someone is).
        if ($questions === []) {
            $rows = collect($this->returning->matches(null, $person, [], array_intersect_key($offer->onboarding['statutory'] ?? [], ['pan' => true, 'aadhaar_reference' => true])))->filter(fn (array $m) => $m['employee_id'] !== null);
            $states = AccessScope::withoutScoping(fn () => Employee::query()->whereKey($rows->pluck('employee_id')->all())->get(['id', 'person_id', 'lifecycle_state'])->keyBy('id'));
            $rows = $rows->filter(function (array $m) use ($states, $skipPersonIds) {
                $e = $states->get($m['employee_id']);

                return $e !== null && $e->lifecycle_state !== LifecycleState::NotJoined && ! in_array((int) $e->person_id, $skipPersonIds, true);
            });
            $earlierRows = $rows->filter(fn (array $m) => in_array($states->get($m['employee_id'])->lifecycle_state, [LifecycleState::Exited, LifecycleState::Alumni], true));
            $currentRows = $rows->diffKeys($earlierRows);
            if ($currentRows->isNotEmpty() && ($answers['duplicate'] ?? null) !== 'new') {
                $questions[] = ['key' => 'duplicate', 'kind' => 'possible_duplicate', 'matches' => $currentRows->map(fn (array $m) => $this->matchRow($states->get($m['employee_id']), $m['matched_on'], $m['not_eligible']))->values()->all(),
                    'message' => 'Someone already working here (or about to join) has the same details. Confirm this is a different person, or close the event.'];
            }
            if ($earlierRows->isNotEmpty() && $returningAnswer !== 'new') {
                $questions[] = $this->returningQuestion($earlierRows->map(fn (array $m) => $this->matchRow($states->get($m['employee_id']), $m['matched_on'], $m['not_eligible']))->values()->all());
            }
        }

        // 4. The joining date: the latest RMS sent (a past one too), or HR's answer when it is missing.
        $date = $this->joiningDate($handOver, $answers);
        if ($date === null) {
            $questions[] = ['key' => 'expected_joining_date', 'kind' => 'missing', 'field' => 'expected_joining_date',
                'message' => 'The offer has no expected joining date. Give one.'];
        }

        // 5. Company, organisation values and manager.
        $snapshot = $offer->withSnapshot((array) ($handOver->position ?? []), $handOver->manager, $handOver->salary_template);
        $resolved = $this->masters->resolve($system, $snapshot, $answers);
        $questions = [...$questions, ...$resolved['questions']];

        if ($questions !== []) {
            throw new IntegrationNeedsReview($this->summary($questions), $questions, $offer->applicationReference);
        }

        $reason = "Offer handed over by {$system->name}";
        try {
            $employee = $this->create->handle([
                'person' => $person,
                // The employee code itself is taken when HR marks them as joined (JoinerCodes).
                'employee_code' => app(JoinerCodes::class)->temporary($handOver, isset($resolved['position']['company_id']) ? (int) $resolved['position']['company_id'] : null,
                    isset($resolved['position']['employment_type_id']) ? (int) $resolved['position']['employment_type_id'] : null),
                'code_is_temporary' => true,
                'offer' => ['external_reference' => mb_substr((string) ($handOver->offer_reference ?? $handOver->application_reference), 0, 128),
                    'expected_joining_date' => $date->toDateString(), 'accepted_at' => $handOver->offer_accepted_at?->toIso8601String()],
                'position_ids' => $resolved['position'],
                'manager_id' => $resolved['manager_id'],
                'source' => 'rms',
            ], $reason, announce: false);
        } catch (EmploymentRequirementsException $e) {
            throw new IntegrationNeedsReview('The employment data requirements refuse this joiner.', [['key' => 'requirements', 'kind' => 'requirements',
                'problems' => array_values(array_map('strval', $e->result->blockingMessages())), 'message' => $e->getMessage()]], $offer->applicationReference);
        } catch (ApplicabilityRefusedException $e) {
            throw new IntegrationNeedsReview($e->getMessage(), [['key' => 'requirements', 'kind' => 'requirements', 'problems' => [$e->getMessage()], 'message' => $e->getMessage()]], $offer->applicationReference);
        } catch (InvalidArgumentException $e) {
            throw new IntegrationRejected($e->getMessage(), 'unprocessable');
        }

        if (! $employee->wasRecentlyCreated) {
            // The offer reference already names a joiner (an earlier hand-over through the pre-employee API): adopt it once.
            $taken = RecruitmentHandOver::query()->where('employee_id', $employee->id)->where('id', '!=', $handOver->id)->exists();
            if ($taken || ! $employee->lifecycle_state->isPreJoining()) {
                throw new IntegrationRejected('The offer reference already belongs to another employee here.', 'offer_reference_taken', 409);
            }
        }

        $this->linkReferences($system, $handOver, $employee);
        $handOver->forceFill([
            'employee_id' => $employee->id, 'person_id' => $employee->person_id, 'returning' => false,
            'position_ids' => $resolved['position'] + array_filter(['manager_id' => $resolved['manager_id'], 'shift_id' => $resolved['shift_id']]),
            'salary_structure_id' => $resolved['salary_structure_id'], 'last_inbound_event_id' => $event->id,
        ]);
        $this->setStatus($handOver, 'upcoming', $at);
        $this->documents->queue($handOver, $event, $offer);

        $this->timeline->record($employee, 'lifecycle', "Offer handed over by {$system->name}", now(),
            trim('Application '.$handOver->application_reference.($handOver->offer_reference ? ' · offer '.$handOver->offer_reference : '')."\n".implode("\n", $resolved['notes'])), $handOver,
            ['integration' => $system->code, 'application' => $handOver->application_reference, 'offer' => $handOver->offer_reference]);
        $this->audit->record(AuditAction::RecruitmentHandOverLinked, 'integration', $handOver, [], null,
            metadata: ['system' => $system->code, 'employee_id' => $employee->id, 'how' => 'created', 'event_id' => $event->id]);
        $received = $this->profiles->receive($handOver, $employee, $system, $offer, $at);

        // employee.created goes out after the references are linked, so the webhook carries them back (WebhookEventBridge).
        EmploymentEvent::dispatch('employee.created', $employee, $employee, ['employee_code' => $employee->employee_code, 'expected_joining_date' => $date->toDateString(), 'source' => 'rms']);

        $this->notices->received($handOver, $employee, $system, $event, true, $received, $resolved['notes']);

        return $this->result($handOver, ['employee_id' => (int) $employee->id, 'employee_code' => $employee->employee_code, 'notes' => $resolved['notes'],
            'requirement_warnings' => $employee->requirementWarnings ?? []] + $this->details($received));
    }

    /**
     * The hand-over belongs to an earlier employee (exited or alumni). HumIQ links it and tells the recruitment system the
     * employee's code; HR re-employs them on the day (Employees → Re-employ), which reports them joined.
     */
    private function linkReturning(InboundEvent $event, IntegrationSystem $system, RecruitmentOffer $offer, RecruitmentHandOver $handOver, Employee $employee, Carbon $at, array $answers, string $how): array
    {
        if (! in_array($employee->lifecycle_state, [LifecycleState::Exited, LifecycleState::Alumni], true)) {
            throw new IntegrationRejected("{$employee->employee_code} is not an earlier employee ({$employee->lifecycle_state->getLabel()}).", 'not_returning', 409);
        }
        $otherCandidate = ExternalReference::query()->where('integration_system_id', $system->id)->where('entity_type', 'person')->where('entity_id', $employee->person_id)
            ->where('external_entity_type', 'candidate')->where('status', 'active')->where('external_entity_id', '!=', $offer->candidateReference)->exists();
        if ($otherCandidate) {
            throw new IntegrationRejected("{$employee->employee_code} is already linked to another candidate of this recruitment system.", 'employee_linked_to_other_candidate', 409);
        }
        $open = RecruitmentHandOver::query()->where('employee_id', $employee->id)->where('id', '!=', $handOver->id ?? 0)->whereIn('status', ['pending', 'upcoming'])->exists();
        if ($open) {
            throw new IntegrationRejected("{$employee->employee_code} already has an open offer from a recruitment system.", 'employee_has_open_hand_over', 409);
        }

        $snapshot = $offer->withSnapshot((array) ($handOver->position ?? []), $handOver->manager, $handOver->salary_template);
        // Resolved to prefill the re-employment; a value HumIQ cannot place stays a name for HR (no question for a rehire).
        $resolved = $this->masters->resolve($system, $snapshot, $answers);

        $this->linkReferences($system, $handOver, $employee);
        $handOver->forceFill([
            'employee_id' => $employee->id, 'person_id' => $employee->person_id, 'returning' => true,
            'position_ids' => $resolved['position'] + array_filter(['manager_id' => $resolved['manager_id'], 'shift_id' => $resolved['shift_id']]),
            'salary_structure_id' => $resolved['salary_structure_id'], 'last_inbound_event_id' => $event->id,
        ]);
        $this->setStatus($handOver, 'upcoming', $at);
        $this->documents->queue($handOver, $event, $offer);

        $date = $this->joiningDate($handOver, $answers);
        $this->timeline->record($employee, 'lifecycle', "Returning: offer handed over by {$system->name}", now(),
            'Application '.$handOver->application_reference.($date !== null ? "\nExpected to rejoin on ".$date->format('d M Y').'. Re-employ them on the day.' : "\nRe-employ them on the day."),
            $handOver, ['integration' => $system->code, 'application' => $handOver->application_reference, 'how' => $how]);
        $this->audit->record(AuditAction::RecruitmentHandOverLinked, 'integration', $handOver, [], null,
            metadata: ['system' => $system->code, 'employee_id' => $employee->id, 'how' => $how, 'returning' => true, 'event_id' => $event->id]);
        $received = $this->profiles->receive($handOver, $employee, $system, $offer, $at); // kept on the hand-over only
        $this->notices->received($handOver, $employee, $system, $event, true, $received, $resolved['notes']);

        // Only the recruitment system hears of it: for everyone else this employee already exists.
        app(Webhooks::class)->publish('employee.created', ['employee_id' => $employee->id, 'employee_code' => $employee->employee_code,
            'expected_joining_date' => $date?->toDateString(), 'source' => 'rms'] + self::webhookContext($employee), $employee, onlyForIntegration: (int) $system->id);

        return $this->result($handOver, ['employee_id' => (int) $employee->id, 'employee_code' => $employee->employee_code, 'returning' => true, 'notes' => $resolved['notes']]);
    }

    /**
     * Changes to an existing joiner: acceptance, position, manager and joining date, each only when this event is the
     * newest to set it.
     *
     * @param  list<string>  $changed
     */
    private function syncExisting(InboundEvent $event, IntegrationSystem $system, RecruitmentOffer $offer, RecruitmentHandOver $handOver, array $changed, Carbon $at, array $answers, bool $acceptance): array
    {
        $employee = $this->employee($handOver);
        $state = $employee->lifecycle_state;
        $base = ['employee_id' => (int) $employee->id, 'employee_code' => $employee->employee_code];

        if ($handOver->returning) {
            if (in_array($state, [LifecycleState::Exited, LifecycleState::Alumni], true)) {
                // Kept for the re-employment.
                $received = $this->profiles->receive($handOver, $employee, $system, $offer, $at);
                if ($event->event_type === 'candidate.handed_over') {
                    $this->notices->received($handOver, $employee, $system, $event, in_array('handover_reference', $changed, true), $received);
                }

                return $this->result($handOver, $base + ['returning' => true, 'changed' => $changed]);
            }
            if ($acceptance) {
                return $this->result($handOver, $base + ['unchanged' => true] + $this->lateDocuments($event, $system, $offer, $handOver));
            }
            throw new IntegrationRejected("{$employee->employee_code} has rejoined; HumIQ keeps their record from now on.", 'already_joined', 409);
        }
        if ($state === LifecycleState::NotJoined) {
            throw new IntegrationRejected("{$employee->employee_code} was marked as not joining; a new offer needs a new application in the recruitment system.", 'not_joined', 409);
        }
        if (! $state->isPreJoining()) {
            if ($acceptance) {
                return $this->result($handOver, $base + ['unchanged' => true] + $this->lateDocuments($event, $system, $offer, $handOver));
            }
            throw new IntegrationRejected("{$employee->employee_code} has already joined ({$state->getLabel()}); HumIQ keeps their record from now on.", 'already_joined', 409);
        }

        $applied = [];
        $reason = "Offer revised in {$system->name}";
        if ($acceptance && $employee->offer_accepted_at === null) {
            $employee->withAuditReason("Offer accepted in {$system->name}")->update(['offer_accepted_at' => $handOver->offer_accepted_at ?? $at]);
            $applied[] = 'offer_accepted_at';
        }

        $notes = [];
        $shiftChanged = in_array('position.shift', $changed, true);
        $positionChanged = array_values(array_filter($changed, fn (string $f) => str_starts_with($f, 'position.') && $f !== 'position.shift'));
        $managerChanged = in_array('manager', $changed, true);
        $payChanged = array_values(array_intersect(self::PAY_FIELDS, $changed));
        if ($positionChanged !== [] || $managerChanged || $shiftChanged || in_array('salary_template', $payChanged, true)) {
            $snapshot = $offer->withSnapshot((array) ($handOver->position ?? []), $handOver->manager, $handOver->salary_template);
            $resolved = $this->masters->resolve($system, $snapshot, $answers);
            $companyChanged = in_array('position.company', $positionChanged, true);
            // Only the values this event changed ask HR anything; the others stay as the joiner has them.
            $questions = array_values(array_filter($resolved['questions'], function (array $q) use ($positionChanged, $managerChanged, $companyChanged) {
                $dimension = (string) ($q['dimension'] ?? '');

                return $dimension === 'employee' ? $managerChanged : ($companyChanged || in_array('position.'.$dimension, $positionChanged, true));
            }));
            if ($questions !== []) {
                throw new IntegrationNeedsReview($this->summary($questions), $questions, $offer->applicationReference);
            }
            if ($positionChanged !== []) {
                $columns = $companyChanged ? self::POSITION_COLUMNS : array_map(fn (string $f) => substr($f, 9).'_id', $positionChanged);
                $ids = array_intersect_key($resolved['position'], array_flip($columns));
                $corrected = $this->correctPlannedPosition($employee, $ids, $reason);
                if ($corrected === null) {
                    $this->timeline->record($employee, 'lifecycle', "Offer revised in {$system->name}: position not updated", now(),
                        'The joiner\'s position history was already changed here; update it by hand if needed.', $handOver, ['integration' => $system->code]);
                } else {
                    array_push($applied, ...$corrected);
                }
                $handOver->position_ids = array_replace((array) ($handOver->position_ids ?? []), $ids);
            }
            if ($managerChanged && $resolved['manager_id'] !== null) {
                $manager = AccessScope::withoutScoping(fn () => Employee::query()->findOrFail($resolved['manager_id']));
                try {
                    $this->managers->handle($employee, $manager, 'line', UpcomingJoiners::expectedDate($employee) ?? now(), $reason);
                } catch (InvalidArgumentException $e) {
                    throw new IntegrationRejected($e->getMessage(), 'unprocessable');
                }
                $handOver->position_ids = array_replace((array) ($handOver->position_ids ?? []), ['manager_id' => $resolved['manager_id']]);
                $applied[] = 'manager';
            }
            if ($shiftChanged || $companyChanged) {
                $handOver->position_ids = array_replace((array) ($handOver->position_ids ?? []), ['shift_id' => $resolved['shift_id']]);
                $shiftChanged && $applied[] = 'shift';
            }
            $handOver->salary_structure_id = $resolved['salary_structure_id'];
            $handOver->save();
            $notes = $resolved['notes'];
        }

        if ($payChanged !== []) {
            $this->timeline->record($employee, 'lifecycle', "Offered pay changed in {$system->name}", now(),
                'A salary already drafted here keeps the earlier figures: draft it again from the hand-over.', $handOver, ['integration' => $system->code, 'fields' => $payChanged]);
        }

        if (in_array('expected_joining_date', $changed, true) && $handOver->expected_joining_date !== null
            && $this->applyJoiningDate($employee->refresh(), $handOver->expected_joining_date, $system)) {
            $applied[] = 'expected_joining_date';
        }

        if ($applied !== [] && ! in_array($event->event_type, ['offer.accepted'], true)) {
            $this->timeline->record($employee, 'lifecycle', "Offer revised in {$system->name}", now(), 'Updated: '.implode(', ', array_map(fn ($f) => str_replace('_', ' ', preg_replace('/_id$/', '', $f)), $applied)).'.',
                $handOver, ['integration' => $system->code, 'fields' => $applied]);
        }

        $this->documents->queue($handOver, $event, $offer);
        $received = $this->profiles->receive($handOver, $employee, $system, $offer, $at);
        if ($event->event_type === 'candidate.handed_over') {
            $this->notices->received($handOver, $employee, $system, $event, in_array('handover_reference', $changed, true), $received, $notes);
        }

        return $this->result($handOver, $base + ['changed' => [...$applied, ...$received['candidate']]] + $this->details($received));
    }

    /**
     * The letters and proofs a hand-over brings for someone who has joined; nothing else of it is taken.
     *
     * @return array<string, int>
     */
    private function lateDocuments(InboundEvent $event, IntegrationSystem $system, RecruitmentOffer $offer, RecruitmentHandOver $handOver): array
    {
        $queued = $event->event_type === 'candidate.handed_over' ? $this->documents->queue($handOver, $event, $offer, only: RecruitmentDocuments::AFTER_JOINING) : 0;

        if ($queued === 0) {
            return [];
        }
        $this->notices->lateDocuments($this->employee($handOver), $system, $queued);

        return ['documents_queued' => $queued];
    }

    /** True when the date moved. A past one is taken too: the person may have joined before the change was sent. */
    private function applyJoiningDate(Employee $employee, Carbon $date, IntegrationSystem $system): bool
    {
        $current = UpcomingJoiners::expectedDate($employee);
        if ($current !== null && $current->isSameDay($date)) {
            return false;
        }
        try {
            $this->joiners->changeJoiningDate($employee, $date, "Joining date changed in {$system->name}", null, allowPast: true);
        } catch (RuntimeException $e) {
            throw new IntegrationRejected($e->getMessage(), 'unprocessable');
        }

        return true;
    }

    /**
     * Corrects the planned hire row of an upcoming joiner (their only position row, still open). Returns the columns
     * changed, or null when the joiner's position history was already changed here (left alone).
     *
     * @param  array<string, int>  $ids
     * @return list<string>|null
     */
    private function correctPlannedPosition(Employee $employee, array $ids, string $reason): ?array
    {
        $rows = EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)->get();
        $row = $rows->count() === 1 ? $rows->first() : null;
        if ($row === null || $row->effective_to !== null) {
            return null;
        }
        $update = [];
        foreach ($ids as $column => $id) {
            if ((int) $row->getAttribute($column) !== (int) $id) {
                $update[$column] = (int) $id;
            }
        }
        if ($update !== []) {
            $row->withAuditReason($reason)->update($update);
        }

        return array_keys($update);
    }

    /**
     * Records the offer as RMS describes it on the hand-over (created when new). A field is set only when this event is not
     * older than the event that set it last; absent or empty values never clear one.
     *
     * @return array{0: RecruitmentHandOver, 1: list<string>} the hand-over and the fields this event changed
     */
    private function observe(InboundEvent $event, IntegrationSystem $system, RecruitmentOffer $offer, ?RecruitmentHandOver $handOver, Carbon $at, ?string $status = null): array
    {
        $handOver ??= new RecruitmentHandOver(['integration_system_id' => $system->id, 'candidate_reference' => $offer->candidateReference,
            'application_reference' => $offer->applicationReference, 'status' => 'pending']);
        $scope = self::OBSERVES[$event->event_type] ?? [];
        $values = ['offer_reference' => $offer->offerReference];
        if (in_array('offer', $scope, true)) {
            $values += ['requisition_reference' => $offer->requisitionReference, 'offer_status' => $status ?? $offer->offerStatus, 'offer_released_at' => $offer->releasedAt,
                'offer_accepted_at' => $offer->acceptedAt, 'expected_joining_date' => $offer->expectedJoiningDate, 'offered_ctc' => $offer->ctc,
                'offered_variable_pay' => $offer->variablePay, 'offered_joining_bonus' => $offer->joiningBonus, 'offer_currency' => $offer->currency,
                'salary_template' => $offer->salaryTemplate, 'manager' => $offer->manager];
        }
        if (in_array('status', $scope, true)) {
            $values['offer_status'] = $status;
        }
        if (in_array('date', $scope, true)) {
            $values['expected_joining_date'] = $offer->expectedJoiningDate;
        }
        if (in_array('position', $scope, true)) {
            foreach ($offer->position as $field => $value) {
                $values['position.'.$field] = $value;
            }
        }
        if (in_array('handover', $scope, true)) {
            $handOverData = $offer->handOver();
            $values += ['handover_reference' => $handOverData['reference'], 'handed_over_at' => $handOverData['handed_over_at'] ?? $at,
                'preboarding_completed_at' => $handOverData['preboarding_completed_at']];
        }

        $versions = (array) ($handOver->field_versions ?? []);
        $position = (array) ($handOver->position ?? []);
        $codes = (array) ($position['codes'] ?? []);
        unset($position['codes']);
        $changed = [];
        foreach ($values as $field => $value) {
            if ($value === null || (isset($versions[$field]) && Carbon::parse($versions[$field])->gt($at))) {
                continue;
            }
            $versions[$field] = RecruitmentHandOver::stamp($at);
            if (str_starts_with($field, 'position.')) {
                $key = substr($field, 9);
                $code = $offer->codes[$key] ?? null;
                if (($position[$key] ?? null) !== $value || ($codes[$key] ?? null) !== $code) {
                    $position[$key] = $value;
                    // The code belongs to this name: a name sent without one is placed by its name again.
                    $codes = $code !== null ? [$key => $code] + $codes : array_diff_key($codes, [$key => true]);
                    $changed[] = $field;
                }

                continue;
            }
            $current = $handOver->getAttribute($field);
            if ($current === null && in_array($field, ['offered_variable_pay', 'offered_joining_bonus'], true) && (float) $value === 0.0) {
                continue; // none, as before
            }
            if (! self::same($current, $value)) {
                $handOver->setAttribute($field, $value);
                $changed[] = $field;
            }
        }
        ksort($codes);
        $handOver->position = $position === [] ? null : $position + ($codes !== [] ? ['codes' => $codes] : []);
        $handOver->field_versions = $versions;
        if ($handOver->last_event_at === null || $handOver->last_event_at->lte($at)) {
            $handOver->last_event_type = $event->event_type;
            $handOver->last_event_at = $at;
        }
        $handOver->last_inbound_event_id = $event->id;
        $handOver->save();

        return [$handOver, $changed];
    }

    /** Waits while an earlier event of the same application is unfinished (the hub releases it when that one ends). */
    /** An event waits while an earlier event of the same application is unfinished (also for RecruitmentSeparations). */
    public function assertTurn(InboundEvent $event, IntegrationSystem $system, string $application): void
    {
        $earlier = InboundEvent::query()->where('integration_system_id', $system->id)->where('subject_reference', $application)->where('id', '<', $event->id)
            ->whereNotIn('status', ['succeeded', 'failed', 'dead_letter'])->orderBy('id')->first(['id', 'event_type', 'status']);
        if ($earlier !== null) {
            throw new IntegrationNeedsReview('Waiting for an earlier event of this application.', [['key' => 'waiting', 'kind' => 'waiting', 'event_id' => (int) $earlier->id,
                'message' => "Waits for event #{$earlier->id} ({$earlier->event_type}, ".str_replace('_', ' ', $earlier->status).') of the same application.']], $application);
        }
    }

    private function closedSince(?RecruitmentHandOver $handOver, Carbon $at): bool
    {
        return $handOver !== null && in_array($handOver->status, ['closed', 'not_joined'], true) && ($handOver->versionOf('status')?->gt($at) ?? false);
    }

    private function reopen(RecruitmentHandOver $handOver, Carbon $at): void
    {
        if ($handOver->status === 'closed') {
            $handOver->not_joined_reason = null;
            $this->setStatus($handOver, 'pending', $at);
        }
    }

    private function setStatus(RecruitmentHandOver $handOver, string $status, Carbon $at, ?string $reason = null): void
    {
        $versions = (array) ($handOver->field_versions ?? []);
        $versions['status'] = RecruitmentHandOver::stamp($at);
        $handOver->forceFill(['status' => $status, 'field_versions' => $versions] + ($reason !== null ? ['not_joined_reason' => mb_substr($reason, 0, 64)] : []))->save();
    }

    /** @return array{0: string, 1: string} the not-joining reason code HumIQ offers and the note */
    private function notJoiningReason(IntegrationSystem $system, RecruitmentOffer $offer, bool $withdrawn): array
    {
        $offered = $this->joiners->reasons();
        if ($withdrawn) {
            $code = 'offer_withdrawn';
            $note = in_array($offer->offerStatus, ['expired', 'lapsed'], true) ? "The offer lapsed in {$system->name}." : "The offer was withdrawn in {$system->name}.";
        } else {
            $code = $offer->reason !== null && array_key_exists($offer->reason, $offered) ? $offer->reason : 'candidate_declined';
            $note = "The candidate declined the offer in {$system->name}.";
        }
        if (! array_key_exists($code, $offered)) {
            $code = 'other'; // the organisation hid the matching reason: the note says what happened
        }

        return [$code, $note];
    }

    private function joiningDate(RecruitmentHandOver $handOver, array $answers): ?Carbon
    {
        $answer = $answers['expected_joining_date'] ?? null;
        if (is_string($answer) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $answer) === 1) {
            $date = Carbon::createFromFormat('!Y-m-d', $answer);
            if ($date !== false && $date->format('Y-m-d') === $answer) {
                return $date;
            }
        }

        return $handOver->expected_joining_date?->copy()->startOfDay();
    }

    private function linkReferences(IntegrationSystem $system, RecruitmentHandOver $handOver, Employee $employee): void
    {
        $person = Person::query()->findOrFail($employee->person_id);
        $metadata = array_filter(['application' => $handOver->application_reference, 'requisition' => $handOver->requisition_reference]);
        // The candidate names the person the first time only (a later joiner record for the same candidate keeps the first link).
        if ($this->references->resolve($system, 'candidate', $handOver->candidate_reference) === null
            && ! ExternalReference::query()->where('integration_system_id', $system->id)->where('external_entity_type', 'candidate')->where('external_entity_id', $handOver->candidate_reference)->exists()) {
            $this->references->link($system, $person, 'candidate', $handOver->candidate_reference, null, $metadata);
        }
        $this->references->link($system, $employee, 'application', $handOver->application_reference, null, $metadata);
        if ($handOver->offer_reference !== null) {
            $this->references->link($system, $employee, 'offer', $handOver->offer_reference, null, $metadata);
        }
    }

    private function employee(RecruitmentHandOver $handOver): Employee
    {
        return AccessScope::withoutScoping(fn () => Employee::query()->find($handOver->employee_id))
            ?? throw new IntegrationRejected('The joiner of this application no longer exists here.', 'not_found', 404);
    }

    private function assertBeforeJoining(Employee $employee): void
    {
        $state = $employee->lifecycle_state;
        if ($state === LifecycleState::NotJoined) {
            throw new IntegrationRejected("{$employee->employee_code} was marked as not joining.", 'not_joined', 409);
        }
        if (! $state->isPreJoining()) {
            throw new IntegrationRejected("{$employee->employee_code} has already joined ({$state->getLabel()}); HumIQ keeps their record from now on.", 'already_joined', 409);
        }
    }

    /** @param  list<string>  $matchedOn */
    private function matchRow(Employee $employee, array $matchedOn, bool $notEligible): array
    {
        return ['employee_id' => (int) $employee->id, 'state' => $employee->lifecycle_state?->value, 'matched_on' => array_values($matchedOn), 'not_eligible' => $notEligible];
    }

    /** @param  list<array<string, mixed>>  $matches */
    private function returningQuestion(array $matches): array
    {
        $blocked = collect($matches)->contains(fn (array $m) => $m['not_eligible']);

        return ['key' => 'returning', 'kind' => 'returning_employee', 'matches' => $matches,
            'message' => $blocked ? 'This candidate matches an earlier employee marked not eligible for rehire. Link them, hire as a new person, or close the event.'
                : 'This candidate matches an earlier employee. Link them (a rehire), or hire as a new person.'];
    }

    /** @param  list<array<string, mixed>>  $questions */
    private function summary(array $questions): string
    {
        $labels = ['mapping' => 'values to map', 'returning_employee' => 'a possible returning employee', 'possible_duplicate' => 'a possible duplicate',
            'missing' => 'missing details', 'requirements' => 'employment requirements', 'waiting' => 'an earlier event'];
        $kinds = array_values(array_unique(array_map(fn (array $q) => $labels[$q['kind'] ?? ''] ?? 'a question', $questions)));

        return 'Needs review: '.implode(', ', $kinds).'.';
    }

    private function stale(?RecruitmentHandOver $handOver, string $note): array
    {
        return ($handOver !== null ? $this->result($handOver) : ['entity' => 'recruitment_hand_over']) + ['stale' => true, 'note' => $note];
    }

    /**
     * What happened to the candidate's own details, for the event's result: section keys, never a value.
     *
     * @param  array{candidate: list<string>, filed: list<string>, kept: list<string>}  $received
     * @return array<string, list<string>>
     */
    private function details(array $received): array
    {
        return array_filter(['details_filed' => $received['filed'], 'details_kept' => $received['kept']]);
    }

    /** @param  array<string, mixed>  $extra */
    private function result(RecruitmentHandOver $handOver, array $extra = []): array
    {
        return ['entity' => 'recruitment_hand_over', 'hand_over_id' => (int) $handOver->id, 'application' => $handOver->application_reference, 'status' => $handOver->status]
            + ($handOver->employee_id !== null ? ['employee_id' => (int) $handOver->employee_id] : []) + $extra;
    }

    private static function same(mixed $current, mixed $value): bool
    {
        if ($current instanceof \DateTimeInterface || $value instanceof \DateTimeInterface) {
            if (! $current instanceof \DateTimeInterface || ! $value instanceof \DateTimeInterface) {
                return false;
            }

            return $current->format('Y-m-d H:i:s') === $value->format('Y-m-d H:i:s');
        }
        if (is_array($current) || is_array($value)) {
            return $current == $value;
        }

        return (string) $current === (string) $value && ($current === null) === ($value === null);
    }
}
