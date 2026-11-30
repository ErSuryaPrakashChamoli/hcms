# Changing statutory rules when the law changes

Owner, 2026-11-29: "since all the compliance of Indian labour law — PF, ESI, PT, LWF and gratuity — is hard-coded, what if
there are changes in the labour law, how can I modify it". Rates, ceilings, slabs, months and dates were already data
(versioned rule records); since this change, everything except a brand-new way of calculating is changed on screen by a
**platform administrator**, filled in with the values in force.

## Where

| What changed in the law | Where (admin panel) | What it does |
|---|---|---|
| A rate, ceiling, slab, month or amount of PF, ESI, PT, LWF, gratuity, income tax or the Labour Code wage definition | **People → Pay → Compliance rules** (`/admin/compliance-rules`) → the law on the left → the rule's row → **Manage → Law change** | A new version from the date the change takes effect. The version in force is not touched: earlier months keep it. |
| A version's own figures were wrong from the start | same row → **Manage → Correct this version** | A corrected draft version (same date). |
| A proposed version (prepared for review, not used by payroll) should apply now, e.g. a Labour Code version | same row → **Manage → Put in force** (with the reason) | Payroll uses it from its start date; earlier months keep the version that applied then. It still needs a second platform administrator's verification (owner, 2026-11-29; gratuity v2 and v3 were put in force this way through the pack). |
| A state brings in PT or LWF, or PeopleOS holds no rule for it yet | **Compliance rules** or **State PT & LWF** → **Add rule for a state** | The state's first rule, its values copied from another state's rule for you to change. Switches the state on from the date. |
| A state starts or stops charging PT or LWF (e.g. Odisha's PT repeal) | **People → Pay → State PT & LWF** (`/admin/state-pt-lwf`) → the state's row → **Change** | Whether the state charges each levy, from a date. |

Search "State PT & LWF" or "Statutory rules" in the Admin Centre finder or the command bar (Ctrl K) to jump there.
Organisation users with `compliance.view` (or `payroll.view`) see both pages read-only; only platform administrators see
the buttons.

## Finding a rule (by law)

Owner, 2026-11-29 ("hard to find — segregate them by compliance, with a clear definition of what is for what"): the page
lists the laws down the left — **central laws** (one rule for the whole of India: provident fund, ESI, gratuity, bonus,
the Labour Code wage definition, income tax), **state-wise laws** (one rule per state: professional tax, labour welfare
fund) and **other countries** (UAE pension) — each with its number of versions and what is in force. Choosing a law
explains it above its versions: what it is, the Act behind it (and the Labour Code or new Act that replaced it), who it
covers, who pays and how often, who runs it, and the figures in force today (state-wise laws: the states, each a filter).
A law can be linked to: `/admin/compliance-rules?tab=pt`. **All rules** groups every version by law and says what the
page's words mean.

Amounts are shown in the rule's country's currency: ₹ in Indian grouping for India, AED for the UAE pension (labels,
form prefixes and rounding words too; `RuleParameters::inCurrencyOf()`).

Every version says where it stands **today**: *In force* (payroll uses it today — the same choice payroll makes),
*Starts …* (a later start date), *Replaced by vN* (a later version applies today; this one still covers the months
before it), *Ended …*, *Proposed* (not used until accepted), *Withdrawn* or *Rejected*; and its **verification**
(Draft → In review → Verified). **Open** (or a click on the row) shows one sheet with everything about the version: the
law, its figures in plain words, the source, the verification trail and the evidence. Built on
`App\Domain\Compliance\Support\ComplianceLaws` (the definitions; no figures — those stay in the versions) and
`RuleStandings`.

## How a change goes live

1. **Law change** (three steps): the date it takes effect, the Act or notification and its link → the values, filled
   with today's (rates as %, rupee amounts, month boxes, slab tables) → **Review**: every value that changes, old → new,
   and what happens. Choose whether payroll uses it **right away** from the date or **only after verification**.
2. The version starts as a **draft**. On its row, under **Manage**: **Attach evidence document** (the gazette PDF) and
   **Submit evidence**.
3. A **second** platform administrator chooses **Manage → Verify** (nobody verifies their own submission). Payroll that uses an
   unverified version can be calculated but not finalized while verified rules are enforced (always in production).

Payroll, salary previews and the salary wizard, the compliance reports and the public website's CTC calculator all read
the version in force on each date. Back-dated reruns and arrears use the figures that applied then. Nothing published is
ever edited or deleted; every step is in the audit trail.

## What it is built on

- Rule versions: `compliance_rules` (platform, immutable, checksummed). Screen versions:
  `RuleVerifications::publishLawChange`, `publishStateRule`, `publishCorrection`. Forms:
  `App\Filament\Support\Compliance\RuleChangeActions` + `RuleParameterFields`; labels, formats and checks:
  `App\Domain\Compliance\Support\RuleParameters`.
- State switches: `compliance_state_levies` (`StateLevyChange`, append-only) recorded by `StateLevyChanges`, read by
  `StateLevies` on top of the catalogue `database/data/compliance/reports/in.php`.
- Labour Code wages: the `CODE_WAGES` rule (core classifications basic / DA / retaining allowance, share 50%) read by
  `App\Domain\Payroll\Support\CodeWages` for PF wages, ESI and gratuity; `peopleos.payroll.code_wages` is only the
  default before the packs are loaded.
- Website calculator: `App\Domain\Website\Support\CalculatorRules::ctc()` reads EPF, ESI, GRATUITY and CODE_WAGES in force
  today (cached an hour; cleared when a version or a state changes).
- The packs (`database/data/compliance/*.php`, `php artisan peopleos:compliance:sync`) still ship versions with
  releases. A pack entry must take the **next free version number**: sync refuses one that reuses a number already
  published on screen, and says which number to use.

## The starting values and their status (29 Nov 2026 audit)

The release ships the values in `database/data/compliance/*.php`, checked parameter by parameter against official
sources on 29 Nov 2026 ([statutory-audit-2026-11-29.md](statutory-audit-2026-11-29.md); sources in
`docs/compliance-research/2026-11-29-baseline-audit/`). Most match; the audit lists the ones that do not (for example the
EPF EDLI ceiling, the PF admin minimum, Haryana and Karnataka LWF, and the state PT items) and the changes that need a
decision ([statutory-remediation-requirements-2026-11-29.md](statutory-remediation-requirements-2026-11-29.md)).
**No version is verified yet**: until a second platform administrator verifies each one, production payroll that uses
it cannot be finalised.

What is verified and what is not, for the people approving:
- The maker-checker applies to rule versions (Law change, Correct this version, Add rule for a state, pack versions)
  **and** to the State PT & LWF switches: a switch is recorded as *waiting for verification* and applies only after a
  second platform administrator chooses **Verify change** on the state's row (or **Reject change**, with the reason).
- Payroll records and checks every version it depends on — including the Labour Code wage definition and the gratuity
  rate when gratuity is inside CTC: an unverified version is flagged and, under enforcement, blocks finalisation.
- After the owner approved the audit's requirements (29 Nov 2026), the PT and LWF versions confirmed against official
  sources (West Bengal, Tamil Nadu, Kerala and Madhya Pradesh PT; Karnataka and Haryana LWF) and the corrected EPF v3,
  ESI v2, GRATUITY v4 and TDS v4 are in force from their dates — still drafts until a second administrator verifies
  each.

## One engine, many consumers

Payroll, the salary preview (salary change wizard, Employee 360 → Rewards), the salary structure preview, the revision
breakup, full and final settlement (final salary), the statutory returns (from finalised payroll lines) and the website
calculator all take the same rule versions; automated parity tests hold them to the same results
(`tests/Feature/Compliance/StatutoryParityTest.php`, `tests/Feature/Website/CalculatorParityTest.php`). The website's
arithmetic runs in the browser (`resources/js/statutory-math.js`) and is tested against the PHP engine. Exception:
gratuity at exit is worked out on basic + DA while the monthly provision uses Code wages (AUD-05, awaiting decision).

## Still needs a developer

A new **way** of calculating that the engine does not have. Professional tax supports monthly slabs, half-yearly and
yearly bases, deduction months, different slabs in particular months, a February / March amount, a women's exemption and
a minimum yearly salary by tax regime; LWF supports flat amounts, wage slabs and a percentage with a cap and an employer
multiple; PF, ESI and gratuity take any rate, ceiling and rounding. ESI's ₹25,000 ceiling for a person with a disability
and the ₹176 daily-wage exemption, cover continuing to the end of a contribution period and the disability employer
relief are now in payroll (ESI v2; Employee → Edit → Statutory: *Person with disability*, *from*, *ESI employer relief
from*; also in the statutory upload), and the website calculator reads the same figures. Also supported since the
audit: the PF admin minimum per establishment (on the PF challan), marginal relief on surcharge, the 80D self / parents
limits, the employer-NPS cap on basic + DA and the old-regime slabs for 60–79 and 80+. Still not supported: the EPF 10%
rate classes, LWF exclusions by role, per-establishment LWF minimums and coverage by headcount, PT person-level
exemptions and local-body rates (see the audit, section H).
