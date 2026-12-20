<?php

namespace App\Domain\Compliance\Support;

use App\Domain\Compliance\Models\StateLevyChange;
use App\Domain\ComplianceReports\Support\ReportCatalogue;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Owner, 2026-11-28: "PT and LWF apply state-wise — a state that has no such levy means not applicable". Whether a state
 * or union territory levies professional tax on salaries and has a payroll labour welfare fund contribution, from the
 * India compliance catalogue (database/data/compliance/reports/in.php, states → pt.levied / lwf.applies; reviewed
 * 28 Nov 2026 against each state's Act). A state that levies neither is "not applicable" — payroll deducts nothing and
 * raises no missing-rule exception there; the amounts themselves always come from the state's rule version.
 *
 * A levy repealed from a date (Odisha PT, deemed repealed from 1 April 2026) still applies to months before it.
 *
 * Owner, 2026-11-29 ("what if the law changes"): a platform administrator changes it from a date on Compliance →
 * State PT & LWF (StateLevyChange rows, recorded by StateLevyChanges). The latest change in force on a date wins over
 * the catalogue; before the first change, the catalogue answers. Bound scoped: the changes load once per request.
 */
final class StateLevies
{
    /** @var Collection<string, Collection<int, StateLevyChange>>|null verified changes keyed "STATE|LEVY", newest first */
    private ?Collection $changes = null;

    /** @var Collection<int, StateLevyChange>|null every change recorded, whatever its status */
    private ?Collection $all = null;

    public function __construct(private readonly ReportCatalogue $catalogue) {}

    /** Whether the state levies professional tax on salaries on the date; null for a code the catalogue does not know. */
    public function pt(?string $state, CarbonInterface|string|null $on = null): ?bool
    {
        return $this->levied($state, 'PT', $on);
    }

    /** Whether the state has a payroll labour welfare fund contribution on the date; null for an unknown code. */
    public function lwf(?string $state, CarbonInterface|string|null $on = null): ?bool
    {
        return $this->levied($state, 'LWF', $on);
    }

    /** What the catalogue shipped with the release says (before any change recorded on screen); null when unknown. */
    public function shipped(?string $state, string $levy, CarbonInterface|string|null $on = null): ?bool
    {
        $code = ReportCatalogue::canonicalState($state);
        [$part, $flag] = strtoupper($levy) === 'PT' ? ['pt', 'levied'] : ['lwf', 'applies'];
        $entry = $code === null ? null : ($this->catalogue->state($code)[$part] ?? null);
        if (! is_array($entry) || ! array_key_exists($flag, $entry)) {
            return null;
        }
        // A levy repealed (or started) from a date answers for that date.
        $day = Carbon::parse($on ?? now())->toDateString();
        if (filled($entry['repealed_from'] ?? null)) {
            return $day < (string) $entry['repealed_from'];
        }
        if (filled($entry['levied_from'] ?? null) && $day < (string) $entry['levied_from']) {
            return false;
        }

        return (bool) $entry[$flag];
    }

    /** The change recorded on screen that is in force for the state and levy on the date, if any. */
    public function change(?string $state, string $levy, CarbonInterface|string|null $on = null): ?StateLevyChange
    {
        $code = ReportCatalogue::canonicalState($state);
        if ($code === null) {
            return null;
        }
        $day = Carbon::parse($on ?? now())->toDateString();

        return $this->changes()->get($code.'|'.strtoupper($levy))?->first(fn (StateLevyChange $c) => $c->effective_from->toDateString() <= $day);
    }

    /**
     * Every change recorded for a state (both levies, pending, verified and rejected), newest first.
     *
     * @return Collection<int, StateLevyChange>
     */
    public function history(?string $state): Collection
    {
        $code = ReportCatalogue::canonicalState($state);
        $this->changes();

        return ($this->all ?? collect())->where('state', $code)
            ->sortByDesc(fn (StateLevyChange $c) => [$c->effective_from->toDateString(), $c->getKey()])->values();
    }

    /** The change of a levy in a state waiting for a second administrator's verification, if any. */
    public function pending(?string $state, string $levy): ?StateLevyChange
    {
        return $this->history($state)->first(fn (StateLevyChange $c) => $c->levy === strtoupper($levy) && $c->isPending());
    }

    /** A dated change was just recorded or decided: read the changes again. */
    public function forget(): void
    {
        $this->changes = null;
        $this->all = null;
    }

    public function name(?string $state): ?string
    {
        $code = ReportCatalogue::canonicalState($state);

        return $code === null ? null : ($this->catalogue->states()[$code] ?? config("humiq.compliance.states.{$code}"));
    }

    /**
     * Every state and union territory for a state picker, each saying what it levies:
     * "Karnataka — PT and LWF", "Uttar Pradesh — no PT, no LWF".
     *
     * @return array<string, string>
     */
    public function options(CarbonInterface|string|null $on = null): array
    {
        $out = [];
        foreach ((array) config('humiq.compliance.states') as $code => $name) {
            $pt = $this->pt($code, $on);
            $lwf = $this->lwf($code, $on);
            $out[$code] = $name.' — '.match (true) {
                $pt && $lwf => 'PT and LWF',
                (bool) $pt => 'PT, no LWF',
                (bool) $lwf => 'LWF, no PT',
                default => 'no PT, no LWF',
            };
        }
        asort($out);

        return $out;
    }

    /**
     * The states with a labour welfare fund on the date, for a picker: "MH" => "Maharashtra".
     *
     * @return array<string, string>
     */
    public function welfareFundStates(CarbonInterface|string|null $on = null): array
    {
        $states = array_filter((array) config('humiq.compliance.states'), fn (string $name, string $code) => $this->lwf($code, $on) === true, ARRAY_FILTER_USE_BOTH);
        asort($states);

        return $states;
    }

    private function levied(?string $state, string $levy, CarbonInterface|string|null $on): ?bool
    {
        $change = $this->change($state, $levy, $on);

        return $change !== null ? (bool) $change->levied : $this->shipped($state, $levy, $on);
    }

    /** @return Collection<string, Collection<int, StateLevyChange>> */
    private function changes(): Collection
    {
        if ($this->changes !== null) {
            return $this->changes;
        }
        try {
            $rows = StateLevyChange::query()->where('jurisdiction', 'IN')->orderByDesc('effective_from')->orderByDesc('id')->get();
            $this->all = $rows;
            // Only a change a second platform administrator has verified applies (AUD-01, R2).
            $rows = $rows->where('status', StateLevyChange::VERIFIED)->values();
        } catch (Throwable) {
            // Before the migration has run (or without a database, e.g. building the website config), the catalogue answers.
            $rows = collect();
            $this->all = collect();
        }

        return $this->changes = $rows->groupBy(fn (StateLevyChange $c) => $c->state.'|'.$c->levy);
    }
}
