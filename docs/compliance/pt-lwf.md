# Professional Tax and Labour Welfare Fund Guide

For: payroll and compliance operators handling state levies.

> When a state brings in, changes or ends PT or LWF, a platform administrator changes it on screen: **People → Pay →
> State PT & LWF** (whether a state charges each levy, from a date) and **Compliance rules → Law change / Add rule for a
> state** (the amounts). See [Changing statutory rules when the law changes](changing-statutory-rules.md).

## Principle: the state comes from the establishment

Professional tax (PT) and labour welfare fund (LWF) are state levies. PeopleOS resolves them as:

```
Employee → establishment assignment on the period end date → establishment state
        → establishment statutory profile (PT / LWF applicable?) → state rule version
```

The company's country or the legacy company profile never decides the state for a return. The
payroll line records `state` and `state_source`:

| state_source | Meaning | Effect on the PT return |
|---|---|---|
| `establishment` | From the employee's establishment | Accepted |
| `employee_override` | From the employee's statutory detail (legacy override) | Warning: assign the employee to an establishment in that state |
| `legacy_company_profile` | From the pre-Phase-5 company profile | **Blocking** |
| missing | Line calculated before Phase 5 | **Blocking**: recalculate on engine payroll-2.1 |

## Professional tax return

- One return per **establishment × state × month** (`professional_tax_returns`,
  `professional_tax_return_entries`); `ProfessionalTaxProfile` is the PT view of an establishment
  statutory profile and `ProfessionalTaxRuleVersion` the PT view of the rule store.
- Each line: employee, state, how the state was found, gross used, PT deducted, rule version.
- Blocking: establishment without a state (generation refused), no PT registration certificate,
  state on the line different from the establishment's, state from the legacy profile or unknown,
  no PT rule version for the state and month, rule mismatch or unverified (when enforced).
- Warnings: the rule version does not state the return frequency (monthly, quarterly or annual
  differs by state), employee override, unverified rule (enforcement off), export format.

## Labour welfare fund return

- One return per **establishment × state × month** (`lwf_returns`, `lwf_return_entries`).
- Contribution months, employee and employer amounts and any wage ceiling come from the state's LWF
  rule version (extensible: a new state is a new rule version, not code).
- Blocking: no LWF registration, no LWF rule for the state, a month that is not a contribution month
  but has deductions, state mismatch, rule mismatch or unverified (when enforced).

## Exports

Both exports are generic **reconciliation schedules** (employee, state, amounts). Every state and
welfare board prescribes its own form and portal; these files are not state return files and are
prefixed `UNVERIFIED-FORMAT_`.

## Which states levy PT and LWF (28 Nov 2026)

`App\Domain\Compliance\Support\StateLevies` reads `pt.levied` and `lwf.applies` per state from the compliance
catalogue (`database/data/compliance/reports/in.php`, revision 2026-11-28). A state without the levy is **not
applicable**: payroll deducts nothing, records `statutory_not_levied` on the computation and raises no
`statutory_rule_missing`. The salary breakup and the CTC calculator say "<state> has no professional tax / labour
welfare fund". A levy repealed from a date (`repealed_from`, Odisha PT from 1 Apr 2026) still applies before it.

- **PT on salaries (20):** AP, AS, BR, GJ, JH, KA, KL, MP, MH, MN, ML, MZ, NL, PB (State Development Tax), PY, SK, TN,
  TG, TR, WB.
- **LWF (16):** AP, CH, CG, DL, GA, GJ, HR, KA, KL, MP, MH, OD, PB, TN, TG, WB.

The state comes from the establishment, as above. When the employee's own state is used (`employee_override`, chosen
from the list in the salary change wizard or on the Edit page), it is the state for **LWF as well as PT**. LWF is also
a switch on the employee (`employee_statutory_details.lwf_applicable`, null = applies), for the supervisory and
managerial staff a state's Act leaves out. Company statutory settings now default LWF to on.

## How the amounts are worked out

`StatutoryEngine::professionalTax()` applies a state's slabs on the basis its law uses:

- `basis` is `monthly`, `half_yearly` (KL, TN v2, PY) or `annual` (BR, JH, MN). The month's PT wages are scaled to it.
- `deduction_months` deducts the period's tax only in those months: Bihar in September, Puducherry in September and
  March, Tamil Nadu v2 in August and January. Without it, a half-yearly or annual tax is spread evenly over the months.
- `month_slabs` replaces the slabs in one month (Madhya Pradesh v2: ₹174 and ₹212 in March).
- `february_amount` and `march_amount` replace the top band only.
- `female_exempt_upto` exempts women up to a monthly salary (Maharashtra).
- `min_annual_salary`, by regime, charges only above a year's salary (Punjab: ₹4,75,000 in the new regime, ₹3,00,000 in
  the old).

`StatutoryEngine::labourWelfareFund()` applies flat amounts in the contribution `months`, amounts by wage band
(`slabs` = [upper, employee, employer]), or a rate capped per month with an employer multiple (Haryana). Optional
`wage_ceiling` and `wage_floor` limits apply.

## Current rule status (28 Nov 2026)

Every PT and LWF rule version is a DRAFT. Production finalisation stays blocked until a second platform administrator
verifies it against the official source. The review of 28 Nov 2026 is in
`docs/compliance-research/2026-11-28-statutory-review/`.

- **PT in force:** MH, KA, TG, AP, WB, TN, GJ, MP and KL, plus active drafts added 28 Nov 2026 for AS, BR, JH, MN, MZ,
  NL, PB, PY, SK and TR. Meghalaya has none: its notified schedule was not found.
- **PT corrections proposed** (not used until verified):
  - TN v2: Chennai rates from 1 Oct 2024, half-yearly.
  - MP v2: 12th-month amounts per band.
  - WB v2: from 1 Oct 2026.
  - KL v2.
- **PT correction still to prepare:** Karnataka's February ₹300 only from 1 Apr 2025. v1 applies it from 2023.
- **LWF in force:** MH, KA, TG, DL, TN, GJ and HR, plus active drafts added 28 Nov 2026 for AP, CH, CG, GA, KL (shops
  and commercial establishments fund), MP, OD, PB and WB.
- **LWF corrections proposed:**
  - KA v2 (₹50 / ₹100). Until verified, payroll deducts ₹20 / ₹40.
  - HR v2–v5 (0.2% capped at ₹35). Until verified, payroll deducts a flat ₹31 / ₹62.
