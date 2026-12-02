# Final statutory verification register

Date: 11 October 2026; **updated 2 December 2026**. **For:** the owner and the statutory specialist(s) to be engaged.

**Read first:** [Status at 2 December 2026](#status-at-2-december-2026). Sections 1 to 5 are kept as written on 11 October;
where one is out of date it says so and points to that section.

**This is the authoritative statutory register.** It supersedes `SaaS-12-Statutory-Verification-Register.md` (kept as
history). The specialist's worksheet and sign-off record remain `SaaS-11-Statutory-Verification-Evidence-Package.md`; full
data: `evidence/SaaS-11-statutory-rules.json`.

> **2 December 2026: 0 of 62 rule versions are verified; 7 regulatory notices are open; no specialist is engaged.** (11 and
> 13 October: 0 of 24, with 5 notices.) No rule is labelled verified. In production the verified-rules gate refuses to finalise payroll or export a return that uses an unverified
> rule, or a rule with an open notice. Since 11 October 2026 it also refuses payroll in a jurisdiction for which
> HumIQ holds no rule at all.

## Status at 2 December 2026

| | 11 October | 2 December |
|---|---|---|
| Rule versions | 24 (23 India, 1 UAE) | **62** (61 India, 1 UAE) |
| Verified | 0 | **0** |
| Draft / in review | 24 not verified | **51 / 11** |
| Open notices | 5 | **7** |
| Specialist engaged | No | **No** |
| Payroll finalisation in production | Refused | **Still refused** |

**What changed since 11 October:**
- **More versions, not more verification.** Professional tax and labour welfare fund now cover every state that levies
  them; statutory bonus and wages under the Labour Codes were added; provident fund, health insurance, gratuity and income
  tax have corrected versions.
- **29 November audit and remediation** (`docs/compliance/statutory-audit-2026-11-29.md`): EPF v3, ESI v2, GRATUITY v4,
  TDS v4 and the PT and LWF versions corrected. 13 versions are in force before verification: payroll calculates with
  them, and production refuses to finalise.
- **Gratuity is implemented** (it was not on 11 October, section 3): exit settlement and register on Labour Code wages
  (owner decision C6, 29 November), and the monthly provision inside CTC or over and above it. It is not verified.
- **2 December:** the figure shown as take-home is now always the estimated regular monthly take-home. Deductions made in
  some months only, such as labour welfare fund, are listed with their months. Payroll deducts them as before. No rule
  value changed, so this does not count as verification of anything.

**The two notices added since 11 October:** EPF v3 (September 2026 treatment within the month still not established) and
TDS v4 (deduction sections still labelled under the Income-tax Act, 1961).

**Coverage today:** India 61 versions (EPF 3, ESI 2, PT 23, LWF 22, TDS 4, gratuity 4, bonus 2, Labour Code wages 1), UAE 1.
USA, UK and EU: none, and payroll there is blocked.

### Every rule version (read from the database on 2 December 2026)

Specialist review is "None" for all until a specialist is engaged. Approval stays BLOCKED until a second operator records
`verified` against official evidence after the specialist's sign-off. "Source" is the stored lead, not a verified document.

| ID | Jurisdiction | Rule | Effective | Source (stored lead) | Status | Open notices | Specialist review | Approval |
|---|---|---|---|---|---|---|---|---|
| 1 | AE | SS v1: UAE pension (nationals) | 2023-10-31 | Federal Decree-Law No. 57 of 2023 | draft | 0 | **None** | BLOCKED |
| 25 | IN | BONUS v1: Statutory bonus | 2014-04-01 to 2025-11-20 | Payment of Bonus Act, 1965 ss.2(13), 8, 10, 11, 12, 19 (as a | review | 0 | **None** | BLOCKED |
| 26 | IN | BONUS v2: Statutory bonus | 2025-11-21 | Code on Wages, 2019 ss.26–41 (in force 21 Nov 2025, S.O. 532 | review | 0 | **None** | BLOCKED |
| 61 | IN | CODE_WAGES v1: Wages under the Labour Codes | 2025-11-21 | Code on Social Security, 2020 s.2(88) and Code on Wages, 201 | draft | 0 | **None** | BLOCKED |
| 2 | IN | EPF v1: Provident fund | 2014-09-01 | EPF & MP Act 1952; EPFO circulars | draft | 2 | **None** | BLOCKED |
| 3 | IN | EPF v2: Provident fund | 2026-09-17 | Gazette Notification S.O. 5109(E) (cited, not retrieved); Mi | review | 2 | **None** | BLOCKED |
| 62 | IN | EPF v3: Provident fund | 2026-09-17 | Code on Social Security, 2020 s.2(89); S.O. 5109(E) of 17 Se | draft | 1 | **None** | BLOCKED |
| 4 | IN | ESI v1: Health insurance | 2019-07-01 | ESI (Central) Amendment Rules 2019; wage ceiling notificatio | review | 0 | **None** | BLOCKED |
| 63 | IN | ESI v2: Health insurance | 2019-07-01 | SS (Central) Rules 2026 r.19 (rates, rounding, disability re | draft | 0 | **None** | BLOCKED |
| 24 | IN | GRATUITY v1: Gratuity | 2018-03-29 | Payment of Gratuity Act 1972 (amended 2018) | draft | 0 | **None** | BLOCKED |
| 27 | IN | GRATUITY v2: Gratuity | 2025-11-21 | Code on Social Security, 2020 ss.53–58 (in force 21 Nov 2025 | review | 0 | **None** | BLOCKED |
| 28 | IN | GRATUITY v3: Gratuity | 2026-05-08 | Code on Social Security, 2020 ss.53–58; Social Security (Cen | review | 0 | **None** | BLOCKED |
| 64 | IN | GRATUITY v4: Gratuity | 2025-11-21 | Code on Social Security, 2020 ss.53–58 (in force 21 Nov 2025 | draft | 0 | **None** | BLOCKED |
| 51 | IN-AP | LWF v1: Labour welfare fund | 2015-04-23 | A.P. Labour Welfare Fund Act, 1987 s.10(1) as amended by A.P | draft | 0 | **None** | BLOCKED |
| 53 | IN-CG | LWF v1: Labour welfare fund | 2015-01-01 | Chhattisgarh Shram Kalyan Nidhi Adhiniyam, 1982 s.9; Rules, | draft | 0 | **None** | BLOCKED |
| 52 | IN-CH | LWF v1: Labour welfare fund | 2018-04-10 | Punjab Labour Welfare Fund Act, 1965 as extended to Chandiga | draft | 0 | **None** | BLOCKED |
| 17 | IN-DL | LWF v1: Labour welfare fund | 2015-01-01 | Bombay Labour Welfare Fund Act 1953 (as applied to Delhi) | draft | 0 | **None** | BLOCKED |
| 54 | IN-GA | LWF v1: Labour welfare fund | 2015-08-28 | Goa Labour Welfare Fund Act, 1986 s.14(1) as substituted by | draft | 0 | **None** | BLOCKED |
| 19 | IN-GJ | LWF v1: Labour welfare fund | 2015-01-01 | Gujarat Labour Welfare Fund Act 1953 | draft | 0 | **None** | BLOCKED |
| 20 | IN-HR | LWF v1: Labour welfare fund | 2020-01-01 | Punjab Labour Welfare Fund Act 1965 (Haryana) | draft | 0 | **None** | BLOCKED |
| 30 | IN-HR | LWF v2: Labour welfare fund | 2020-01-01 to 2022-12-31 | Punjab Labour Welfare Fund Act, 1965 (Haryana) s.9A(1), as s | draft | 0 | **None** | BLOCKED |
| 31 | IN-HR | LWF v3: Labour welfare fund | 2023-01-01 to 2024-12-31 | Punjab LWF Act, 1965 (Haryana) s.9A(1); limit ₹31 from Janua | draft | 0 | **None** | BLOCKED |
| 32 | IN-HR | LWF v4: Labour welfare fund | 2025-01-01 to 2025-12-31 | Punjab LWF Act, 1965 (Haryana) s.9A(1); limit ₹34 from Janua | draft | 0 | **None** | BLOCKED |
| 33 | IN-HR | LWF v5: Labour welfare fund | 2026-01-01 | Punjab LWF Act, 1965 (Haryana) s.9A(1) and (2); limit ₹35 fr | review | 0 | **None** | BLOCKED |
| 15 | IN-KA | LWF v1: Labour welfare fund | 2018-01-01 | Karnataka Labour Welfare Fund Act 1965 | draft | 0 | **None** | BLOCKED |
| 29 | IN-KA | LWF v2: Labour welfare fund | 2025-01-10 | Karnataka Labour Welfare Fund (Amendment) Act, 2024 (Karnata | review | 0 | **None** | BLOCKED |
| 55 | IN-KL | LWF v1: Labour welfare fund | 2022-09-01 | Kerala Shops and Commercial Establishments Workers' Welfare | draft | 0 | **None** | BLOCKED |
| 14 | IN-MH | LWF v1: Labour welfare fund | 2015-01-01 | Maharashtra Labour Welfare Fund Act 1953 | draft | 0 | **None** | BLOCKED |
| 56 | IN-MP | LWF v1: Labour welfare fund | 2015-01-01 to 2026-01-29 | M.P. Shram Kalyan Nidhi Adhiniyam, 1982 s.9 (₹10 employee, ₹ | draft | 0 | **None** | BLOCKED |
| 57 | IN-MP | LWF v2: Labour welfare fund | 2026-01-30 | M.P. Shram Kalyan Nidhi Adhiniyam, 1982 s.9; notification F. | draft | 0 | **None** | BLOCKED |
| 58 | IN-OD | LWF v1: Labour welfare fund | 2015-01-01 | Odisha Labour Welfare Fund Act, 1996 s.10; Odisha LWF Rules, | draft | 0 | **None** | BLOCKED |
| 59 | IN-PB | LWF v1: Labour welfare fund | 2015-01-01 | Punjab Labour Welfare Fund Act, 1965 s.9-A(1) as amended by | draft | 0 | **None** | BLOCKED |
| 16 | IN-TG | LWF v1: Labour welfare fund | 2015-01-01 | Telangana Labour Welfare Fund Act 1987 | draft | 0 | **None** | BLOCKED |
| 18 | IN-TN | LWF v1: Labour welfare fund | 2015-01-01 | TN Labour Welfare Fund Act 1972 | draft | 0 | **None** | BLOCKED |
| 60 | IN-WB | LWF v1: Labour welfare fund | 2024-11-19 | West Bengal Labour Welfare Fund Act, 1974 s.9; notification | draft | 0 | **None** | BLOCKED |
| 8 | IN-AP | PT v1: Professional tax | 2013-02-01 | AP Tax on Professions Act 1987 | draft | 0 | **None** | BLOCKED |
| 36 | IN-AS | PT v1: Professional tax | 2025-04-02 | Assam Professions, Trades, Callings and Employments Taxation | draft | 0 | **None** | BLOCKED |
| 37 | IN-BR | PT v1: Professional tax | 2011-05-27 | Bihar Tax on Professions, Trades, Callings and Employments A | draft | 0 | **None** | BLOCKED |
| 11 | IN-GJ | PT v1: Professional tax | 2022-04-01 | Gujarat Professions Tax Act 1976 (amended 2022) | draft | 0 | **None** | BLOCKED |
| 38 | IN-JH | PT v1: Professional tax | 2012-02-01 | Jharkhand Tax on Professions, Trades, Callings and Employmen | draft | 0 | **None** | BLOCKED |
| 6 | IN-KA | PT v1: Professional tax | 2023-04-01 | Karnataka Tax on Professions Act 1976 (amended 2023) | draft | 0 | **None** | BLOCKED |
| 13 | IN-KL | PT v1: Professional tax | 2016-04-01 | Kerala Municipality Act 1994 (half-yearly, monthly equivalen | draft | 0 | **None** | BLOCKED |
| 35 | IN-KL | PT v2: Professional tax | 2024-10-01 | G.O.(Rt) No. 1149/2024/LSGD dated 27-06-2024 (Kerala Panchay | review | 0 | **None** | BLOCKED |
| 5 | IN-MH | PT v1: Professional tax | 2023-04-01 | Maharashtra State Tax on Professions Act 1975 (Sch. I, amend | draft | 0 | **None** | BLOCKED |
| 39 | IN-MN | PT v1: Professional tax | 2012-08-31 | Manipur Professions, Trades, Callings and Employments Taxati | draft | 0 | **None** | BLOCKED |
| 12 | IN-MP | PT v1: Professional tax | 2018-04-01 | MP Vritti Kar Adhiniyam 1995 | draft | 0 | **None** | BLOCKED |
| 47 | IN-MP | PT v2: Professional tax | 2018-04-01 | MP Vritti Kar Adhiniyam, 1995 Schedule entry 1 as substitute | draft | 0 | **None** | BLOCKED |
| 40 | IN-MZ | PT v1: Professional tax | 2024-07-11 | Mizoram Professions, Trades, Callings and Employments Taxati | draft | 0 | **None** | BLOCKED |
| 41 | IN-NL | PT v1: Professional tax | 2013-01-09 | Nagaland Professions, Trades, Callings and Employments Taxat | draft | 0 | **None** | BLOCKED |
| 42 | IN-PB | PT v1: Professional tax | 2025-04-01 | Punjab State Development Tax Act, 2018 s.4 and Schedule S.No | draft | 0 | **None** | BLOCKED |
| 43 | IN-PY | PT v1: Professional tax | 2017-05-17 | Puducherry Municipalities Act, 1973 ss.144–151 (Schedule IV | draft | 0 | **None** | BLOCKED |
| 44 | IN-SK | PT v1: Professional tax | 2006-04-01 | Sikkim Tax on Professions, Trades, Callings and Employments | draft | 0 | **None** | BLOCKED |
| 7 | IN-TG | PT v1: Professional tax | 2014-06-02 | Telangana Tax on Professions Act 1987 | draft | 0 | **None** | BLOCKED |
| 10 | IN-TN | PT v1: Professional tax | 2018-04-01 | TN Municipal Laws (half-yearly, shown as monthly equivalent) | draft | 0 | **None** | BLOCKED |
| 46 | IN-TN | PT v2: Professional tax | 2024-10-01 | TN Urban Local Bodies Act, 1998 ss.117-B, 117-C; TN Urban Lo | draft | 0 | **None** | BLOCKED |
| 45 | IN-TR | PT v1: Professional tax | 2018-07-25 | Tripura Professions, Trades, Callings and Employments Taxati | draft | 0 | **None** | BLOCKED |
| 9 | IN-WB | PT v1: Professional tax | 2013-04-01 | WB State Tax on Professions Act 1979 | draft | 0 | **None** | BLOCKED |
| 34 | IN-WB | PT v2: Professional tax | 2026-10-01 | WB State Tax on Professions, Trades, Callings and Employment | review | 0 | **None** | BLOCKED |
| 21 | IN | TDS v1: Income tax on salary | 2025-04-01 to 2026-03-31 | Finance Act 2025 | draft | 0 | **None** | BLOCKED |
| 22 | IN | TDS v2: Income tax on salary | 2026-04-01 | Finance Act 2025 rates carried forward pending Finance Act 2 | draft | 1 | **None** | BLOCKED |
| 23 | IN | TDS v3: Income tax on salary | 2026-04-01 | Income-tax Act, 2025 s.392(1); Finance Act, 2026 (No. 4 of 2 | review | 1 | **None** | BLOCKED |
| 65 | IN | TDS v4: Income tax on salary | 2026-04-01 | Income-tax Act, 2025 ss.392(1), 202, 124, 126; Finance Act, | draft | 1 | **None** | BLOCKED |

## 1. Launch-market coverage

*As written on 11 October 2026. The India and UAE rows are out of date: see [Status at 2 December 2026](#status-at-2-december-2026).*

The intended markets are India, the USA, the UK, the EU and the UAE.

| Market | Payroll statutory rules in HumIQ | Payroll in production today | What is needed |
|---|---|---|---|
| India | 23 rule versions (EPF, ESI, PT for 9 states, LWF for 7 states, TDS, gratuity), all unverified | **Blocked** by the verified-rules gate | Specialist verification per rule; gratuity decision (§3) |
| UAE | 1 rule (GPSSA pension for UAE nationals), unverified | **Blocked** by the verified-rules gate | Specialist verification; confirmation that no other UAE payroll statute applies to the launch scope |
| USA | **None** (country pack only: formats, labour defaults) | **Blocked**: no rules (fix `064c262`) | An owner decision: exclude payroll for the USA from launch, or commission specialist-defined federal and state rules. Nothing is invented |
| UK | **None** (country pack only) | **Blocked** (`064c262`) | As for the USA (PAYE, National Insurance, workplace pension) |
| EU | **None** (no country pack for any member state) | **Blocked** (`064c262`) | As above, per member state |

**Billing in these markets is a separate question.** Tax rules for invoicing (GST, VAT, US sales tax) are SaaS.7 tax
configuration (B-8, B-9), with live payments off.

Payroll is not the only capability that depends on country rules. Leave minimums and notice periods come from country
packs as defaults that tenants configure. They are not statutory calculations.

## 2. Rule register

*As written on 11 October 2026 (24 versions). The current list of 62 is under
[Status at 2 December 2026](#status-at-2-december-2026). The implementation and test columns below still describe the same code.*

The columns follow the programme's requirements:
- **Specialist review**: none, until engaged.
- **Approval**: BLOCKED until a second operator records `verified` against official evidence, after the specialist's
  sign-off.
- **Source**: the stored lead only. The specialist must replace it with the authoritative document.

| ID | Jurisdiction | Rule and calculation scope | Effective | Source | Specialist review | Implementation | Tests (calculation, boundary, refusal) | Uncertainty | Approval |
|---|---|---|---|---|---|---|---|---|---|
| 2 | IN | EPF v1: Provident fund contributions (employee, employer, EPS, EDLI, admin) | 2014-09-01 | EPF & MP Act 1952; EPFO circulars (stored lead, unverified) | **None** | `StatutoryEngine` (EPF block); EPF ECR return | Calculation: CTC split at the wage ceiling. Boundary: EPF v1/v2 change on 17 Sep 2026; above-ceiling exemption. Refusal: verification blocked on open questions | draft; 2 open notice(s) | BLOCKED |
| 3 | IN | EPF v2: Provident fund contributions (employee, employer, EPS, EDLI, admin) | 2026-09-17 | EPF Scheme, 2026 (G.S.R. 525(E), 29 Jun 2026, CG-DL-E-010720 (stored lead, unverified) | **None** | `StatutoryEngine` (EPF block); EPF ECR return | Calculation: CTC split at the wage ceiling. Boundary: EPF v1/v2 change on 17 Sep 2026; above-ceiling exemption. Refusal: verification blocked on open questions | review; 2 open notice(s) | BLOCKED |
| 4 | IN | ESI v1: Health insurance contributions within the wage ceiling | 2019-07-01 | ESIC — Contribution (with ESIC — Coverage, https://esic.gov. (stored lead, unverified) | **None** | `StatutoryEngine` (ESI block); ESI return | Calculation: low wages. Boundary: drop-out within the contribution period; ceiling eligibility. Refusal: published as DRAFT or REVIEW, never VERIFIED | review; 0 open notice(s) | BLOCKED |
| 24 | IN | GRATUITY v1: Gratuity at exit | 2018-03-29 | Payment of Gratuity Act 1972 (amended 2018) (stored lead, unverified) | **None** | **None**: no calculation uses it | **None** | draft; 0 open notice(s); no consumer | BLOCKED |
| 17 | IN-DL | LWF v1: State labour welfare fund in contribution months | 2015-01-01 | Bombay Labour Welfare Fund Act 1953 (as applied to Delhi) (stored lead, unverified) | **None** | `StatutoryEngine` (LWF block); LWF return | Calculation and boundary: contribution months only. **Thinnest coverage (2 files)** | draft; 0 open notice(s) | BLOCKED |
| 19 | IN-GJ | LWF v1: State labour welfare fund in contribution months | 2015-01-01 | Gujarat Labour Welfare Fund Act 1953 (stored lead, unverified) | **None** | `StatutoryEngine` (LWF block); LWF return | Calculation and boundary: contribution months only. **Thinnest coverage (2 files)** | draft; 0 open notice(s) | BLOCKED |
| 20 | IN-HR | LWF v1: State labour welfare fund in contribution months | 2020-01-01 | Punjab Labour Welfare Fund Act 1965 (Haryana) (stored lead, unverified) | **None** | `StatutoryEngine` (LWF block); LWF return | Calculation and boundary: contribution months only. **Thinnest coverage (2 files)** | draft; 0 open notice(s) | BLOCKED |
| 15 | IN-KA | LWF v1: State labour welfare fund in contribution months | 2018-01-01 | Karnataka Labour Welfare Fund Act 1965 (stored lead, unverified) | **None** | `StatutoryEngine` (LWF block); LWF return | Calculation and boundary: contribution months only. **Thinnest coverage (2 files)** | draft; 0 open notice(s) | BLOCKED |
| 14 | IN-MH | LWF v1: State labour welfare fund in contribution months | 2015-01-01 | Maharashtra Labour Welfare Fund Act 1953 (stored lead, unverified) | **None** | `StatutoryEngine` (LWF block); LWF return | Calculation and boundary: contribution months only. **Thinnest coverage (2 files)** | draft; 0 open notice(s) | BLOCKED |
| 16 | IN-TG | LWF v1: State labour welfare fund in contribution months | 2015-01-01 | Telangana Labour Welfare Fund Act 1987 (stored lead, unverified) | **None** | `StatutoryEngine` (LWF block); LWF return | Calculation and boundary: contribution months only. **Thinnest coverage (2 files)** | draft; 0 open notice(s) | BLOCKED |
| 18 | IN-TN | LWF v1: State labour welfare fund in contribution months | 2015-01-01 | TN Labour Welfare Fund Act 1972 (stored lead, unverified) | **None** | `StatutoryEngine` (LWF block); LWF return | Calculation and boundary: contribution months only. **Thinnest coverage (2 files)** | draft; 0 open notice(s) | BLOCKED |
| 8 | IN-AP | PT v1: State professional tax by slab | 2013-02-01 | AP Tax on Professions Act 1987 (stored lead, unverified) | **None** | `StatutoryEngine` (PT block, establishment state); PT return | Calculation: state slab per establishment. Boundary: February amount, female exemption. Refusal: legacy-profile state or no registration blocked | draft; 0 open notice(s) | BLOCKED |
| 11 | IN-GJ | PT v1: State professional tax by slab | 2022-04-01 | Gujarat Professions Tax Act 1976 (amended 2022) (stored lead, unverified) | **None** | `StatutoryEngine` (PT block, establishment state); PT return | Calculation: state slab per establishment. Boundary: February amount, female exemption. Refusal: legacy-profile state or no registration blocked | draft; 0 open notice(s) | BLOCKED |
| 6 | IN-KA | PT v1: State professional tax by slab | 2023-04-01 | Karnataka Tax on Professions Act 1976 (amended 2023) (stored lead, unverified) | **None** | `StatutoryEngine` (PT block, establishment state); PT return | Calculation: state slab per establishment. Boundary: February amount, female exemption. Refusal: legacy-profile state or no registration blocked | draft; 0 open notice(s) | BLOCKED |
| 13 | IN-KL | PT v1: State professional tax by slab | 2016-04-01 | Kerala Municipality Act 1994 (half-yearly, monthly equivalen (stored lead, unverified) | **None** | `StatutoryEngine` (PT block, establishment state); PT return | Calculation: state slab per establishment. Boundary: February amount, female exemption. Refusal: legacy-profile state or no registration blocked | draft; 0 open notice(s) | BLOCKED |
| 5 | IN-MH | PT v1: State professional tax by slab | 2023-04-01 | Maharashtra State Tax on Professions Act 1975 (Sch. I, amend (stored lead, unverified) | **None** | `StatutoryEngine` (PT block, establishment state); PT return | Calculation: state slab per establishment. Boundary: February amount, female exemption. Refusal: legacy-profile state or no registration blocked | draft; 0 open notice(s) | BLOCKED |
| 12 | IN-MP | PT v1: State professional tax by slab | 2018-04-01 | MP Vritti Kar Adhiniyam 1995 (stored lead, unverified) | **None** | `StatutoryEngine` (PT block, establishment state); PT return | Calculation: state slab per establishment. Boundary: February amount, female exemption. Refusal: legacy-profile state or no registration blocked | draft; 0 open notice(s) | BLOCKED |
| 7 | IN-TG | PT v1: State professional tax by slab | 2014-06-02 | Telangana Tax on Professions Act 1987 (stored lead, unverified) | **None** | `StatutoryEngine` (PT block, establishment state); PT return | Calculation: state slab per establishment. Boundary: February amount, female exemption. Refusal: legacy-profile state or no registration blocked | draft; 0 open notice(s) | BLOCKED |
| 10 | IN-TN | PT v1: State professional tax by slab | 2018-04-01 | TN Municipal Laws (half-yearly, shown as monthly equivalent) (stored lead, unverified) | **None** | `StatutoryEngine` (PT block, establishment state); PT return | Calculation: state slab per establishment. Boundary: February amount, female exemption. Refusal: legacy-profile state or no registration blocked | draft; 0 open notice(s) | BLOCKED |
| 9 | IN-WB | PT v1: State professional tax by slab | 2013-04-01 | WB State Tax on Professions Act 1979 (stored lead, unverified) | **None** | `StatutoryEngine` (PT block, establishment state); PT return | Calculation: state slab per establishment. Boundary: February amount, female exemption. Refusal: legacy-profile state or no registration blocked | draft; 0 open notice(s) | BLOCKED |
| 1 | AE | SS v1: UAE pension contributions (nationals) | 2023-10-31 | Federal Decree-Law No. 57 of 2023 (stored lead, unverified) | **None** | `StatutoryEngine::applyGeneric` (pension branch) | Calculation: GPSSA on gross. Refusal: applicability switch off (EnterpriseTest) | draft; 0 open notice(s) | BLOCKED |
| 21 | IN | TDS v1: Salary income-tax withholding (projection, regimes) | 2025-04-01 to 2026-03-31 | Finance Act 2025 (stored lead, unverified) | **None** | `TaxComputer` / TDS engine; TDS returns | Calculation: regimes, rebate, chapter VI-A limits, no-PAN rate. Boundary: payment-date cases A–F. Refusal: open questions blocked | draft; 0 open notice(s) | BLOCKED |
| 22 | IN | TDS v2: Salary income-tax withholding (projection, regimes) | 2026-04-01 | Finance Act 2025 rates carried forward pending Finance Act 2 (stored lead, unverified) | **None** | `TaxComputer` / TDS engine; TDS returns | Calculation: regimes, rebate, chapter VI-A limits, no-PAN rate. Boundary: payment-date cases A–F. Refusal: open questions blocked | draft; 1 open notice(s) | BLOCKED |
| 23 | IN | TDS v3: Salary income-tax withholding (projection, regimes) | 2026-04-01 | Income-tax Rules, 2026 (G.S.R. 198(E), Central Board of Dire (stored lead, unverified) | **None** | `TaxComputer` / TDS engine; TDS returns | Calculation: regimes, rebate, chapter VI-A limits, no-PAN rate. Boundary: payment-date cases A–F. Refusal: open questions blocked | review; 1 open notice(s) | BLOCKED |

**Statute-agnostic refusal tests**, which apply to every rule:
- unverified or noticed rules block calculation, finalisation and export (`StatutorySafetyTest`, `ProductionGateTest`,
  `RegulatoryReadinessTest`, `StatutoryUpdatesTest`; mutants G1–G5 killed);
- production always enforces;
- a jurisdiction without rules blocks (`EnterpriseTest`, 11 Oct 2026).

## 3. Gratuity

*Out of date since 29 November 2026: gratuity is implemented, and what is missing is the specialist's view of it as built
(O-12). The text below is what was true on 11 October.*

- **Status (11 October):** not implemented.
  - A stored rule exists (Payment of Gratuity Act 1972, as amended 2018; parameters `rate`, `ceiling`, `minimum_years`,
    all unverified), but no calculation uses it.
  - The exit settlement computes final-period salary, leave encashment, notice recovery and asset recovery, with no
    gratuity line; operators can add only manual lines.
  - A payroll classification labelled "Gratuity provision" is a tenants' component label, not a calculation.
- **Whether it is mandatory for launch is undecided** (owner, with the specialist). The stored rule cites the Payment
  of Gratuity Act 1972; whether and how it applies to the launch customers is for the specialist. Whether HumIQ must
  compute it, or the customer settles it outside HumIQ with a manual settlement line, is a scope and product
  decision. Engineering does not decide it.
- **If required:** the sequence in the owner action register (O-12) applies. The specialist approves a specification
  first, implementation follows it, the specialist verifies, and it stays behind the verified-rules gate. **If
  excluded:** record the decision and tell customers that settlement lines for gratuity are their own figures.

## 4. Conflicts and uncertainty

*2 December 2026: seven are open; the two added are named above.* On 11 October five notices were open (EPF wage-ceiling change and intra-month treatment; EDLI ceiling and admin charge; TDS 2026-27 rule
basis and new-regime rates). Each blocks its rules until the specialist resolves it with a new rule version or a recorded
resolution. Where sources conflict, the rule stays unverified and the responsible specialist is named here.

## 5. Sign-off

Per rule: reviewer, qualification, source document and clause, date, outcome (verified, not applicable with the owner's
approval, or conflict), approval reference. Use the worksheet in `SaaS-11-Statutory-Verification-Evidence-Package.md` §5.
Verify in the product through Compliance → Rules → Verify (a second operator). Never set the status in the database.
