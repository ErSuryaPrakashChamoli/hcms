<?php

namespace App\Domain\Compliance\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Compliance\Models\StateLevyChange;
use App\Domain\Compliance\Support\StateLevies;
use App\Domain\ComplianceReports\Support\ReportCatalogue;
use App\Domain\Identity\Models\User;
use App\Domain\Website\Support\CalculatorRules;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Owner, 2026-11-29: when a state starts or stops professional tax or its labour welfare fund, a platform administrator
 * records it from a date (Compliance → State PT & LWF) instead of a release editing the catalogue. Payroll, the salary
 * wizard's state picker, the reports and the website calculator read it through StateLevies from that date; months
 * before it keep what applied then. Every change is audited and needs a reason; nothing is ever edited or deleted.
 */
final class StateLevyChanges
{
    public function __construct(private readonly AuditRecorder $audit, private readonly StateLevies $levies) {}

    /**
     * Record that the state charges (or stops charging) the levy from the date. It waits as PENDING — payroll and every
     * other reader ignore it — until a second platform administrator verifies it (AUD-01, R2). $verifiedWith: the change
     * follows from a rule version a second administrator has just verified (the state's first PT / LWF rule), so it is
     * verified with it, by that administrator.
     */
    public function record(string $state, string $levy, bool $levied, CarbonInterface|string $from, string $reason, ?string $sourceUrl, User $actor, ?string $verifiedWith = null): StateLevyChange
    {
        if (! $actor->isPlatformAdmin()) {
            throw new RuntimeException('Only platform administrators change where professional tax and LWF apply.');
        }
        $code = ReportCatalogue::canonicalState($state);
        if ($code === null || ! array_key_exists($code, (array) config('peopleos.compliance.states'))) {
            throw new RuntimeException('Choose a state or union territory.');
        }
        $levy = strtoupper($levy);
        if (! array_key_exists($levy, StateLevyChange::LEVIES)) {
            throw new RuntimeException('Choose professional tax or labour welfare fund.');
        }
        if (blank(trim($reason))) {
            throw new RuntimeException('Give the reason (the Act, amendment or notification).');
        }
        if (filled($sourceUrl) && filter_var($sourceUrl, FILTER_VALIDATE_URL) === false) {
            throw new RuntimeException('The official source must be a web address.');
        }
        $day = Carbon::parse($from)->toDateString();
        if ($levied === $this->levies->{strtolower($levy)}($code, $day)) {
            throw new RuntimeException(sprintf('%s is already %s in %s on %s.', StateLevyChange::LEVIES[$levy], $levied ? 'charged' : 'not charged', $this->levies->name($code), Carbon::parse($day)->format('j M Y')));
        }
        if (StateLevyChange::query()->where('state', $code)->where('levy', $levy)->where('status', StateLevyChange::PENDING)->exists()) {
            throw new RuntimeException('A change of '.mb_strtolower(StateLevyChange::LEVIES[$levy]).' in '.$this->levies->name($code).' is already waiting for verification: verify or reject it first.');
        }

        $change = StateLevyChange::query()->create([
            'jurisdiction' => 'IN', 'state' => $code, 'levy' => $levy, 'levied' => $levied, 'effective_from' => $day,
            'reason' => trim($reason), 'source_url' => filled($sourceUrl) ? $sourceUrl : null,
            'created_by' => $actor->getKey(), 'created_by_label' => $actor->name ?? $actor->email,
        ] + ($verifiedWith !== null ? ['status' => StateLevyChange::VERIFIED, 'verified_by' => $actor->getKey(), 'verified_by_label' => $actor->name ?? $actor->email,
            'verified_at' => now(), 'verification_notes' => $verifiedWith] : []));
        $this->audit->record(
            action: AuditAction::StatutoryStateLevyChanged,
            module: 'compliance',
            entity: $change,
            changes: [['field' => strtolower($levy).'_levied', 'before' => ! $levied, 'after' => $levied, 'sensitive' => false]],
            reason: trim($reason),
            effectiveDate: $day,
            metadata: ['state' => $code, 'levy' => $levy, 'levied' => $levied, 'source_url' => $change->source_url],
            entityLabel: $change->label(),
            actor: $actor,
            // Applies to every organisation: Markedge's own trail of what platform operators did.
            platform: true,
        );
        $this->levies->forget();
        CalculatorRules::forget();

        return $change;
    }

    /** A second platform administrator confirms a pending change against its source: from now on payroll applies it. */
    public function verify(StateLevyChange $change, User $reviewer, string $notes): StateLevyChange
    {
        $this->decide($change, $reviewer, $notes, StateLevyChange::VERIFIED);
        // Verifying may also be what makes a waiting rule apply; nothing else to do — StateLevies reads verified changes.

        return $change->refresh();
    }

    /** A second platform administrator turns a pending change down, with the reason; it never applies. */
    public function reject(StateLevyChange $change, User $reviewer, string $reason): StateLevyChange
    {
        $this->decide($change, $reviewer, $reason, StateLevyChange::REJECTED);

        return $change->refresh();
    }

    private function decide(StateLevyChange $change, User $reviewer, string $notes, string $verdict): void
    {
        if (! $reviewer->isPlatformAdmin()) {
            throw new RuntimeException('Only platform administrators verify where professional tax and LWF apply.');
        }
        if (! $change->isPending()) {
            throw new RuntimeException('This change is already '.$change->status.'.');
        }
        if ((int) $change->created_by === (int) $reviewer->getKey()) {
            throw new RuntimeException('The person who recorded the change cannot '.($verdict === StateLevyChange::VERIFIED ? 'verify' : 'reject').' it: a second platform administrator does.');
        }
        if (blank(trim($notes))) {
            throw new RuntimeException($verdict === StateLevyChange::VERIFIED ? 'Say what you checked it against.' : 'Give the reason.');
        }
        $change->update(['status' => $verdict, 'verified_by' => $reviewer->getKey(), 'verified_by_label' => $reviewer->name ?? $reviewer->email, 'verified_at' => now(), 'verification_notes' => trim($notes)]);
        $this->audit->record(
            action: AuditAction::StatutoryStateLevyChanged,
            module: 'compliance',
            entity: $change,
            changes: [['field' => 'status', 'before' => StateLevyChange::PENDING, 'after' => $verdict, 'sensitive' => false]],
            reason: trim($notes),
            effectiveDate: $change->effective_from->toDateString(),
            metadata: ['state' => $change->state, 'levy' => $change->levy, 'levied' => $change->levied, 'verdict' => $verdict],
            entityLabel: $change->label(),
            actor: $reviewer,
            platform: true,
        );
        $this->levies->forget();
        CalculatorRules::forget();
    }
}
