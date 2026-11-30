# Statutory review, 28 Nov 2026: PF, ESI, gratuity, professional tax, labour welfare fund

For: payroll, compliance and the platform administrators who verify rule versions.

The owner asked for every statutory deduction to follow its Act and the Labour Codes as they stand on 28 Nov 2026,
before any change to the product. Four research notes sit beside this file. Each has a summary table, the details, and
every source with its publisher, date and whether it is official:

| Note | Covers |
|---|---|
| [research-pf-esi.md](research-pf-esi.md) | "Wages" under SS Code s.2(88); ESI coverage and contribution base; EPF ceiling, rates, EDLI |
| [research-gratuity.md](research-gratuity.md) | Eligibility, the formula, Code wages for gratuity, the ₹20 lakh ceiling, gratuity in CTC |
| [research-pt.md](research-pt.md) | Professional tax in all 36 states and UTs: slabs, basis, deduction months |
| [research-lwf.md](research-lwf.md) | Labour welfare fund in all 36 states and UTs: amounts, months |

## What the review settled

- **Wages under the Labour Codes** (in force from 21 Nov 2025) are basic + DA + retaining allowance. Where the other
  remuneration is more than half of all pay, the part above half is added back. Worked out, that is the greater of
  the core and half of the total (`App\Domain\Payroll\Support\CodeWages`). The Ministry, EPFO and ESIC treat every
  allowance other than the core, special allowance included, as counting only through the add-back.
- **ESI** coverage (₹21,000 a month; ₹25,000 for a person with a disability; S.O. 6339(E), in force 21 Nov 2026) is
  tested on those wages, not gross. Contributions (0.75% / 3.25%, rounded up to the rupee) are on them too: SS
  (Central) Rules 2026 r.19, the ESIC HQ letter of 11 Dec 2025, and the MoLE FAQs.
- **Gratuity**: 15/26 of a month's wages under the Codes for each year of service. It is due after 5 years, or 1 year
  for a fixed-term employee, with no minimum on death or disablement. The cap is ₹20 lakh (MoLE FAQs of 25 Oct 2026).
  The law does not recognise CTC: putting the provision (4.81% a month) inside CTC or over and above it are both lawful
  if disclosed.
- **EPF**: the ceiling is ₹25,000 from 17 Sep 2026, and it applies to EDLI as well (EPF v2 carried ₹15,000 for EDLI).
  Rates are unchanged. EPFO's FAQ Q25 puts PF wages on the Code definition too, and PeopleOS now does so.
- **Professional tax**: 20 states and UTs levy it on salaries. Odisha's levy was repealed with effect from 1 Apr 2026
  (Repeal Act, gazette 23 Oct 2026). Ten levying states had no rule version, and the rules held for TN, MP and KA
  needed corrections.
- **LWF**: 16 states and UTs have a payroll contribution. Nine had no rule version. No state has a general wage
  ceiling: supervisory and managerial staff are excluded by their role.

## What changed in PeopleOS (28 Nov 2026)

- The salary breakup estimates PF, ESI, PT and LWF from the rule version in force, and marks drafts as drafts. Before
  this, only verified versions were estimated, so employer PF showed (from the structure) but employee PF did not.
- `StateLevies` reads which states levy PT and LWF from the compliance catalogue. A state without a levy is "not
  applicable" in payroll and the breakup, never a missing rule.
- The engine handles annual and half-yearly PT bases, deduction months, 12th-month amounts per band and Punjab's
  income condition (`StatutoryEngine::professionalTax`). LWF supports flat amounts, wage bands and a capped rate
  (`StatutoryEngine::labourWelfareFund`).
- ESI coverage and contributions, and PF wages, use Code wages from 21 Nov 2025.
- The gratuity provision is calculated on Code wages. The company chooses on Statutory profiles whether it is part of
  CTC (it then comes out of the balancing component) or over and above CTC (the default, so existing salaries keep
  their breakup).
- In the salary change wizard, the employee's state is chosen from a list that says what each state levies, and it
  decides both PT and LWF. LWF is also a switch on the employee. ESI cannot be switched on above the ceiling.
- The public CTC calculator deducts PT and LWF only once the state is chosen, from that state's rule version. ESI and
  gratuity are on Code wages.

### Rule versions added to `database/data/compliance/in.php`

- **Active drafts, for states that had none** (production finalisation stays blocked until a second platform
  administrator verifies each):
  - PT: AS, BR, JH, MN, MZ, NL, PB, PY, SK, TR.
  - LWF: AP, CH, CG, GA, KL (shops fund), MP (two versions), OD, PB, WB.
  - Meghalaya PT is left out: its notified schedule was not found and the sources conflict.
- **Proposed corrections of versions in force** (payroll keeps the version in force until they are verified):
  - PT TN v2: Chennai rates from 1 Oct 2024, half-yearly.
  - PT MP v2: ₹166 a month with ₹174 in the 12th month.
- **Corrections still to prepare.** These were left out of the pack because existing tests create these version
  numbers themselves, so the tests need renumbering first:
  - PT Karnataka: the February ₹300 applies only from 1 Apr 2025 (₹200 before). v1 applies it from 2023. This affects
    only reruns of February 2024.
  - EPF: EDLI on the ₹25,000 ceiling (v2 carries ₹15,000). This affects only the employer's admin and EDLI charges.

## Open, for the owner or the verifiers

1. **PF wages on Code wages: decided 28 Nov 2026 (owner: "apply PF on code wages too").** From 21 Nov 2025 PF wages
   are wages under the Codes. The core (basic, DA, retaining allowance and any earning marked "PF applicable") counts in
   full, plus the part of gross pay above half of it. The ₹25,000 ceiling restricts contributions as before. Employer
   PF depends on the balancing component, so the preview settles it in a few passes and payroll uses the settled figure.
2. **Waiting in Rule verification.** These versions are already prepared but not in force, so payroll still uses the
   older figures:
   - LWF KA v2 (₹50 / ₹100). Until verified, payroll deducts ₹20 / ₹40.
   - LWF HR v2–v5 (0.2% capped at ₹35). Until verified, payroll deducts a flat ₹31 / ₹62.
   - PT WB v2 (from 1 Oct 2026).
   - PT KL v2.
   - GRATUITY v2 and v3.
3. **Not modelled:**
   - The ESI ₹25,000 ceiling for persons with disability (no disability attribute on the person).
   - The ₹176 daily-wage exemption from the employee's ESI share.
   - Continuing ESI to the end of the contribution period. The research found no current text for it.
   - Age and disability exemptions from PT. Switch PT off on the employee instead.
   - Kerala's 1975 LWF Act for factories (₹45 / ₹45 a half-year).
   - Bihar's February catch-up.
4. **Placeholder effective dates:** LWF CG, OD, PB and MP v1 (see each version's notes).
