# Website calculators: income tax, PF, statutory bonus and state minimum wages (research, 29 Nov 2026)

Owner, 2026-11-29: "add an income tax calculator and a PF calculator to the website as per latest compliance, add it to the
CMS so the admin can make changes", then "statutory bonus calculator as well, as per latest compliance, state-wise
minimum wage". Research done before building (two research passes, official sources first). Some official hosts refused
automated reads (epfindia.gov.in, incometaxindia.gov.in: 403; egazette.gov.in: certificate failure); where a copy of the
notification was read elsewhere it says so. The calculators read the rule versions in force (TDS v4, EPF v3, BONUS v2);
this note records what was checked against them.

## Income tax, tax year 2026-27 (Income-tax Act, 2025)

| Figure | Pack (TDS v4) | Finding | Source |
| --- | --- | --- | --- |
| New-regime slabs (s.202(1)) nil to ₹4L … 30% above ₹24L | same | Matches; Finance Bill 2026 Memorandum: "There is no change proposed in tax rates" | indiabudget.gov.in/doc/memo.pdf; Budget Speech 1 Feb 2026 |
| Old-regime slabs, 60–79 (₹3L nil), 80+ (₹5L nil) | same | Matches | as above (Finance Act 2026 Part III) |
| Standard deduction ₹75,000 / ₹50,000; rebate ₹60,000 to ₹12L / ₹12,500 to ₹5L | same | Not changed in 2026 (secondary sources; Act text not read) | BusinessToday, CAclubindia |
| Surcharge 10/15/25/37%, new regime capped at 25%, marginal relief; cess 4% | same | Matches | Finance Act 2026 Part III Para F; s.3(16) |
| Employer NPS (s.124, old 80CCD(2)) | old 10%, new 14% | **Partial**: 14% in both regimes where the employer is the Central or a State Government (s.124(1)(a)); 10% other employers (b); 14% under s.202(1) (2) | CAclubindia text of s.124 |
| Home-loan interest, self-occupied (s.22(2)) | not held | ₹2,00,000, old regime only; Finance Act 2026 made it include pre-construction interest | Memorandum p.57 |
| HRA (Rule 279, Income-tax Rules 2026, from 1 Apr 2026) | n/a | 50% of salary in **Delhi, Mumbai, Kolkata, Chennai, Bengaluru, Hyderabad, Pune, Ahmedabad**; 40% elsewhere; least-of formula unchanged | EY alert Mar/Apr 2026; Taxmann |

Website: the calculator reads TDS v4 and adds two website-only figures (CalculatorRules::shape): home-loan interest
₹2,00,000 (old regime) and 14% government-employer NPS. The HRA checkbox names the eight cities.

**For the owner (payroll, not changed here):** (1) payroll's old-regime employer NPS limit is a flat 10% — wrong for
government employers (14%); (2) the investment declaration's HRA toggle (DeclareInvestments, "Delhi, Mumbai, Kolkata
or Chennai") and the formula examples in FormulaVariables still list four cities; from tax year 2026-27 there are eight.

## EPF (Code on Social Security, 2020; EPF / EPS / EDLI Schemes 2026)

| Figure | Pack (EPF v3) | Finding | Source |
| --- | --- | --- | --- |
| Wage ceiling ₹25,000 from 17 Sep 2026 | same | **Confirmed**: S.O. 5109(E), Gazette Extraordinary No. 4918 (CG-DL-E-17092026-276299), s.2(89), "for the purposes of Chapter III" (EPF, EPS, EDLI); supersedes S.O. 2702(E) | gazette scan (copy); PIB 2314111 (23 Sep 2026); EPFO FAQ Q5 |
| EPS 8.33% of wages up to ₹25,000 (max ₹2,083) | same | Matches | PIB 2314111; EPFO FAQ Q13 (₹2,083 EPS, ₹917 EPF, ₹125 EDLI at ₹25,000) |
| EDLI 0.5% to ₹25,000; admin 0.5%, min ₹500 per establishment (₹75 without members) | same | Matches | EPFO FAQ |
| Not an EPS member if PF wages were above the ceiling at first joining | n/a | Confirmed (whole 12% to EPF) | EPFO FAQ Q13 footnote |
| EPS stops at 58 | n/a | Implied by superannuation at 58 in EPS 2026 (early pension from 50, deferral to 60); exact wording not read | SCC Online 5 Jul 2026 |
| Interest rate | n/a | **8.25% for 2025-26** (239th CBT, 2 Mar 2026; MoF concurrence reported 18 Jun 2026) and 8.25% for 2024-25 | newsonair.gov.in; ThePrint (PTI); EPFO FAQ Q47 |

Website: the PF calculator reads EPF v3; interest rate 8.25% is a CMS field (the rate the calculator starts with); an
"EPS member" switch and no EPS from 58.

## Statutory bonus (Code on Wages, 2019, in force 21 Nov 2025)

Confirmed against BONUS v2: 30 days' work and the minimum 8.33% or ₹100 (s.26(1)), maximum 20% (s.26(3)), payment within
8 months (s.39); S.O. 4710(E) (read in the gazette): base ₹7,000 "or the minimum wage fixed by the Central Government,
whichever is higher"; S.O. 4711(E) ₹21,000 eligibility (law-firm reports). Both are central-sphere notifications; for a
state-sphere establishment the state's own notification governs once issued — only Bihar found (30 Oct 2026, S.O. 239 /
241, aggregator only). No national floor wage notified under s.9 yet.

## Minimum wages (MinimumWages::TABLE)

One general monthly rate per state/UT and skill (unskilled, semi-skilled, skilled, highly skilled), all-inclusive (basic +
VDA); daily rates × 26 unless the state notifies a monthly rate. Each row carries its date, employment/zone and source;
"secondary" rows rest on an aggregator and the site tells visitors to check the notification.

- Central sphere (Labour Bureau VDA order 6/1/2026-VDA, 30 Sep 2026, from 1 Oct 2026; construction/maintenance):
  area A 840/933/1024/1111 a day, B 704/794/933/1024, C 565/661/794/933.
- Latest found but old (recheck): Arunachal (2016), Nagaland (2019, revision pending), J&K and Ladakh (2022), Sikkim
  (2022), Rajasthan (2023), Mizoram (2023), Delhi (Apr 2025; a forged Oct 2025 order circulates).
- Job-title schedules mapped to skill levels by us: Kerala, Tamil Nadu, Andhra Pradesh, Puducherry.
- Lakshadweep: not confirmed — left blank (the visitor types it).
- Central area A unskilled (₹21,840) is already above the ₹21,000 bonus eligibility limit.

Full table with URLs: app/Domain/Website/Support/MinimumWages.php. Administrators can replace it on the bonus block
(Website → Pages → Statutory bonus calculator → Minimum wages by state → Set them on this page).
