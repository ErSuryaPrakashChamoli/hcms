<?php

namespace App\Domain\Compliance\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Compliance\Models\ComplianceRule;
use App\Domain\Compliance\Models\ComplianceRuleNotice;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Website\Support\CalculatorRules;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Resolves the statutory rule version effective on a date and publishes the platform packs
 * (Phase 5 Parts E and F).
 *
 * Resolution picks the newest version effective on the date that is not SUPERSEDED or REJECTED. It
 * never falls back to an older version because the newest one is unverified: that version is
 * returned and the calculation flags it (blocking when enforcement is on).
 */
final class ComplianceRules
{
    /** @var array<string, ComplianceRule|null> */
    private array $cache = [];

    /** @var Collection<int, ComplianceRuleNotice>|null */
    private ?Collection $notices = null;

    public function __construct(private readonly RuleVerifications $verifications) {}

    public function resolve(string $code, CarbonInterface|string|null $on = null, ?string $state = null, string $jurisdiction = 'IN'): ?ComplianceRule
    {
        $day = Carbon::parse($on ?? now())->toDateString();
        $key = "{$jurisdiction}|{$code}|{$state}|{$day}";

        return $this->cache[$key] ??= ComplianceRule::query()
            ->where('jurisdiction', $jurisdiction)
            ->where('code', $code)
            ->when($state === null, fn ($q) => $q->whereNull('state'), fn ($q) => $q->where('state', $state))
            ->where('status', 'active')
            ->whereNotIn('verification_status', [ComplianceRule::SUPERSEDED, ComplianceRule::REJECTED])
            ->effectiveOn($day)
            // Phase 7: the most recent legal position first (latest effective date), then the latest
            // correction of it — a correction of an older period never overrides a later change.
            ->orderByDesc('effective_from')
            ->orderByDesc('version')
            ->first();
    }

    /**
     * For reports only: the version in force on the date and, separately, a newer proposed version prepared for review
     * that would take its place once verified. Payroll never sees proposed versions (resolve() only returns active ones).
     *
     * @return array{active: ?ComplianceRule, proposed: ?ComplianceRule}
     */
    public function resolveWithProposed(string $code, CarbonInterface|string|null $on = null, ?string $state = null, string $jurisdiction = 'IN'): array
    {
        $day = Carbon::parse($on ?? now())->toDateString();
        $active = $this->resolve($code, $day, $state, $jurisdiction);
        $proposed = $this->cache["proposed|{$jurisdiction}|{$code}|{$state}|{$day}"] ??= ComplianceRule::query()
            ->where('jurisdiction', $jurisdiction)->where('code', $code)
            ->when($state === null, fn ($q) => $q->whereNull('state'), fn ($q) => $q->where('state', $state))
            ->where('status', ComplianceRule::PROPOSED)
            ->whereNotIn('verification_status', [ComplianceRule::SUPERSEDED, ComplianceRule::REJECTED])
            ->effectiveOn($day)
            ->orderByDesc('effective_from')->orderByDesc('version')
            ->first();

        return ['active' => $active, 'proposed' => $proposed];
    }

    /** Whether PeopleOS holds any statutory rule for this jurisdiction (verified or not). */
    /**
     * A value worked out from the rules once per request / job (cleared with the cache by forget()), also when it is null.
     *
     * @template T
     *
     * @param  \Closure(): T  $resolve
     * @return T
     */
    public function remember(string $key, \Closure $resolve): mixed
    {
        $key = "memo|{$key}";
        if (! array_key_exists($key, $this->cache)) {
            $this->cache[$key] = $resolve();
        }

        return $this->cache[$key];
    }

    /** Whether any active version of the rule is loaded at all (before the packs are synced, callers fall back). */
    public function has(string $code, string $jurisdiction = 'IN'): bool
    {
        return $this->cache["has|{$jurisdiction}|{$code}"] ??= ComplianceRule::query()->where('jurisdiction', $jurisdiction)->where('code', $code)->where('status', ComplianceRule::ACTIVE)->exists();
    }

    public function covers(string $jurisdiction): bool
    {
        return $this->cache["covers|{$jurisdiction}"] ??= ComplianceRule::query()->where('jurisdiction', $jurisdiction)->exists();
    }

    public function forget(): void
    {
        $this->cache = [];
        $this->notices = null;
    }

    /**
     * Phase 6 §33: enforcement is always on in the production environment. The
     * PEOPLEOS_ENFORCE_VERIFIED_RULES=false override exists for development and tests only and is
     * ignored in production; it is never a readiness mechanism.
     */
    public static function enforced(): bool
    {
        return app()->environment('production') || (bool) config('peopleos.payroll.enforce_verified_rules', true);
    }

    /** An open regulatory notice that makes this rule version unsafe on the given date. */
    public function pendingNotice(ComplianceRule $rule, CarbonInterface|string $on): ?ComplianceRuleNotice
    {
        $day = Carbon::parse($on)->toDateString();

        $this->notices ??= ComplianceRuleNotice::query()->where('status', ComplianceRuleNotice::OPEN)->get();

        return $this->notices->first(fn (ComplianceRuleNotice $n) => $n->affects($rule) && $n->effective_date->toDateString() <= $day);
    }

    /**
     * Publish new versions from the packs. Insert-only: an existing version whose pack definition
     * changed is refused (publish a new version). Packs can attach official evidence, which moves a
     * new draft to REVIEW; a pack can never mark a rule VERIFIED.
     */
    public function sync(): Collection
    {
        $synced = collect();

        foreach (glob(database_path('data/compliance/*.php')) ?: [] as $file) {
            $jurisdiction = strtoupper(pathinfo($file, PATHINFO_FILENAME));

            foreach (require $file as $definition) {
                $state = $definition['state'] ?? null;
                $checksum = ComplianceRule::checksumFor($jurisdiction, $definition['code'], $state, (int) $definition['version'], $definition['effective_from'], $definition['effective_to'] ?? null, $definition['parameters']);
                $rule = ComplianceRule::query()->where('jurisdiction', $jurisdiction)->where('code', $definition['code'])
                    ->when($state === null, fn ($q) => $q->whereNull('state'), fn ($q) => $q->where('state', $state))
                    ->where('version', $definition['version'])->first();

                if ($rule !== null && $rule->checksum !== null && ! hash_equals($rule->checksum, $checksum)) {
                    // Owner, 2026-11-29: versions are also published on screen (Law change, Add rule for a state), so a
                    // pack entry may reuse a number already taken there.
                    if ($rule->verifications()->where('action', 'created')->whereNotNull('actor_id')->exists()) {
                        $next = (int) ComplianceRule::query()->where('jurisdiction', $jurisdiction)->where('code', $definition['code'])
                            ->when($state === null, fn ($q) => $q->whereNull('state'), fn ($q) => $q->where('state', $state))->max('version') + 1;
                        throw new RuntimeException("{$rule->label()} ({$jurisdiction}".($state ? "/{$state}" : '').") was published on the Compliance rules screen. Number the pack entry {$next} (the next free version) instead.");
                    }
                    throw new RuntimeException("The pack changes {$rule->label()} ({$jurisdiction}".($state ? "/{$state}" : '').'), which is immutable. Publish it as version '.($rule->version + 1).' instead.');
                }

                $corrects = null;
                if (isset($definition['corrects_version'])) {
                    $corrects = ComplianceRule::query()->where('jurisdiction', $jurisdiction)->where('code', $definition['code'])
                        ->when($state === null, fn ($q) => $q->whereNull('state'), fn ($q) => $q->where('state', $state))
                        ->where('version', $definition['corrects_version'])->first();
                    if ($rule === null && ($corrects === null || blank($definition['correction_reason'] ?? null))) {
                        throw new RuntimeException("{$definition['name']} v{$definition['version']} corrects v{$definition['corrects_version']}, which needs to exist and a correction_reason.");
                    }
                }

                if ($rule === null) {
                    $rule = ComplianceRule::query()->create([
                        'jurisdiction' => $jurisdiction,
                        'code' => $definition['code'],
                        'state' => $state,
                        'authority' => $definition['authority'] ?? null,
                        'name' => $definition['name'],
                        'version' => $definition['version'],
                        'effective_from' => $definition['effective_from'],
                        'effective_to' => $definition['effective_to'] ?? null,
                        'parameters' => $definition['parameters'],
                        'source' => $definition['source'] ?? null,
                        // A version prepared for review (e.g. a reported amendment not yet confirmed) is published as
                        // `proposed`: payroll never resolves it, and only its verification activates it.
                        'status' => in_array($definition['status'] ?? 'active', [ComplianceRule::ACTIVE, ComplianceRule::PROPOSED], true) ? ($definition['status'] ?? 'active') : throw new RuntimeException("{$definition['name']} v{$definition['version']}: unknown status {$definition['status']}."),
                        'verification_status' => ComplianceRule::DRAFT,
                        'verification_notes' => $definition['notes'] ?? null,
                        'corrects_rule_id' => $corrects?->getKey(),
                        'correction_reason' => $definition['correction_reason'] ?? null,
                    ]);
                    $this->verifications->recordCreated($rule, actorLabel: 'pack:'.basename($file));
                }

                // Owner, 2026-11-29: an entry that now says active over a version loaded as proposed puts it in force
                // (one way only: the pack never takes a version out of use).
                if (($definition['status'] ?? null) === ComplianceRule::ACTIVE && $rule->isProposed() && $rule->isResolvable()) {
                    $this->verifications->putInForce($rule, null, (string) ($definition['in_force_reason'] ?? 'The statutory pack marks this version as in force.'), 'pack:'.basename($file));
                    $rule->refresh();
                }

                if (isset($definition['evidence']) && $rule->verification_status === ComplianceRule::DRAFT) {
                    $this->verifications->submit($rule, $definition['evidence'], actorLabel: 'pack:'.basename($file));
                }

                // Phase 7: official documents shipped with the pack (database/data/compliance/evidence)
                // are attached as evidence documents while the version is not yet verified.
                $this->attachPackDocuments($rule, $definition['evidence_documents'] ?? [], 'pack:'.basename($file));

                // Phase 8: later evidence for a version still in draft or review is an append-only
                // revision — submitted once (identified by its label), never replacing earlier
                // submissions, and never verifying anything: verification stays a second person's act.
                foreach ($definition['evidence_revisions'] ?? [] as $revision) {
                    $label = 'pack:'.basename($file).'#'.$revision['revision'];
                    if (! in_array($rule->refresh()->verification_status, [ComplianceRule::DRAFT, ComplianceRule::REVIEW], true)) {
                        continue;
                    }
                    $this->attachPackDocuments($rule, $revision['evidence_documents'] ?? [], $label);
                    if (! $rule->verifications()->where('action', 'submitted')->where('actor_label', $label)->exists()) {
                        $this->verifications->submit($rule, $revision['evidence'], actorLabel: $label);
                    }
                }

                $synced->push($rule->refresh());
            }
        }

        $this->syncNotices();
        app(ExportLayouts::class)->sync();
        $this->forget();
        CalculatorRules::forget();

        return $synced;
    }

    /** Insert new regulatory notices from database/data/compliance/notices/*.php (content immutable). */
    public function syncNotices(): int
    {
        $added = 0;
        $definitions = collect(glob(database_path('data/compliance/notices/*.php')) ?: [])->flatMap(fn (string $file) => require $file);

        foreach ($definitions as $definition) {
            $checksum = hash('sha256', (string) json_encode(collect($definition)->only(['jurisdiction', 'code', 'state', 'affects_versions', 'effective_date', 'title', 'summary', 'references'])->all()));
            $notice = ComplianceRuleNotice::query()->firstOrCreate(['checksum' => $checksum], collect($definition)->only(['jurisdiction', 'code', 'state', 'affects_versions', 'effective_date', 'title', 'summary', 'references', 'retrieved_at'])->all() + ['status' => ComplianceRuleNotice::OPEN]);

            if ($notice->wasRecentlyCreated) {
                $added++;
                app(AuditRecorder::class)->record(action: AuditAction::StatutoryRuleNoticeRecorded, module: 'compliance', entity: $notice, reason: $notice->summary, metadata: ['code' => $notice->code, 'effective_date' => $notice->effective_date->toDateString(), 'affects_versions' => $notice->affects_versions], entityLabel: $notice->title);
            }
        }

        return $added;
    }

    /** @return Collection<int, ComplianceRuleNotice> */
    public function openNotices(): Collection
    {
        return ComplianceRuleNotice::query()->where('status', ComplianceRuleNotice::OPEN)->orderBy('effective_date')->get();
    }

    /** Active rule versions of a jurisdiction that are not VERIFIED (dashboard / readiness). */
    public function unverified(string $jurisdiction = 'IN'): Collection
    {
        return ComplianceRule::query()->where('jurisdiction', $jurisdiction)->where('status', 'active')
            ->whereNotIn('verification_status', [ComplianceRule::VERIFIED, ComplianceRule::SUPERSEDED, ComplianceRule::REJECTED])
            ->orderBy('code')->get();
    }

    /**
     * Part F gate for one run: when enforcement is on, every rule version the run used must still be
     * VERIFIED and intact (its checksum unchanged since calculation). Missing and unverified rules
     * were already raised as blocking exceptions by the statutory engine.
     *
     * @return list<string> problems (empty = safe)
     */
    public function problemsFor(PayrollRun $run): array
    {
        if (! self::enforced()) {
            return [];
        }

        $problems = [];
        $used = (array) $run->rule_versions;
        $rules = ComplianceRule::query()->whereIn('id', array_keys($used))->get()->keyBy('id');

        foreach ($used as $id => $ref) {
            $rule = $rules->get($id);
            $label = ($ref['rule_code'] ?? 'rule').' v'.($ref['rule_version'] ?? '?').(isset($ref['state']) && $ref['state'] ? " ({$ref['state']})" : '');

            if ($rule === null) {
                $problems[] = "{$label} no longer exists.";
            } elseif (! $rule->isVerified()) {
                $problems[] = "{$label} is {$rule->verification_status}, not verified against an official source.";
            } elseif (! $rule->checksumIntact() || (isset($ref['rule_checksum']) && ! hash_equals((string) $ref['rule_checksum'], (string) $rule->checksum))) {
                $problems[] = "{$label} does not match the version the run was calculated with.";
            } elseif ($notice = $this->pendingNotice($rule, $run->period?->end_date ?? now())) {
                $problems[] = "{$label} is affected by an open regulatory notice: {$notice->title}.";
            }
        }

        return $problems;
    }

    public function assertRunVerified(PayrollRun $run): void
    {
        $problems = $this->problemsFor($run);

        if ($problems !== []) {
            throw new RuntimeException('Statutory rules are not verified for production finalization: '.implode(' ', $problems).' Verify them (compliance) before finalizing payroll.');
        }
    }

    /** @param  list<array{path: string, sha256?: string, retrieved_at: string, source_url?: ?string}>  $documents */
    private function attachPackDocuments(ComplianceRule $rule, array $documents, string $label): void
    {
        foreach ($documents as $document) {
            $path = database_path('data/compliance/evidence/'.$document['path']);
            if (in_array($rule->refresh()->verification_status, [ComplianceRule::DRAFT, ComplianceRule::REVIEW], true) && is_file($path)) {
                $contents = (string) file_get_contents($path);
                if (isset($document['sha256']) && ! hash_equals($document['sha256'], hash('sha256', $contents))) {
                    throw new RuntimeException("Evidence file {$document['path']} does not match its recorded SHA-256.");
                }
                $this->verifications->attachEvidence($rule, $contents, basename($path), $document['retrieved_at'], $document['source_url'] ?? null, null, $label);
            }
        }
    }
}
