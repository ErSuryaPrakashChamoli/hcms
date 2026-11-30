# Indian professional tax (PT) on salaried employees: state-by-state, as of 28 Nov 2026

Researched 28 Nov 2026 for the PeopleOS payroll engine. No repository file was edited.

Baselines compared:
- `database/data/compliance/reports/in.php`, the `states.*.pt` entries, reviewed 27 Oct 2026.
- `database/data/compliance/in.php`, the PT rule versions. MH, KA, TG, AP, GJ, MP and TN are at v1. WB is at v1, plus v2 from 1 Oct 2026 with status `proposed`. KL is at v1, plus v2 from 1 Oct 2024 with status `proposed`.

Confidence labels:
- **official**: I or the baseline read the text on a government host, or a verbatim copy of the government text.
- **secondary**: payroll-vendor or compliance-site tables only.
- **conflicting**: the sources disagree on substance.

Slab convention, as `StatutoryEngine::slab()` reads it: `[upper bound inclusive (null = no upper), amount]`. Where the law says "less than X", I give the bound as X − 0.01.

---

## 1. Summary table (36 states and UTs)

"Changed vs baseline" means a change in the **law or evidence** since the 27 Oct 2026 review. Places where the **app's rule data** differs from the law are listed separately in §3.

| Code | State / UT | PT levied on salary (Nov 2026)? | Frequency (law) | Current schedule effective from | Changed vs 27 Oct baseline? |
|---|---|---|---|---|---|
| AN | Andaman & Nicobar Is. | No | — | — | No |
| AP | Andhra Pradesh | **Yes** | Monthly | Feb 2013 (G.O.Ms.No.82, 04-02-2013) | No |
| AR | Arunachal Pradesh | No | — | — | No |
| AS | Assam | **Yes** | Monthly | **2 Apr 2025** (eCF No.169350/124) | No (now read in the official gazette) |
| BR | Bihar | **Yes** | **Annual**: deducted from the September salary; late or increased liability from the February salary | 2011 Act Schedule | No |
| CH | Chandigarh | No | — | — | No |
| CG | Chhattisgarh | No: everyone exempt since 1 Apr 2011 (the Act still exists) | — | 2011-04-01 (exemption) | No |
| DH | Dadra & Nagar Haveli and Daman & Diu | No | — | — | No |
| DL | Delhi | No | — | — | No |
| GA | Goa | No | — | — | No |
| GJ | Gujarat | **Yes** | Monthly | 1 Apr 2022 | No |
| HR | Haryana | No | — | — | No |
| HP | Himachal Pradesh | No | — | — | No |
| JK | Jammu & Kashmir | No in practice: the 2005 Act is on the statute book, but no schedule or collection was found | — | — | No |
| JH | Jharkhand | **Yes** | **Annual** slabs; deposit quarterly | 2011 Act (gazetted Feb 2012) | No |
| KA | Karnataka | **Yes** | Monthly (₹300 in February) | 1 Apr 2025 (Feb ₹300); ₹25,000 threshold since 1 Apr 2023 | No |
| KL | Kerala | **Yes** (collected by the local body) | **Half-yearly** (Apr–Sep, Oct–Mar) | 1 Oct 2024 | No |
| LA | Ladakh | No | — | — | No |
| LD | Lakshadweep | No | — | — | No |
| MP | Madhya Pradesh | **Yes** | Annual bands, deducted monthly; 12th-month top-up | 1 Apr 2018 | No |
| MH | Maharashtra | **Yes** | Monthly (₹300 in February) | 1 Apr 2023 (women ₹25,000) | No (due-date rule change of 28 Feb 2026 only) |
| MN | Manipur | **Yes** | **Annual** slabs, equal monthly instalments | 31 Aug 2012 (8th Amendment) | No |
| ML | Meghalaya | **Yes** (schedule uncertain) | Annual gross-income bands, deducted monthly | 2022 amendment (Act 15 of 2022); notified schedule not found | No (still conflicting) |
| MZ | Mizoram | **Yes** | Monthly | 11 Jul 2024 | No |
| NL | Nagaland | **Yes** | Monthly | 4th Amendment 2012 (gazetted 9 Jan 2013) | No |
| OD | Odisha | **No**: repealed from **1 Apr 2026** | — | Repeal deemed from 2026-04-01 | **Yes**: the Ordinance is now replaced by the **Repeal Act, 2026** (assent 15 Oct 2026, gazette 23 Oct 2026) |
| PY | Puducherry | **Yes** (collected by the local body) | **Half-yearly** | 17 May 2017 (minimum rates) | No |
| PB | Punjab | **Yes**: State Development Tax ₹200 a month in place of PT, only if income is above the IT exemption limit | Monthly (₹2,200 annual lump-sum option since 2025) | 2018; amended 2025 | No |
| RJ | Rajasthan | No | — | — | No |
| SK | Sikkim | **Yes** | Monthly | 2006 Act | No |
| TN | Tamil Nadu | **Yes** (collected by the local body) | **Half-yearly**, deducted from the August and January pay bills | 1 Oct 2024 (Greater Chennai Corporation) | No (the law is unchanged, but the **app's rule is stale**, see §3) |
| TG | Telangana | **Yes** | Monthly | 2014-06-02 (state formation; 2013 slabs) | No |
| TR | Tripura | **Yes** | Monthly deduction | 25 Jul 2018 | No |
| UP | Uttar Pradesh | No | — | — | No |
| UK | Uttarakhand | No | — | — | No |
| WB | West Bengal | **Yes** | Monthly | **1 Oct 2026** | Partly: the final notification **1607-F.T. of 16 Sep 2026** is now reported by several secondary sources with the same slabs as the official draft |

That makes **20 levying** and **16 not levying**:
- Levying: AP, AS, BR, GJ, JH, KA, KL, MP, MH, MN, ML, MZ, NL, PB (as State Development Tax), PY, SK, TN, TG, TR, WB.
- Not levying: AN, AR, CH, CG, DH, DL, GA, HR, HP, JK, LA, LD, OD, RJ, UP, UK.

---

## 2. Per levying state: engine-ready blocks

Keys beyond the engine's current ones (`slabs`, `february_amount`, `march_amount`, `female_exempt_upto`) are **proposals**, marked `// proposed key`. The engine does not read them today.

- `basis`: `monthly` | `annual` | `half_yearly`. Slabs are given on the basis the law uses.
- `monthly_equivalent_slabs`: for annual or half-yearly states, the bands and amounts ÷12 or ÷6. Use these only if the product decides to spread the tax over every month (see §4).
- `deduction_months`: the months the law says to deduct in (1–12). `null` means every month.

### AP — Andhra Pradesh
```php
['state' => 'AP', 'effective_from' => '2013-02-01', 'basis' => 'monthly',
 'slabs' => [[15000, 0], [20000, 150], [null, 200]],
 'february_amount' => null, 'female_exempt_upto' => null, 'deduction_months' => null,
 'source' => 'AP Tax on Professions, Trades, Callings and Employments Act, 1987, First Schedule entry 1 as substituted by Act 12 of 2013; G.O.Ms.No.82, Revenue (CT-IV), 04-02-2013 (gazette 06-02-2013)',
 'source_url' => 'https://apct.gov.in (Act and Schedule; baseline read the G.O.) | secondary: https://hrengage.ai/compliance/professional-tax/andhra-pradesh',
 'confidence' => 'official']
```
- One vendor (Saachi HRMS) claims ₹300 in March. Nothing official supports this, so ignore it. The annual maximum is ₹2,400.
- The exact commencement day in Feb 2013 is not confirmed: the G.O. is dated 04-02 and was gazetted 06-02. This only matters for history.

### AS — Assam
```php
['state' => 'AS', 'effective_from' => '2025-04-02', 'basis' => 'monthly',
 'slabs' => [[15000, 0], [24999.99, 180], [null, 208]],
 'february_amount' => null, 'female_exempt_upto' => null, 'deduction_months' => null,
 'senior_exempt_age' => 60, // proposed key — FTX.76/2006/2 of 04-11-2006 "Exemption of tax for persons above 60 years of age" (title only read)
 'source' => 'Assam Professions, Trades, Callings and Employments Taxation Act, 1947, Schedule Entry 1 as substituted by Finance (Taxation) Dept notification eCF No.169350/124 dated 01-04-2025, Assam Gazette Extraordinary No.139 of 02-04-2025: "(i) Up to Rs.15,000.00 Nil; (ii) Rs.15,001.00 or more but less than Rs.25,000.00 Rs.180.00 per month; (iii) Rs.25,000.00 and more Rs.208.00 per month"; in force on publication',
 'source_url' => 'https://tax.assam.gov.in/GST/FORMATS/No.%20139%20169350-124%20Dated%2001-04-25.pdf',
 'confidence' => 'official']
```
- Previous schedule, 15 Oct 2014 to 1 Apr 2025 (FTX.72/2012/33): nil up to ₹10,000; ₹150 to <15,000; ₹180 to <25,000; ₹208 from ₹25,000. Source: https://tax.assam.gov.in/content/professional_tax.html.
- **The app has no AS rule version.**

### BR — Bihar
```php
['state' => 'BR', 'effective_from' => '2011-05-27', 'basis' => 'annual',
 'slabs' => [[300000, 0], [500000, 1000], [1000000, 2000], [null, 2500]],          // annual salary → annual tax
 'monthly_equivalent_slabs' => [[25000, 0], [41666.67, 83.33], [83333.33, 166.67], [null, 208.33]], // proposed key
 'february_amount' => null, 'female_exempt_upto' => null,
 'deduction_months' => [9],            // whole annual tax from the September salary (Rules 2011 r.5(1))
 'catch_up_month' => 2,                // proposed key — r.5(4): liability arising after September, or an increase, is deducted from the February salary
 'source' => 'Bihar Tax on Professions, Trades, Callings and Employments Act, 2011 s.4 (cap ₹2,500/yr) and Schedule; Bihar Professional Tax Rules, 2011 r.5: deduct from September salary, deposit by 15 November; PT-IV by end of November; February deduction for late/increased liability, deposit by 15 April, PT-V by end of May',
 'source_url' => 'https://indiankanoon.org/doc/39327457/ (Rules text) | Act: https://www.comply360.in/labor-law-library/wp-content/uploads/2023/12/THE-BIHAR-TAX-ON-PROFESSIONS-TRADES-CALLINGS-AND-EMPLOYMENTS-ACT-2011-1.pdf (the Schedule page is not in that copy)',
 'confidence' => 'secondary']   // rules read verbatim on a secondary host; slab table consistent across vendors and the baseline, but the Schedule itself was not read
```
- Armed forces serving in Bihar are exempt (s.15(1)).
- Where a person has more than one employer, they may self-pay using Form PT-VII (s.5, second proviso).
- **The app has no BR rule version.**

### GJ — Gujarat
```php
['state' => 'GJ', 'effective_from' => '2022-04-01', 'basis' => 'monthly',
 'slabs' => [[12000, 0], [null, 200]],
 'february_amount' => null, 'female_exempt_upto' => null, 'deduction_months' => null,
 'source' => 'Gujarat State Tax on Professions, Traders, Callings and Employments Act, 1976 s.3(2); Finance Dept notification No. GHN-35-PFT-2022-S.3(2)(10)-Th dated 08-04-2022, deemed in force 01-04-2022 (supersedes GHN-11 of 2008): classes (A) Govt/PSU and (B) others — up to ₹12,000 nil; more than ₹12,000 ₹200 per month; tax reduced proportionately for a part month when a person ceases to be a salary earner',
 'source_url' => 'https://taxguru.in/?p=816874 (verbatim notification) | https://commercialtax.gujarat.gov.in/vatwebsite/download/schedule/Rate_of_Profession_Tax.pdf (official; TLS error on fetch)',
 'confidence' => 'official']
```
- There is no February ₹300, so the annual total is ₹2,400. Any table showing the ₹80 and ₹150 bands predates 2022.
- The part-month pro-rata rule is not modelled.

### JH — Jharkhand
```php
['state' => 'JH', 'effective_from' => '2012-02-01', 'basis' => 'annual',
 'slabs' => [[300000, 0], [500000, 1200], [800000, 1800], [1000000, 2100], [null, 2500]],
 'monthly_equivalent_slabs' => [[25000, 0], [41666.67, 100], [66666.67, 150], [83333.33, 175], [null, 208.33]], // proposed key
 'february_amount' => null, 'female_exempt_upto' => null,
 'deduction_months' => null,   // law fixes quarterly deposit (s.5(1): within 15 days after each quarter), not a single deduction month → spread monthly
 'source' => 'Jharkhand Tax on Professions, Trades, Callings and Employments Act, 2011, Schedule entry 1 (annual salary); Rules 2012 (amended S.O. 79 of 22-09-2020, procedure only)',
 'source_url' => 'secondary: https://www.zoho.com/in/payroll/academy/payroll-laws/jharkhand/professional-tax.html ; https://www.offrd.co/landing/statutory/professional-tax-slab-rates-india-state-wise.html',
 'confidence' => 'secondary']   // baseline: OFFICIAL_SOURCE_PARTIALLY_VERIFIED (Act Schedule read)
```
- **The app has no JH rule version.**

### KA — Karnataka
```php
['state' => 'KA', 'effective_from' => '2025-04-01', 'basis' => 'monthly',
 'slabs' => [[24999.99, 0], [null, 200]],
 'february_amount' => 300, 'female_exempt_upto' => null, 'deduction_months' => null,
 'senior_exempt_age' => 60, // proposed key — secondary (notification PT/CR/09/2025-26 per TeamLease); verify
 'source' => 'Karnataka Tax on Professions, Trades, Callings and Employments Act, 1976 Schedule entry 1: salary ₹25,000 and above ₹200 p.m. (Act 14 of 2023, from 01-04-2023); ₹300 for February (Amendment Act 33 of 2025, from 01-04-2025 → annual ₹2,500); Act 22 of 2026 (gazette 27-03-2026) changed return rules only',
 'source_url' => 'baseline (official, Acts 14/2023 and 33/2025) | secondary: https://greythr.freshdesk.com/support/solutions/articles/1060000142762 ; https://www.offrd.co/landing/statutory/professional-tax-slab-rates-india-state-wise.html',
 'confidence' => 'official']
// History: ['state' => 'KA', 'effective_from' => '2023-04-01', 'slabs' => [[24999.99, 0], [null, 200]], 'february_amount' => null]  // Feb was ₹200 (annual ₹2,400) until 31-03-2025
```
- Exempt: persons with 40%+ disability, on a certificate, and senior citizens. Most sources say 60+; the age is not verified.

### KL — Kerala
```php
['state' => 'KL', 'effective_from' => '2024-10-01', 'basis' => 'half_yearly',
 'slabs' => [[11999, 0], [17999, 320], [29999, 450], [44999, 600], [99999, 750], [124999, 1000], [null, 1250]], // half-year income → half-year tax
 'monthly_equivalent_slabs' => [[1999.83, 0], [2999.83, 53.33], [4999.83, 75], [7499.83, 100], [16666.5, 125], [20833.17, 166.67], [null, 208.33]], // = app v2 (rounded bands)
 'february_amount' => null, 'female_exempt_upto' => null,
 'deduction_months' => [8, 2],   // pay before end of August (Apr–Sep half) and end of February (Oct–Mar half): Panchayat Raj Act s.205F(2)
 'excluded_components' => ['HRA', 'CCA', 'conveyance', 'travelling allowance'], // proposed key — s.204(3)
 'source' => 'Kerala Panchayat Raj Act, 1994 ss.204–205H and Kerala Municipality Act, 1994 (tax levied by the local body); G.O.(Rt) No.1149/2024/LSGD dated 27-06-2024: revised rates from 01-10-2024 in grama panchayats and urban local bodies',
 'source_url' => 'https://go.lsgkerala.gov.in/files/go20240627_37169.pdf',
 'confidence' => 'official']
```
- The G.O. table gives ceilings. Each local body fixes its rate within the maximum, so legal review is needed.
- Akrivia splits the ₹750 band into three sub-bands. Same amount, so no impact.
- No 2025–26 change was found.

### MP — Madhya Pradesh
```php
['state' => 'MP', 'effective_from' => '2018-04-01', 'basis' => 'annual',
 'slabs' => [[225000, 0], [300000, 1500], [400000, 2000], [null, 2500]],  // annual salary → annual tax
 'monthly_slabs' => [[18750, 0], [25000, 125], [33333.33, 166], [null, 208]], // proposed key — monthly deduction pattern
 'month_overrides' => [3 => [[18750, 0], [25000, 125], [33333.33, 174], [null, 212]]], // proposed key — 12th month (March): 166×11+174 = 2,000; 208×11+212 = 2,500
 'february_amount' => null, 'march_amount' => 212, 'female_exempt_upto' => null, 'deduction_months' => null,
 'source' => 'MP Vritti Kar Adhiniyam, 1995, Schedule entry 1 as substituted by MP Vritti Kar (Sanshodhan) Adhiniyam, 2018 (Act 20 of 2018); Vritti Kar Niyam, 1995',
 'source_url' => 'baseline (official) | secondary: https://calcguru.in/professional-tax-madhya-pradesh/ ; https://www.taxfra.com/v/professional-tax-slab-in-madhya-pradesh',
 'confidence' => 'official']
```
- Taxfra mentions "a 2026 amendment notification has also been reported" but gives no details. Nothing else found; treat the schedule as unchanged.

### MH — Maharashtra
```php
['state' => 'MH', 'effective_from' => '2023-04-01', 'basis' => 'monthly',
 'slabs' => [[7500, 0], [10000, 175], [null, 200]],
 'february_amount' => 300,            // top band only (₹175 band stays ₹175)
 'female_exempt_upto' => 25000,       // women: nil to ₹25,000; above ₹25,000 → ₹200 (₹300 Feb)
 'deduction_months' => null,
 'senior_exempt_age' => 65,           // proposed key — s.27A(f): completed 65 years
 'source' => 'Maharashtra State Tax on Professions, Trades, Callings and Employments Act, 1975, Schedule I entry 1 (as amended by Mah. Act XIX of 2023); s.27A exemptions (benchmark disability under RPwD Act 2016, parent/guardian of a child with benchmark disability, age 65+, armed forces, CAPF added by Mah. Act XXXII of 2024); Profession Tax (Amendment) Rules of 28-02-2026 moved the monthly due date to the 15th (no slab change)',
 'source_url' => 'https://www.mahagst.gov.in/en/profession-tax-and-other-rate-schedule (official; TLS error on fetch today — baseline read it) | secondary: https://factohr.com/professional-tax/maharashtra/',
 'confidence' => 'official']
```

### MN — Manipur
```php
['state' => 'MN', 'effective_from' => '2012-08-31', 'basis' => 'annual',
 'slabs' => [[50000, 0], [75000, 1200], [100000, 2000], [125000, 2400], [null, 2500]],
 'monthly_equivalent_slabs' => [[4166.67, 0], [6250, 100], [8333.33, 166.67], [10416.67, 200], [null, 208.33]], // proposed key
 'february_amount' => null, 'female_exempt_upto' => null,
 'deduction_months' => null,   // deducted in equal monthly instalments (baseline); one source says once a year by 30 Sep
 'source' => 'Manipur Professions, Trades, Callings and Employments Taxation Act, 1981 (Eighth Amendment, 2012) Schedule; Rules 1982',
 'source_url' => 'secondary: https://simpliance.in/India/LEI/professional_tax/state-wise-details/manipur ; https://www.offrd.co/landing/statutory/professional-tax-slab-rates-india-state-wise.html',
 'confidence' => 'secondary']   // a Ninth Amendment Act (gazette 06-03-2020) exists and nobody has read it — verify before verifying the rule
```
- **The app has no MN rule version.**

### ML — Meghalaya: conflicting
```php
// Candidate A — 2022 amendment as reported (cabinet 4 Jul 2022; Act 15 of 2022, assent 23-09-2022, gazette 27-09-2022; Rules ERTS(T) 122/2021/Pt.I/33 of 18-01-2023)
['state' => 'ML', 'effective_from' => '2022-04-01', 'basis' => 'annual',
 'slabs' => [[180000, 0], [300000, 500], [500000, 1000], [750000, 1500], [null, 2500]],
 'monthly_equivalent_slabs' => [[15000, 0], [25000, 41.67], [41666.67, 83.33], [62500, 125], [null, 208.33]], // proposed key
 'deduction_months' => null,
 'source' => 'Meghalaya PTCE Taxation (Amendment) Act, 2022 removed the Schedule from the Act; rates by government notification (not located). Bands from Meghalaya Monitor (4 Jul 2022) and taxgarden.in',
 'source_url' => 'https://meghalayamonitor.com/cabinet-nod-to-professional-tax-act/',
 'confidence' => 'conflicting']
// Candidate B — legacy 12-band schedule still shown by most vendors (annual salary): ≤50,000 nil; ≤75,000 200; ≤1,00,000 300; ≤1,50,000 500; ≤2,00,000 750; ≤2,50,000 1,000; ≤3,00,000 1,250; ≤3,50,000 1,500; ≤4,00,000 1,800; ≤4,50,000 2,100; ≤5,00,000 2,400; above 2,500
// (monthly form: ≤4,166 nil; 16.50; 25; 41.50; 62.50; 83.33; 104.16; 125; 150; 175; 200; >41,666 → 208)
// source_url: https://www.simpliance.in/professional-tax-detail/meghalaya
```
- **Recommendation:** do not ship a verified ML rule until the notified schedule is obtained from the Meghalaya Taxation Dept (megvat.gov.in / meggst.gov.in).
- Autonomous District Council areas may be handled separately under a 1996 order.

### MZ — Mizoram
```php
['state' => 'MZ', 'effective_from' => '2024-07-11', 'basis' => 'monthly',
 'slabs' => [[5000, 0], [8000, 75], [10000, 120], [12000, 150], [15000, 180], [20000, 195], [null, 208]],
 'february_amount' => null, 'female_exempt_upto' => null, 'deduction_months' => null,
 'source' => 'Mizoram Professions, Trades, Callings and Employments Taxation Act, 1995; Rules 1996; Taxation Dept notification J.17011/1/2017-TAX dated 11-07-2024 (new schedule; annual lump sum = 12× monthly allowed)',
 'source_url' => 'baseline (official) | secondary: https://www.offrd.co/landing/statutory/professional-tax-slab-rates-india-state-wise.html',
 'confidence' => 'official']
```
- The effective date assumes the notification took effect on its own date. Confirm whether a later commencement was specified.
- **The app has no MZ rule version.**

### NL — Nagaland
```php
['state' => 'NL', 'effective_from' => '2013-01-09', 'basis' => 'monthly',
 'slabs' => [[3999.99, 0], [4999.99, 35], [6999.99, 75], [8999.99, 110], [11999.99, 180], [null, 208]],
 'february_amount' => null, 'female_exempt_upto' => null, 'deduction_months' => null,
 'source' => 'Nagaland Professions, Trades, Callings and Employments Taxation Act, 1968 (4th Amendment 2012, gazette 09-01-2013); Commissioner of Taxes rate sheet (bands "below 4,000 / 4,000–4,999 / … / 12,000 and above")',
 'source_url' => 'baseline (dept rate sheet) | secondary: https://www.zoho.com/in/payroll/academy/payroll-laws/nagaland/professional-tax.html',
 'confidence' => 'secondary']
```
- Vendors draw the boundaries at "up to 4,000 nil; 4,001–5,000 ₹35 …". That is a ₹1 boundary difference only.
- **The app has no NL rule version.**

### PB — Punjab (State Development Tax, in place of PT)
```php
['state' => 'PB', 'effective_from' => '2018-04-01', 'basis' => 'monthly',
 'slabs' => [[null, 200]],
 'february_amount' => null, 'female_exempt_upto' => null, 'deduction_months' => null,
 'requires_income_above_it_exemption' => true, // proposed key — s.4: only where taxable income for the FY (before deducting PSDT) exceeds the maximum amount not chargeable to income tax (basic exemption: ₹4,00,000 new regime FY 2025-26+, ₹2,50,000 old regime)
 'senior_exempt' => true,                       // proposed key — senior citizens (IT Act definition) exempt (2025 amendment, secondary)
 'source' => 'Punjab State Development Tax Act, 2018 s.4 and Schedule S.No.1 ("persons assessable under the head Income from Salaries and/or Wages", ₹200 per month); employer deducts monthly (ss.5, 10); PSDT Rules 2018 (am. 2021, 2022); PSDT (Amendment) Act, 2025 (Act 10 of 2025, gazette 09-08-2025): optional ₹2,200 annual lump sum by 30 April',
 'source_url' => 'https://taxguru.in/?p=646921 (Act text summary) | https://gateway2media.com/post/detail/3706 | https://taxguru.in/corporate-law/overview-punjab-state-development-tax-act-2025.html',
 'confidence' => 'secondary']   // legal review: the "taxable income above exemption limit" test and how it interacts with the new-regime 87A rebate
```
- The engine cannot express the income-tax condition with slabs alone. It needs either a projected-annual-taxable-income check or a per-employee flag.
- **The app has no PB rule version.**

### PY — Puducherry
```php
['state' => 'PY', 'effective_from' => '2017-05-17', 'basis' => 'half_yearly',
 'slabs' => [[99999, 0], [200000, 250], [300000, 500], [400000, 750], [500000, 1000], [null, 1250]], // half-year income → half-year tax (minimum rates; local body may levy more within ₹2,500/yr)
 'monthly_equivalent_slabs' => [[16666.5, 0], [33333.33, 41.67], [50000, 83.33], [66666.67, 125], [83333.33, 166.67], [null, 208.33]], // proposed key
 'february_amount' => null, 'female_exempt_upto' => null,
 'deduction_months' => [9, 3],   // one deduction per half-year (Apr–Sep, Oct–Mar), on the Commissioner's requisition; credit within 15 days; Form II within 30 days after the half-year
 'source' => 'Puducherry Municipalities Act, 1973 ss.144–151 and Village & Commune Panchayats Act, 1973 (Schedule IV substituted by the Amendment Acts, 2017, gazette 17-05-2017 / 11-05-2017); Profession Tax Rules, 1976; Finance Dept G.O.Ms.No.24/F3/2017 dt 04-07-2017 (table read from the scan)',
 'source_url' => 'https://finance.py.gov.in/sites/default/files/proftaxgo04jul17.pdf',
 'confidence' => 'official']
```
- For **government** employees, G.O.Ms.No.24/F3/2017 has the tax recovered quarterly. Deductions come from the May, August, November and February salaries. Quarterly gross bands: 50,000–1,00,000 → ₹125; 1,00,001–1,50,000 → ₹250; 1,50,001–2,00,000 → ₹375; 2,00,001–2,50,000 → ₹500; 2,50,001 and above → ₹625.
- Liability arises only if the person holds the post for at least 60 days in the half-year.
- **The app has no PY rule version.**

### SK — Sikkim
```php
['state' => 'SK', 'effective_from' => '2006-04-01', 'basis' => 'monthly',
 'slabs' => [[20000, 0], [30000, 125], [40000, 150], [null, 200]],
 'february_amount' => null, 'female_exempt_upto' => null, 'deduction_months' => null,
 'source' => 'Sikkim Tax on Professions, Trades, Callings and Employments Act, 2006, Schedule; Rules 2006 (pay within 15 days of month end; Form 5 quarterly)',
 'source_url' => 'https://prsindia.org/files/bills_acts/acts_states/sikkim/2006/2006SK5.pdf | secondary: https://www.zoho.com/in/payroll/academy/payroll-laws/sikkim/professional-tax.html',
 'confidence' => 'secondary']   // baseline: the gazette column is headed "Rate of tax (Proposal)"
```
- **The app has no SK rule version.**

### TN — Tamil Nadu (Greater Chennai Corporation rates)
```php
['state' => 'TN', 'effective_from' => '2024-10-01', 'basis' => 'half_yearly',
 'slabs' => [[21000, 0], [30000, 180], [45000, 425], [60000, 930], [75000, 1025], [null, 1250]], // half-year income → half-year tax
 'monthly_equivalent_slabs' => [[3500, 0], [5000, 30], [7500, 70.83], [10000, 155], [12500, 170.83], [null, 208.33]], // proposed key (app v1 uses the 2018 amounts 22.5/52.5/115)
 'february_amount' => null, 'female_exempt_upto' => null,
 'deduction_months' => [8, 1],   // TN Urban Local Bodies Rules, 2023 r.277: deducted from the August and January pay bills; remitted with Form 14 by 30 Sep / 31 Mar
 'source' => 'TN Urban Local Bodies Act, 1998 ss.117-B, 117-C; TN Urban Local Bodies Rules, 2023 rr.277–278; Greater Chennai Corporation revised rates w.e.f. second half 2024-25 (council resolution No.574/2024; R.D.(HQ).C.No.PT/SPL/2024 of 06-03-2025 — dates vary by source)',
 'source_url' => 'secondary: https://www.hinote.in/chennai-profession-tax-revision-october-2024/ ; https://hrdeck.in/revised-professional-tax-slab-for-greater-chennai-corporation-effective-oct-2024/ ; https://www.dtnext.in/news/city/chennai-corporation-passes-resolution-to-hike-professional-tax-by-35-percent-for-those-earning-between-rs-21001-rs-60000-797436',
 'confidence' => 'secondary']   // baseline: OFFICIAL_SOURCE_PARTIALLY_VERIFIED
```
- These are **Chennai** rates. Coimbatore, Madurai and other local bodies notify their own schedules within the ₹1,250-per-half-year ceiling. A single state-level rule is an approximation.
- The previous (2018) Chennai rates were: nil to ₹21,000; ₹135; ₹315; ₹690; ₹1,025; ₹1,250. The app's TN v1 still uses these.

### TG — Telangana
```php
['state' => 'TG', 'effective_from' => '2014-06-02', 'basis' => 'monthly',
 'slabs' => [[15000, 0], [20000, 150], [null, 200]],
 'february_amount' => null, 'female_exempt_upto' => null, 'deduction_months' => null,
 'source' => 'Telangana Tax on Professions, Trades, Callings and Employments Act, 1987 (adapted by G.O.Ms.No.169 of 18-09-2015; slab from AP Act 12 of 2013); latest G.O. No.30 of 08-03-2021 concerns rules only',
 'source_url' => 'https://tgct.gov.in | secondary: https://remunance.com/blog/professional-tax-telangana/',
 'confidence' => 'official']   // baseline: partially verified; no 2025–26 change found
```

### TR — Tripura
```php
['state' => 'TR', 'effective_from' => '2018-07-25', 'basis' => 'monthly',
 'slabs' => [[7500, 0], [15000, 150], [null, 208]],
 'february_amount' => null, 'female_exempt_upto' => null, 'deduction_months' => null,
 'source' => 'Tripura Professions, Trades, Callings and Employments Taxation Act, 1997; Rules 1998 (am. 2021); "Notification on Revision of Rate of Professions Tax (Salary & Wages earners)" (2018)',
 'source_url' => 'https://taxes.tripura.gov.in/index.php/sites/default/files/2024-04/Notification%20on%20Revision%20of%20Rate%20of%20Professions%20Tax%20%28Salary%20%26%20Wages%20earners%29.pdf',
 'confidence' => 'official']   // baseline read it; an unread "Feb 2025 amendment" is mentioned by one aggregator only
```
- **The app has no TR rule version.**

### WB — West Bengal
```php
['state' => 'WB', 'effective_from' => '2026-10-01', 'basis' => 'monthly',
 'slabs' => [[20000, 0], [30000, 100], [50000, 140], [100000, 170], [null, 208]],
 'february_amount' => null, 'female_exempt_upto' => null, 'deduction_months' => null,
 'source' => 'WB State Tax on Professions, Trades, Callings and Employments Act, 1979 (amended by WB Finance Act, 2026 = WB Act XIII of 2026, notification 756-L of 07-08-2026); Schedule substituted by Finance Dept (Revenue) notification 1607-F.T. dated 16-09-2026 (Kolkata Gazette Extraordinary) — final of draft 1407-F.T. of 18-08-2026; Part A Sl.No.1 (salaried) from 01-10-2026, Part A Sl.2–3 and (per secondary) Part C from 01-04-2027',
 'source_url' => 'https://comtax.wb.gov.in/pdf/SAR-470_Finance%20Dept(Rev)_1407-FT.pdf (official draft) | https://wbxpress.com/schedule-rates-tax-professions-trades-callings-employments-2026/ | final, secondary: https://teamleaseregtech.com/updates/article/60103/west-bengal-finance-department-amendment-of-professional-tax-schedule/ ; https://www.dcpsol.com/west-bengal-professional-tax-slabs-revised-2026-notification-1607-ft ; https://mercans.com/resources/statutory-alerts/india-west-bengal-professional-tax-revised-rates-1-october-2026/',
 'confidence' => 'secondary']   // official draft + ≥3 independent secondaries saying the final kept the draft's salaried rates; final PDF not retrieved
// Until 30-09-2026: [[10000, 0], [15000, 110], [25000, 130], [40000, 150], [null, 200]]  (= app v1)
```
- Sources differ on whether Part C starts on 1 Oct 2026 (draft N.B.(1)) or 1 Apr 2027 (TeamLease's summary of the final). This does not affect salaried employees.

---

## 3. Where the app's rule data differs from the findings

| # | State | App (database/data/compliance/in.php) | Finding | Effect |
|---|---|---|---|---|
| 1 | **TN** | v1 from 2018-04-01: `[[3500,0],[5000,22.5],[7500,52.5],[10000,115],[12500,171],[null,208]]` (2018 Chennai rates ÷6) | Chennai rates changed **from 1 Oct 2024**: half-yearly 180 / 425 / 930 (were 135 / 315 / 690). Monthly equivalents 30 / 70.83 / 155 / 170.83 / 208.33. The reports file already has the 2024 rates; the rule data does not. | Under-deducts for half-year incomes of ₹21,001–60,000. A **TN v2** from 2024-10-01 is needed. |
| 2 | **MP** | `[[18750,0],[25000,125],[33333,167],[null,208]]`, `march_amount 212` (top band only) | Middle band (annual ₹3–4 lakh) is **₹166 a month and ₹174 in the 12th month** (total ₹2,000). The engine applies `march_amount` only to the top band. | Middle band deducts ₹167×12 = ₹2,004, which is **over the statutory ₹2,000**. Needs per-band 12th-month amounts, e.g. the proposed `month_overrides`. |
| 3 | **KA** | v1 from 2023-04-01 with `february_amount 300` | ₹300 in February only **from 1 Apr 2025** (Act 33 of 2025). Feb 2024 was ₹200. | Only back-dated or rerun Feb 2024 payroll is wrong. Split into v1 (2023, no February amount) and v2 (2025-04-01, ₹300). |
| 4 | **WB** | v2 `proposed` | Final 1607-F.T. reported by several secondaries with identical slabs | Can be promoted once the final gazette PDF is obtained. Slabs need no change. |
| 5 | **OD** | Reports: "repealed by Ordinance 02 of 2026, LEGAL_REVIEW_REQUIRED" | Now **Odisha Repeal Act, 2026**: assent 15 Oct 2026, Law Dept notification No.14298-Legis-39/2026/L, Ex. Gazette No.4793 of 23 Oct 2026. Deemed in force **1 Apr 2026**; repeals the Ordinance and saves actions under it. | Update the reports entry to levied: false from 2026-04-01 and confidence official. Keep the pre-April 2026 schedule only for arrears. |
| 6 | **Missing rule versions** | No PT rule for **AS, BR, JH, MN, ML, MZ, NL, PB, PY, SK, TR** | All levy PT or an equivalent tax | The engine raises `statutory_rule_missing` and deducts nothing for employees in these 11 states. |
| 7 | **KL / TN / PY** (half-yearly) | Monthly equivalent (÷6) deducted every month | The law collects twice a year: KL in Aug and Feb, TN from the Aug and Jan pay bills, PY per half-year. | The total is right if the employee works all 6 months. It is wrong for joiners or leavers, because liability is per half-year. See §4. |
| 8 | **Boundaries** | KA `[24999, 0]` | The law says "less than 25,000". Use `24999.99` (likewise AS `24999.99`, NL `x999.99`). | Only matters for fractional wages. |

Matches with no change needed: **MH, GJ, AP, TG, WB v1/v2 slabs and KL v2**.

---

## 4. How to deduct annual and half-yearly schedules in a monthly payroll

| State | Basis in law | Deduction timing in law | Recommended engine treatment |
|---|---|---|---|
| **BR** | Annual salary | Whole annual tax from the **September** salary. A liability arising after September, or an increase, comes from the **February** salary (r.5(1), (4)). | Deduct in September on projected annual salary, with a February true-up. Do not spread. |
| **JH** | Annual salary | Deposit within 15 days after each **quarter**. No deduction month is fixed. | Spread monthly (annual ÷ 12: ₹100 / 150 / 175 / 208.33), with rounding in March. Alternatively, a quarterly deduction in Jun, Sep, Dec and Mar is also law-consistent. |
| **MN** | Annual salary | Equal monthly instalments (per the baseline; one source says annual by 30 Sep). | Spread monthly: ₹100 / 166.67 / 200 / 208.33. |
| **MP** | Annual salary | Monthly deduction (paid within 10 days after the month end). | Monthly bands ÷12 with 12th-month (March) amounts: ₹174 for the middle band, ₹212 for the top band. |
| **ML** | Annual gross (post-2022) | Monthly deposit | Spread monthly, once the schedule is confirmed. |
| **KL** | Half-year income (excluding HRA, CCA, conveyance, TA) | Paid before the end of **August** and **February** | Deduct the half-year amount in **August** (Apr–Sep) and **February** (Oct–Mar) on projected half-year income. Spreading ÷6 is an acceptable fallback. |
| **TN** | Half-year income | Deducted from the **August** and **January** pay bills; remitted by 30 Sep and 31 Mar | Deduct in August and January on projected half-year income. |
| **PY** | Half-year income | Once per half-year on requisition (government employees: quarterly in May, Aug, Nov, Feb) | Deduct in September and March, or per the local body's requisition. |
| **PB** | Monthly flat ₹200 | Monthly (₹2,200 lump-sum option, chiefly for self-payers) | Monthly ₹200 where projected FY taxable income is above the basic exemption limit. |

A half-yearly or annual model needs new engine support: `deduction_months`, a half-year or annual income projection, and true-up months. Until that exists, the current ÷6 monthly-equivalent approach is a documented approximation.

---

## 5. Notes on states with no PT

| Code | Note | Confidence |
|---|---|---|
| CG | Chhattisgarh Vritti Kar Adhiniyam, 1995 still exists, but every person has been exempt since 1 Apr 2011 (notification F-10/22/2011/CT/V(22) of 31-03-2011). Vendor tables showing CG slabs are stale. | official (baseline, scan on a non-government host) and secondary (taxgarden, Sep 2026) |
| OD | Repealed, deemed from 1 Apr 2026: Ordinance 02/2026 (No.1496, 21-04-2026), replaced by the Repeal Act 2026 (gazette 23-10-2026). Govt DDOs were told to stop deducting from April 2026 salary. Dues up to 31 Mar 2026 remain recoverable. | official |
| JK | The J&K Professions, Trades, Callings and Employment Tax Act, 2005 (Act IX of 2005; cap ₹250/yr per the Act) is on India Code and extends to the UT. No rate schedule, form or collection facility was found, and the baseline lists it as not levied. | secondary / conflicting (vendor lists disagree) |
| GA | No PT law in force. A 2009 Bill was gazetted but never commenced. A 2023 Goa State Finance Commission proposal (Taxscan, 18-11-2023) did not result in a levy. | official (baseline) and secondary |
| HR | No levy (Invest Haryana memo 1657/ST-1 of 08-07-2019, per Offrd). | official (baseline) |
| HP | 2005 Act repealed the same year. | official (baseline) |
| RJ | Abolished from 1 Apr 2004; the 2000 Act was never operated. | official (baseline) |
| DL, UP, UK, AR, AN, CH, DH, LA, LD | No Act or notification in force. The DNHDD 1976 Act was re-adapted in 2022, but there are no rules, rates or payment facility. Chandigarh is not covered by Punjab's PSDT Act. | official (baseline) and secondary (Offrd) |

The baseline did not check local-body levies in non-PT states. Nothing found suggests such levies exist.

---

## 6. Other notes

- **Constitutional cap:** ₹2,500 per person per year (Art. 276(2)). Every schedule above respects it.
  - MH and KA reach ₹2,500 through February ₹300.
  - AS, MZ, NL and TR top out at ₹208 × 12 = ₹2,496.
  - AP, TG, GJ and SK top out at ₹2,400.
  - WB's new top rate is ₹208, so ₹2,496.
- **Gender exemption:** only Maharashtra has one (women up to ₹25,000).
- **Age and disability exemptions:** none are modelled by the engine.
  - MH: age 65+, benchmark disability, parents of a child with a disability, armed forces and CAPF.
  - KA: 40% disability, and senior citizens (reported as 60+).
  - AS: 60+ (by the title of a 2006 notification).
  - PB: senior citizens.
  - BR: armed forces.
  - These need a per-employee `pt_applicable = false`, which the engine already honours, or a new rule parameter.
- **Odisha history, for arrears only, until 31 Mar 2026** (secondary: greytHR, ClearTax): nil up to ₹13,304 a month; ₹125 from ₹13,305 to ₹25,000; ₹200 above ₹25,000, with ₹300 in the 12th month. The app has no OD rule, so FY 2025-26 arrears cannot be computed.
- **Maharashtra procedure:** the 28 Feb 2026 Amendment Rules moved the monthly return and payment to the 15th of the next month, and the annual return to 15 March. Slabs did not change.
- **Gujarat:** municipal corporations (Ahmedabad, Surat, etc.) collect within their limits and the Commercial Tax Dept elsewhere. Same rates.
- **Not reachable:** mahagst.gov.in and commercialtax.gujarat.gov.in failed TLS from this environment. I did not bypass certificate checks. The baseline had already read the MH schedule.

---

## 7. Sources

Ordered by state. Accessed 28 Nov 2026 unless noted; "baseline" means read by the 27 Oct 2026 review and not re-fetched.

**Official government sources**

| State | Publisher | Document | Date | URL |
|---|---|---|---|---|
| AS | Finance (Taxation) Dept, Govt of Assam | eCF No.169350/124, Assam Gazette Extraordinary No.139 | dated 01-04-2025, published 02-04-2025 | https://tax.assam.gov.in/GST/FORMATS/No.%20139%20169350-124%20Dated%2001-04-25.pdf (read from the scan) |
| AS | Commissionerate of Taxes, Assam | Gazette notifications list | — | https://tax.assam.gov.in/AssamTimsInfo/content/assam_professional_tax.html |
| AS | Commissionerate of Taxes, Assam | 2014 rate table | — | https://tax.assam.gov.in/content/professional_tax.html |
| OD | Law Dept, Govt of Odisha (posted by the Finance Dept) | Odisha State Tax on Professions, Trades, Callings and Employments (Repeal) Act, 2026; notification No.14298-Legis-39/2026/L, Ex. Gazette No.4793 | 23-10-2026 | https://finance.odisha.gov.in/sites/default/files/2026-11/PT%20Repeal%20Act%202026.pdf |
| OD | Finance Dept, Odisha | Notification listing (Ordinance No.1496 of 21-04-2026; Repeal Act No.14298 of 23-10-2026) | — | https://finance.odisha.gov.in/en/notification/tax-profession |
| PY | Finance Dept, Govt of Puducherry | G.O.Ms.No.24/F3/2017 | 04-07-2017 | https://finance.py.gov.in/sites/default/files/proftaxgo04jul17.pdf (read from the scan) |
| WB | Finance Dept (Revenue), Govt of West Bengal | Notification 1407-F.T. (draft Schedule), Kolkata Gazette SAR-470 | 18-08-2026 | https://comtax.wb.gov.in/pdf/SAR-470_Finance%20Dept(Rev)_1407-FT.pdf (baseline); text mirror: https://wbxpress.com/schedule-rates-tax-professions-trades-callings-employments-2026/ |
| WB | Directorate of Commercial Taxes, WB | Communications page (PT return extension, May 2026) | — | https://comtax.wb.gov.in/communications/communications.html |
| WB | — | WB Finance Act 2026 notification 756-L | 2026 | https://comtax.wb.gov.in/GST/GST_Acts_Rules/756L_20260820.pdf (not opened) |
| WB | PRS India | WB Act 13 of 2026 | 2026 | https://prsindia.org/files/bills_acts/acts_states/west-bengal/2026/Act13of2026WB.pdf (not opened) |
| KL | LSGD, Govt of Kerala | G.O.(Rt) No.1149/2024/LSGD | 27-06-2024 | https://go.lsgkerala.gov.in/files/go20240627_37169.pdf (baseline) |
| TR | Taxes Dept, Govt of Tripura | Profession tax notifications | — | https://taxes.tripura.gov.in/index.php/profession_notification |
| GJ | Commercial Tax Dept, Gujarat | Rate of Profession Tax | — | https://commercialtax.gujarat.gov.in/vatwebsite/download/schedule/Rate_of_Profession_Tax.pdf (TLS failure today) |
| MH | State Tax Dept, Maharashtra | Profession tax rate schedule | — | https://www.mahagst.gov.in/en/profession-tax-and-other-rate-schedule (TLS failure today; baseline) |
| BR | Govt of Bihar, via a secondary host | Bihar Tax on Professions, Trades, Callings and Employments Act, 2011 | — | https://www.comply360.in/labor-law-library/wp-content/uploads/2023/12/THE-BIHAR-TAX-ON-PROFESSIONS-TRADES-CALLINGS-AND-EMPLOYMENTS-ACT-2011-1.pdf |
| BR | Indian Kanoon | Bihar Professional Tax Rules, 2011 (r.5) | — | https://indiankanoon.org/doc/39327457/ |
| GJ | TaxGuru (verbatim copy) | Gujarat notification GHN-35-PFT-2022-S.3(2)(10)-Th | 08-04-2022 | https://taxguru.in/?p=816874 |
| PB | TaxGuru | Summary of the PSDT Act, 2018 text | 2018 | https://taxguru.in/?p=646921 |

**News and secondary sources**

| State | Publisher | Article | Date | URL |
|---|---|---|---|---|
| OD | SCC Online | Odisha repeals PT | 23-04-2026 | https://www.scconline.com/blog/post/2026/04/23/odisha-repeals-levy-of-professional-tax-effective-from-1-april-2026/ |
| OD | OdishaTV | Odisha discontinues PT from April 2026 | 23-04-2026 | https://odishatv.in/odisha/odisha-discontinues-professional-tax-from-april-2026-following-repeal-ordinance-11756417 |
| OD | Deccan Chronicle | Odisha scraps PT | 23-04-2026 | https://www.deccanchronicle.com/nation/in-other-news/odisha-scraps-professional-tax-directs-halt-to-salary-deductions-from-april-2026-1952256 |
| OD | Deccan Chronicle | Assembly adjourned sine die; PT Bill passed | 28-09-2026 | https://www.deccanchronicle.com/nation/amid-repeated-disruptions-odisha-assembly-adjourned-sine-die-1991344 |
| WB | TeamLease RegTech | 1607-F.T. | — | https://teamleaseregtech.com/updates/article/60103/west-bengal-finance-department-amendment-of-professional-tax-schedule/ |
| WB | DCP Solutions | 1607-F.T. | 01-10-2026 | https://www.dcpsol.com/west-bengal-professional-tax-slabs-revised-2026-notification-1607-ft |
| WB | Mercans | Statutory alert | 2026 | https://mercans.com/resources/statutory-alerts/india-west-bengal-professional-tax-revised-rates-1-october-2026/ |
| ML | Meghalaya Monitor | Cabinet nod to PT Act amendment | 04-07-2022 | https://meghalayamonitor.com/cabinet-nod-to-professional-tax-act/ |
| ML | Taxgarden | Meghalaya 2026 | 2026 | https://taxgarden.in/blog/professional-tax-meghalaya-rates-slabs-registration-payment-2026 |
| ML | Simpliance | Meghalaya legacy table | — | https://www.simpliance.in/professional-tax-detail/meghalaya |
| PB | Gateway2Media | PSDT Amendment Bill passed | 15-07-2025 | https://gateway2media.com/post/detail/3706 |
| PB | TaxGuru | PSDT Act 2025 overview | 17-08-2025 | https://taxguru.in/corporate-law/overview-punjab-state-development-tax-act-2025.html |
| TN | Hinote Systems | Chennai revision | 2024–25 | https://www.hinote.in/chennai-profession-tax-revision-october-2024/ |
| TN | HR Deck | Chennai revision | 2024–25 | https://hrdeck.in/revised-professional-tax-slab-for-greater-chennai-corporation-effective-oct-2024/ |
| TN | DT Next | GCC resolution | 2024 | https://www.dtnext.in/news/city/chennai-corporation-passes-resolution-to-hike-professional-tax-by-35-percent-for-those-earning-between-rs-21001-rs-60000-797436 |
| TN | Akrivia HCM | GCC revision | 2025 | https://akriviahcm.com/resources/global-payroll/alerts/revision-of-greater-chennai-corporation-professional-tax-rates |
| All | Offrd | State-wise PT 2026 (aggregator; checked 27-08-2026, updated 12-09-2026) | 2026 | https://www.offrd.co/landing/statutory/professional-tax-slab-rates-india-state-wise.html |
| AS | HRengage | Assam slabs | 2026 | https://hrengage.ai/compliance/professional-tax/assam |
| AS | greytHR | Assam slabs | 2025 | https://greythr.freshdesk.com/support/solutions/articles/1060000142757 |
| KA | greytHR | KA slabs from April 2025 | — | https://greythr.freshdesk.com/support/solutions/articles/1060000142762 |
| KA | hivepayroll | KA slabs | 2026 | https://www.hivepayroll.co.in/professional-tax/karnataka/ |
| KA | salaryslipmaker | KA slabs | 2026 | https://www.salaryslipmaker.in/professional-tax-karnataka |
| MH | factohr | MH slabs | 2026 | https://factohr.com/professional-tax/maharashtra/ |
| MH | salarybox | MH slabs | 2026 | https://academy.salarybox.in/professional-tax/maharashtra |
| MP | calcguru | MP slabs | 2026 | https://calcguru.in/professional-tax-madhya-pradesh/ |
| MP | Taxfra | MP slabs | 2026 | https://www.taxfra.com/v/professional-tax-slab-in-madhya-pradesh |
| TG | remunance | TG slabs | 2026 | https://remunance.com/blog/professional-tax-telangana/ |
| TG | innbuilt | TG slabs | 2026 | https://innbuilt.com/insights/india/compliance/professional-tax/telangana |
| AP | HRengage | AP slabs | 2026 | https://hrengage.ai/compliance/professional-tax/andhra-pradesh |
| JH | Zoho Payroll | JH slabs | — | https://www.zoho.com/in/payroll/academy/payroll-laws/jharkhand/professional-tax.html |
| MN | Simpliance | MN slabs | — | https://simpliance.in/India/LEI/professional_tax/state-wise-details/manipur |
| NL | Zoho Payroll | NL slabs | — | https://www.zoho.com/in/payroll/academy/payroll-laws/nagaland/professional-tax.html |
| SK | Zoho Payroll | SK slabs | — | https://www.zoho.com/in/payroll/academy/payroll-laws/sikkim/professional-tax.html |
| CG | Taxgarden | CG exempt | 2026 | https://taxgarden.in/blog/professional-tax-chhattisgarh-exempted-slab-rates-employer-guide-2026 |
| GA | Taxscan | GSFC PT proposal | 18-11-2023 | https://www.taxscan.in/gsfc-panaji-likely-to-propose-professional-tax-in-goa/344220 |
| JK | India Code | J&K PT Act 2005 | — | https://www.indiacode.nic.in/handle/123456789/16488 |
