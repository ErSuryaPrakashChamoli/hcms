# Labour welfare fund (LWF): India, state by state, as of 28 Nov 2026

Researched 2026-11-28 for the PeopleOS payroll engine (`StatutoryEngine` LWF section). The baseline I compared against:
- `database/data/compliance/reports/in.php` → `states.*.lwf` (reviewed 27 Oct 2026)
- `database/data/compliance/in.php` → `LWF` payroll rule versions

**Confidence labels**
- **official**: read in a statute, bill-as-enacted, gazette or board page.
- **secondary**: only payroll-vendor or consultancy pages.
- **conflicting**: the sources disagree on something that changes the deduction.

**Not reachable from here:** lwb.tn.gov.in and labour.tn.gov.in (connection refused), indiacode.nic.in (403), labour.wb.gov.in (TLS certificate mismatch; I did not bypass it). For those I relied on search snippets of the official page, plus the baseline's own reading.

## 0. Key findings for the engine (read first)

1. **Payroll rules exist for only 7 of the 16 paying states.** `in.php` has LWF rules for MH, KA, TG, DL, TN, GJ and HR only. These 9 states are in the reports file but have **no payroll rule**, so payroll deducts nothing there today: **AP, KL, MP, CG, GA, OD, WB, PB, CH**.
2. **Two seeded "active" rules give the wrong amount today.** `ComplianceRules::resolve()` only reads `status = active`.
   - **KA:** v1 (₹20/₹40) is active. v2 (₹50/₹100, from 2025-01-10) is still `proposed`.
   - **HR:** v1 (flat ₹31/₹62 every month) is active. v2–v5 (0.2%, capped) are `proposed`.
   - Unless someone approved them in the database, KA under-deducts and HR deducts a flat ₹31/₹62 instead of 0.2% capped at ₹35 with the employer paying 2×.
3. **No state has a general wage ceiling.** Every wage figure in these Acts excludes *supervisory* staff above a wage, or excludes managerial staff. None excludes all employees above a wage.
   - So `wage_ceiling` should be `null` everywhere.
   - The exclusion belongs on the employee, for example a "managerial/supervisory, LWF-exempt" flag. It should not be a wage test.
   - Maharashtra's old ₹3,000 slab (₹6 vs ₹12) was **abolished** by Mah. Act XXV of 2024.
4. **Two state rules the engine cannot model.**
   - **Kerala has two parallel schemes**: the LWF Act 1975 at ₹45/₹45 half-yearly, and the Shops & Commercial Establishments Workers' Welfare Fund at ₹50/₹50 monthly. The engine holds one LWF rule per state, so choosing between them needs an establishment-type decision.
   - **MP employer floor**: ₹2,500 per establishment per half-year. This is a return-level top-up, not a per-employee line.
5. **Changes in 2025–2026 that are not in the payroll seed yet**
   - MP employer share ₹30 → ₹50, from 30 Jan 2026.
   - Karnataka coverage cut from more than 50 employees to 10 or more, from 7 Jan 2026 (Karnataka Act 05 of 2026). Rates are unchanged.
   - Haryana cap ₹35 from 1 Jan 2026 (already prepared as proposed v5).
   - Punjab ₹10/₹40 is **passed by the Assembly but not shown to be notified**. Keep ₹5/₹20.
6. **Effective dates on the seeded v1 rows are historically wrong.** This matters only for back-dated runs.
   - **MH v1** shows ₹25/₹75 from 2015. Before 18 Mar 2024 the rates were ₹6/₹18 (wages ≤ ₹3,000) and ₹12/₹36 (wages above ₹3,000).
   - **TN v1** shows ₹20/₹40 from 2015. From 23 Jan 2015 to 1 Dec 2022 the rates were ₹10/₹20.
   - **KA v1** shows ₹20/₹40 from 2018. Those rates had been in force since 2015.

## 1. Summary table (all 36 states and UTs)

| Code | State / UT | Payroll LWF? | Employee | Employer | Deduction months | Current amounts from | vs app baseline |
|---|---|---|---|---|---|---|---|
| AN | Andaman & Nicobar | No | — | — | — | — | same |
| AP | Andhra Pradesh | **Yes** | ₹30 /yr | ₹70 /yr | Dec | 2015-04-23 | report same; **payroll rule missing** |
| AR | Arunachal Pradesh | No | — | — | — | — | same |
| AS | Assam | No (only a tea-plantation fund) | — | — | — | — | same |
| BR | Bihar | No | — | — | — | — | same |
| CH | Chandigarh | **Yes** | ₹5 /month | ₹20 /month | every month | 2018-04-10 | report same; **payroll rule missing** |
| CG | Chhattisgarh | **Yes** | ₹15 /half-yr | ₹45 /half-yr | Jun, Dec | not found | report same; **payroll rule missing**; secondary only |
| DH | DNH & Daman-Diu | No in practice | (draft ₹0.50) | (draft ₹1) | — | draft rules 15 Mar 2024 | report says "needs review"; see notes |
| DL | Delhi | **Yes** | ₹0.75 /half-yr | ₹2.25 /half-yr | Jun, Dec | long-standing | same |
| GA | Goa | **Yes** | ₹60 /half-yr | ₹180 /half-yr | Jun, Dec | 2015-08-28 | report same; **payroll rule missing**; Board page shows stale ₹10/₹30 |
| GJ | Gujarat | **Yes** | ₹6 /half-yr | ₹12 /half-yr | Jun, Dec | long-standing | same |
| HR | Haryana | **Yes** | 0.2% of wages, cap ₹35 /month | 2× employee | every month | 2026-01-01 | report same; **active seed = flat ₹31/₹62; v5 still proposed** |
| HP | Himachal Pradesh | No | — | — | — | — | same |
| JK | Jammu & Kashmir | No | — | — | — | — | same |
| JH | Jharkhand | No | — | — | — | — | same |
| KA | Karnataka | **Yes** | ₹50 /yr | ₹100 /yr | Dec | 2025-01-10 | amounts same; **active seed = ₹20/₹40 (v2 proposed)**; **new: coverage 10 or more employees from 2026-01-07** |
| KL | Kerala | **Yes (two schemes)** | ₹45 /half-yr (LWF Act) or ₹50 /month (shops fund) | ₹45 /half-yr or ₹50 /month | Jun, Dec or every month | 2020-01-16 / 2022-09-01 | report same; **payroll rule missing**; regime choice needed |
| LA | Ladakh | No | — | — | — | — | same |
| LD | Lakshadweep | No | — | — | — | — | same |
| MP | Madhya Pradesh | **Yes** | ₹10 /half-yr | ₹50 /half-yr (floor ₹2,500 per establishment) | Jun, Dec | 2026-01-30 | report same; **payroll rule missing** |
| MH | Maharashtra | **Yes** | ₹25 /half-yr | ₹75 /half-yr | Jun, Dec | 2024-03-18 (Board: from Jun 2024 half) | amounts same; **v1 effective date wrong (2015)** |
| MN | Manipur | No | — | — | — | — | same |
| ML | Meghalaya | No | — | — | — | — | same |
| MZ | Mizoram | No | — | — | — | — | same (secondary evidence only) |
| NL | Nagaland | No | — | — | — | — | same |
| OD | Odisha | **Yes** | ₹10 /half-yr (₹20 /yr) | ₹20 /half-yr (₹40 /yr) | Jun, Dec | Rules 2015 | report same; **payroll rule missing** |
| PY | Puducherry | No | — | — | — | — | same |
| PB | Punjab | **Yes** | ₹5 /month | ₹20 /month | every month | Punjab Act 32 of 2014 | report same; **payroll rule missing**; ₹10/₹40 bill pending |
| RJ | Rajasthan | No | — | — | — | — | same |
| SK | Sikkim | No | — | — | — | — | same |
| TN | Tamil Nadu | **Yes** | ₹20 /yr | ₹40 /yr | Dec (rule text conflict: Jun) | 2022-12-02 | amounts same; **v1 effective date wrong (2015)** |
| TG | Telangana | **Yes** | ₹2 /yr | ₹5 /yr | Dec | 2014-06-02 | same |
| TR | Tripura | No | — | — | — | — | same |
| UP | Uttar Pradesh | No (Act exists, no contribution) | — | — | — | — | same |
| UK | Uttarakhand | No | — | — | — | — | same |
| WB | West Bengal | **Yes** | ₹3 /half-yr | ₹30 /half-yr | Jun, Dec | 2024-11-19 (some say 2024-01-01) | report same; **payroll rule missing** |

**Totals:** 16 paying jurisdictions (AP, CH, CG, DL, GA, GJ, HR, KA, KL, MP, MH, OD, PB, TN, TG, WB). The other 20 have no payroll LWF. Assam has a sector-only tea fund. DNH&DD has an Act but no workable payroll contribution.

## 2. Engine-ready blocks, one per paying state

`months` = payroll months in which the deduction is taken. Monthly states use 1–12.

**Maharashtra (MH)**
```php
['state' => 'MH', 'effective_from' => '2024-03-18', 'months' => [6, 12], 'employee_amount' => 25, 'employer_amount' => 75, 'wage_ceiling' => null,
 'source' => 'Maharashtra Labour Welfare Fund Act, 1953 s.6BB(2) as substituted by the Maharashtra Labour Welfare Fund (Amendment) Act, 2024 (Mah. Act XXV of 2024, notified 18-03-2024). Employee ₹25 per six months, employer thrice. Register on 30 June and 31 December. The Board applied the new rate from the June 2024 half.',
 'source_url' => 'https://mls.org.in/assembly-bill/2024/Intro%20Copy/HB%203151%20Bill%20No.%2010%20Eng..pdf',
 'confidence' => 'official']
// Earlier version, for back-dated runs only (2003 – 2024-03-17): a wage slab the engine cannot express.
// Wages ≤ ₹3,000/month: ₹6 / ₹18. Wages > ₹3,000: ₹12 / ₹36.
// Exclusions in s.2(2): (i) employed mainly in a managerial capacity; (ii) supervisory staff drawing more than ₹3,500/month,
// or doing mainly managerial functions; (iii) apprentices. These are employee flags, not a wage ceiling.
// The new s.6BB(2)(a) proviso lets the Government raise the employee rate once every 3 years, by up to 30%.
// The earliest such raise is about 2027.
```

**Karnataka (KA)**
```php
['state' => 'KA', 'effective_from' => '2025-01-10', 'months' => [12], 'employee_amount' => 50, 'employer_amount' => 100, 'wage_ceiling' => null,
 'source' => 'Karnataka Labour Welfare Fund Act, 1965 s.7A(2) as amended by Karnataka Act 05 of 2025 (in force 10-01-2025). ₹50 / ₹100 / State ₹50 for every employee on the register on 31 December. Deducted from December wages only (s.7A(4) proviso). Paid by 15 January.',
 'source_url' => 'https://prsindia.org/files/bills_acts/bills_states/karnataka/2025/Bill68of2025KA.pdf',
 'confidence' => 'official']
// LA Bill 68 of 2025 (Govt Press, Belagavi, 08-12-2025) reproduces s.7A(2) as amended (₹50/₹100/₹50).
// Enacted as the Karnataka LWF (Amendment) Act, 2025 (cited as Karnataka Act 05 of 2026), in force 07-01-2026:
//   s.2(4)(iii): coverage changes from establishments employing more than 50 persons to 10 or more persons.
//   s.7A(3): online payment allowed.
//   Rates unchanged. First affected year: calendar 2026 (deducted Dec 2026, paid by 15 Jan 2027).
// Engine: this is a coverage flag on the establishment profile. The rule amounts are unchanged.
// Seed v2 has this rule but it is still status 'proposed'.
```

**Telangana (TG)**
```php
['state' => 'TG', 'effective_from' => '2014-06-02', 'months' => [12], 'employee_amount' => 2, 'employer_amount' => 5, 'wage_ceiling' => null,
 'source' => 'A.P. Labour Welfare Fund Act, 1987 s.10(1) as adapted to Telangana (G.O.Ms. No. 6, 01-02-2016, deemed from 02-06-2014). Annual, employees on the register on 31 December. Paid by 31 January with Form F. No State share.',
 'source_url' => 'https://calcguru.in/labour-welfare-fund-telangana/',
 'confidence' => 'secondary']
// No 2025–26 amendment found. Exclusions: managerial staff, supervisors above ₹1,600/month, apprentices and part-timers.
// Some vendors show ₹10/₹20 half-yearly; no basis found for that.
```

**Andhra Pradesh (AP)**
```php
['state' => 'AP', 'effective_from' => '2015-04-23', 'months' => [12], 'employee_amount' => 30, 'employer_amount' => 70, 'wage_ceiling' => null,
 'source' => 'A.P. Labour Welfare Fund Act, 1987 s.10(1) as amended by A.P. Act 7 of 2015 (₹2→₹30 and ₹5→₹70; commenced by G.O.Ms. No. 7 of 22-04-2015). Annual, employees on the register on 31 December. Paid by 31 January with Form F.',
 'source_url' => 'https://www.legitquest.com/act/andhra-pradesh-labour-welfare-fund-amendment-act-2015/52A7',
 'confidence' => 'official']
// Act text: ₹30/₹70. Commencement date 23-04-2015 is from a secondary source (calcguru), not seen in the gazette.
// The 2015 Act also omitted the supervisory-wage limb, so only managerial staff, apprentices and part-timers are excluded.
// Acts 3 and 27 of 2022 changed the Board's structure and penalties, not the amounts.
// A proviso allows revision by notification; none found.
```

**Tamil Nadu (TN)**
```php
['state' => 'TN', 'effective_from' => '2022-12-02', 'months' => [12], 'employee_amount' => 20, 'employer_amount' => 40, 'wage_ceiling' => null,
 'source' => 'TN Labour Welfare Fund Act, 1972 s.15(1) as substituted by TN Act of 2021 (ceilings ₹50 / ₹100 / ₹50). TN LWF Rules, 1973 r.11-A as amended by G.O.(Ms) No. 161, Labour Welfare & Skill Development (G2), 02-12-2022: ₹20 / ₹40 / Govt ₹20 per year.',
 'source_url' => 'https://www.lwb.tn.gov.in/about.php',
 'confidence' => 'conflicting']
// Amounts are settled. The Board's rate table shows "2022 onwards | Rs.20 | Rs.40 | Rs.20 | No.161 / 02.12.2022".
// The ₹50/₹100 figures are only the statutory CEILINGS from the 2021 amendment. They are NOT the rate.
// Previous rate: ₹10/₹20 (G.O.Ms.16, published 23-01-2015) until 01-12-2022.
//
// TIMING CONFLICT
//   Indian Kanoon's copy of r.12(1): June wages, register on 30 June, pay before 31 July.
//   India Code's copy shows r.12 amended: register on 31 December, pay by 31 January.
//   The Board's practice matches the January version. Examples: its 2022 press release on 2021 dues;
//   the notice "pay 2025 contribution by 31 January 2026"; the LWMIS guideline.
//   Recommendation: keep [12], flagged.
// Exclusions: managerial staff; supervisors above ₹15,000/month (TN Act 8 of 2018); apprentices and part-timers.
```

**Delhi (DL)**
```php
['state' => 'DL', 'effective_from' => '2015-01-01', 'months' => [6, 12], 'employee_amount' => 0.75, 'employer_amount' => 2.25, 'wage_ceiling' => null,
 'source' => 'Bombay Labour Welfare Fund Act, 1953 s.6BB as extended to Delhi; Delhi LWF Rules, 1997. Employee ₹0.75 and employer ₹2.25 per six months (Govt ₹1.50). Register on 30 June and 31 December. Paid before 15 July and 15 January.',
 'source_url' => 'https://dlwb.delhi.gov.in/dlwb/constitution-labour-welfare-fund-national-capital-territory-delhi-notification-ii',
 'confidence' => 'official']
// DLWB page (last updated 18-11-2026) shows no revision. The rate is long-standing, so the effective date is immaterial.
```

**Gujarat (GJ)**
```php
['state' => 'GJ', 'effective_from' => '2015-01-01', 'months' => [6, 12], 'employee_amount' => 6, 'employer_amount' => 12, 'wage_ceiling' => null,
 'source' => 'Bombay Labour Welfare Fund Act, 1953 s.6-B as amended in Gujarat; LWF (Gujarat) Rules, 1962 (Form A-1). Register on 30 June and 31 December. Paid before 15 July and 15 January.',
 'source_url' => 'https://glwb.gujarat.gov.in/images/glwb/pdf/Bombay-labour-welfare-fund-act-1953.pdf',
 'confidence' => 'official']
// I could not re-read the Act PDF here (it is a scan). The baseline marks it as official primary.
// Vendors agree on ₹6/₹12 and show no 2025–26 change.
// Exclusion: supervisory staff above ₹3,500/month (secondary). One vendor's "₹15,000 limit" is unsupported.
```

**Haryana (HR)**
```php
['state' => 'HR', 'effective_from' => '2026-01-01', 'months' => [1,2,3,4,5,6,7,8,9,10,11,12], 'employee_rate' => 0.002, 'employee_cap' => 35, 'employer_multiplier' => 2, 'wage_ceiling' => null,
 'source' => 'Punjab LWF Act, 1965 (Haryana) s.9A(1)–(2) (Haryana Acts 18 of 2019, 16 of 2021). HLWB notification of 08-05-2026 (HLWB/REV/2026/3436): 0.2% of salary, limit ₹35, from 01-01-2026. Employer pays twice. Paid yearly, before 31 December.',
 'source_url' => 'https://hrylabour.gov.in/content/cms/MTU',
 'confidence' => 'official']
// The HLWB table shows rows for Jan 2025 (₹34) and Jan 2026 (₹35), and none after.
// The cap is revised each January, so expect a 2027 row.
// Seed v5 has exactly this rule but it is 'proposed'. The active v1 is a flat ₹31/₹62.
```

**Punjab (PB)**
```php
['state' => 'PB', 'effective_from' => '2015-01-01' /* PLACEHOLDER: commencement of Punjab Act 32 of 2014 not verified */, 'months' => [1,2,3,4,5,6,7,8,9,10,11,12], 'employee_amount' => 5, 'employer_amount' => 20, 'wage_ceiling' => null,
 'source' => 'Punjab Labour Welfare Fund Act, 1965 s.9-A(1) as amended by Punjab Act 32 of 2014: ₹5 / ₹20 per month. Paid half-yearly by 15 October (April–September) and 15 April (October–March).',
 'source_url' => 'https://prsindia.org/files/bills_acts/bills_states/punjab/2025/Bill15of205PB.pdf',
 'confidence' => 'conflicting']
// PENDING: Punjab LWF (Amendment) Bill, 2025 (Bill 15-PLA-2025). Cabinet 21-06-2025; passed by the Vidhan Sabha on 10/11-07-2025.
//   Clause 7: s.9-A(1) "five rupees" → "ten rupees" and "twenty rupees" → "forty rupees".
//   Same April–September / October–March return.
//   Also redefines "employee" and "establishment" (shops with 20+ employees, motor transport with 10+).
//   Commencement is "on publication in the Official Gazette" after assent.
//   No assent or gazette publication found as of 28-11-2026. Current 2026 vendor pages still show ₹5/₹20.
// Suggest a 'proposed' v2: ₹10 / ₹40, effective_from = gazette date once it is found.
```

**Chandigarh (CH)**
```php
['state' => 'CH', 'effective_from' => '2018-04-10', 'months' => [1,2,3,4,5,6,7,8,9,10,11,12], 'employee_amount' => 5, 'employer_amount' => 20, 'wage_ceiling' => null,
 'source' => 'Punjab Labour Welfare Fund Act, 1965 as extended to Chandigarh (s.87 Punjab Reorganisation Act). MHA G.S.R. 353(E), 10-04-2018, extends Punjab Act 32 of 2014: ₹5 / ₹20 per month. Paid by 15 October and 15 April.',
 'source_url' => 'https://calcguru.in/?p=8420',
 'confidence' => 'secondary']
// A Punjab amendment reaches Chandigarh only through a separate MHA extension notification.
// So the Punjab 2025 bill would NOT change Chandigarh automatically.
// Earlier rates: ₹2/₹4 (G.S.R. 885(E), 10-12-2012) and ₹1/₹2 (G.S.R. 364(E), 28-05-2009).
```

**Madhya Pradesh (MP)**
```php
['state' => 'MP', 'effective_from' => '2026-01-30', 'months' => [6, 12], 'employee_amount' => 10, 'employer_amount' => 50, 'wage_ceiling' => null,
 'source' => 'M.P. Shram Kalyan Nidhi Adhiniyam, 1982 s.9; notification F. LAB-8-0003-2025-Sec-1-XVI (LAB), Labour Dept, 28-01-2026, MP Rajpatra Part 1 p.530, 30-01-2026. Employee ₹10 and employer ₹50 per half-year; employer at least ₹2,500 per half-year. Register on 30 June and 31 December. Paid before 15 July and 15 January.',
 'source_url' => 'https://calcguru.in/labour-welfare-fund-madhya-pradesh/',
 'confidence' => 'secondary']
// The notification details come from a secondary page that read a photo of the Rajpatra.
// United Consultancy agrees on "effective January 2026; first due 15-07-2026".
// Earlier rate: ₹10 / ₹30, with a ₹1,500 floor. The MP Board's employer-guidelines page still shows ₹30/₹1,500.
// The ₹2,500 floor applies to the establishment's half-year total. Below 50 employees, top up in the return, not per employee.
// Exclusion: supervisors above ₹1,600 (Act) per calcguru; Keka says above ₹10,000. Unresolved.
```

**Chhattisgarh (CG)**
```php
['state' => 'CG', 'effective_from' => '2015-01-01' /* PLACEHOLDER: notification not found */, 'months' => [6, 12], 'employee_amount' => 15, 'employer_amount' => 45, 'wage_ceiling' => null,
 'source' => 'Chhattisgarh Shram Kalyan Nidhi Adhiniyam, 1982 s.9 (rates revisable by notification under s.9(9)); Rules 1984. Employee ₹15 and employer ₹45 per half-year. Register on 30 June and 31 December. Paid before 15 July and 15 January.',
 'source_url' => 'https://www.simpliance.in/labour-welfare-fund-detail/chhattisgarh',
 'confidence' => 'secondary']
// The Board's page (shramevjayate.cg.gov.in) publishes no rate table. All vendors agree on ₹15/₹45.
// Exclusion: supervisors above ₹10,000 (Simpliance) or ₹1,600 (Keka).
```

**Goa (GA)**
```php
['state' => 'GA', 'effective_from' => '2015-08-28', 'months' => [6, 12], 'employee_amount' => 60, 'employer_amount' => 180, 'wage_ceiling' => null,
 'source' => 'Goa Labour Welfare Fund Act, 1986 s.14(1) as substituted by the Goa LWF (Amendment) Act, 2015 (Bill 14 of 2015; Official Gazette Series I No. 22, 28-08-2015; "come into force at once"): ₹120 / ₹360 / Govt ₹240 per YEAR, paid in two halves. Goa LWF Rules, 1990 r.4: statement for registers on 30 June / 31 December, due 31 July / 31 January.',
 'source_url' => 'https://www.goavidhansabha.gov.in/uploads/bills/1154_field_BILLNO14OF2015-AI.pdf',
 'confidence' => 'official']
// CONFLICT TO NOTE: the Goa Labour Department's Board page (last updated 27-11-2026) still shows ₹10 / ₹30 per half-year.
//   That appears stale: the statute was raised in 2015, and later amendments (2022 compounding, 2024 Board) do not touch s.14.
// Exclusion: supervisors above ₹1,600; managerial staff.
// The Act number "9 of 2015" in the baseline is unverified. Act No. 09 is the 2022 amendment.
```

**Odisha (OD)**
```php
['state' => 'OD', 'effective_from' => '2015-01-01' /* PLACEHOLDER: Odisha LWF Rules 2015 gazette date not verified */, 'months' => [6, 12], 'employee_amount' => 10, 'employer_amount' => 20, 'wage_ceiling' => null,
 'source' => 'Odisha Labour Welfare Fund Act, 1996 (Odisha Act 14 of 2005) s.10; Odisha LWF Rules, 2015 r.6(1) (₹20 employee and ₹40 employer per YEAR); r.6(2): paid before 15 January and 15 July for registers on 31 December and 30 June, with Form F.',
 'source_url' => 'https://pareshram-labour.odisha.gov.in/sites/default/files/2023-05/EoDB-OLWF%20Act.pdf',
 'confidence' => 'conflicting']
// Settled: the annual amounts (₹20/₹40), confirmed by an Odisha I&PR release of 23-06-2025.
// Not settled: the half-yearly split into ₹10/₹20 is an inference from the two payment dates. No Board circular confirms it.
//   Some vendors deduct ₹20/₹40 each half.
//   Alternative if the Board says so: months [12] with ₹20/₹40.
// No wage ceiling. Supervisory test is functional only.
```

**West Bengal (WB)**
```php
['state' => 'WB', 'effective_from' => '2024-11-19', 'months' => [6, 12], 'employee_amount' => 3, 'employer_amount' => 30, 'wage_ceiling' => null,
 'source' => 'West Bengal Labour Welfare Fund Act, 1974 s.9(2) (amounts by notification since 2017); notification No. Labr/576641/2024/LC-LW/MW dated 19-11-2024: employer ₹15 → ₹30 per half-year, employee ₹3. s.9(4) proviso: employee share only from June and December wages. Paid before 15 July and 15 January.',
 'source_url' => 'https://www.labour.wb.gov.in/sites/default/files/upload/notice/Labr-576641%20Dated-19-11-2024.pdf',
 'confidence' => 'conflicting']
// Amounts: the baseline read the notification (official). Deloitte's alert ("₹15 → ₹30") agrees.
// Effective date: several vendors say from 01-01-2024; the notification is dated 19-11-2024 (Deloitte: Dec 2024).
//   So the June 2024 half is uncertain. From Dec 2024 onward ₹3/₹30 is safe.
// The 2023 amendment (₹10,000 supervisory limit, e-payment) has no commencement notification; the ₹1,600 limit still applies.
```

**Kerala (KL)**: two schemes; an establishment-type decision is needed.
```php
// (a) Kerala Labour Welfare Fund Act, 1975: factories, plantations, motor transport and other covered establishments.
['state' => 'KL', 'effective_from' => '2020-01-16', 'months' => [6, 12], 'employee_amount' => 45, 'employer_amount' => 45, 'wage_ceiling' => null,
 'source' => 'Kerala Labour Welfare Fund Act, 1975 s.15(1) as amended by the Kerala LWF (Amendment) Act, 2021 (Bill 70 of 2021, deemed in force 16-01-2020; replaces Ordinances 8 & 11 of 2020 and 120 of 2021): ₹4 → ₹45 employee and ₹8 → ₹45 employer per half-year. Paid before 15 July and 15 January.',
 'source_url' => 'https://prsindia.org/files/bills_acts/bills_states/kerala/2021/Bill%20no.%2070%20of%202021_Kerala.pdf',
 'confidence' => 'official']
// (b) Kerala Shops & Commercial Establishments Workers' Welfare Fund Act, 2006: shops and commercial establishments (typical offices and IT).
['state' => 'KL', 'effective_from' => '2022-09-01', 'months' => [1,2,3,4,5,6,7,8,9,10,11,12], 'employee_amount' => 50, 'employer_amount' => 50, 'wage_ceiling' => null,
 'source' => 'GO(P) No. 41/2022/LBR dated 19-05-2022: contribution ₹20 → ₹50 each, from 01-09-2022. Remitted monthly.',
 'source_url' => 'https://sgcservicesblog.com/notification-for-enhancement-of-contribution-to-kerala-s-e-workers-welfare-fund-sgc-services/',
 'confidence' => 'secondary']
// The Kerala LWF Board's own pages still show the pre-2020 ₹4/₹8 (stale).
// Vendors (Keka, hrengage) show ₹50/₹50 monthly for shops and ₹45/₹45 half-yearly for others.
// Recommendation: a per-establishment LWF scheme choice. If only one rule is allowed, (b) fits most office clients.
```

## 3. Jurisdictions with no payroll LWF: evidence

- **UP**: The U.P. Labour Welfare Fund Act, 1965 exists, but it has no employee or employer contribution. The fund is fed by fines and unpaid accumulations.
  - The 2024 amendment (Bill 70 of 2024; U.P. Act 23 of 2024) only adds "semi-skilled", lifts the s.2(2) wage limit from ₹400 to ₹24,000, and adds Assistant Commissioners. It adds no contribution.
  - **UK (Uttarakhand)** inherited the UP Act and rules, so it has no contribution either.
- **DH (DNH & Daman-Diu)**: "The DNH and DD Labour Welfare Fund Act, 1986 (Act 4 of 1987)" was republished in the UT gazette in 2022.
  - Draft DNH&DD LWF Rules, 2024 (Notification LE/LI/DM/W.F./398/2024/870, 15-03-2024), Form A: employee ₹0.50 and employer ₹1 per half-year, only for employees "drawing salary up to ₹1,600 per month". Registers on 30 June / 31 December, statement by 31 July / 31 January.
  - No final rules were found.
  - Because of the ₹1,600 salary limit, almost no one qualifies, and the amounts are negligible.
  - Recommendation: keep `applies = false`, with a note. Revisit if final rules raise the amounts.
  - Goa's 2015 amendment (₹120/₹360) applies to Goa only; it deleted "Daman and Diu" from the Act.
- **MZ (Mizoram)**: No LWF Act found. labourcodes360 says it is not implemented. The evidence is secondary and thin, but consistent with no vendor listing Mizoram.
- **RJ, SK, ML, PY**: The labour departments' own lists of Acts they enforce contain no LWF Act (baseline, official lists).
- **AS (Assam)**: Only a tea-plantation employees' welfare fund, which is sector-specific. No general LWF.
- **AN, AR, BR, HP, JK, JH, LA, LD, MN, NL, TR**: No general LWF Act found (PRS index; vendor lists of the 16 paying states). This is evidence of absence, not proof.

## 4. Other notes

- **Labour Codes**: The four Labour Codes took effect on 21-11-2025. State LWF Acts are state laws and are not among the laws the Code on Social Security subsumed. They continue alongside it.
- **Supervisory / managerial exclusions by state** (employee-level flag, not `wage_ceiling`):

  | State | Exclusion | Basis |
  |---|---|---|
  | MH | supervisory > ₹3,500 | Act s.2(2) |
  | GJ | supervisory > ₹3,500 | secondary |
  | DL | supervisory > ₹2,500 | Keka, unverified |
  | GA | supervisory > ₹1,600 | |
  | TG | supervisory > ₹1,600 | |
  | WB | supervisory > ₹1,600 | |
  | MP | supervisory > ₹1,600 vs ₹10,000 | conflicting |
  | CG | supervisory > ₹10,000 vs ₹1,600 | conflicting |
  | TN | supervisory > ₹15,000 | |
  | AP | managerial only | |
  | OD | functional test only | |
  | KA, HR, PB, CH, KL | no wage-based exclusion found | |

- **Mid-year joiners and leavers**: Half-yearly and annual states charge whoever is "on the register" on 30 June / 31 December. The engine approximates this by deducting in the June and December runs when LWF wages are above 0, which is acceptable.
- **Haryana**: 0.2% is applied to the month's salary, capped. The employer pays 2× the actual employee amount, which is what the engine does.

## 5. Sources (publisher, date; type)

**Official**
- Maharashtra LA Bill X of 2024 (Maharashtra Legislature Secretariat, signed 29-02-2024): https://mls.org.in/assembly-bill/2024/Intro%20Copy/HB%203151%20Bill%20No.%2010%20Eng..pdf
- PRS India, Maharashtra LWF (Amendment) Bill 2024 page: https://prsindia.org/bills/states/he-maharashtra-labour-welfare-fund-amendment-bill-2024
- Maharashtra LWF Act s.2(2) transcription (lawgist.in, n.d.; secondary copy of statute): https://lawgist.in/states/maharashtra/maharashtra-labour-welfare-fund-act-1953/2
- Karnataka LA Bill 68 of 2025 (Govt Press, Belagavi, 08-12-2025), via PRS: https://prsindia.org/files/bills_acts/bills_states/karnataka/2025/Bill68of2025KA.pdf
- KLWB press note 05-12-2025 with gazette of Karnataka Act 05 of 2025 (cited by the app baseline; not re-fetched): https://klwb.karnataka.gov.in/uploads/Contribution%202025%20Press%20Note%20&%20Gazette%20Copy_1765191206.pdf
- Tamil Nadu LA Bill 28 of 2021 (TN Gazette Extraordinary, 06-09-2021), via PRS: https://prsindia.org/files/bills_acts/bills_states/tamil-nadu/2021/BILL%20No.%2028%20of%202021%20TN.pdf
- TN Labour Welfare Board, About page (rate table, G.O. 161/02.12.2022; seen via search snippet, site refused connection): https://www.lwb.tn.gov.in/about.php
- TN LWF Rules 1973 (Indian Kanoon copy, unverified print): https://indiankanoon.org/doc/62748304/
- Punjab Bill 15-PLA-2025 (Punjab Govt Gazette Extraordinary, 10-07-2025), via PRS: https://prsindia.org/files/bills_acts/bills_states/punjab/2025/Bill15of205PB.pdf
- Kerala Bill 70 of 2021 (Kerala Legislature Secretariat, 2021), via PRS: https://prsindia.org/files/bills_acts/bills_states/kerala/2021/Bill%20no.%2070%20of%202021_Kerala.pdf
- Kerala LWF Board contribution page (stale ₹4/₹8): https://labourwelfarefund.in/index.php/Controller/contribution
- A.P. LWF (Amendment) Act 2015 (Act 7 of 2015), transcription: https://www.legitquest.com/act/andhra-pradesh-labour-welfare-fund-amendment-act-2015/52A7 ; PRS copy: https://prsindia.org/files/bills_acts/acts_states/andhra-pradesh/2015/2015AP10.pdf
- Goa LWF (Amendment) Bill 14 of 2015 (Goa Legislative Assembly): https://www.goavidhansabha.gov.in/uploads/bills/1154_field_BILLNO14OF2015-AI.pdf
- Goa LWF (Amendment) Bills 25 of 2022 and 3 of 2024 (PRS): https://prsindia.org/files/bills_acts/bills_states/goa/2022/Bill%20No.%2025%20of%202022%20GOA.pdf ; https://prsindia.org/files/bills_acts/bills_states/goa/2024/BillNo3of2024Goa.pdf
- Goa Labour Dept, About Labour Welfare Board (last updated 27-11-2026; shows ₹10/₹30): https://labour.goa.gov.in/?p=2773 ; notifications list: https://labour.goa.gov.in/notifications-wb/
- Delhi Labour Welfare Board notification page (last updated 18-11-2026): https://dlwb.delhi.gov.in/dlwb/constitution-labour-welfare-fund-national-capital-territory-delhi-notification-ii
- Haryana Labour Welfare Board, rate table (Jan 2025 ₹34, Jan 2026 ₹35): https://hrylabour.gov.in/content/cms/MTU
- Odisha Labour & ESI Dept, EoDB OLWF procedure (May 2023): https://pareshram-labour.odisha.gov.in/sites/default/files/2023-05/EoDB-OLWF%20Act.pdf
- Odisha I&PR news release (23-06-2025): https://inpr.odisha.gov.in/sites/default/files/2025-06/News-Labour%20ESI_23062025EEEE.pdf
- West Bengal Labour Dept notification Labr/576641/2024, 19-11-2024 (not fetched: TLS error; amounts per baseline): https://www.labour.wb.gov.in/sites/default/files/upload/notice/Labr-576641%20Dated-19-11-2024.pdf
- Chhattisgarh Labour Welfare Board page (no rates published): https://shramevjayate.cg.gov.in/shramik/About/Organization/Lwb/
- DNH&DD Gazette Extraordinary No. 24, 15-03-2024, draft LWF Rules 2024: https://cdnbbsr.s3waas.gov.in/s371e09b16e21f7b6919bbfc43f6a5b2f0/uploads/2024/03/20240318315567059.pdf
- U.P. LWF (Amendment) Bill 2024 (Bill 70 of 2024), via PRS: https://prsindia.org/files/bills_acts/bills_states/uttar-pradesh/2024/Bill70of2024UP.pdf

**Secondary**
- TaxGuru, "Labour Welfare Fund in 2026 Payroll…" (Mannu Matta, 15-11-2026): https://taxguru.in/corporate-law/labour-welfare-fund-2026-payroll-months-amounts-change-state.html
- Gupta Consultants, MLWB public notice summary (06-06-2024): https://www.guptaconsultants.com/maharashtra-revision-in-rates-of-employee-from-rs-12-to-rs-25-and-employer-contribution-from-rs-36-to-rs-75-from-june-2024-under-maharashtra-lwf-act/
- K S & K, Karnataka LWF coverage (2026): https://ksandk.com/newsletter/karnataka-labour-welfare-fund-coverage/
- Lexplosion, Karnataka LWF (Amendment) Act 2025 (2026): https://lexplosion.in/karnataka-government-notifies-the-karnataka-labour-welfare-fund-amendment-act-2025/
- CalcGuru state pages (all "current as of Aug 2026"):
  - TN: https://calcguru.in/labour-welfare-fund-tamil-nadu/
  - TG: https://calcguru.in/labour-welfare-fund-telangana/
  - AP: https://calcguru.in/?p=8408
  - GA: https://calcguru.in/?p=8394
  - MP: https://calcguru.in/labour-welfare-fund-madhya-pradesh/
  - CH: https://calcguru.in/?p=8420
  - OD: https://calcguru.in/?p=8424
  - WB: https://calcguru.in/?p=8416
- VelHR, TN LWF (checked 17-11-2026): https://www.velhr.com/labour-welfare-fund-tamil-nadu/
- Praans Consultech, TN notice "pay 2025 contribution by 31-01-2026" (11-11-2025): https://www.praansconsultech.com/gazette-details/notification-to-pay-the-labour-welfare-fund-contribution-for-the-year-2025-by-31-january-2026
- Babushahi, Punjab Cabinet approves doubling (June 2025): https://www.babushahi.com/full-news.php?id=206288 ; Assembly passes (July 2025): https://www.babushahi.com/full-news.php?id=207344
- hrengage.ai:
  - Punjab (28-11-2026): https://hrengage.ai/compliance/lwf/punjab
  - Kerala (28-11-2026): https://hrengage.ai/compliance/lwf/kerala
- SGC Services, Kerala S&E fund GO(P) 41/2022/LBR (2022): https://sgcservicesblog.com/notification-for-enhancement-of-contribution-to-kerala-s-e-workers-welfare-fund-sgc-services/
- United Consultancy, MP revision effective Jan 2026 (2026): https://unitedconsultancy.com/revision-in-mp-labour-welfare-fund-contribution-effective-january-2026/
- SCC Online blog, Haryana LWF revised (11-05-2026): https://www.scconline.com/blog/post/2026/05/11/haryana-labour-welfare-fund-contribution-revised-2026/
- Simpliance, Chhattisgarh LWF: https://www.simpliance.in/labour-welfare-fund-detail/chhattisgarh
- Zimyo, WB revision (claims from 01-01-2024): https://zimyo.com/resources/insights/revised-contribution-rates-for-labour-welfare-fund-lwf-in-west-bengal ; greytHR WB slabs: https://greythr.freshdesk.com/support/solutions/articles/1060000106401-what-are-the-new-lwf-slabs-for-west-bengal-
- Keka, LWF glossary state table (2026): https://www.keka.com/glossary/labour-welfare-fund-lwf
- labourcodes360, Mizoram (2026): https://labourcodes360.com/lwf-rates/mizoram
