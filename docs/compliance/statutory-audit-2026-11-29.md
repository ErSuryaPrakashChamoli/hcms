# Statutory compliance audit — legal baseline and zero-deviation check (29 Nov 2026)

For: the PeopleOS owner deciding whether the statutory rule feature may be committed and released. Two gates, as the
owner set them: **legal accuracy** (the values are right in law) and **software consistency** (every module uses those
values and gets the same results). Detailed legal tables with sources: `docs/compliance-research/2026-11-29-baseline-audit/`.
Changes that need approval: [statutory-remediation-requirements-2026-11-29.md](statutory-remediation-requirements-2026-11-29.md).

## A. Executive summary

| Gate | Result |
|---|---|
| **Overall** | At audit: **NOT READY — REMEDIATION REQUIRED** (section N). **After the same-day remediation: READY FOR COMMIT WITH EXPLICITLY ACCEPTED LIMITATIONS; not for production until every version is verified by a second platform administrator** (section O) |
| Legal baseline | **Fails.** Most values match the law and the PT / LWF state lists are right, but confirmed mismatches remain in the versions payroll uses: EPF EDLI ceiling and admin minimum; ESI disability ceiling, ₹176 exemption and continuation missing; gratuity fixed-term rule; income-tax gaps; LWF in Haryana and Karnataka; PT in West Bengal, Tamil Nadu, Kerala and Madhya Pradesh (for LWF and PT the correct versions already exist but are unverified). All 58 versions are unverified. |
| Software consistency | **Passes for PF, ESI, PT, LWF and tax between payroll, salary preview, structure preview, revision breakup and the website** (automated parity tests, SQLite and MySQL). **Fails for gratuity at exit**, which uses a different wage base from the monthly provision. |
| Security / maker-checker | Rule versions: enforced (platform-only, submitter ≠ verifier, evidence required, production enforcement fixed on). **Gap:** the Labour Code wage definition, the gratuity rate inside CTC and the state PT/LWF switches bypass the verification gate (AUD-01). |
| Historical accuracy | **Passes:** each month resolves its own version (day before / on / after, financial-year change, leap-year month end, back-dated correction, future version); finalised payroll is immutable; lines carry rule id, version and checksum. Exception: payroll does not record which wage-definition version it used (AUD-01). |
| Critical limitations | ESI disability ceiling, ₹176 exemption and period continuation not in payroll (AUD-02); exit gratuity wage base (AUD-05). |
| Outstanding defects | 10 P1 open (statutory / security; reported, not changed under the audit rules); 5 P2 fixed; 4 P2 and 6 P3 open (section K). |

## B. Indian statutory baseline verification

Method: four independent research passes on 29 Nov 2026 against official texts (eGazette, MoLE, EPFO, ESIC, Income Tax
Department, state gazettes and departments), every pack parameter compared with the verified value. Full tables (one
row per parameter, with source URLs, dates and confidence) are in the research folder; the summary:

### B.1 PF, ESI, gratuity, Labour Code wages ([pf-esi-gratuity-codewages.md](../compliance-research/2026-11-29-baseline-audit/pf-esi-gratuity-codewages.md))

| Area | Parameter | Verified legal value | PeopleOS value | Effective | Official source | Result |
|---|---|---|---|---|---|---|
| EPF | employee / employer rate | 12% / 12% | 0.12 / 0.12 | 21 Nov 2025 (S.O. 3582(E)) | EPF Scheme 2026 para 18(2) | Match (10% classes not modelled) |
| EPF | EPS share | 8.33% (EPFO applies 8.33%, not 8⅓%) | 0.0833 | — | EPS 2026 para 4(1) | Match |
| EPF | wage ceiling / EPS ceiling | ₹15,000 to 16 Sep 2026; ₹25,000 from 17 Sep 2026 | v1 15000; v2 25000 | 17 Sep 2026 | S.O. 5109(E) | Match |
| EPF | EDLI rate | 0.5% | 0.005 | — | EDLI Scheme 2026 | Match |
| EPF | **EDLI wage ceiling** | **₹25,000 from 17 Sep 2026** | **v2: 15000** | 17 Sep 2026 | EDLI 2026 para 5(1) + S.O. 5109(E); EPFO FAQ Q5, Q13 | **Mismatch (AUD-03)** |
| EPF | admin rate | 0.5% (from 1 Jun 2018; earlier 0.65 / 0.85 / 1.10%) | 0.005 from 2014 | 1 Jun 2018 | S.O. 2011(E) | Match from 2018; history mismatch (AUD-18) |
| EPF | **admin minimum** | **₹500 a month per establishment** (₹75 if no contributing member) | **75, applied per employee** | — | EPFO FAQ Q13; S.O. 2011(E) | **Mismatch (AUD-04)** |
| EPF | rounding | nearest rupee | nearest | — | EPFS 2026 18(5) | Match |
| ESI | employee / employer rate | 0.75% / 3.25% | 0.0075 / 0.0325 | 1 Jul 2019 | SS (Central) Rules 2026 r.19 | Match |
| ESI | ceiling | ₹21,000 of Code wages | 21000 (on Code wages) | 21 Nov 2026 re-notified | S.O. 6339(E) | Match |
| ESI | **ceiling, person with disability** | **₹25,000** | **absent** | 21 Nov 2026 (earlier r.50) | S.O. 6339(E) proviso | **Missing (AUD-02)** |
| ESI | **₹176 daily-wage exemption** | **no employee share ≤ ₹176/day** (÷26) | **absent** | 21 Nov 2026 | S.O. 6338(E) (r.52) | **Missing (AUD-02)** |
| ESI | **continuation to period end** | contributions continue to the end of the contribution period | **absent** (periods held, not applied) | — | MoLE FAQ 124 (guidance) | **Missing / needs review (AUD-02)** |
| ESI | disability employer relief | employer share nil up to 3 years | absent | — | SSR r.19(2)–(3) | Missing (Med) |
| ESI | rounding; periods | next higher rupee; Apr–Sep, Oct–Mar | ceil; [[4,9],[10,3]] | — | SSR r.19; ESI Regs 2026 reg 5 | Match |
| Gratuity | rate, minimum years, ceiling | 15/26 per year; 5 years; ₹20 lakh | v1–v3 same | — | SSC s.53; S.O. 1420(E) | Match |
| Gratuity | **fixed-term eligibility** | **1 year, pro rata** (from 21 Nov 2025) | v1 (in force) none; v2 null; v3 1 (proposed, unverified) | 21 Nov 2025 | IRC s.2(o)(c); SSR r.33 | **Missing in force (AUD-06)** |
| Gratuity | wage base at exit | s.2(88) wages for every exit from 21 Nov 2025 | exit: basic + DA | 21 Nov 2025 | MoLE FAQs 106, 107, 128 | **Mismatch (AUD-05)** |
| Code wages | core heads; one-half; date | basic, DA, retaining allowance; 50%; 21 Nov 2025 | same | 21 Nov 2025 | SSC s.2(88); CoW s.2(y); S.O. 5319(E), 5322(E) | Match (citation of S.O. 5322(E) missing) |

### B.2 Income tax ([income-tax.md](../compliance-research/2026-11-29-baseline-audit/income-tax.md))

Every figure in TDS v1–v3 matches (new and old regime slabs, ₹75,000 / ₹50,000 standard deduction, ₹60,000 rebate to
₹12 lakh with marginal relief, ₹12,500 rebate to ₹5 lakh, 80C ₹1.5 lakh, 80CCD(1B) ₹50,000, 80TTA ₹10,000, HRA old
regime only, 4% cess, surcharge bands, 25% new-regime cap; the old regime still exists for tax year 2026-27).
**Mismatches / gaps (AUD-07):** marginal relief on surcharge not applied; 80D one cap instead of self + parents (and
senior limits); 80CCD(2) uncapped (10% / 14% of basic + DA); senior / super-senior old-regime slabs absent; section
labels not renumbered for the 2025 Act; home-loan interest limits absent from the pack; citation errors in v2/v3. The
claim that r.279 of the 2026 Rules lists eight 50%-HRA cities (the screen names four) is unconfirmed.

### B.3 Professional tax ([professional-tax.md](../compliance-research/2026-11-29-baseline-audit/professional-tax.md))

All 23 PT versions and the 36-state catalogue checked. **Applicability: correct** — the 20 states marked as levying PT on
salaries are right as of 29 Nov 2026 (Odisha's repeal from 1 Apr 2026 confirmed in the Repeal Act, gazette 23-10-2026;
no state introduced PT in 2025–26). Meghalaya levies PT (2022 Amendment Act) but its current rates could not be verified,
so the pack holds no rule and payroll stops with a missing-rule exception there (fails safe).

| State | Parameter | Verified legal value | PeopleOS value (version payroll uses) | Effective | Official source | Result |
|---|---|---|---|---|---|---|
| **West Bengal** | slabs | **from 1 Oct 2026: up to ₹20,000 nil; ₹30,000 ₹100; ₹50,000 ₹140; ₹1 lakh ₹170; above ₹208** | **v1 (2013 table)**; v2 with the new slabs is *proposed* | 1 Oct 2026 | Notification 1406-F.T. (comtax.wb.gov.in); final 1607-F.T. secondary | **Mismatch (AUD-23)** — High that v1 is stale, Med-High on v2 slabs |
| **Tamil Nadu** | basis, amounts, months | **half-yearly ₹180 / 425 / 930 / 1,025 / 1,250, deducted with the August and January pay** | **v1: 2018 rates ÷ 6 every month** (also rounds 170.83 / 208.33); v2 = law, *proposed* | Oct 2024 | Greater Chennai Corporation release 04-08-2026 | **Mismatch (AUD-23)** |
| **Kerala** | slabs | G.O.(Rt) 1149/2024/LSGD rates | **v1: pre-2024 rates**; v2 = law, *proposed* | Oct 2024 | G.O.(Rt) 1149/2024/LSGD | **Mismatch (AUD-23)** |
| **Madhya Pradesh** | middle band; March | ₹166 a month, ₹174 in March (₹2,000 a year); bound ₹33,333.33 | **v1: ₹167 every month** (₹2,004 a year); v2 = law, *proposed* | 2018 | MP Act 20 of 2018 | **Mismatch (AUD-23)** |
| Karnataka | February ₹300 | only from 1 Apr 2025 (₹200 in Feb 2024 / Feb 2025); bound 24,999.99 | v1: ₹300 from 2023 | 2025-04-01 | Karnataka Act 33 of 2025 | Mismatch (history, reruns only) |
| Manipur | slabs | 2020 schedule (nil ≤ ₹1 lakh/yr, ₹1,800 ≤ ₹2 lakh, ₹2,500 above) **if notified** — commencement not found | v1 (2012 schedule) | unknown | Manipur Act 7 of 2020 | Unverifiable (Medium) |
| Puducherry | deduction months | on the Commissioner's requisition (government payroll quarterly); no fixed months in law | v1 [9, 3] | — | — | Mismatch / review (Medium) |
| Punjab | start; seniors | 19 Apr 2018; seniors get the higher income-tax threshold, not an exemption | v1 from 2025-04-01 | 2018-04-19 | PSDT FAQ | Mismatch (history, note) |
| Assam | 60+ exemption note | only if gross income ≤ ₹5 lakh a year | note | — | FTX.76/2006/2 | Note wrong |
| Bihar | ₹5–10 lakh band | ₹2,000 (a 2018 rise to ₹2,500 reported by one garbled secondary source) | ₹2,000 | — | — | Unverified (Low) |
| AP, AS, BR, GJ, JH, MH, MZ, NL, PB, SK, TG, TR | slabs, special months | as the pack | as the pack | — | state notifications (see note) | Match |

Not verifiable: WB's final 1607-F.T. text; Manipur commencement; Meghalaya rates; Bihar 2018; Mizoram's date; Puducherry
minimum vs maximum; other Tamil Nadu local bodies; AP / TG exemption orders; JH, SK, NL start dates.

### B.4 Labour welfare fund ([labour-welfare-fund.md](../compliance-research/2026-11-29-baseline-audit/labour-welfare-fund.md))

All 22 LWF versions and the 36-state catalogue checked. **Applicability: correct** — the 16 states marked as having a
payroll LWF are exactly the ones that do (UP, Rajasthan, Bihar and the rest have none; Dadra & Nagar Haveli and Daman &
Diu only draft rules).

| State | Parameter | Verified legal value | PeopleOS value (version payroll uses) | Effective | Official source | Result |
|---|---|---|---|---|---|---|
| **Haryana** | contribution | **0.2% of wages, at most ₹35; employer twice** (cap indexed each January) | **v1: flat ₹31 / ₹62 a month** (v2–v5 with the rate are *proposed*, unverified) | 1 Jan 2026 (₹35) | Haryana LWB rate table; Haryana Act 18 of 2019 | **Mismatch (AUD-22)** |
| Haryana | v2 start | 1 Apr 2019 (₹10 / ₹20 flat Apr 2012–Mar 2019, not in the pack) | v2 2020-01-01 | 1 Apr 2019 | as above | Mismatch (history) |
| **Karnataka** | amounts | **₹50 employee / ₹100 employer a year** (December) | **v1: ₹20 / ₹40** (v2 with ₹50/₹100 is *proposed*) | 10 Jan 2025 | Karnataka Gazette 10-01-2025 | **Mismatch (AUD-22)** |
| Maharashtra | start of ₹25/₹75 | June 2024 half-year (earlier ₹6/₹18 or ₹12/₹36) | v1 from 2015 | Jun 2024 | Maharashtra Bill X of 2024 | Mismatch (history, AUD-23) |
| Tamil Nadu | start of ₹20/₹40 | 2 Dec 2022 (earlier ₹10/₹20) | v1 from 2015 | 02-12-2022 | G.O. 161; TN Gazette | Mismatch (history) |
| Gujarat | start | Dec 2016 (secondary date) | v1 from 2015 | Dec 2016 | Gujarat LWB Act copy | Mismatch (history, Medium) |
| Odisha | start; Act | 28 Jan 2016 (S.R.O. 73/2016); *Orissa LWF Act, 2005* | v1 from 2015; "1996" | 2016-01-28 | S.R.O. 73/2016 | Mismatch (history, citation) |
| Kerala | 1975 Act fund | ₹45 / ₹45 a half-year (factories, plantations, motor transport) | absent (only the shops fund) | 16-01-2020 | Kerala Bill 70 of 2021 | Missing (needs establishment type) |
| Chhattisgarh | employer minimum | ₹1,500 per establishment per half-year | absent | — | secondary only | Missing (Low) |
| AP, CH, CG, DL, GA, GJ, KL (shops), MH, MP v1/v2, OD, PB, TG, TN, WB | amounts, months | as the pack | as the pack | — | state boards / gazettes (see note) | Match |

Not verifiable: Tamil Nadu's deduction month (Rules say June; board practice December — the pack uses December); West
Bengal's start date (Jan vs Nov 2024); Odisha's split (₹10/₹20 twice vs ₹20/₹40 once); Punjab's ₹10/₹40 Bill (no assent
found); Chhattisgarh figures (secondary only).

**Verified facts vs interpretations.** Rows marked Match / Mismatch rest on official texts (High / Medium confidence as
the notes say). Items needing qualified compliance review (not decided here): whether special allowance counts only
through the 50% add-back (administrative reading, applied) or in full (literal text); whether employer PF and bonus
belong in "all remuneration"; ESI continuation after 21 Nov 2026; fixed-term gratuity for non-"workers"; EPFO's
September 2026 day-split; the s.202 rates as "rates in force" for salary TDS.

## C. Statutory architecture (as built)

- **Storage:** `compliance_rules` — platform-owned versions (jurisdiction, code, state, version, effective_from/to,
  parameters, checksum over identity + dates + payload; never edited or deleted; unique (jurisdiction, code, state,
  version)). Packs `database/data/compliance/*.php` synced insert-only by `peopleos:compliance:sync`.
- **Versioning / selection:** `ComplianceRules::resolve($code, $date, $state)` — active, not rejected or superseded,
  effective on the date, latest `effective_from` then highest version (request-scoped cache). Proposed versions are
  never resolved until verified. State switches: `StateLevies` (catalogue + dated `compliance_state_levies`).
- **Engine:** `StatutoryEngine::apply(PayrollComputation)` — PF, ESI, PT, LWF, TDS (`TaxComputer`), each from the
  version in force, wages from `CodeWages`; records `rules_consulted` and line bases (rule id, version, checksum, source).
  Previews call the same `apply()` on an in-memory month (`SalaryProposalPreview`), or the engine's
  `contributionsOn` / `employerPfOn` (structure preview), proven equal to `apply()` by test.
- **Verification:** `RuleVerifications` — platform administrators only; evidence document + submission with
  parameter-by-parameter mapping; a different administrator verifies; open notices block; checksums checked;
  `ComplianceRules::enforced()` always true in production: payroll using an unverified or notice-affected version
  cannot be finalised.
- **On-screen changes:** Law change / Correct this version / Add rule for a state (`RuleChangeActions`,
  `RuleParameterFields`, `RuleParameters`), State PT & LWF (`StateLevyChanges`). Audit trail on every step.

## D. Cross-module consistency matrix

| Area | Payroll | Salary preview / wizard / Employee 360 | Structure preview | Exit / F&F | Reports | Website | Result |
|---|---|---|---|---|---|---|---|
| Code wages | `CodeWages` | same (engine) | same | final salary via payroll | from payroll lines | JS copy, parity-tested | **Consistent** |
| PF | engine `apply` | same `apply` | `employerPfOn` / `contributionsOn` (= `apply`, tested) | final salary via `PayrollCalculator` | ECR from finalised lines (EDLI ceiling from rule — AUD-03) | parity-tested | **Consistent** |
| ESI | engine | same | `contributionsOn` (= `apply`) | via payroll | ESI return from lines | parity-tested; website also applies ₹176 / disability (payroll does not — AUD-02) | Consistent on modelled provisions |
| PT | `professionalTax` | same | — | via payroll | PT statement from lines | parity-tested (10,000+ cases) | **Consistent** (website: no gender exemption input; new regime for Punjab) |
| LWF | `labourWelfareFund` | same | — | via payroll | LWF statement from lines | parity-tested | **Consistent** |
| Gratuity | provision on Code wages (in / over CTC) | same | same | **basic + DA** (`GratuityEntitlements`) | register: basic + DA | Code wages | **Inconsistent at exit (AUD-05)** |
| Income tax | `TaxComputer::annualTax` | regime comparison now the same function (AUD-09 fixed) | — | via payroll | Form 16 / 24Q from payroll | not on website | **Consistent after fix** |

Evidence (all passing on SQLite in-memory and on MySQL 8.4): `tests/Feature/Compliance/StatutoryParityTest.php`
(payroll = salary preview = structure preview = revision breakup for ₹2.4 / 4.8 / 6 / 12 lakh, every statutory line;
engine paths at 12 wages around the ceilings × both PF bases; tax comparison = payroll at the ₹12 lakh marginal
relief), `tests/Feature/Website/CalculatorParityTest.php` (website JS vs engine: PT and LWF for every pack rule × 23
wages × 12 months; whole-CTC split vs preview and payroll for six CTCs, gratuity in and over CTC). Legitimate
differences: the website asks no gender (Maharashtra's women's exemption) and assumes the new tax regime (Punjab's
minimum salary); it shows a typical month (April) for PT/LWF.

## E. Duplicate logic register

| Location | What | Class | Disposition |
|---|---|---|---|
| `TaxEstimator::compare` | its own slab → rebate → cess, no marginal relief or surcharge | Active duplicate | **Removed**: uses `TaxComputer::annualTax` (AUD-09) |
| `resources/js/site.js` (CTC) | PF/ESI/PT/LWF/gratuity maths in the browser | Active (necessary client copy) | **Centralised** in `resources/js/statutory-math.js`, parity-tested against PHP; ESI-in-CTC and rounding fixed (AUD-10) |
| `StatutoryEngine::contributionsOn` / `employerPfOn` | PF/ESI base × rate, second path | Active, same engine | Kept; **proven equal** to `apply()` (AUD-19 suggests a refactor) |
| `CalculatorRules` constants, `statutory-math.js` `RULE_DEFAULTS` | rates, ceilings | Default before packs load | Documented; never used once rules exist (tested) |
| `config peopleos.payroll.code_wages` | wage definition | Default before packs load | Cannot override the CODE_WAGES rule (tested) |
| `TaxComputer` | no-PAN 20% (s.206AA), ₹10 rounding, HRA 50%/40%/10% | Active statutory values in code | Documented (AUD-16); to become rule parameters |
| `SiteDefaults` gratuity calculator ceiling `'2000000'` | website block default | Display default | Documented (AUD-16) |
| `GratuityEntitlements` | basic + DA wage base | Active, divergent | Reported (AUD-05) |
| `ProfessionalTaxRuleVersion` | model over `compliance_rules` | Same table | No duplicate |
| `BonusRuns` | verified BONUS rule only | Rule-driven | No duplicate |
| `FormulaVariables`, import templates, `PayslipDesigns` sample | example figures | Display / fixtures | No action |

## F. Historical reproducibility

Evidence: `StatutoryParityTest` "uses each month's own rule version": a law change from 1 Apr 2027 (ESI ceiling ₹25,000)
→ 31 Mar resolves v1, 1 Apr and 2 Apr v2; TDS 31 Mar 2026 → FY 2025-26 version, 1 Apr 2026 → 2026-27; payroll March 2027
for a ₹6 lakh employee (Code wages ₹23,585) has no ESI and records ESI v1, April has ESI with rule version 2 and its
checksum, March recalculated afterwards is unchanged; a change from 29 Feb 2028 governs February 2028 (period end) and
not the 28th. `RuleChangesOnScreenTest` / `StatutoryGovernanceTest`: published versions keep their checksums across
syncs and law changes; corrections never edit the original; same-date law changes refused; concurrent publication
refused. Existing: `PayrollFoundationTest` (finalised entries, lines, adjustments and back-dated salaries refused),
`PayrollVersionCompatibilityTest` (finalised runs immutable across engine versions), `ComplianceReportIntegrityTest`
(reports read finalised payroll only), `StatutoryProfileHistoryTest` (back-dated profiles over finalised months refused).
Gap: the wage-definition version used is not recorded on the entry (AUD-01).

## G. Security report

| Control | Evidence | Result |
|---|---|---|
| Only platform administrators publish / correct / add state rules / change levies | service checks + `StatutoryGovernanceTest` (tenant super-admin with every permission: Livewire calls to the hidden actions save nothing; services refuse) | Pass |
| Organisation users read-only | `RuleChangesOnScreenTest`; browser: org admin sees no action buttons | Pass |
| Submitter ≠ verifier; evidence required; verifier not on own evidence only | `RuleVerifications::verify`; `RuleVerificationTest`, `RegulatoryReadinessTest` | Pass |
| Verified evidence immutable; versions immutable; never deleted | model guards; tests | Pass |
| Production enforcement cannot be switched off | `ComplianceRules::enforced()`; `StatutoryGovernanceTest` | Pass |
| API | `/api/v1/compliance/rules` read-only (`compliance.read` key) | Pass (no write path) |
| Queued jobs | no job publishes or verifies rules | Pass |
| Concurrent publication | unique key + plain refusal (`StatutoryGovernanceTest`) | Pass (fixed AUD-12) |
| **Every statutory input gated** | CODE_WAGES, gratuity-in-CTC, state levy switches bypass verification | **Fail (AUD-01)** |
| Tenant isolation | rules and levy changes are platform data; audit of levy changes on the platform chain | Pass |

## H. Calculation-engine coverage

Supported: EPF/EPS/EDLI/admin on Code wages with ceiling or actual wages, VPF; ESI on Code wages (coverage monthly);
PT monthly / half-yearly / annual bases, deduction months, month-specific slabs, February/March amounts, women's
exemption, minimum yearly salary by regime; LWF flat, wage slabs, capped percentage with employer multiple, wage
floor/ceiling; gratuity provision (in / over CTC) and exit entitlement; TDS both regimes, rebate with marginal relief,
surcharge with new-regime cap, cess, HRA, standard deduction, Chapter VI-A with single limits.
**Not supported (real limitations):** ESI disability ceiling, ₹176 exemption, continuation to period end, disability
employer relief (AUD-02); EPF 10% rate classes; establishment-level PF admin minimum (AUD-04); surcharge marginal
relief, 80D/80CCD(2) sub-limits, senior slabs (AUD-07); exit gratuity on Code wages (AUD-05); PT person-level exemptions (disability, armed forces, Assam's 60+ with income cap), income definitions other than
gross wages (Bihar's Income-tax income, Kerala / Manipur excluding allowances, previous-year income), part-month
pro-rata (GJ, MP), MP's twelfth-month top-up for joiners / leavers, Bihar's February catch-up, local-body rates (TN, KL,
PY, Meghalaya — one rule per state), Puducherry's 60-day rule, lump-sum options (MZ, PB); LWF exclusions by role and
wage, per-establishment minimums (MP ₹2,500, CG ₹1,500), coverage by headcount / establishment type, Kerala's second
fund, liability by register date, Haryana's yearly-indexed cap (needs a version each January).

## I. Compliance pack synchronisation

`StatutoryGovernanceTest` and the MySQL run: a second sync changes nothing (count and checksums identical; 58 rows both
times on MySQL); a version published on screen survives every sync untouched; a later pack reusing its number is
refused with "Number the pack entry 3 (the next free version)"; an unknown status is refused and a corrected rerun
completes; fresh install on MySQL 8.4: 268 migrations, no failure (109 s), sync 58 versions. The sync is insert-only and
not one transaction: a failure leaves earlier entries inserted, and a rerun completes (AUD-20, documented).
Migrations (`2027_02_11_100001`, `2027_02_12_100001`): up / down / up clean on SQLite (test) and MySQL; upgrade from the
committed schema with an existing company profile kept it (`gratuity_in_ctc` defaulted false); index and foreign key
present; both idempotent.

## J. Test report

All runs on disposable databases (SQLite in-memory per phpunit.xml; a private MySQL 8.4 server on 127.0.0.1:3307 with
`*_test` databases, against a copy of the working tree). Never the local `hcm` or any production database.

| Run (command) | Engine | Result |
|---|---|---|
| New audit tests: `php artisan test tests/Feature/Compliance/StatutoryParityTest.php tests/Feature/Website/CalculatorParityTest.php tests/Feature/HroneParity/TaxSwitchesTest.php tests/Feature/Website/PublicWebsiteTest.php` | SQLite | 38 passed |
| `tests/Feature/Compliance/StatutoryGovernanceTest.php` + `RuleChangesOnScreenTest.php` | SQLite | 17 passed |
| Broad affected set (audit stage): `tests/Feature/Architecture tests/Feature/Compliance tests/Feature/Website/PublicWebsiteTest.php tests/Feature/Admin/CompliancePagesRenderTest.php tests/Feature/Compensation/CurrentSalaryTest.php tests/Feature/Payroll/StructureFormulasTest.php tests/Feature/Payroll/PayrollRunTest.php tests/Feature/Exit/GratuityEntitlementTest.php` | SQLite | 383 passed, 4 failed (architecture registration of the new model and table — fixed and re-run green) |
| `tests/Feature/Architecture/ArchitectureTest.php tests/Feature/Compliance/RuleChangesOnScreenTest.php tests/Feature/Payroll tests/Feature/Compensation tests/Feature/Exit` + tax / bonus / pay / admin render files | SQLite | 249 passed, 1 skipped |
| Statutory tests on MySQL (audit stage): screen, parity, governance, website parity, state-wise | MySQL 8.4 | 42 passed |
| Full suite before remediation | SQLite | stopped at 380 tests by the owner's go-ahead to remediate (not a full run) |

## K. Defect register

Severity: P0 critical, P1 high, P2 medium, P3 low. "Reported" = not changed: statutory business logic, statutory values
or security controls (audit rules, Part 18); proposals in the requirements document.

| ID | Sev. | Defect | Where | Evidence | Impact | Disposition |
|---|---|---|---|---|---|---|
| AUD-01 | P1 | Three statutory inputs bypass the verification gate and are not recorded on the payroll entry: the Labour Code wage definition, the gratuity rate inside CTC, the state PT/LWF switches (one administrator, immediate) | `CodeWages.php:37`; `StatutoryEngine.php:241` (gratuityRateOn, used by `StructureFormulas` / `PayrollCalculator`); `StateLevyChanges.php:29`; gate only in `StatutoryEngine::rule()` | code trace | An unverified wage definition / gratuity rate / levy switch can reach finalised production payroll; not reproducible from the entry | Reported — R2 |
| AUD-02 | P1 | ESI disability ceiling (₹25,000), ₹176 exemption, continuation to period end, disability employer relief not modelled; no disability field | `StatutoryEngine::apply` ESI block | research B.1; code | Disabled employees earning ₹21,001–25,000 not covered; employee share deducted at ≤ ₹176/day; coverage dropped mid-period | Reported — R1 (new model) |
| AUD-03 | P1 | EPF v2 EDLI wage ceiling ₹15,000 (law ₹25,000 from 17 Sep 2026) | `database/data/compliance/in.php` EPF v2; read by `StatutoryEngine.php:67` and `EpfReturns.php:164` | EDLI 2026 para 5(1), S.O. 5109(E) | ECR EDLI wages capped at ₹15,000; EDLI charge ₹75 instead of ₹125 at the ceiling | Reported — R3 (corrected version + verification) |
| AUD-04 | P1 | PF admin minimum ₹75 applied per employee (law: ₹500 per establishment, ₹75 if no contributing member) | `StatutoryEngine.php:68`; EPF v1/v2 `admin_minimum` | EPFO FAQ Q13 | Employer cost / challan admin misstated | Reported — R3 |
| AUD-05 | P1 | Exit gratuity and the gratuity register on basic + DA; the provision on Code wages | `FinalSettlements.php:131`; `GratuityEntitlements`; `GratuityRegister.php:43` | MoLE FAQs 106, 107, 128 | Under-payment at exit where allowances exceed half of pay; provision ≠ payout | Reported — R4 (owner decision C6) |
| AUD-06 | P1 | GRATUITY v1 (repealed Act) still in force: v2/v3 proposed, unverified; no one-year fixed-term rule | pack GRATUITY v1–v3 | IRC s.2(o)(c); SSR r.33 | Fixed-term employees leaving after 1–5 years not paid gratuity | Reported — R4 (verify v3) |
| AUD-07 | P1 | Income tax: no marginal relief on surcharge; 80D single cap; 80CCD(2) uncapped; no senior slabs; 2025-Act labels | `TaxComputer.php:170` (`annualTax`); TDS v1–v3 | FA 2025 / FA 2026 Part III; ITA 2025 | Over-deduction above ₹50 L (e.g. ₹11,91,300 vs ₹10,90,000 at ₹50.1 L); wrong deductions | Reported — R5 |
| AUD-08 | P1 | No rule version verified (0 of 58) | `compliance_rules` | sync output | Production payroll cannot be finalised (enforcement) | Release blocker: second-administrator verification |
| AUD-22 | P1 | LWF amounts in force wrong: Haryana flat ₹31/₹62 (law 0.2% ≤ ₹35, employer ×2); Karnataka ₹20/₹40 (law ₹50/₹100 from 10 Jan 2025) — correct versions exist only as *proposed* | pack LWF HR v1–v5, KA v1–v2 | section B.4 | Wrong LWF every month (HR) and each December (KA) | Reported — verify KA v2, HR v2–v5 (HR v2 from 2019-04-01) |
| AUD-23 | P1 | PT in force wrong or stale: West Bengal (old slabs after 1 Oct 2026), Tamil Nadu (monthly sixths instead of half-yearly August / January), Kerala (pre-Oct 2024 rates), Madhya Pradesh (₹167 instead of ₹166 + ₹174 in March) — correct versions exist only as *proposed* | pack PT WB/TN/KL/MP v1–v2 | section B.3 | Wrong PT every month in four states | Reported — verify WB v2, TN v2, KL v2, MP v2 |
| AUD-24 | P2 | Meghalaya levies PT, rates unverifiable, no rule | catalogue ML; pack | section B.3 | Payroll blocked (missing-rule exception) for Meghalaya employees — fails safe | Open — needs the rate notification |
| AUD-25 | P2 | PT history / notes: Karnataka February ₹300 before Apr 2025; Punjab start 2018; Assam and Punjab senior notes; Puducherry months; Manipur 2020 schedule (commencement unknown) | pack | section B.3 | Reruns of past periods; Puducherry timing | Open — R6 / review |
| AUD-09 | P2 | Employee tax regime comparison left out marginal relief and surcharge | `TaxEstimator::compare` | code | Wrong regime advice near ₹12 L / above ₹50 L | **Fixed**: shared `TaxComputer::annualTax`; test |
| AUD-10 | P2 | Website CTC calculator: employer ESI inside CTC (app: over and above), gratuity default "in CTC" (app: over), rounding hard-coded | `resources/js/site.js` | code | Website gross / take-home differed from the app for ESI-covered CTCs | **Fixed**: `statutory-math.js`, rounding from rules, defaults aligned; parity tests |
| AUD-11 | P2 | Code wages formula `max(core, p × total)` right only at p = ½ | `CodeWages::of` | research note | A future change of the share would mis-compute wages | **Fixed**: `max(core, (1 − p) × total)` (no figure changes at ½); test |
| AUD-12 | P2 | Two administrators publishing at once → server error | `RuleVerifications` publish methods | code | Confusing failure (no data harm: unique key) | **Fixed**: plain refusal; test |
| AUD-13 | P2 | Corrections skipped the value checks law changes have | `RuleVerifications::publishCorrection` | code | Negative / >100% values possible in a correction | **Fixed**; test |
| AUD-14 | P2 | Website ₹176 exemption uses ÷30 (SSR r.2(1)(h): ÷26 for monthly-rated) | `statutory-math.js` | research | Website exemption slightly too generous | Open — with R1 |
| AUD-15 | P2 | "All remuneration" for Code wages counts gross earnings only (employer PF / bonus excluded) | `CodeWages` callers | research §5 | Interpretation | Open — qualified review |
| AUD-16 | P3 | Statutory values in code: no-PAN 20%, ₹10 rounding, HRA 50/40/10% and four metro cities (r.279 may list eight — unconfirmed) | `TaxComputer.php:77,106,111`; `DeclareInvestments.php:191` | code; research | Change needs a release | Open — R5 |
| AUD-17 | P3 | Outdated citations in pack `source` fields and notices; no notice for ESI 21 Nov 2026 | pack, `notices/in.php` | research | Evidence trail | Open — R6 |
| AUD-18 | P3 | EPF admin rate history before Jun 2018 and LWF start dates (MH, TN, GJ, OD, HR v2) | pack | research | Reruns of old periods only | Open — R6 |
| AUD-19 | P3 | Two PF/ESI paths in the engine (`apply` and `contributionsOn` / `employerPfOn`) | `StatutoryEngine.php:226,260` | proven equal by test | Drift risk | Open — refactor later |
| AUD-20 | P3 | Pack sync not one transaction | `ComplianceRules::sync` | test | A failed entry leaves earlier ones inserted; rerun completes | Documented |
| AUD-21 | P3 | LWF shapes not expressible: role/wage exclusions, establishment minimums (MP ₹2,500, CG ₹1,500), coverage by headcount, Kerala's second fund, register-date liability | engine | research B.4 | Over/under-collection for excluded staff | Open — product requirement |

Concurrent work noted, not a defect of this audit: during the audit another session rebuilt the Compliance rules list
page (`ListComplianceRules.php`, `ComplianceRuleResource.php`, `ComplianceLaws`, `RuleStandings`); while it was mid-edit
the page returned errors (missing class import and view). Those files were left untouched.

## L. Deployment readiness (not executed)

Order, on the server, after a database backup:
1. `php artisan down` (optional; the migrations are additive, < 1 s on MySQL).
2. `php artisan migrate --force` — creates `compliance_state_levies`, adds two nullable / defaulted columns.
3. `php artisan peopleos:compliance:sync` — inserts CODE_WAGES v1 and any new pack versions; repeatable.
4. `npm run build` — the website module `statutory-math.js` and the Filament theme.
5. `php artisan optimize:clear` then `php artisan filament:cache-components` (new State PT & LWF page) and the usual
   `optimize` caches.
6. Restart queue workers (`php artisan queue:restart`) so they load the new code.
7. `php artisan up`.
All steps are repeatable; a failed sync can be rerun after fixing the pack. Not to be run until the P1 items are decided.

## M. Git report

- Branch `main`; HEAD at the start and the end: `f29824bf` ("update final nov 28 2026"). No commit, push, merge or
  deployment was made; nothing was run against production.
- Working tree at the start: 76 changed paths (62 modified, 14 untracked), from earlier uncommitted work. At the end:
  158, including other sessions' concurrent work during the audit (the Compliance rules page by law, `putInForce`, a
  website Studio panel, website media and posts) — not touched by this audit except where noted in section O.
- Added by this audit: `resources/js/statutory-math.js`, `tests/js/statutory-math-runner.mjs`,
  `tests/Feature/Compliance/{StatutoryParityTest,StatutoryGovernanceTest,StatutoryP1RemediationTest}.php`,
  `tests/Feature/Website/CalculatorParityTest.php`, migrations `2027_02_12_100002`, `2027_02_12_100003`, this report, the
  requirements, the research notes. Modified: the files listed in sections K and O, the pack and notices, and the tests
  updated for the approved changes. Deleted: none.

## N. Final acceptance decision

**3. NOT READY — REMEDIATION REQUIRED.**

The software side is sound where it is modelled — one engine, proven parity across payroll, previews, the revision
breakup and the website, historical versions respected, maker-checker enforced for rule versions — but both gates fail
on specific points: legal accuracy (EDLI ceiling, PF admin minimum, missing ESI provisions, gratuity fixed-term rule in
force, income-tax gaps, the PT/LWF items, and no version verified yet) and consistency / control (exit gratuity wage
base; three statutory inputs outside the verification gate). The P1 items are reported, not changed, as the audit
rules require; each has a proposal in the requirements document awaiting approval.

## O. Remediation after the owner's approval (29 Nov 2026, same day)

The owner approved every requirement (R1–R7) and asked for the P1 items to be fixed. What was built (uncommitted):

| Defect | Fix | Where | Tests |
|---|---|---|---|
| AUD-01 | Every rule payroll depends on is recorded and gated: the Labour Code wage definition and the gratuity rate inside CTC go through the same check as PF / ESI / PT / LWF / TDS (`StatutoryEngine::consultIfAny`); state PT / LWF switches are recorded **pending** and apply only when a **second platform administrator** verifies them (Verify / Reject on State PT & LWF; the recorder cannot); a switch that follows a rule a second administrator verified is verified with it | `StatutoryEngine`, `PayrollCalculator`, `StateLevyChanges`, `StateLevies`, `StatePtLwf`, migration `2027_02_12_100002` | `StatutoryP1RemediationTest`, `RuleChangesOnScreenTest`, `StatutoryGovernanceTest` |
| AUD-02 | ESI v2 (correction of v1): ₹25,000 ceiling for a person with disability, no employee share at an average daily wage ≤ ₹176 (month's rate ÷ 26, employer share kept, line kept at ₹0 so the wages reach the return), coverage continuing to the end of the contribution period (from finalised months of the period), three years' employer relief (recorded as borne by the Central Government). Employee fields *Person with disability*, *from*, *ESI employer relief from* (Edit employee → Statutory; statutory upload). The ESI return checks payroll's recorded exemption decision; the engine's preview path and the website use the same rule | pack ESI v2; `StatutoryEngine`, `EsiReturns`, `EmployeeStatutoryDetail`, `ChangeStatutoryApplicabilityAction`, `EmployeeForm`, `EmployeeStatutoryImports`, `statutory-math.js`; migration `2027_02_12_100003` | `StatutoryP1RemediationTest`, `EsiReturnTest`, `CalculatorParityTest` |
| AUD-03 / 04 | EPF v3 (correction of v2 from 17 Sep 2026): EDLI ceiling ₹25,000; administration minimum ₹500 per establishment (₹75 without members) applied on the PF challan, no per-employee floor | pack EPF v3; `StatutoryEngine`, `PfChallan` | `StatutoryP1RemediationTest`, `LocationBasedApplicabilityTest` |
| AUD-05 / 06 | Gratuity at exit and in the gratuity register on wages under the Code (core basic + DA + retaining allowance, other pay above half added back) for exits from 21 Nov 2025 — owner decision C6; GRATUITY v4 corrects v2 with one year for fixed-term employees (v2–v3 were put in force earlier the same day by the owner through another session) | `GratuityEntitlements`, `FinalSettlements`, `GratuityRegister`; pack GRATUITY v4 | `StatutoryP1RemediationTest`, `GratuityEntitlementTest`, `ComplianceReportCalculationTest` |
| AUD-07 | Marginal relief on surcharge (one place, `TaxComputer::annualTax`, for payroll and the regime comparison); old-regime slabs for 60–79 and 80+; 80D self / family and parents limits from the declared items; employer NPS capped at 10% / 14% of basic + DA (TDS v4, correction of v3) | `TaxComputer`, `TaxEstimator`, `InvestmentDeclarations`; pack TDS v4 | `StatutoryP1RemediationTest`, `StatutoryParityTest` |
| AUD-22 / 23 | The confirmed PT (WB, TN, KL, MP v2) and LWF (KA v2, HR v2–v5) versions are in force from their dates (pack `active` + `in_force_reason`; an existing database gets them through `RuleVerifications::putInForce` on sync) | pack | `StatutoryP1RemediationTest`, `StatutoryEvidenceMaintenanceTest` |
| AUD-08 | **Not fixable in code**: every version (now 62) still needs evidence and a second platform administrator's verification; under enforcement payroll that uses an unverified version cannot be finalised | — | — |

Governance kept intact: new versions never escape an open concern — two notices carry the unsettled September 2026 EPF
ceiling split to EPF v3 and the 2025-Act deduction labels to TDS v4 (7 open notices). Corrections now get the same value
checks as law changes. Every version stays a draft until a second platform administrator verifies it.

Still not done (outside R1–R7 or needing a person): verification of the 62 versions (AUD-08); citations and history
(AUD-17, AUD-18); Meghalaya PT rates (AUD-24); PT/LWF history dates and notes (AUD-25); the EPF 10% classes; LWF
exclusions by role and per-establishment minimums; HRA metro cities (r.279 unconfirmed); 2025-Act section labels
(notice on TDS v4). Haryana LWF v2's start (law: 1 Apr 2019; version: 1 Jan 2020) affects only 2019 reruns.

Tests after remediation (SQLite unless stated):

| Run | Result |
|---|---|
| `tests/Feature/Compliance/StatutoryP1RemediationTest.php` (8 tests, one per P1 item) | 8 passed |
| All changed compliance files (13 files: production gate, readiness, verification, evidence, updates, ESI return, location applicability, rules by law, screen, governance, parity, P1) | 85 passed |
| `tests/Feature/Payroll/StatutoryTest.php tests/Feature/HroneParity/TaxStatutoryTest.php tests/Feature/Compliance/StatutoryP1RemediationTest.php` | 24 passed (after fixing the 80D item-key defect the run found) |
| `tests/Feature/HroneParity/SalaryStructureRegisterTest.php tests/Feature/Exit/GratuityEntitlementTest.php tests/Feature/Compliance/ComplianceReportCalculationTest.php` | 24 passed |
| Broad affected set (Compliance, Payroll, Exit, Website, Architecture, Compensation, tax / bonus / pay / separation / imports, admin renders, letters) | 626 passed, 41 failed, 1 skipped — every failure re-run green after the updates above (most were files edited during the run); `PhoneVerificationTest` failed once on timing and passed alone (unrelated) |
| MySQL 8.4 private server: fresh install 271 migrations (106 s), sync twice 62 versions unchanged, rollback / re-apply of the new migrations with indexes and foreign keys, upgrade from the committed schema with an existing profile; statutory tests (screen, parity, governance, website, state-wise, P1, ESI return, gratuity, tax) | 74 passed |
| Full suite after remediation (`php artisan test`, 14:03–16:59, 10,407 s) | 3,623 passed, 3 failed, 148 skipped (65,015 assertions). The three failures: (1) `PayrollImportsTest` — the statutory upload's format guide lacked the three new disability columns; **fixed** and re-run green (17 passed with the P1 file); (2) `Ux15FoundationTest` — raw `font-size` px values in the website CMS search preview and two raw `border-radius` values in the compliance-laws styles (theme §Y); (3) `Ux15ModuleExperienceTest` — the rebuilt Compliance rules list page lacked the "you can see …" context line. (2) and (3) were other sessions' work; both sessions fixed them after being told. Re-run of the three failing files afterwards: **21 passed, 0 failed** |

### Decision after remediation

**2. READY FOR COMMIT WITH EXPLICITLY ACCEPTED LIMITATIONS — not yet for production release.**

- **Software consistency: passes.** Every module uses the same rules (PF, ESI, PT, LWF, tax, gratuity at exit and in
  CTC), the gate covers every rule payroll uses, and state switches are maker-checker. Evidence: the parity tests,
  the P1 tests, the private-MySQL run and the full suite above.
- **Legal accuracy: values corrected; verification still outstanding.** The confirmed mismatches are corrected in
  ESI v2, EPF v3, GRATUITY v4, TDS v4 and the PT/LWF versions now in force. No version is verified yet (AUD-08), so
  production payroll that uses one is calculated but cannot be finalised until a second platform administrator
  verifies it against the cited source. That is the release blocker, and it is deliberately a person's step.
- **Limitations to accept for commit:** AUD-08 (human verification), the open items listed above (AUD-17, 18, 24, 25,
  EPF 10% classes, LWF role exclusions and establishment minimums, HRA metro list, 2025-Act labels under notice),
  The three full-suite failures are all fixed and re-run green; the whole suite was not run a second time.
