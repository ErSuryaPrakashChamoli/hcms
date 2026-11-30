# ESI Guide

For: payroll and compliance operators preparing ESI monthly contributions.

## Official basis

From esic.gov.in ("Contribution" and "Coverage", retrieved 28 September 2026):

- Employee contribution 0.75% and employer 3.25% of wages, w.e.f. 01.07.2019.
- Coverage wage limit ₹21,000 per month w.e.f. 01.01.2017 (₹25,000 for persons with disability).
- Employees with a daily average wage up to ₹176 are exempt from the employee contribution.
- Contribution periods: 1 April–30 September and 1 October–31 March.
- Contributions are payable within 15 days of the last day of the month.

The ESI rule version in PeopleOS is in **REVIEW** with this evidence attached. It is not VERIFIED:
rounding is unconfirmed, and the disability limit and the ₹176 exemption are not modelled by
payroll.

## Wages under the Labour Codes (from 21 November 2025)

ESI coverage and contributions are on **wages as the Code on Social Security, 2020 s.2(88) defines them**, not gross
(owner, 28 Nov 2026). The sources are the SS (Central) Rules 2026 r.19, the ESIC HQ letter of 11 Dec 2025 and
S.O. 6339(E), which re-notified the ₹21,000 ceiling in force from 21 Nov 2026. Wages are basic, DA and retaining
allowance in full, plus the part of the other remuneration above half of it. Worked out, that is the greater of the
core and half of the total (`App\Domain\Payroll\Support\CodeWages`). The total is the earnings marked as ESI wages,
or for the ceiling test the earnings marked for the ESI ceiling.

- **Coverage:** the employee is covered when the full month's wages under the Code are ₹21,000 or less.
  `StatutoryEngine` records the wages tested (`eligibility_wages`) and `wage_definition: code_wages` on the ESI lines.
  When the employee is not covered, it records `esi_not_covered` on the computation.
- **Contributions:** 0.75% and 3.25% of the month's wages under the Code, rounded up to the rupee.
- **Earlier months:** periods ending before 21 Nov 2025 keep the earlier base (the earnings marked as ESI wages).
- **Salary change wizard:** ESI cannot be switched on while the employee's wages under the Code are above the
  ceiling. The step checks the salary in force; submitting checks the proposed salary
  (`SalaryProposalPreview::esiEligibility`).

## How PeopleOS builds it

- One return per **establishment × month**, from finalized payroll entries that carry `ESI_EE`.
- Tables: `esi_return_runs`, `esi_return_entries`.
- Each line: IP number (encrypted, hashed, masked), contribution period (from the rule version's
  `contribution_periods`, e.g. `2026-04..2026-09`), paid days, ESI wages, employee and employer
  contributions (calculated), and exported days and wages.

## Validations

Blocking: no ESIC employer code; payroll not finalized or month in the future; missing IP number;
IP number not matching the configured pattern (10 digits, itself pending verification); duplicate
IP number; wages with zero days; zero ESI wages; rule mismatch or unverified rule (when enforcement
is on); employee contribution deducted for someone within the daily-wage exemption (only checked
when the rule version carries the threshold).

Warnings: the rule version carries no exemption threshold, so the exemption was not checked;
**coverage continuity** — an employee covered earlier in the contribution period has no ESI this
month (payroll decides coverage month by month, while ESI coverage continues to the end of the
contribution period); export layout unverified; unverified rule when enforcement is off.

Reconciliation: employee and employer contributions against payroll `ESI_EE` / `ESI_ER` lines,
entry count, establishment members, and return totals.

## Export

CSV with IP number, name, days, total monthly wages, and empty columns for the zero-day reason code
and last working day. The column layout follows the ESIC monthly upload template as commonly
published but was **not** verified against the ESIC portal; files are prefixed
`UNVERIFIED-FORMAT_`. PeopleOS does not submit to the ESIC portal.

## Known limitations

- Coverage continuation through the contribution period is detected, not applied, by payroll.
- Persons-with-disability limit, the ₹176 exemption, zero-day reason codes and last working day are
  not modelled.
