# Professional tax (PT) baseline audit, as of 29 Nov 2026

Legal research only. No code or data file was changed. Audited:

- every `'code' => 'PT'` rule in `database/data/compliance/in.php`: 19 states, plus the proposed TN v2, MP v2, WB v2 and KL v2;
- every state and UT's `states.*.pt` entry in `database/data/compliance/reports/in.php`.

Parameters are read the way `StatutoryEngine::professionalTax()` reads them:

- A slab is `[upper bound inclusive (null = and above), amount]`.
- `basis` is `monthly`, `half_yearly` (×6) or `annual` (×12) on the month's PT wages.
- With `deduction_months`, the whole period's tax is charged in those months. Without it, a half-yearly or annual tax is spread evenly over the months.
- `february_amount` and `march_amount` replace the top band's amount only.
- `month_slabs` replace the slabs for one month.

Every source was read on **2026-11-29** unless a row says otherwise. Official = read on a government host, or in a gazette copy (PRS or India Code) of the gazetted text. Where a government host served an incomplete certificate chain, the missing intermediate certificate was fetched from the CA's own AIA URL and the full chain was verified. Certificate checks were never switched off.

Status matters for the results below. Payroll uses the **active** version. The `proposed` versions (TN v2, MP v2, WB v2, KL v2) do not run until a second administrator verifies them. So where a proposed version is right and the active one is stale, the result is **Mismatch for current payroll**.

---

## 1. Per-state verification

### MH — Maharashtra

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| PT MH v1 | slabs (men) | `[[7500,0],[10000,175],[null,200]]` | Up to ₹7,500: nil. ₹7,501–10,000: ₹175 a month. Above ₹10,000: ₹2,500 a year, paid as ₹200 a month except February. | 2023-04-01 | Mah. Act XIX of 2023 s.3 (Schedule I entry 1), in force 1 Apr 2023 | https://www.mahagst.gov.in/public/uploads/mvatservices/1760521417PT%20Amendment%20Act,%202023_English.pdf | 2026-11-29 | Match | High (official gazette). Also matches the department's "Rate schedules as on 31.03.2025": https://www.mahagst.gov.in/public/uploads/menufiles/PT%20Rate%20Schedule%20updated%20upto%2031.03.2025%20(1)%20(1).pdf |
| PT MH v1 | february_amount | 300 (top band only) | ₹300 for February in the "exceeds ₹10,000" band (men) and the "exceeds ₹25,000" band (women). The ₹175 band has no February amount. | 2023-04-01 | same | same | 2026-11-29 | Match | High |
| PT MH v1 | female_exempt_upto | 25000 | Women: nil up to ₹25,000; above that, ₹200 a month (₹300 in February). | 2023-04-01 | same | same | 2026-11-29 | Match | High. The engine exempts women up to ₹25,000 and otherwise applies the men's slabs, which give ₹200/₹300 above ₹10,000. Same result. |
| PT MH v1 | effective_from | 2023-04-01 | 1 Apr 2023 | — | Act XIX of 2023 s.1(2) | same | 2026-11-29 | Match | High |
| PT MH v1 | exemptions | not modelled | s.27A(c) as substituted in 2023: persons with benchmark disability (RPwD Act 2016), and parents or guardians of a child with benchmark disability, on a certificate. Clauses (e) and (g) were deleted. | 2023-04-01 | Act XIX of 2023 s.2 | same | 2026-11-29 | Unsupported | High for the disability clause. The 65+ exemption (s.27A(f)) was **not re-read** in official text this pass. |
| PT MH v1 | annual total | ₹2,500 | ₹2,500 (Art. 276 cap) | — | — | — | 2026-11-29 | Match | — |

### KA — Karnataka

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| PT KA v1 | slabs | `[[24999,0],[null,200]]` | "Salary or wage … for a month is Rs. 25,000-00 and above": ₹200 a month. Nil below ₹25,000. | 2023-04-01 | Karnataka Act 14 of 2023 s.7 (Schedule substituted), in force 1 Apr 2023 | https://gst.karnataka.gov.in/Documents/General/ptnotificationact29323.pdf | 2026-11-29 | Match (boundary nit) | High. The law says "less than ₹25,000" is nil, so the bound should be 24999.99. Today a wage of ₹24,999.01–24,999.99 is charged ₹200. |
| PT KA v1 | february_amount | 300, from 2023-04-01 | ₹300 for February **only from 1 Apr 2025** (Act 33 of 2025, s.2; in force 1 Apr 2025). February 2024 and February 2025 were ₹200 (annual ₹2,400). | 2025-04-01 | Karnataka Act 33 of 2025 | https://erajyapatra.karnataka.gov.in/WriteReadData/2025/8459.pdf | 2026-11-29 | **Mismatch** (history) | High. Current payroll is right. Back-dated runs or reruns of Feb 2024 or Feb 2025 over-deduct ₹100. Split into v1 (2023-04-01, no February amount) and v2 (2025-04-01, ₹300). The PT portal notice confirms ₹300 for Feb-2026. |
| PT KA v1 | exemptions | not modelled | Official FAQ lists: blind, deaf and dumb persons; people with about 40% permanent disability; an employee with a single child and a sterilisation certificate; armed forces. | — | KA PT employer portal FAQ | https://ptax.karnataka.gov.in/ptemployer/FAQ | 2026-11-29 | Unsupported | Medium (official FAQ, not the Act). The senior-citizen (60+) exemption in the previous pass is **not** in the official FAQ. |

### TG — Telangana

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| PT TG v1 | slabs | `[[15000,0],[20000,150],[null,200]]` | Up to ₹15,000: nil. ₹15,001–20,000: ₹150 a month. Above ₹20,000: ₹200 a month. | 2014-06-02 (adapted from the AP 2013 schedule) | TG Tax on Professions Act 1987, First Schedule "as amended upto date" | https://www.tgct.gov.in/tgportal/AllActs/APPT/APPTSchedule.aspx | 2026-11-29 | Match | High (official). Annual ₹2,400. Exemptions are by G.O. under s.31; the G.O.s were not read. |

### AP — Andhra Pradesh

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| PT AP v1 | slabs | `[[15000,0],[20000,150],[null,200]]` | Up to ₹15,000: nil. ₹15,001–20,000: ₹150 a month. Above ₹20,000: ₹200 a month. | Feb 2013 | AP Tax on Professions Act 1987, First Schedule "as amended upto date" (Act 12 of 2013; G.O.Ms.82 of 04-02-2013) | https://apvatisold.apct.gov.in/apportal/AllActs/APPT/APPTSchedule.aspx | 2026-11-29 | Match | High (official, read with WebFetch). The exact 2013 start day (pack: 01-02; the G.O. is dated 04-02 and was gazetted 06-02) is **Unverifiable**. It affects history only. |

### WB — West Bengal

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| PT WB v1 (active) | slabs | `[[10000,0],[15000,110],[25000,130],[40000,150],[null,200]]` | Not re-read in official text this pass. Secondary sources and the previous pass agree on these bands. **From 1 Oct 2026, s.3(2) was substituted** by WB Finance Act 2026 s.2(2)(a); 1406-F.T. appointed 1 Oct 2026. The old Schedule-based levy therefore cannot apply to October 2026 onwards. | 2013-04-01 → 2026-09-30 | WB Act VI of 1979; WB Finance Act 2026 (756-L); notification 1406-F.T. of 18-08-2026 | https://comtax.wb.gov.in/GST/GST_Acts_Rules/1406-FT_20260820.pdf · https://comtax.wb.gov.in/GST/GST_Acts_Rules/756L_20260820.pdf | 2026-11-29 | **Mismatch for current payroll** (Oct 2026 onwards); Unverifiable (pre-Oct slabs, official) | High that v1 is stale from 1 Oct 2026 (official commencement). For example, a ₹12,000 salary is charged ₹110 against nil in law; ₹45,000 is charged ₹200 against ₹140; ₹1,50,000 is charged ₹200 against ₹208. |
| PT WB v2 (proposed) | slabs | `[[20000,0],[30000,100],[50000,140],[100000,170],[null,208]]` | Part A Sl.1: up to ₹20,000 nil; above ₹20,000 to ₹30,000 ₹100; above ₹30,000 to ₹50,000 ₹140; above ₹50,000 to ₹1,00,000 ₹170; above ₹1,00,000 ₹208 a month. | 2026-10-01 | Draft Schedule 1407-F.T. of 18-08-2026 (Kolkata Gazette SAR-470), N.B.(1). Final 1607-F.T. of 16-09-2026 per TeamLease and DCP. | https://comtax.wb.gov.in/pdf/SAR-470_Finance%20Dept(Rev)_1407-FT.pdf · secondary: https://teamleaseregtech.com/updates/article/60103/west-bengal-finance-department-amendment-of-professional-tax-schedule/ | 2026-11-29 | Match (to the official draft) | Medium-high. The final 1607-F.T. text is **not on comtax.wb.gov.in**; only 1406 and 1407 are listed. Secondary sources report identical salaried slabs. |
| PT WB v2 | exemptions | not modelled | Part B: classes already exempt under s.26 notifications 941-F.T. (07-03-1981) and 368-F.T. (28-03-2013), and BSF personnel on active duty, are nil. Armed forces are exempt under s.26(1). | 2026-10-01 | 1407-F.T. Part B; Act s.26 | same; https://comtax.wb.gov.in/Act_Rule_Schedule_Form/PT_Act.pdf | 2026-11-29 | Unsupported | High. The classes in 941-F.T. and 368-F.T. were not read. |

### TN — Tamil Nadu

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| PT TN v1 (active) | slabs (monthly equivalent of half-year) | `[[3500,0],[5000,22.5],[7500,52.5],[10000,115],[12500,171],[null,208]]`, every month | Greater Chennai Corporation, half-year, w.e.f. 01-04-2018: up to ₹21,000 nil; ₹135; ₹315; ₹690; ₹1,025; ₹1,250 above ₹75,000. Divided by 6 that is 22.5 / 52.5 / 115 / 170.83 / 208.33. | 2018-04-01 → 2024-09-30 | TN Urban Local Bodies Act 1998 s.117-B/117-C; GCC rate table | https://chennaicorporation.gov.in/gcc/department/revenue/ | 2026-11-29 | **Mismatch for current payroll** (Oct 2024 onwards); minor mismatch before | High (official GCC). Up to Sep 2024, the rounding is off: 171 × 6 = ₹1,026 (law ₹1,025) and 208 × 6 = ₹1,248 (law ₹1,250). From Oct 2024, the ₹21,001–60,000 half-year bands are under-deducted (see v2). |
| PT TN v2 (proposed) | basis / slabs | `half_yearly`, `[[21000,0],[30000,180],[45000,425],[60000,930],[75000,1025],[null,1250]]` | GCC "w.e.f. II/2024-2025": up to ₹21,000 nil; ₹21,001–30,000 ₹180; ₹30,001–45,000 ₹425; ₹45,001–60,000 ₹930; ₹60,001–75,000 ₹1,025; ₹75,001 and above ₹1,250, per half-year. | 2024-10-01 | GCC Press Release R.D. PT C.No/3555/2026 dated 04-08-2026; GCC revenue page | https://chennaicorporation.gov.in/gcc/pdf/PT_Press_Release.pdf | 2026-11-29 | Match | High (official). The previous pass rated this "secondary"; it is now official. |
| PT TN v2 | deduction_months | `[8, 1]` | "deducted … through the respective pay bills for the months of August and January every year" (r.277(2), TN ULB Rules 2023). August deductions are remitted by 30 September with Form 14. | — | GCC press release citing r.277(2)–(3) | same | 2026-11-29 | Match | High. These are Chennai rates; other urban local bodies notify their own (see §5). |

### GJ — Gujarat

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| PT GJ v1 | slabs | `[[12000,0],[null,200]]` | (A) government and PSU and (B) other salary earners: up to ₹12,000 zero; more than ₹12,000 ₹200 a month. | 01/04/2022 | Rate of Profession Tax (State Govt as designated authority), Commercial Tax Dept | https://commercialtax.gujarat.gov.in/vatwebsite/download/schedule/Rate_of_Profession_Tax.pdf | 2026-11-29 | Match | High (official; the previous pass could not open it). Annual ₹2,400. |
| PT GJ v1 | part month | not modelled | Explanation II: a person who stops being a salary earner before month end pays proportionately less for that month. | 2022-04-01 | same | same | 2026-11-29 | Unsupported | High |

### MP — Madhya Pradesh

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| PT MP v1 (active) | slabs | `[[18750,0],[25000,125],[33333,167],[null,208]]`, `march_amount` 212 | Annual salary: up to ₹2,25,000 nil; above that to ₹3,00,000 ₹1,500 (₹125 a month); above ₹3,00,000 to ₹4,00,000 ₹2,000 (**₹166 a month for eleven months and ₹174 in the twelfth**); above ₹4,00,000 ₹2,500 (₹208 × 11 + ₹212). | 2018-04-01 | MP Vritti Kar (Sanshodhan) Adhiniyam 2018 (Act 20 of 2018) s.5, deemed from 1 Apr 2018 | https://mptax.mp.gov.in/mpvatweb/download/act/pdf/PT-Amendment-Act-2018.pdf | 2026-11-29 | **Mismatch** | High (official gazette, OCR). The middle band charges 167 × 12 = ₹2,004, above the statutory ₹2,000. The bound 33333 should be 33333.33. The top band (208 plus 212 in March) is right. |
| PT MP v2 (proposed) | slabs / month_slabs | `[[18750,0],[25000,125],[33333.33,166],[null,208]]`, month 3: `[…,174],[null,212]` | as above | 2018-04-01 | same | same | 2026-11-29 | Match | High. Treating March as the "twelfth month" assumes an April–March employment year (§5). |
| PT MP | later changes | none | Act 20 of 2023 only omits ss.23, 24 and 26 (offences). Notification CT-15-0001-2025-Sec-1-V-(CT)(08) of 31-03-2026 extends a 2011 s.6 exemption notification (F A-3-28-2011-1-V(05)) to 31-03-2030. No slab change. | — | PRS compilation (gazette scans); MP Gazette (Ex.) 31-03-2026 | https://prsindia.org/files/bills_acts/acts_states/madhya-pradesh/1995/1995MP16.pdf | 2026-11-29 | Match | Medium. The content of the 2011 exemption notification was not read. |
| PT MP | cessation | not modelled | Explanation: liability is reduced proportionately if a person leaves employment before year end. | 2018-04-01 | Act 20 of 2018 | as above | 2026-11-29 | Unsupported | High |

### KL — Kerala

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| PT KL v1 (active) | slabs (monthly equivalent) | `[[1999,0],[2999,20],[4999,30],[7499,50],[9999,75],[12499,100],[16666,125],[20833,166],[null,208]]` | G.O. "Current Rate" column (half-year): up to ₹11,999 nil; ₹120; ₹180; ₹300; 450/600/750 (₹45,000–99,999); ₹1,000; ₹1,250. Divided by 6: 20 / 30 / 50 / 75–100–125 / 166.67 / 208.33. **Replaced from 1 Oct 2024.** | 2016-04-01 (Unverifiable) → 2024-09-30 | G.O.(Rt) No.1149/2024/LSGD dated 27-06-2024 | https://go.lsgkerala.gov.in/files/go20240627_37169.pdf | 2026-11-29 | **Mismatch for current payroll** (Oct 2024 onwards) | High. From Oct 2024, for example, the ₹12,000–17,999 half-year band pays ₹20 a month against ₹53.33. |
| PT KL v2 (proposed) | slabs (monthly equivalent) | `[[1999,0],[2999,53.33],[4999,75],[7499,100],[16666,125],[20833,166.67],[null,208.33]]` | Half-year: up to ₹11,999 nil; ₹12,000–17,999 ₹320; ₹18,000–29,999 ₹450; ₹30,000–44,999 ₹600; ₹45,000–99,999 ₹750; ₹1,00,000–1,24,999 ₹1,000; ₹1,25,000 and above ₹1,250. "From October 1, 2024" (start of the second half-year). | 2024-10-01 | same G.O. (6th SFC recommendation 2.118) | same | 2026-11-29 | Match (amounts); interpretation (timing) | High for amounts. The bands are rounded down by up to ₹0.83 a month (11,999 ÷ 6 = 1,999.83). The law collects per half-year; the engine could use `basis: half_yearly` instead of spreading. |

### AS — Assam

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| PT AS v1 | slabs | `[[15000,0],[24999.99,180],[null,208]]` | "(i) Up to Rs.15,000.00 Nil; (ii) Rs.15,001.00 or more but less than Rs.25,000.00 Rs.180.00 per month; (iii) Rs.25,000.00 and more Rs.208.00 per month" | 2025-04-02 (in force on publication) | eCF No.169350/124 of 01-04-2025, Assam Gazette Ex. No.139 of 02-04-2025 | https://tax.assam.gov.in/GST/FORMATS/No.%20139%20169350-124%20Dated%2001-04-25.pdf | 2026-11-29 | Match | High (official, OCR) |
| PT AS v1 | senior exemption (notes) | "Persons above 60 exempt … switch PT off for them" | Persons above 60 are exempt "**subject to the condition that his gross income does not exceed Rs.5.00 lakhs in a financial year**" (deemed from 1 Apr 2006). | 2006-04-01 | FTX.76/2006/2 of 04-11-2006 (Assam Gazette Ex. No.257 of 10-11-2006) | https://tax.assam.gov.in/circular/circular/apt/notification/aptce/FTX.76_2006_2_20001_aptce.pdf | 2026-11-29 | **Mismatch** (note) / Unsupported | High (official). The pack note and the previous pass (which read only the title) miss the ₹5 lakh condition. |

### BR — Bihar

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| PT BR v1 | basis / slabs | `annual`, `[[300000,0],[500000,1000],[1000000,2000],[null,2500]]` | Schedule: income above ₹3 lakh to ₹5 lakh ₹1,000 a year; above ₹5 lakh to ₹10 lakh ₹2,000; above ₹10 lakh ₹2,500. | Act published 27-05-2011 | Bihar Act 10 of 2011, Schedule and s.4 | https://prsindia.org/files/bills_acts/acts_states/bihar/2011/2011Bihar10.pdf | 2026-11-29 | Match (with caveat) | Medium-high (PRS copy of the gazette). One secondary source (lexplosion, garbled) reports a 20-11-2018 notification raising Sl. No. 2 (₹5–10 lakh) to ₹2,500. **Unverifiable.** Other sources still show ₹2,000. |
| PT BR v1 | income basis | gross salary × 12 | s.2(e): "'Income' means Income as defined under the Income Tax Act, 1961" | — | same | same | 2026-11-29 | Unsupported / interpretation | High that the text says this. The engine uses gross wages. |
| PT BR v1 | deduction_months | `[9]` | r.5(1): deduct from the September salary; deposit by 15 November. r.5(4): liability arising after September, or an increase, is deducted from the February salary. | 2011-09-06 | Bihar Professional Tax Rules 2011 (S.O. 245, 06-09-2011) | https://indiankanoon.org/doc/39327457/ (secondary host) | 2026-11-29 | Match (r.5(1)); Unsupported (r.5(4)) | Medium (rules read only on a secondary host) |
| PT BR v1 | effective_from | 2011-05-27 | The Act commences "on such date as the State Government may, by notification, appoint" (s.1(3)). That notification was not found. | — | Act s.1(3) | same | 2026-11-29 | Unverifiable | History only |

### JH — Jharkhand

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| PT JH v1 | basis / slabs | `annual`, `[[300000,0],[500000,1200],[800000,1800],[1000000,2100],[null,2500]]` | Entry 1, annual salaries: up to ₹3,00,000 nil; ₹3,00,001–5,00,000 ₹1,200; ₹5,00,001–8,00,000 ₹1,800; ₹8,00,001–10,00,000 ₹2,100; above ₹10,00,000 ₹2,500 a year. | appointed day (Unverifiable) | Jharkhand Tax on Professions … Act 2011, Schedule entry 1 | https://ctax.jharkhand.gov.in/documents/10231/16291/Other+Acts+and+Rules/4191b34f-315c-43c9-9ceb-628d3c2cb46a?version=1.2 | 2026-11-29 | Match | Medium. The official host serves the Bill text. |
| PT JH v1 | spreading | no deduction_months (÷12) | s.6 Explanation: tax "shall be charged on monthly basis, but shall be paid by the fifteenth day of the month after the expiry of a quarter". | — | same | same | 2026-11-29 | Match | Medium. 208.33 × 12 = ₹2,499.96 (₹0.04 short of the annual amount). |
| PT JH v1 | effective_from | 2012-02-01 | The appointed-day notification was not found. | — | Act s.1(3) | same | 2026-11-29 | Unverifiable | History only |

### MN — Manipur

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| PT MN v1 | basis / slabs | `annual`, `[[50000,0],[75000,1200],[100000,2000],[125000,2400],[null,2500]]` | Eighth Amendment Act 2012 Schedule A (total gross annual income): up to ₹50,000 nil; to ₹75,000 ₹1,200; to ₹1,00,000 ₹2,000; to ₹1,25,000 ₹2,400; above ₹2,500. | 2012 | Manipur Act 1 of 2012 (Gazette Ex. 199 of 31-08-2012) | https://prsindia.org/files/bills_acts/acts_states/manipur/1981/Manipur%20Act%205%20of%201981.pdf | 2026-11-29 | Match to 2012 text, but **possibly superseded** | High that the 2012 text says this. **The Ninth Amendment Act 2020** (Manipur Act No. 7 of 2020, assent 05-03-2020, Gazette Ex. No.431 of 06-03-2020) substitutes the whole Schedule. Entry 1, salary and wage earners by range of total gross annual income: up to ₹1,00,000 nil; ₹1,00,001–2,00,000 ₹1,800 a year; ₹2,00,001 and above ₹2,500 a year. It comes into force on a date to be notified (s.1(2)). **The commencement notification was not found.** If in force, the pack is wrong for annual incomes of ₹50,001–1,00,000 (should be nil) and ₹1,25,001–2,00,000 (₹1,800, not ₹2,500). |
| PT MN v1 | effective_from | 2012-08-31 | The previous pass read a commencement notification of 28-08-2012 (Gazette Ex. 197) appointing 1 Sep 2012. | 2012-09-01 | (previous evidence, 27-10-2026; not re-read) | http://manipurvat.gov.in/professionaltax.asp (timed out today) | 2026-11-29 | Mismatch (minor, history) | Low-medium |
| PT MN v1 | income definition | gross wages | "Total gross income" excludes overtime, pensions, local, sumptuary, medical, HRA, conveyance and travelling allowances. Tax is fixed on the previous year's income. The 2020 Act adds a definition of "salary" by reference to s.17 of the IT Act. | — | Act s.2(h); Act 7 of 2020 s.2(3) | PRS compilation above | 2026-11-29 | Unsupported | Medium |

### MZ — Mizoram

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| PT MZ v1 | slabs | `[[5000,0],[8000,75],[10000,120],[12000,150],[15000,180],[20000,195],[null,208]]` | Total gross monthly income: up to ₹5,000 nil; above that to ₹8,000 ₹75; to ₹10,000 ₹120; to ₹12,000 ₹150; to ₹15,000 ₹180; to ₹20,000 ₹195; above ₹20,000 ₹208 a month. Optional annual lump sums: 900 / 1,440 / 1,800 / 2,160 / 2,340 / 2,500. | "w.e.f. assessment year 2023-2024 with reference to the total gross income during the return period of 2024-2025" | Taxation Dept notification J.17011/1/2017-TAX of 11-07-2024 (supersedes 24-05-2013) | https://zotax.nic.in/files/tax_schedules/Final%20Profession%20Tax%20Slab%202024.pdf | 2026-11-29 | Match | High (official) |
| PT MZ v1 | effective_from | 2024-07-11 | The effective-date wording is internally inconsistent (see above). | ? | same | same | 2026-11-29 | Unverifiable | It matters only for FY 2023-24 and 2024-25 |
| PT MZ v1 | timing | every month | r.5(1): deduct "in one installment" unless the Commissioner authorises more. Govt DDOs may use up to 2 instalments (regular) or 4 (contract) under Finance OM of 01-06-2022. | — | Rules 1996 (previous evidence) | https://zotax.nic.in/files/rules/The%20Mizoram%20Professions,%20Trades,%20Callings%20and%20Employments%20Taxation%20Rules,%201996.pdf | not re-read | Interpretation | The monthly ₹208 option exists in the notification, so a monthly deduction is defensible. |

### NL — Nagaland

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| PT NL v1 | slabs | `[[3999.99,0],[4999.99,35],[6999.99,75],[8999.99,110],[11999.99,180],[null,208]]` | "(i) Less than ₹4,000 Nil (ii) ₹4,000 or more, but less than ₹5,000 35 per mensem (iii) ₹5,000 or more, but less than ₹7,000 75 (iv) ₹7,000 or more, but less than ₹9,000 110 (v) ₹9,000 or more, but less than ₹12,000 180 (vi) ₹12,000 or more 208" | — | Commissioner of State Taxes Public Notices CT/LEG/P.TAX/2/2022 of 10-12-2024 and Sep 2025 (Act Schedule as amended) | https://nagalandtax.nic.in/docs/P_TAX_Public_Notice.pdf · https://nagalandtax.nic.in/docs/Public%20notice%20on%20P%20Tax%20.pdf | 2026-11-29 | Match | High (official). The undated department rate sheet (https://nagalandtax.nic.in/docs/Professional%20Tax%20%20Rate.pdf) says "more than ₹4,000 but less than ₹5,000", which leaves the exact band edges undefined. The notices' wording is the one used. |
| PT NL v1 | effective_from | 2013-01-09 | The previous pass read the Fourth Amendment Ordinance as published 23-01-2012 "with immediate effect" (later Act 5 of 2012). | 2012-01-23? | previous evidence (not re-read) | — | 2026-11-29 | Unverifiable | History only |

### PB — Punjab (State Development Tax in place of PT)

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| PT PB v1 | slabs | `[[null,200]]` | Schedule S.No.1: persons assessable under the head "Income from Salaries and/or Wages": ₹200 a month. The 2025 amendment adds S.No.3: ₹2,200 a year for those opting for a lump sum, paid by 30 April. | 2018-04-19 (in force on publication) | PSDT Act 2018 s.1(3), s.4, Schedule; PSDT (Amendment) Bill 2025 as passed (No. 17-PLA-2025), commencement by notification | https://psdt.punjab.gov.in/docs/Punjab_State_Development_Tax_2018.pdf · https://www.punjabassembly.gov.in/images/docs/AssemblyFiles/16/179/20250711/Documents/17%20PLA%20passed%20Bill%202025.pdf | 2026-11-29 | Match | High |
| PT PB v1 | effective_from | 2025-04-01 | The levy has been in force since 19-04-2018 (gazette publication). | 2018-04-19 | Act s.1(3) | same | 2026-11-29 | Mismatch (history only) | High. It matters only for runs before April 2025. |
| PT PB v1 | min_annual_salary | `{new: 475000, old: 300000}` | s.4(3): payable only where taxable income for the year, before the PSDT deduction, exceeds the maximum amount not chargeable to income tax by the PSDT payable. The official FAQ says "net taxable income … calculated after deducting all the permissible exemptions and deductions". | 2018-04-19 | Act s.4(3); PSDT FAQ | https://psdt.punjab.gov.in/docs/FrequentlyAskedQuestionApproved.pdf | 2026-11-29 | Unsupported (approximation) | High that the test is taxable income, not gross salary. The figures (basic exemption plus standard deduction) are a gross-salary proxy. They ignore Chapter VI-A deductions (old regime) and the senior (₹3 lakh) and super-senior (₹5 lakh) limits. |
| PT PB v1 | senior exemption (notes) | "Senior citizens exempt (2025): switch PT off for them" | s.4(2) (2018, not 2025): "Senior citizens shall, however, be exempted as per the Income Tax Act, 1961". The official FAQ Q4 says senior citizens are **not** exempt outright; they are liable if net taxable income exceeds the senior-citizen threshold. The 2025 amendment does not touch this. | 2018-04-19 | Act s.4(2); PSDT FAQ Q4 | same | 2026-11-29 | **Mismatch** (note) | High (official FAQ). Switching PT off for every senior under-deducts for seniors above their IT threshold. |

### PY — Puducherry

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| PT PY v1 | basis / slabs | `half_yearly`, `[[99999,0],[200000,250],[300000,500],[400000,750],[500000,1000],[null,1250]]` | Half-year income: up to ₹99,999 nil; ₹1,00,000–2,00,000 ₹250; ₹2,00,001–3,00,000 ₹500; ₹3,00,001–4,00,000 ₹750; ₹4,00,001–5,00,000 ₹1,000; ₹5,00,001 and above ₹1,250 ("minimum half yearly rates"). | 2017-05-17 (municipalities); 2017-05-11 (panchayats) | Puducherry Municipalities (Amendment) Act 2017; Village and Commune Panchayats (Amendment) Act 2017; Finance G.O.Ms.No.24/F3/2017 of 04-07-2017 | https://finance.py.gov.in/sites/default/files/proftaxgo04jul17.pdf | 2026-11-29 | Match | High (official). The LAD guide (https://lad.py.gov.in/sites/default/files/ladprofessionaltaxrules.pdf) labels the same column "**Maximum** Half-Yearly Tax", which conflicts with the G.O.'s "minimum". See §5. |
| PT PY v1 | deduction_months | `[9, 3]` | The law fixes no month. The employer deducts "on receipt of a requisition from the Commissioner"; a statement is due after every half-year (Apr–Sep, Oct–Mar). For government DDOs (G.O. 24/F3/2017), the deduction is quarterly from the May, August, November and February salaries. | — | LAD guide; G.O. 24/F3/2017 para 3 | same | 2026-11-29 | Unverifiable (product choice) | Medium. Sep and Mar are reasonable but not legal dates. Liability needs at least 60 days in the half-year (not modelled). |

### SK — Sikkim

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| PT SK v1 | slabs | `[[20000,0],[30000,125],[40000,150],[null,200]]` | "(i) Rs.20000 or less Nil (ii) Rs.20001 or more, but less than Rs.30001 Rs.125 per month (iii) Rs.30001 or more, but less than Rs.40001 Rs.150 (iv) Rs.40001 and more Rs.200" | appointed day | Sikkim Act 5 of 2006 Schedule (column headed "Rate of tax (Proposal)") | https://prsindia.org/files/bills_acts/acts_states/sikkim/2006/2006SK5.pdf | 2026-11-29 | Match | Medium. Only fractional rupees fall in the boundary gaps (₹30,000.01–30,000.99 is band (ii) in law, band (iii) in the pack). No revision was found. The 2006-04-01 start date is Unverifiable (s.1(3), appointed day). Armed forces are exempt (s.33). |

### TR — Tripura

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| PT TR v1 | slabs | `[[7500,0],[15000,150],[null,208]]` | "(i) Up to Rs.7,500 Nil (ii) Rs.7,501 and above and upto Rs.15,000 (Rs.150 per month) (iii) Rs.15001 and above (Rs.208 per month)". The 7,501 wording comes from the corrigendum of 30-10-2018. | 2018-07-25 (on publication) | Notification F.II-1(7)-TAX/99(P-I) of 25-07-2018, Tripura Gazette Ex. No.443; corrigendum Ex. No.1031 of 30-10-2018; reflected in the 2021 Amendment Rules forms (Gazette 11-01-2021) | https://taxes.tripura.gov.in/sites/default/files/2024-04/PTAX_NOTF_2_up.pdf · https://taxes.tripura.gov.in/sites/default/files/2024-04/PTAX_NOTF_3_up.pdf · https://taxes.tripura.gov.in/sites/default/files/2024-04/2_1.pdf | 2026-11-29 | Match | High (official, OCR). **The previous pass's source URL is wrong**: "Notification on Revision of Rate of Professions Tax (Salary & Wages earners).pdf" is the **2004** schedule (in force 01-04-2004, ₹2,500-and-above bands), not the 2018 one. |

### Proposed versions (summary)

TN v2, MP v2 and KL v2 match the law. WB v2 matches the official draft and the secondary reports of the final. All four are `proposed`, so payroll still runs TN v1, MP v1, KL v1 and WB v1. Each of those four active versions is wrong for current or recent periods (see §3).

---

## 2. Levying states (catalogue `reports/in.php` → `states.*.pt`)

"Not re-verified" means this pass found no new evidence and did not repeat the catalogue's budget-document check. The catalogue's own evidence stands.

| Code | State / UT | Catalogue levied? | Verified levied (29 Nov 2026)? | Source | Result |
|---|---|---|---|---|---|
| AN | Andaman & Nicobar | No | Not re-verified | catalogue (2026-27 budget) | Match (not re-verified) |
| AP | Andhra Pradesh | Yes | Yes | apct First Schedule | Match |
| AR | Arunachal Pradesh | No (secondary only) | Not re-verified; no levy found | — | Unverifiable (no official source either way) |
| AS | Assam | Yes | Yes | Assam Gazette Ex.139/2025 | Match |
| BR | Bihar | Yes | Yes | Bihar Act 10 of 2011 | Match |
| CH | Chandigarh | No | Not re-verified (PSDT extends only to Punjab and Punjab Govt offices in the capital, s.1(2)) | PSDT Act s.1(2) | Match |
| CG | Chhattisgarh | No (all exempt since 1 Apr 2011) | Secondary only (F-10/22/2011/CT/V(22)); Act dormant, not repealed | TaxGarden, SAP KB | Match (secondary) |
| DH | DNH & DD | No | Not re-verified | catalogue | Match (not re-verified) |
| DL | Delhi | No | Not re-verified | catalogue | Match (not re-verified) |
| GA | Goa | No | Not re-verified | catalogue | Match (not re-verified) |
| GJ | Gujarat | Yes | Yes | Commercial Tax Dept rate schedule (2022) | Match. Confidence can be raised to official. |
| HR | Haryana | No | Not re-verified | catalogue | Match (not re-verified) |
| HP | Himachal Pradesh | No | Not re-verified | catalogue | Match (not re-verified) |
| JK | Jammu & Kashmir | No | Not re-verified. The 2005 J&K PT Act is on India Code, but no schedule or collection was found (previous pass). | India Code (previous pass) | Match, with an open question (§5) |
| JH | Jharkhand | Yes | Yes | ctax.jharkhand.gov.in Act | Match |
| KA | Karnataka | Yes | Yes | Acts 14/2023, 33/2025 | Match |
| KL | Kerala | Yes | Yes | G.O. 1149/2024 | Match |
| LA | Ladakh | No | Not re-verified | catalogue | Match (not re-verified) |
| LD | Lakshadweep | No | Not re-verified | catalogue | Match (not re-verified) |
| MP | Madhya Pradesh | Yes | Yes | Act 20 of 2018 | Match |
| MH | Maharashtra | Yes | Yes | Act XIX of 2023 | Match |
| MN | Manipur | Yes | Yes | Acts 1/2012 and 7/2020 | Match on the levy. The catalogue note quotes the 2012 slabs, which may be superseded (§3). |
| ML | Meghalaya | Yes (CONFLICTING_SOURCES, empty note) | **Yes**: Act 15 of 2022 is in force "at once"; registration and enrolment operate (Rules amended 18-01-2023; ease-of-business notifications 15-10-2024). **Rates Unverifiable**: s.4 now says "rates as may be notified" and the Schedule was omitted; no rate notification was found. | https://prsindia.org/files/bills_acts/acts_states/meghalaya/2022/Act15of2022Meghalaya.pdf · https://www.meghalaya.gov.in/sites/default/files/rules/Notification_ERTS_T_122_2021_Pt_I_33.pdf · https://megpns.gov.in/gazette/2012/06/14-06-12-IV.pdf | Match on the levy; **Missing** rule in `in.php` |
| MZ | Mizoram | Yes | Yes | J.17011/1/2017-TAX (2024) | Match |
| NL | Nagaland | Yes | Yes | Public notices 2024/2025 | Match |
| OD | Odisha | No, repealed from 2026-04-01 | **Repealed**: Repeal Act 2026, assent 15-10-2026, Ex. Gazette No.4793 of 23-10-2026, deemed in force 1 Apr 2026; repeals Ordinance 02 of 2026, with savings | https://finance.odisha.gov.in/sites/default/files/2026-11/PT%20Repeal%20Act%202026.pdf | Match |
| PY | Puducherry | Yes | Yes (local body) | G.O.Ms.24/F3/2017 | Match |
| PB | Punjab | Yes (PSDT) | Yes | PSDT Act 2018 | Match |
| RJ | Rajasthan | No | Not re-verified | catalogue | Match (not re-verified) |
| SK | Sikkim | Yes | Yes | Sikkim Act 5 of 2006 | Match |
| TN | Tamil Nadu | Yes | Yes (local body) | GCC press release 04-08-2026 | Match. Confidence can be raised to official. |
| TG | Telangana | Yes | Yes | tgct First Schedule | Match |
| TR | Tripura | Yes | Yes | Gazette Ex. 443/2018 | Match |
| UP | Uttar Pradesh | No | Not re-verified | catalogue | Match (not re-verified) |
| UK | Uttarakhand | No | Not re-verified | catalogue | Match (not re-verified) |
| WB | West Bengal | Yes | Yes | 756-L, 1406-F.T., 1407-F.T. | Match |

The catalogue marks **20** states as levying. `in.php` has PT rules for **19**: Meghalaya has none, so payroll raises a missing-rule exception there. No state or UT was found to have introduced PT on salaries in 2025–26. The only abolition found is Odisha's.

---

## 3. Discrepancies

| # | State / rule | Parameter | Pack | Believed correct | Source | Confidence |
|---|---|---|---|---|---|---|
| D1 | WB v1 (active) | whole rule from 2026-10-01 | old 5-band slabs still apply (v2 is only `proposed`) | From 1 Oct 2026: `[[20000,0],[30000,100],[50000,140],[100000,170],[null,208]]` (= v2). s.3(2) was substituted from 1 Oct 2026 by 1406-F.T., so v1 has no legal basis after 30 Sep 2026. | 1406-F.T., 756-L, 1407-F.T. (official); 1607-F.T. final (secondary) | High that v1 is stale; medium-high for the v2 slabs |
| D2 | TN v1 (active) | slabs from 2024-10-01 | 2018 Chennai rates ÷6, every month | v2: half-yearly 180 / 425 / 930 / 1,025 / 1,250, deducted from the August and January pay bills | GCC press release 04-08-2026 (official) | High |
| D3 | TN v1 | rounding (to 2024-09-30) | 171 and 208 a month | 170.83 and 208.33 (half-year ₹1,025 and ₹1,250) | GCC revenue page | High (₹1–2 a half-year) |
| D4 | KL v1 (active) | slabs from 2024-10-01 | pre-2024 rates | v2 (amounts 53.33 / 75 / 100 / 125 / 166.67 / 208.33 a month equivalent) | G.O.(Rt) 1149/2024/LSGD (official) | High |
| D5 | MP v1 (active) | middle band | 167 every month (₹2,004 a year); bound 33333 | 166 × 11 + 174 in March (₹2,000); bound 33333.33 (= v2) | MP Act 20 of 2018 (official) | High |
| D6 | KA v1 | february_amount | 300 from 2023-04-01 | No February amount from 2023-04-01 to 2025-03-31; ₹300 from 2025-04-01 | Acts 14/2023 and 33/2025 (official) | High (history only) |
| D7 | KA v1 | slab bound | `[24999, 0]` | `[24999.99, 0]` ("₹25,000 and above" is taxed) | Act 14/2023 | High (fractional wages only) |
| D8 | MN v1 | slabs | 2012 five-band annual schedule | Possibly Act 7 of 2020: up to ₹1,00,000 nil; ₹1,00,001–2,00,000 ₹1,800; above ₹2,00,000 ₹2,500 a year, **if a commencement notification exists** | Manipur Gazette Ex. No.431, 06-03-2020 (official text); commencement not found | Medium that review is needed; whether it is in force is unknown |
| D9 | MN v1 | effective_from | 2012-08-31 | 2012-09-01 (appointed day) | previous pass, gazette Ex. 197 (not re-read) | Low-medium |
| D10 | AS v1 | notes (senior) | 60+ exempt outright | 60+ exempt only if gross income ≤ ₹5 lakh in the financial year | FTX.76/2006/2 (official) | High |
| D11 | PB v1 | notes (senior) | seniors exempt; switch PT off | Not exempt outright: liable if net taxable income exceeds the senior IT threshold (s.4(2) and FAQ Q4) | PSDT Act 2018; official FAQ | High |
| D12 | PB v1 | effective_from | 2025-04-01 | 2018-04-19 (levy start). Fine for current periods. | Act s.1(3) | High (history only) |
| D13 | ML | rule | none | Rule needed (levy active), but rates are **Unverifiable**. The last official schedule is the 2012 12-band annual one (JHADC adoption, Gazette 14-06-2012): up to ₹50,000 nil; 200; 300; 500; 750; 1,000; 1,250; 1,500; 1,800; 2,100; 2,400; above ₹5,00,000 ₹2,500. It was omitted from the Act in 2022 with no replacement notification found. | Act 15/2022; megpns gazette 2012 | Missing; low confidence on any value |
| D14 | PY v1 | deduction_months | `[9, 3]` | No statutory month (deducted on requisition); government payroll uses May/Aug/Nov/Feb | LAD guide; G.O. 24/F3/2017 | Medium (product choice, not law) |
| D15 | BR v1 | Sl. No. 2 amount | 2,000 | 2,000 per the 2011 Act; a 20-11-2018 amendment to ₹2,500 is reported by one garbled secondary source | Act 10/2011 (official); lexplosion (secondary) | Low; needs the 2018 notification |

The engine's own limits (§4) are not repeated here. Effective-date gaps that affect history only (AP, BR, JH, SK, NL, MZ) are marked Unverifiable in §1.

---

## 4. Rule shapes the engine cannot express

1. **Exemptions by person** (age, disability, family, service). There is no rule parameter; the only lever is turning PT off per employee.
   - MH: benchmark disability, or parent of a child with benchmark disability (s.27A(c)); 65+ per previous research, not re-read.
   - KA: about 40% disability; blind, deaf and dumb; a single child with sterilisation certificate; armed forces (FAQ).
   - AS: 60+ **with gross income ≤ ₹5 lakh** (needs an income condition, not just an age).
   - WB: Part B notified classes and BSF.
   - Armed forces in BR, NL, SK, MN, MZ (MZ also co-operative societies).
2. **An income-tax test** (PB: only where IT-taxable income exceeds the exemption limit, with senior and super-senior limits). `min_annual_salary` on gross salary is only a proxy.
3. **Income definitions that differ from gross PT wages:**
   - BR: income as defined in the IT Act.
   - KL: excludes HRA, CCA, conveyance and travelling allowance.
   - MN: excludes overtime, pensions, local, sumptuary, medical, HRA, conveyance and travel allowances.
   - Previous-year income (MN, MZ) and income from all sources (MZ).
4. **Pro-rata for a part month or leaving** (GJ Explanation II; MP Explanation).
5. **A "twelfth month" tied to the employee's year** (MP). `month_slabs[3]` assumes an April–March year; joiners and leavers would need a top-up in their own final month.
6. **Catch-up or true-up months** (BR r.5(4): liability arising after September goes to the February salary).
7. **Rates set by the local body:**
   - TN: each urban local body, and panchayats separately.
   - KL: within the G.O. maximum.
   - PY: minimum (or maximum) rates.
   - ML: Autonomous District Councils adopt rates and handle registration separately.
   - The engine has one rule per state.
8. **Half-yearly liability rules:**
   - PY needs 60 days' presence in the half-year.
   - KL v2 is modelled as a monthly spread, which is wrong for joiners and leavers.
   - TN v2 projects the half-year from one month's wage × 6.
9. **Optional annual lump sums or instalment authorisations** (MZ lump sums and one-instalment default; PB ₹2,200 lump sum).
10. **Employer- or entity-level PT** (WB Part C companies and directors; KA GST-registered persons; MN contractors and directors). This is outside an employee-deduction engine.
11. **Multiple employers / self-payment certificates** (WB s.4 proviso; BR s.5; PB s.5; MN s.3A). These need a per-employee "self-pays" flag.

---

## 5. Unresolved interpretations needing qualified review

1. **Manipur Ninth Amendment Act 2020.** Was a commencement notification issued under s.1(2)? If yes, from when, and do the new salary bands (₹1 lakh / ₹2 lakh) replace the 2012 bands? The Manipur e-gazette search failed from this environment; manipurvat.gov.in timed out.
2. **West Bengal 1607-F.T.** The final text is not on comtax.wb.gov.in. Confirm the salaried slabs and the Part C start date (draft: 1 Oct 2026; TeamLease on the final: 1 Apr 2027).
3. **Meghalaya.**
   - Has any rate notification been issued under the new s.4 (since 27-09-2022)?
   - If not, does any rate apply? The Schedule was omitted outright, with a saving only for Ordinance actions.
   - How do Autonomous District Council areas apply their own adopted schedules?
4. **Punjab PSDT.**
   - What is the threshold under the new regime: basic exemption ₹4 lakh, or nil tax after the s.87A rebate?
   - The Act refers to the "Income Tax Act, 1961", which was replaced by the Income-tax Act, 2025 from 1 Apr 2026.
   - How should employers apply the test before knowing the year's taxable income?
5. **Bihar.**
   - Does "income" (as defined in the IT Act) mean gross salary or taxable income?
   - Is the reported 20-11-2018 schedule amendment real?
   - How should the February true-up work?
6. **Mizoram.** What is the effective date of the 2024 schedule ("AY 2023-24 … return period 2024-25")? Is monthly deduction allowed without the Commissioner's authorisation for private employers?
7. **Puducherry.**
   - Are the 2017 rates minimum (Finance G.O.) or maximum (LAD guide)?
   - Do local bodies levy different rates?
   - When should a private employer deduct without a requisition?
8. **Tamil Nadu.** Applying Greater Chennai rates statewide is an approximation. Coimbatore, Madurai and other corporations, municipalities and town panchayats, and village panchayats (separate Act), need their own schedules.
9. **Kerala.** Does each local body adopt the G.O. rates exactly? Should the half-year be paid in August and February, as the Panchayat Raj Act requires, rather than spread? Which allowances are excluded in municipalities?
10. **Madhya Pradesh.**
    - How does the "twelfth month" apply to mid-year joiners and leavers?
    - What does the 2011 s.6 exemption notification, extended to 31-03-2030, actually exempt?
11. **Nagaland.** At exactly ₹4,000, ₹5,000 and so on, the public notices and the rate sheet word the band edges differently. The effective date of the 2012 Fourth Amendment is also unsettled.
12. **AP and TG.** The exemption G.O.s (disability, senior citizens, etc.) under s.31 were not read.
13. **Jammu & Kashmir.** The 2005 Act is on the statute book. Confirm that no schedule has been notified and nothing is collected.
14. **Chhattisgarh.** The 2011 blanket exemption was read only from secondary sources and a non-government scan.
15. **Karnataka.** Confirm whether any senior-citizen exemption exists. It is absent from the official FAQ.

### Corrections to the previous pass (`2026-11-28-statutory-review/research-pt.md`)

- **Tripura:** the cited "2018" URL is the 2004 notification. The 2018 notification is `PTAX_NOTF_2_up.pdf` (Gazette Ex. No.443, 25-07-2018), with the corrigendum in `PTAX_NOTF_3_up.pdf`.
- **Assam:** the 60+ exemption is conditional on gross income ≤ ₹5 lakh, not unconditional.
- **Punjab:**
  - The senior-citizen clause is in the 2018 Act s.4(2), not the 2025 amendment.
  - The official FAQ says seniors are not exempt outright.
  - The 2025 Bill commences on notification; it is not in force on assent.
- **Manipur:** the Ninth Amendment 2020 is now read. It substitutes the whole Schedule with new salary bands, so the 2012 slabs may be outdated, pending commencement.
- **Tamil Nadu:** the rates and the August/January deduction are now confirmed officially (GCC press release of 04-08-2026). This is no longer secondary.
- **Gujarat:** the official rate schedule is now read and confirms the rule.
- **Karnataka:** the "senior citizens 60+" exemption is not supported by the official FAQ.
- **West Bengal:** WB Finance Act 2026 s.2(1), 2(2)(a) and 2(4) are in force from 1 Oct 2026 (1406-F.T., official). This makes WB v1 legally stale from October 2026, whatever the status of 1607-F.T.
- **Madhya Pradesh:** the "2026 amendment" Taxfra mentions is the 31-03-2026 exemption-extension notification. The slabs are unchanged.
