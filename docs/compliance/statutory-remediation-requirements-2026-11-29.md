# Statutory remediation requirements awaiting approval (29 Nov 2026)

> **Status, 29 Nov 2026: all seven approved by the owner ("approve all requirements, fix the P1 items now") and
> implemented** — see the audit report, section O, for what was built, the tests and what still needs a person
> (second-administrator verification of every version, and the items below marked *not done*).

For: the PeopleOS owner and whoever approves statutory changes. Raised by the statutory audit of 29 Nov 2026
([statutory-audit-2026-11-29.md](statutory-audit-2026-11-29.md)). Every item below changes a statutory calculation, a
security control or a statutory value, so under the audit's rules none was implemented: each waits for an explicit
decision. Legal sources are in `docs/compliance-research/2026-11-29-baseline-audit/`.

## R1 — ESI: the provisions payroll does not model (defect AUD-02)

**Law (verified 29 Nov 2026).**
1. Coverage ceiling ₹21,000 a month of Code wages, **₹25,000 for a person with disability** (RPwD Act 2016 / National
   Trust Act 1999): S.O. 6339(E), in force 21 Nov 2026 (earlier: second proviso to rule 50 of the 1950 Rules).
2. **No employee share at an average daily wage up to and including ₹176**; the employer's 3.25% is still paid:
   S.O. 6338(E) adopting rule 52, in force 21 Nov 2026. Average daily wage per SS (Central) Rules r.2(1)(h) (monthly
   wages ÷ 26 for monthly-rated staff, i.e. ≤ ₹4,576 a month).
3. **Contributions continue to the end of the contribution period** (Apr–Sep, Oct–Mar) after wages cross the ceiling:
   MoLE FAQ 124 (25 Oct 2026). Guidance; no notified text since 21 Nov 2026 (qualified review advised).
4. Employer share not payable for up to three years for a person with disability (reimbursed by the Central
   Government): SS (Central) Rules r.19(2)–(3). Medium confidence on how ESIC applies it.

**Today.** `StatutoryEngine::apply` tests coverage month by month against `wage_ceiling` only and charges both shares.
There is no "person with disability" field on the employee. The website calculator applies (1) and (2), (2) with ÷30.

**Proposed.**
- Employee statutory details: `disability_status` (none / RPwD / National Trust), with effective dates and an audited
  change, captured in the hire wizard, Employee 360 → Profile → Statutory, and the statutory upload.
- ESI rule parameters (a new ESI version, verified): `disability_wage_ceiling` 25000, `exempt_daily_wage` 176,
  `daily_wage_divisor` 26, `continue_to_period_end` true, `disability_employer_relief_years` 3.
- Engine: coverage decided at the start of each contribution period (or on joining) and kept to its end; the ceiling
  for a person with disability; the employee share nil at or below the daily threshold (employer share stays); the
  employer share nil during the relief years (recorded as reimbursable). Every decision written to the line basis.
- Website: the ÷26 divisor from the rule.
- Tests: each provision at its boundary (₹21,000/₹21,001; ₹25,000/₹25,001; ₹176/₹176.01 a day; a mid-period
  increment), parity with the salary preview and the website.

## R2 — Verification gate for every rule payroll uses (defect AUD-01)

**Today.** Only rules looked up through `StatutoryEngine::rule()` are recorded in the payroll entry
(`rules_consulted`) and raise `unverified_statutory_rule` / `statutory_change_pending` (blocking under enforcement).
Three inputs bypass it:
- the Labour Code wage definition (`CodeWages` resolves CODE_WAGES directly) — it decides PF wages, ESI coverage and
  contributions and the gratuity provision;
- the gratuity rate when the company keeps gratuity inside CTC (`StatutoryEngine::gratuityRateOn` → the balancing
  component, so gross pay);
- the state PT / LWF switches (`StateLevyChanges`): one platform administrator's change takes effect at once, with no
  second person and no finalisation block.

**Proposed.**
- `CodeWages` and `gratuityRateOn` take the computation (or a recorder) and go through the same check as `rule()`:
  recorded in `rules_consulted`, an unverified or notice-affected version raises the same blocking exception.
- State levy changes become proposals: recorded as pending, applied only when a second platform administrator verifies
  them with the source (the same maker-checker as rule versions); the screen shows pending changes.
- Tests: an unverified CODE_WAGES / GRATUITY / levy change blocks finalisation under enforcement; payroll records the
  versions used.

## R3 — EPF EDLI ceiling and administration charges (defects AUD-03, AUD-04)

**Law.** EDLI contributions are on wages up to the s.2(89) ceiling, ₹25,000 from 17 Sep 2026 (EDLI Scheme 2026
para 5(1) with S.O. 5109(E); EPFO FAQ Q5, Q13). Administration charges 0.5% with a minimum of **₹500 a month per
establishment** with at least one contributing member (₹75 if none) (EPFO FAQ Q13; S.O. 2011(E) of 2018).

**Today.** EPF v2 carries `edli_wage_ceiling` 15000; the EPF return's EDLI wages column reads it
(`EpfReturns.php:164`), so ECR EDLI wages are capped at ₹15,000 from September 2026. `admin_minimum` 75 is applied
**per employee** in `StatutoryEngine::apply`.

**Proposed.** A corrected EPF version from 2026-09-17 (`edli_wage_ceiling` 25000; through Correct this version or the
pack as v3, with evidence and verification). Admin charges worked out per establishment in the EPF return / challan
(0.5% of EPF wages, at least ₹500, ₹75 with no contributing member); the per-employee line shows the 0.5% share only.

## R4 — Gratuity at exit on Code wages; fixed-term eligibility (defects AUD-05, AUD-06)

**Law.** From 21 Nov 2025 gratuity is on s.2(88) wages for every exit (MoLE FAQs 106, 107, 128); a fixed-term
employee qualifies after one year, pro rata (IRC s.2(o)(c); SSR r.33(1)(a)). Ceiling ₹20 lakh.

**Today.** The monthly provision (salary structure, preview, website) uses Code wages; the exit settlement and the
gratuity register use basic + DA and only *show* the 50% difference for a person to decide (owner decision C6).
GRATUITY v1 (Payment of Gratuity Act, repealed 21 Nov 2025) is the version in force because v2/v3 are proposed and
unverified, so the one-year fixed-term rule is not applied.

**Proposed.** Decide C6: pay exit gratuity on Code wages for exits from 21 Nov 2025 (the same `CodeWages` as the
provision). Verify GRATUITY v3 (or a corrected v2 with `fixed_term_minimum_years` 1) and end v1 at 2025-11-20.

## R5 — Income tax (defect AUD-07)

**Law** (FA 2025; Income-tax Act 2025 and FA 2026 for tax year 2026-27): marginal relief on surcharge at ₹50 lakh,
₹1, ₹2 and ₹5 crore; 80D (s.126): ₹25,000 self/family **plus** ₹25,000 parents, ₹50,000 each for seniors; employer NPS
(80CCD(2) / s.124): 10% of basic + DA (private, old regime), 14% (government; and everyone in the new regime);
old-regime slabs for seniors (60–79) and super-seniors (80+); section labels renumbered in the 2025 Act.

**Today.** `TaxComputer::annualTax` applies surcharge without marginal relief (₹50.1 lakh new regime: ₹11,91,300
instead of ₹10,90,000); 80D is one ₹25,000 cap; 80CCD(2) is uncapped; one old-regime slab table. The HRA exemption
uses 50% only for the four cities named on the declaration screen; the research reports that r.279 of the 2026 Rules
lists eight — **to be confirmed before any change**.

**Proposed.** Marginal relief on surcharge in `annualTax` (one place: payroll and the regime comparison); 80D and
80CCD(2) limits as rule parameters; age-banded old-regime slabs; the metro list as a rule parameter once confirmed.

## R6 — Pack text and history (defects AUD-17, AUD-18)

Source citations to refresh as new versions or notices (no figure changes): EPF v1 (Act repealed 21 Nov 2025),
CODE_WAGES (add S.O. 5322(E)), ESI (SSR r.19, S.O. 6339(E)), TDS v3 (FA26 s.3(10)(ii), s.3(16); new-regime rates in
ITA25 s.202(1)); EPF notices still saying "not retrieved"; a notice for the ESI changes of 21 Nov 2026. EPF admin rate
history before June 2018 (0.65% / 0.85% / 1.10%) only for reruns of 2014–2018.

## R7 — Professional tax and LWF in force (defects AUD-22 to AUD-25)

The state lists are right; the amounts payroll uses are wrong in six states, and in each case the correct version is
**already in the pack as `proposed`** — so the remedy is evidence and a second platform administrator's verification
(which activates it), not new data:

| State | Levy | Verify | Notes |
|---|---|---|---|
| West Bengal | PT | v2 (from 1 Oct 2026) | final notification 1607-F.T. only secondary: attach the gazette copy |
| Tamil Nadu | PT | v2 (half-yearly, Aug / Jan, from Oct 2024) | Greater Chennai Corporation; other local bodies may differ |
| Kerala | PT | v2 (from Oct 2024) | G.O.(Rt) 1149/2024/LSGD |
| Madhya Pradesh | PT | v2 (₹166, ₹174 in March) | MP Act 20 of 2018 |
| Karnataka | LWF | v2 (₹50 / ₹100 from 10 Jan 2025) | Karnataka Gazette 10-01-2025 |
| Haryana | LWF | v2–v5 (0.2%, cap ₹25 → ₹35), v2 dated 2019-04-01 | a new version each January (indexed cap) |

Also: Meghalaya PT needs its rate notification before a rule can be added (payroll blocks there meanwhile); Karnataka's
February ₹300 only from April 2025, Punjab's start 2018-04-19, and the LWF start dates (MH, TN, GJ, OD) for reruns of
earlier periods; Puducherry's deduction months and Manipur's 2020 schedule need a qualified reading. Shapes the engine
cannot express (exclusions by role, per-establishment minimums, local-body rates and others) are listed in the audit,
section H — a separate product requirement if wanted.
