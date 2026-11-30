<?php

namespace App\Domain\Compliance\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Compliance\Models\ComplianceEvidenceDocument;
use App\Domain\Compliance\Models\ComplianceRule;
use App\Domain\Compliance\Models\ComplianceRuleNotice;
use App\Domain\Compliance\Models\ComplianceRuleParameter;
use App\Domain\Compliance\Models\ComplianceRuleVerification;
use App\Domain\Compliance\Support\RuleParameters;
use App\Domain\Compliance\Support\StateLevies;
use App\Domain\ComplianceReports\Support\ReportCatalogue;
use App\Domain\Identity\Models\User;
use App\Domain\Website\Support\CalculatorRules;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Statutory rule verification workflow (Phase 5 Parts F and G).
 *
 *   DRAFT ──submit(evidence)──▶ REVIEW ──verify──▶ VERIFIED ──(correction verified)──▶ SUPERSEDED
 *     └────────────reject────────────┴──reject──▶ REJECTED
 *
 * Evidence must cite an official source (authoritative domain), its title, publication date when
 * stated, the effective date, the requirement text and a mapping of every payload key to that requirement.
 * Only platform administrators review; the verifier is never the submitter. Every step is an
 * append-only verification record and a platform audit event.
 */
final class RuleVerifications
{
    public function __construct(private readonly AuditRecorder $audit) {}

    public function recordCreated(ComplianceRule $rule, ?User $actor = null, ?string $actorLabel = null): void
    {
        $this->history($rule, 'created', null, $rule->verification_status, [], $actor, $actorLabel, 'Version published');
        $this->auditRule($rule, AuditAction::StatutoryRuleCreated, 'Version published', $actor);
    }

    /** @param  array<string, mixed>  $evidence */
    public function submit(ComplianceRule $rule, array $evidence, ?User $actor = null, ?string $actorLabel = null): ComplianceRule
    {
        if (! in_array($rule->verification_status, [ComplianceRule::DRAFT, ComplianceRule::REVIEW], true)) {
            throw new RuntimeException("Only a draft or in-review rule can take evidence ({$rule->label()} is {$rule->verification_status}).");
        }
        $from = $rule->verification_status;
        if ($actor !== null && ! $actor->isPlatformAdmin()) {
            throw new RuntimeException('Only platform administrators maintain statutory rules.');
        }

        $evidence = $this->validateEvidence($rule, $evidence);

        return DB::transaction(function () use ($rule, $evidence, $actor, $actorLabel, $from) {
            $rule->update([
                'verification_status' => ComplianceRule::REVIEW,
                'source_url' => $evidence['source_url'],
                'source_title' => $evidence['source_title'],
                'source_published_date' => $evidence['source_published_date'],
                'authority' => $evidence['authority'] ?? $rule->authority,
            ]);
            $submission = $this->history($rule, 'submitted', $from, ComplianceRule::REVIEW, $evidence, $actor, $actorLabel, $evidence['notes'] ?? null);
            foreach ($evidence['coverage'] as $parameter => $row) {
                ComplianceRuleParameter::query()->create(['compliance_rule_id' => $rule->getKey(), 'compliance_rule_verification_id' => $submission->getKey(), 'parameter' => $parameter, 'status' => $row['status'], 'requirement_excerpt' => $row['excerpt'], 'note' => $row['note'], 'created_at' => now()]);
            }
            $this->auditRule($rule, AuditAction::StatutoryRuleReviewed, 'Submitted for review against '.$evidence['source_url'], $actor);

            return $rule;
        });
    }

    public function verify(ComplianceRule $rule, User $reviewer, string $notes): ComplianceRule
    {
        if ($rule->verification_status !== ComplianceRule::REVIEW) {
            throw new RuntimeException('Only a rule in review can be verified.');
        }
        if (! $reviewer->isPlatformAdmin()) {
            throw new RuntimeException('Only platform administrators verify statutory rules.');
        }
        if (blank($notes)) {
            throw new RuntimeException('Verification notes are required.');
        }
        if (! $rule->checksumIntact()) {
            throw new RuntimeException('The rule payload does not match its checksum; it cannot be verified.');
        }

        $submission = $rule->verifications()->where('action', 'submitted')->reorder()->latest('id')->first()
            ?? throw new RuntimeException('The rule has no submitted evidence.');

        if ($submission->actor_id !== null && (int) $submission->actor_id === (int) $reviewer->getKey()) {
            throw new RuntimeException('The person who submitted the evidence cannot verify it.');
        }

        // Phase 6 §6: at least one stored official evidence document.
        if (! $rule->evidenceDocuments()->exists()) {
            throw new RuntimeException('Attach the official evidence document (with its retrieval date) before verifying.');
        }
        if ($rule->evidenceDocuments()->where('uploaded_by', $reviewer->getKey())->exists() && $rule->evidenceDocuments()->where(fn ($q) => $q->whereNull('uploaded_by')->orWhere('uploaded_by', '!=', $reviewer->getKey()))->doesntExist()) {
            throw new RuntimeException('The verifier cannot rely only on evidence they uploaded themselves.');
        }

        // Phase 6 §7: every payload parameter traced to the evidence, or justified as not applicable.
        $gaps = $this->coverageGaps($rule, $submission);
        if ($gaps !== []) {
            throw new RuntimeException('Parameter coverage is incomplete: '.implode('; ', $gaps).'. Submit fuller evidence or publish a corrected version.');
        }

        // Phase 6: an open regulatory notice means the version is known to be out of date or wrongly based.
        if ($notice = $this->openNoticeFor($rule)) {
            throw new RuntimeException("An open regulatory notice affects this version: {$notice->title}. Resolve it with a new version first.");
        }

        $wasProposed = $rule->isProposed();
        $verified = DB::transaction(function () use ($rule, $reviewer, $notes, $submission) {
            // A proposed version comes into force only through its verification by a second platform administrator.
            $rule->update([
                'verification_status' => ComplianceRule::VERIFIED,
                'verified_by' => $reviewer->getKey(),
                'verified_at' => now(),
                'verification_notes' => $notes,
                'status' => ComplianceRule::ACTIVE,
            ]);
            $this->history($rule, 'verified', ComplianceRule::REVIEW, ComplianceRule::VERIFIED, $submission->only(['authority', 'source_url', 'source_title', 'source_published_date', 'effective_date', 'requirement_text', 'mapping', 'evidence_reference', 'evidence_checksum']), $reviewer, null, $notes);
            $this->auditRule($rule, AuditAction::StatutoryRuleVerified, $notes, $reviewer);

            // A verified correction supersedes earlier versions of the same rule from the same date.
            ComplianceRule::query()
                ->where('jurisdiction', $rule->jurisdiction)->where('code', $rule->code)
                ->when($rule->state === null, fn ($q) => $q->whereNull('state'), fn ($q) => $q->where('state', $rule->state))
                ->whereDate('effective_from', $rule->effective_from->toDateString())
                ->where('version', '<', $rule->version)
                ->whereNotIn('verification_status', [ComplianceRule::SUPERSEDED, ComplianceRule::REJECTED])
                ->get()
                ->each(function (ComplianceRule $old) use ($rule, $reviewer) {
                    $from = $old->verification_status;
                    $old->update(['verification_status' => ComplianceRule::SUPERSEDED, 'superseded_by_id' => $rule->getKey()]);
                    $this->history($old, 'superseded', $from, ComplianceRule::SUPERSEDED, [], $reviewer, null, 'Superseded by '.$rule->label());
                    $this->auditRule($old, AuditAction::StatutoryRuleSuperseded, 'Superseded by '.$rule->label(), $reviewer);
                });

            return $rule;
        });
        // Owner, 2026-11-29: a state's first PT / LWF rule that waited for verification switches the state on with it.
        if ($wasProposed) {
            // Verified by the second administrator, so the switch is verified with it (AUD-01, R2).
            $this->switchStateOn($verified, $reviewer, 'Rule '.$verified->label().' verified', verifiedWith: 'Verified with '.$verified->label());
        }
        $this->changed();

        return $verified;
    }

    /**
     * Owner, 2026-11-29 ("gratuity still uses the old Act — fix it"): a proposed version made the one payroll uses from
     * its start date, before its verification — as a law change published "right away" is. Nothing about the version
     * changes but its status: it keeps its figures, evidence and verification status, and still needs a second platform
     * administrator's verification; while verified rules are enforced (always in production), payroll that uses it can
     * be calculated but not finalized until then. Months before its start date keep the version that applied then.
     * By a platform administrator on screen, or by the pack (an entry marked active over a proposed version).
     */
    public function putInForce(ComplianceRule $rule, ?User $actor, string $reason, ?string $actorLabel = null): ComplianceRule
    {
        if ($actor !== null && ! $actor->isPlatformAdmin()) {
            throw new RuntimeException('Only platform administrators put statutory rule versions in force.');
        }
        if ($actor === null && blank($actorLabel)) {
            throw new RuntimeException('Say who puts the version in force.');
        }
        if (! $rule->isProposed()) {
            throw new RuntimeException("{$rule->label()} is already used by payroll from its dates.");
        }
        if (! $rule->isResolvable()) {
            throw new RuntimeException("{$rule->label()} is {$rule->verification_status} and can never be used.");
        }
        if (blank($reason)) {
            throw new RuntimeException('Say why the version is put in force before its verification.');
        }
        if ($notice = $this->openNoticeFor($rule)) {
            throw new RuntimeException("An open regulatory notice affects this version: {$notice->title}. Resolve it with a new version first.");
        }

        $rule = DB::transaction(function () use ($rule, $actor, $reason, $actorLabel) {
            $rule->update(['status' => ComplianceRule::ACTIVE]);
            $note = 'Put in force from '.$rule->effective_from->format('j M Y').' before verification: '.trim($reason);
            $this->history($rule, 'put_in_force', $rule->verification_status, $rule->verification_status, [], $actor, $actorLabel, $note);
            $this->auditRule($rule, AuditAction::StatutoryRulePutInForce, $note, $actor);

            return $rule;
        });
        if ($actor !== null) {
            // A state's first PT / LWF rule switches the state on with it, as at verification.
            $this->switchStateOn($rule, $actor, 'Rule '.$rule->label().' put in force');
        }
        $this->changed();

        return $rule;
    }

    public function reject(ComplianceRule $rule, User $reviewer, string $reason): ComplianceRule
    {
        if (! in_array($rule->verification_status, [ComplianceRule::DRAFT, ComplianceRule::REVIEW], true)) {
            throw new RuntimeException('Only a draft or in-review rule can be rejected.');
        }
        if (! $reviewer->isPlatformAdmin()) {
            throw new RuntimeException('Only platform administrators reject statutory rules.');
        }
        if (blank($reason)) {
            throw new RuntimeException('A reason is required to reject a rule.');
        }

        return DB::transaction(function () use ($rule, $reviewer, $reason) {
            $from = $rule->verification_status;
            $rule->update(['verification_status' => ComplianceRule::REJECTED, 'verification_notes' => $reason]);
            $this->history($rule, 'rejected', $from, ComplianceRule::REJECTED, [], $reviewer, null, $reason);
            $this->auditRule($rule, AuditAction::StatutoryRuleRejected, $reason, $reviewer);
            $this->changed();

            return $rule;
        });
    }

    /**
     * Store an official evidence document for a DRAFT or REVIEW version (never once VERIFIED).
     */
    public function attachEvidence(ComplianceRule $rule, string $contents, string $filename, CarbonInterface|string $retrievedAt, ?string $sourceUrl = null, ?User $actor = null, ?string $actorLabel = null): ComplianceEvidenceDocument
    {
        if (! in_array($rule->verification_status, [ComplianceRule::DRAFT, ComplianceRule::REVIEW], true)) {
            throw new RuntimeException("Evidence cannot be added to a {$rule->verification_status} version; publish a corrected version instead.");
        }
        if ($actor !== null && ! $actor->isPlatformAdmin()) {
            throw new RuntimeException('Only platform administrators maintain statutory rules.');
        }
        if ($contents === '') {
            throw new RuntimeException('The evidence document is empty.');
        }
        // A person cannot claim a retrieval in the future; pack-shipped documents carry their recorded date.
        if ($actor !== null && Carbon::parse($retrievedAt)->isAfter(now()->endOfDay())) {
            throw new RuntimeException('The retrieval date cannot be in the future.');
        }

        $sha = hash('sha256', $contents);
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '_', basename($filename)) ?: 'evidence';
        $path = "compliance-evidence/{$rule->getKey()}/{$sha}-{$safe}";
        Storage::disk(config('peopleos.storage.compliance_disk', 'local'))->put($path, $contents);

        $document = ComplianceEvidenceDocument::query()->firstOrCreate(
            ['compliance_rule_id' => $rule->getKey(), 'sha256' => $sha],
            ['filename' => $safe, 'path' => $path, 'mime' => (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents) ?: null, 'size' => strlen($contents), 'source_url' => $sourceUrl, 'retrieved_at' => Carbon::parse($retrievedAt)->toDateString(), 'uploaded_by' => $actor?->getKey(), 'uploaded_label' => $actorLabel ?? $actor?->email, 'created_at' => now()],
        );

        if ($document->wasRecentlyCreated) {
            $this->audit->record(action: AuditAction::StatutoryRuleEvidenceAttached, module: 'compliance', entity: $rule, reason: "Evidence {$safe} (sha256 {$sha})", metadata: ['document_id' => $document->getKey(), 'sha256' => $sha, 'retrieved_at' => $document->retrieved_at?->toDateString(), 'source_url' => $sourceUrl], entityLabel: $rule->label(), actor: $actor);
        }

        return $document;
    }

    /** @return list<string> human-readable coverage gaps of a submission */
    public function coverageGaps(ComplianceRule $rule, ?ComplianceRuleVerification $submission = null): array
    {
        $submission ??= $rule->verifications()->where('action', 'submitted')->reorder()->latest('id')->first();
        if ($submission === null) {
            return ['no evidence submitted'];
        }

        $rows = ComplianceRuleParameter::query()->where('compliance_rule_verification_id', $submission->getKey())->get()->keyBy('parameter');
        $gaps = [];
        foreach (array_keys($rule->payload()) as $parameter) {
            $row = $rows->get($parameter);
            if ($row === null) {
                $gaps[] = "{$parameter} not traced";
            } elseif ($row->status === ComplianceRuleParameter::NOT_CONFIRMED) {
                $gaps[] = "{$parameter} not confirmed";
            } elseif ($row->status === ComplianceRuleParameter::NOT_APPLICABLE && blank($row->note)) {
                $gaps[] = "{$parameter} marked not applicable without justification";
            }
        }

        return $gaps;
    }

    public function openNoticeFor(ComplianceRule $rule): ?ComplianceRuleNotice
    {
        return ComplianceRuleNotice::query()->where('status', ComplianceRuleNotice::OPEN)
            ->where('jurisdiction', $rule->jurisdiction)->where('code', $rule->code)->get()
            ->first(fn (ComplianceRuleNotice $n) => $n->affects($rule));
    }

    /**
     * Publish a corrected version (Phase 6 §8). The corrected version is never edited; a reason is
     * required, and the new version starts as DRAFT.
     *
     * @param  array<string, mixed>  $payload
     */
    public function publishCorrection(ComplianceRule $of, array $payload, CarbonInterface|string $effectiveFrom, ?string $effectiveTo, string $reason, User $actor, ?string $name = null): ComplianceRule
    {
        if (! $actor->isPlatformAdmin()) {
            throw new RuntimeException('Only platform administrators publish statutory rule versions.');
        }
        if (blank(trim($reason))) {
            throw new RuntimeException('A correction needs a reason.');
        }
        // 2026-11-29 statutory audit: the same checks as a law change (rates 0–100%, amounts not negative, rising slabs).
        if (($problems = RuleParameters::problems($of->code, $payload)) !== []) {
            throw new RuntimeException(implode(' ', $problems));
        }

        return $this->publishing(fn () => DB::transaction(function () use ($of, $payload, $effectiveFrom, $effectiveTo, $reason, $actor, $name) {
            $version = (int) ComplianceRule::query()->where('jurisdiction', $of->jurisdiction)->where('code', $of->code)
                ->when($of->state === null, fn ($q) => $q->whereNull('state'), fn ($q) => $q->where('state', $of->state))->max('version') + 1;

            $rule = ComplianceRule::query()->create([
                'jurisdiction' => $of->jurisdiction, 'code' => $of->code, 'state' => $of->state, 'authority' => $of->authority,
                'name' => $name ?? $of->name, 'version' => $version, 'effective_from' => Carbon::parse($effectiveFrom)->toDateString(), 'effective_to' => $effectiveTo,
                'parameters' => $payload, 'source' => $of->source, 'status' => 'active', 'verification_status' => ComplianceRule::DRAFT,
                'corrects_rule_id' => $of->getKey(), 'correction_reason' => $reason,
            ]);
            $this->history($rule, 'created', null, ComplianceRule::DRAFT, [], $actor, null, "Correction of {$of->label()}: {$reason}");
            $this->auditRule($rule, AuditAction::StatutoryRuleCreated, "Correction of {$of->label()}: {$reason}", $actor);
            $this->changed();

            return $rule;
        }));
    }

    /**
     * Owner, 2026-11-29 ("what if the law changes"): a change in the law from a date, as a new version of the rule
     * that takes effect then. The version it follows is never touched — payroll resolves the version with the latest
     * effective date in force, so months before the date keep the old figures and back-dated reruns stay right. Starts
     * as a DRAFT needing evidence and a second platform administrator's verification; with $afterVerification it is
     * PROPOSED and payroll ignores it until then.
     *
     * @param  array<string, mixed>  $payload
     */
    public function publishLawChange(ComplianceRule $current, array $payload, CarbonInterface|string $effectiveFrom, string $reason, User $actor, ?string $sourceUrl = null, ?string $name = null, bool $afterVerification = false): ComplianceRule
    {
        if (! $actor->isPlatformAdmin()) {
            throw new RuntimeException('Only platform administrators publish statutory rule versions.');
        }
        if (! $current->isResolvable()) {
            throw new RuntimeException("{$current->label()} is {$current->verification_status}: start the law change from the version in use.");
        }
        $this->guardChange($current->code, $payload, $reason, $sourceUrl);
        $from = Carbon::parse($effectiveFrom)->toDateString();
        if ($from <= $current->effective_from->toDateString()) {
            throw new RuntimeException("A law change takes effect after the version it follows ({$current->label()} applies from {$current->effective_from->format('j M Y')}). To fix that version's own figures, use Correct this version.");
        }
        if (RuleParameters::same($payload, $current->payload())) {
            throw new RuntimeException('Nothing has changed: change at least one value.');
        }
        $clash = $this->versions($current->jurisdiction, $current->code, $current->state)->whereDate('effective_from', $from)
            ->whereNotIn('verification_status', [ComplianceRule::SUPERSEDED, ComplianceRule::REJECTED])->first();
        if ($clash !== null) {
            throw new RuntimeException("{$clash->label()} already takes effect on ".Carbon::parse($from)->format('j M Y').': change that version instead.');
        }

        return $this->publishing(fn () => DB::transaction(function () use ($current, $payload, $from, $reason, $actor, $sourceUrl, $name, $afterVerification) {
            $rule = ComplianceRule::query()->create([
                'jurisdiction' => $current->jurisdiction, 'code' => $current->code, 'state' => $current->state, 'authority' => $current->authority,
                'name' => filled($name) ? trim((string) $name) : $current->name, 'version' => $this->nextVersion($current->jurisdiction, $current->code, $current->state),
                'effective_from' => $from, 'parameters' => $payload, 'source' => trim($reason), 'source_url' => filled($sourceUrl) ? $sourceUrl : null,
                'status' => $afterVerification ? ComplianceRule::PROPOSED : ComplianceRule::ACTIVE, 'verification_status' => ComplianceRule::DRAFT,
            ]);
            $note = "Law change from {$from} (follows {$current->label()}): {$reason}";
            $this->history($rule, 'created', null, ComplianceRule::DRAFT, ['source_url' => $sourceUrl], $actor, null, $note);
            $this->auditRule($rule, AuditAction::StatutoryRuleCreated, $note, $actor);
            $this->changed();

            return $rule;
        }));
    }

    /**
     * Owner, 2026-11-29: the first professional tax or labour welfare fund rule for a state that has none (a state
     * that brings one in, or one PeopleOS did not hold yet). If the state is marked as not charging it on that date,
     * the state is switched on from the same date (State PT & LWF) — at once for an active version, at verification for
     * one that waits for it.
     *
     * @param  array<string, mixed>  $payload
     */
    public function publishStateRule(string $code, string $state, array $payload, CarbonInterface|string $effectiveFrom, string $name, string $reason, User $actor, ?string $sourceUrl = null, bool $afterVerification = false): ComplianceRule
    {
        if (! $actor->isPlatformAdmin()) {
            throw new RuntimeException('Only platform administrators publish statutory rule versions.');
        }
        $code = strtoupper($code);
        if (! in_array($code, ['PT', 'LWF'], true)) {
            throw new RuntimeException('A state rule is professional tax or labour welfare fund.');
        }
        $state = (string) ReportCatalogue::canonicalState($state);
        if (! array_key_exists($state, (array) config('peopleos.compliance.states'))) {
            throw new RuntimeException('Choose a state or union territory.');
        }
        if (blank(trim($name))) {
            throw new RuntimeException('Give the rule a name.');
        }
        $this->guardChange($code, $payload, $reason, $sourceUrl);
        $existing = $this->versions('IN', $code, $state)->whereNotIn('verification_status', [ComplianceRule::SUPERSEDED, ComplianceRule::REJECTED])->orderByDesc('effective_from')->first();
        if ($existing !== null) {
            throw new RuntimeException(config("peopleos.compliance.states.{$state}")." already has {$existing->label()}: use Law change on it.");
        }
        $from = Carbon::parse($effectiveFrom)->toDateString();

        $rule = $this->publishing(fn () => DB::transaction(function () use ($code, $state, $payload, $from, $name, $reason, $actor, $sourceUrl, $afterVerification) {
            $rule = ComplianceRule::query()->create([
                'jurisdiction' => 'IN', 'code' => $code, 'state' => $state, 'authority' => $code === 'PT' ? 'STATE_PT' : 'STATE_LWF',
                'name' => trim($name), 'version' => $this->nextVersion('IN', $code, $state), 'effective_from' => $from, 'parameters' => $payload,
                'source' => trim($reason), 'source_url' => filled($sourceUrl) ? $sourceUrl : null,
                'status' => $afterVerification ? ComplianceRule::PROPOSED : ComplianceRule::ACTIVE, 'verification_status' => ComplianceRule::DRAFT,
            ]);
            $note = "New state rule from {$from}: {$reason}";
            $this->history($rule, 'created', null, ComplianceRule::DRAFT, ['source_url' => $sourceUrl], $actor, null, $note);
            $this->auditRule($rule, AuditAction::StatutoryRuleCreated, $note, $actor);

            return $rule;
        }));
        if (! $afterVerification) {
            $this->switchStateOn($rule, $actor, "Rule {$rule->label()} added: {$reason}", $sourceUrl);
        }
        $this->changed();

        return $rule;
    }

    /**
     * Publish a version, turning a clash on the version number (two administrators publishing the same rule at the same
     * moment: the database's unique (jurisdiction, code, state, version) refuses the second) into a plain refusal.
     *
     * @template T
     *
     * @param  callable(): T  $publish
     * @return T
     */
    private function publishing(callable $publish): mixed
    {
        try {
            return $publish();
        } catch (UniqueConstraintViolationException) {
            throw new RuntimeException('Another version of this rule was published at the same moment. Reload the page: nothing was saved.');
        }
    }

    /** The checks every version published on screen passes: a reason, a web address for the source, sound values. */
    private function guardChange(string $code, array $payload, string $reason, ?string $sourceUrl): void
    {
        if (blank(trim($reason))) {
            throw new RuntimeException('Say what changed and under which Act, amendment or notification.');
        }
        if (filled($sourceUrl) && filter_var($sourceUrl, FILTER_VALIDATE_URL) === false) {
            throw new RuntimeException('The official source must be a web address.');
        }
        if ($payload === []) {
            throw new RuntimeException('The rule needs its values.');
        }
        if (($problems = RuleParameters::problems($code, $payload)) !== []) {
            throw new RuntimeException(implode(' ', $problems));
        }
    }

    /** @return Builder<ComplianceRule> */
    private function versions(string $jurisdiction, string $code, ?string $state): Builder
    {
        return ComplianceRule::query()->where('jurisdiction', $jurisdiction)->where('code', $code)
            ->when($state === null, fn ($q) => $q->whereNull('state'), fn ($q) => $q->where('state', $state));
    }

    private function nextVersion(string $jurisdiction, string $code, ?string $state): int
    {
        return (int) $this->versions($jurisdiction, $code, $state)->max('version') + 1;
    }

    /** A state PT / LWF rule now in force where the state is marked as not charging it: switch the state on from its date. */
    /**
     * The switch waits for a second platform administrator (StateLevyChanges, AUD-01 / R2) unless it follows a rule a
     * second administrator has just verified ($verifiedWith).
     */
    private function switchStateOn(ComplianceRule $rule, User $actor, string $reason, ?string $sourceUrl = null, ?string $verifiedWith = null): void
    {
        if (! in_array($rule->code, ['PT', 'LWF'], true) || $rule->state === null || $rule->status !== ComplianceRule::ACTIVE) {
            return;
        }
        $levies = app(StateLevies::class);
        $from = $rule->effective_from->toDateString();
        if ($levies->{strtolower($rule->code)}($rule->state, $from) === false && $levies->pending($rule->state, $rule->code) === null) {
            app(StateLevyChanges::class)->record($rule->state, $rule->code, true, $from, $reason, $sourceUrl ?? $rule->source_url, $actor, $verifiedWith);
        }
    }

    /** A version was published, verified or rejected: payroll's rule cache and the website calculator read again. */
    private function changed(): void
    {
        app(ComplianceRules::class)->forget();
        CalculatorRules::forget();
    }

    /** Close a regulatory notice by linking the version that addresses it (it still needs its own verification). */
    public function resolveNotice(ComplianceRuleNotice $notice, ComplianceRule $rule, User $actor, string $note): ComplianceRuleNotice
    {
        if (! $actor->isPlatformAdmin()) {
            throw new RuntimeException('Only platform administrators resolve regulatory notices.');
        }
        if ($notice->status !== ComplianceRuleNotice::OPEN) {
            throw new RuntimeException('The notice is already resolved.');
        }
        if ($rule->jurisdiction !== $notice->jurisdiction || $rule->code !== $notice->code || ($notice->state !== null && $rule->state !== $notice->state)) {
            throw new RuntimeException('The resolving version must be for the same rule.');
        }
        if ($notice->affects($rule) || ! $rule->isResolvable()) {
            throw new RuntimeException('Resolve the notice with a new, non-rejected version, not an affected one.');
        }
        if (! $rule->isEffectiveOn($notice->effective_date)) {
            throw new RuntimeException('The resolving version must be effective on '.$notice->effective_date->toDateString().'.');
        }
        if (blank(trim($note))) {
            throw new RuntimeException('Explain how the new version addresses the notice.');
        }

        $notice->update(['status' => ComplianceRuleNotice::RESOLVED, 'resolved_by_rule_id' => $rule->getKey(), 'resolution_note' => $note, 'resolved_by' => $actor->getKey(), 'resolved_at' => now()]);
        $this->audit->record(action: AuditAction::StatutoryRuleNoticeResolved, module: 'compliance', entity: $notice, reason: $note, metadata: ['rule' => $rule->label(), 'notice' => $notice->title], entityLabel: $notice->title, actor: $actor);

        return $notice;
    }

    /**
     * @param  array<string, mixed>  $evidence
     * @return array<string, mixed>
     */
    public function validateEvidence(ComplianceRule $rule, array $evidence): array
    {
        // The publication date is recorded when the source states one; web pages often do not.
        foreach (['source_url', 'source_title', 'effective_date', 'requirement_text', 'mapping'] as $field) {
            if (blank($evidence[$field] ?? null)) {
                throw new RuntimeException("Evidence is incomplete: {$field} is required.");
            }
        }

        $host = strtolower((string) parse_url((string) $evidence['source_url'], PHP_URL_HOST));
        $scheme = strtolower((string) parse_url((string) $evidence['source_url'], PHP_URL_SCHEME));
        $allowed = config('peopleos.compliance.authoritative_domains.'.strtoupper((string) ($rule->country ?: $rule->jurisdiction)), []);
        $official = $scheme === 'https' && collect($allowed)->contains(fn (string $suffix) => $host === $suffix || str_ends_with($host, '.'.$suffix));

        if (! $official) {
            throw new RuntimeException("{$evidence['source_url']} is not an official source for {$rule->jurisdiction}. Use the authority's own site or the gazette; blogs, vendors and articles are not evidence.");
        }

        $mapping = (array) $evidence['mapping'];
        $unmapped = array_diff(array_keys($rule->payload()), array_keys($mapping));
        if ($unmapped !== []) {
            throw new RuntimeException('Every payload parameter must be mapped to the official requirement; unmapped: '.implode(', ', $unmapped).'.');
        }

        // Parameter coverage (Phase 6 §7): "covered" needs an excerpt; "not confirmed" and
        // "not applicable" are recorded as such (a string mapping starting with NOT CONFIRMED /
        // NOT APPLICABLE is read the same way).
        $coverage = [];
        foreach (array_keys($rule->payload()) as $parameter) {
            $value = $mapping[$parameter];
            if (is_array($value)) {
                $status = $value['status'] ?? ComplianceRuleParameter::COVERED;
                $excerpt = $value['excerpt'] ?? null;
                $note = $value['note'] ?? null;
            } else {
                $text = trim((string) $value);
                $status = match (true) {
                    stripos($text, 'NOT CONFIRMED') !== false => ComplianceRuleParameter::NOT_CONFIRMED,
                    stripos($text, 'NOT APPLICABLE') === 0 => ComplianceRuleParameter::NOT_APPLICABLE,
                    default => ComplianceRuleParameter::COVERED,
                };
                $excerpt = $status === ComplianceRuleParameter::COVERED ? $text : null;
                $note = $status === ComplianceRuleParameter::COVERED ? null : $text;
            }
            if (! in_array($status, [ComplianceRuleParameter::COVERED, ComplianceRuleParameter::NOT_CONFIRMED, ComplianceRuleParameter::NOT_APPLICABLE], true)) {
                throw new RuntimeException("Unknown coverage status [{$status}] for {$parameter}.");
            }
            if ($status === ComplianceRuleParameter::COVERED && blank($excerpt)) {
                throw new RuntimeException("Parameter {$parameter} is marked covered without the requirement it rests on.");
            }
            $coverage[$parameter] = ['status' => $status, 'excerpt' => $excerpt, 'note' => $note];
        }
        $evidence['coverage'] = $coverage;
        $evidence['retrieved_at'] = filled($evidence['retrieved_at'] ?? null) ? Carbon::parse($evidence['retrieved_at'])->toDateString() : null;

        $evidence['source_published_date'] = filled($evidence['source_published_date'] ?? null) ? Carbon::parse($evidence['source_published_date'])->toDateString() : null;
        $evidence['effective_date'] = Carbon::parse($evidence['effective_date'])->toDateString();
        $evidence['mapping'] = $mapping;

        return $evidence;
    }

    /** @param  array<string, mixed>  $evidence */
    private function history(ComplianceRule $rule, string $action, ?string $from, string $to, array $evidence, ?User $actor, ?string $actorLabel, ?string $notes): ComplianceRuleVerification
    {
        return ComplianceRuleVerification::query()->create([
            'compliance_rule_id' => $rule->getKey(),
            'action' => $action,
            'from_status' => $from,
            'to_status' => $to,
            'authority' => $evidence['authority'] ?? $rule->authority,
            'source_url' => $evidence['source_url'] ?? null,
            'source_title' => $evidence['source_title'] ?? null,
            'source_published_date' => $evidence['source_published_date'] ?? null,
            'effective_date' => $evidence['effective_date'] ?? null,
            'retrieved_at' => $evidence['retrieved_at'] ?? null,
            'requirement_text' => $evidence['requirement_text'] ?? null,
            'mapping' => $evidence['mapping'] ?? null,
            'evidence_reference' => $evidence['evidence_reference'] ?? null,
            'evidence_checksum' => $evidence['evidence_checksum'] ?? null,
            'rule_checksum' => $rule->checksum,
            'actor_id' => $actor?->getKey(),
            'actor_label' => $actorLabel ?? $actor?->email,
            'notes' => $notes,
            'created_at' => now(),
        ]);
    }

    private function auditRule(ComplianceRule $rule, AuditAction $action, ?string $reason, ?User $actor): void
    {
        $this->audit->record(
            action: $action,
            module: 'compliance',
            entity: $rule,
            changes: [['field' => 'verification_status', 'before' => null, 'after' => $rule->verification_status, 'sensitive' => false]],
            reason: $reason,
            metadata: ['rule' => $rule->label(), 'code' => $rule->code, 'state' => $rule->state, 'version' => $rule->version, 'checksum' => $rule->checksum],
            entityLabel: $rule->label(),
            actor: $actor,
        );
    }
}
