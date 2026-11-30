# Labour welfare fund (LWF): baseline audit, 29 Nov 2026

Scope: every `'code' => 'LWF'` rule in `database/data/compliance/in.php` (active and proposed) and `states.*.lwf` in
`database/data/compliance/reports/in.php`. Parameters are read as `StatutoryEngine::labourWelfareFund()` reads them:
`months` = payroll months the deduction is taken in; flat `employee_amount` / `employer_amount` per such month;
`employee_rate` + `employee_cap` + `employer_multiplier` (Haryana); `wage_ceiling` / `wage_floor` (null = none).

Payroll only resolves `status = active` versions (`ComplianceRules::resolve()`), so "pack value" below means the value
payroll uses **as seeded**, unless the row says "proposed". I did not look at the database; a version approved there
would change what payroll uses.

Research only. No code or data file was changed. Every row was checked on **2026-11-29**.

**Confidence**
- **High**: read in an Act, bill as enacted, gazette, or the state board's own page, fetched today.
- **Medium**: official text read, but one link is secondary (for example the commencement date, or a statute transcription).
- **Low**: secondary sources only (payroll vendors, consultancies, CalcGuru-type explainers).

**Could not reach today.** `indiacode.nic.in` returned 403. `labour.wb.gov.in` has been redesigned (its server says 23-11-2026), and the old notice PDF paths now return the new site's front page. `kygcms.tn.gov.in` refused the connection. `public.mlwb.in` and `olwboard.labdirodisha.gov.in` have broken TLS. `wblwb.org` serves unrelated pharmacy spam links, so treat it as compromised. For `pblabour.gov.in` I completed the missing intermediate certificate from the issuer's published URL; verification stayed on.

---

## 1. State-by-state verification

### Maharashtra (MH)

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| LWF MH v1 (active) | employee_amount | 25 | ₹25 every six months | Half-year ending 30-06-2024 (Act published 18-03-2024) | Mah. LWF Act 1953 s.6BB(2)(a) as substituted by Mah. Act XXV of 2024 | https://mls.org.in/assembly-bill/2024/Intro%20Copy/HB%203151%20Bill%20No.%2010%20Eng..pdf | 2026-11-29 | Match | High. Bill text read. The Act number and the 18-03-2024 publication come from the PRS consolidated-Act listing ("25 of 2024") and vendor copies. |
| LWF MH v1 | employer_amount | 75 | Three times the employee amount = ₹75 | as above | s.6BB(2)(b) as substituted | as above | 2026-11-29 | Match | High |
| LWF MH v1 | months | [6, 12] | Every six months, for employees on the register on 30 June and 31 December | — | s.6BB(2)(a) | as above | 2026-11-29 | Match | High |
| LWF MH v1 | wage_ceiling | null | No general ceiling. The old ₹3,000 slab (₹6 or ₹12) was removed by the 2024 Act | — | s.6BB(2) old and new text, both in the Bill | as above | 2026-11-29 | Match | High |
| LWF MH v1 | effective_from | 2015-01-01 | ₹25/₹75 apply from the June 2024 half. Before that: ₹6/₹18 (wages ≤ ₹3,000) and ₹12/₹36 (wages > ₹3,000), unchanged since 2003 | 2024-03-18 (Act); first half-year June 2024 | Bill's extract of the old s.6BB(2) and its statement of objects ("no increase … since year 2003") | as above | 2026-11-29 | Mismatch | High. Matters only for back-dated runs before June 2024. |
| LWF MH v1 | exclusion | not modelled | Excludes persons employed mainly in a managerial capacity, supervisors earning > ₹3,500 a month (or doing mainly managerial work), and apprentices | — | s.2(2) | https://lawgist.in/states/maharashtra/maharashtra-labour-welfare-fund-act-1953/2 | 2026-11-29 | Unsupported | Medium. Secondary transcription of the statute. |
| — | future change | — | Proviso: the Government may raise the employee rate once every three years, by up to 30% | — | s.6BB(2)(a) proviso | Bill URL | 2026-11-29 | — | No notification found. The earliest likely raise is about 2027. |

### Karnataka (KA)

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| LWF KA v1 (active) | employee_amount / employer_amount | 20 / 40 | ₹50 / ₹100 a year (State Government ₹50) | 2025-01-10 | Karnataka LWF Act 1965 s.7A(2) as amended by the KLWF (Amendment) Act 2024 (Karnataka Act 05 of 2025), Gazette Extraordinary 10-01-2025, "shall come into force at once" | https://klwb.karnataka.gov.in/uploads/Contribution%202025%20Press%20Note%20&%20Gazette%20Copy_1765191206.pdf | 2026-11-29 | Mismatch | High. Gazette scan OCR'd. The KLWB press note of 05-12-2025 applies ₹50/₹100 to calendar year 2025, due 15-01-2026. As seeded, payroll still uses v1 for Dec 2025 and Dec 2026. |
| LWF KA v2 (proposed) | employee_amount / employer_amount | 50 / 100 | ₹50 / ₹100 | 2025-01-10 | as above | as above | 2026-11-29 | Match | High. Not used by payroll until it is activated. |
| LWF KA v1/v2 | months | [12] | Payable for every employee on the register on 31 December of the year; paid by 15 January | — | s.7A(2), (3) (Bill 68 of 2025 annexure reproduces the current text) | https://prsindia.org/files/bills_acts/bills_states/karnataka/2025/Bill68of2025KA.pdf | 2026-11-29 | Match | High for the 31 December register date. The "December wages only" proviso, s.7A(4), is quoted in the pack's evidence; I did not re-read it. |
| LWF KA v1/v2 | wage_ceiling | null | None. "Employee" = any person employed for wages to do skilled or unskilled, manual or clerical work | — | s.2 | Indian Kanoon copy (search snippet) | 2026-11-29 | Match | Low. Managerial and supervisory staff fall outside on function, not on a wage test. |
| LWF KA v2 | coverage | not modelled | From the commencement of the KLWF (Amendment) Act 2025, s.2(4)(iii) establishments employing "ten or more persons" (was "more than fifty"). Online payment allowed | 2026-01-07 (secondary) | LA Bill 68 of 2025, cl. 2–3; enactment reported as Karnataka Act 05 of 2026, DPAL 82 SHASANA 2025, 07-01-2026 | Bill URL above; https://ascent-hr.com (secondary) | 2026-11-29 | Unsupported | Bill text: High. Enactment and date: Low. First affected year: calendar 2026, deducted Dec 2026. The engine applies LWF by establishment profile, not headcount. |
| LWF KA v2 | effective_from | 2025-01-10 | Act in force 10-01-2025. Whether ₹50/₹100 also applies to the CY2024 dues paid by 15-01-2025 is not settled | 2025-01-10 | as above | as above | 2026-11-29 | Unverifiable | Medium. The pack applies v2 from Dec 2025 onwards, which is the safe reading. |

### Telangana (TG)

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| LWF TG v1 (active) | employee_amount / employer_amount | 2 / 5 | ₹2 / ₹5 a year | Since TG formation (02-06-2014; adaptation G.O.Ms. 6 of 2016, secondary) | Telangana LWF Act 1987 s.10(1): "two rupees per year … five rupees per year" | https://labour.telangana.gov.in/content/ActsRules/TELANGANA%20LABOUR%20WELFARE%20FUND%20ACT,%201987.htm | 2026-11-29 | Match | High. The Labour Department's own copy of the Act. AP's 2015 increase did not extend to Telangana. No amendment found. |
| LWF TG v1 | months | [12] | Annual; employees on the register on 31 December; Form F by 31 January | — | LWF Rules 1988 r.6 (via the catalogue and secondary sources) | https://calcguru.in/?p=8410 | 2026-11-29 | Match | Medium. The Act says "per year"; the timing comes from the Rules (secondary). |
| LWF TG v1 | wage_ceiling | null | None. Excludes managerial staff, supervisors earning > ₹1,600 a month (or doing mainly managerial work), apprentices and part-timers; requires 30 days' employment in 12 months | — | s.2(2) | TG Act URL above | 2026-11-29 | Match (ceiling) / Unsupported (exclusions) | High |
| LWF TG v1 | effective_from | 2015-01-01 | 2014-06-02 | — | — | — | 2026-11-29 | Match | Immaterial: the amounts did not change. |

### Delhi (DL)

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| LWF DL v1 (active) | employee_amount / employer_amount | 0.75 / 2.25 | ₹0.75 / ₹2.25 every six months (Government ₹1.50) | Long-standing | Bombay LWF Act 1953 as extended to Delhi; Delhi LWF Rules 1997 | https://dlwb.delhi.gov.in/dlwb/constitution-labour-welfare-fund-national-capital-territory-delhi-notification-ii | 2026-11-29 | Match | High. DLWB page, last updated 18-11-2026. |
| LWF DL v1 | months | [6, 12] | Register as on 30 June and 31 December; paid before 15 July and 15 January | — | as above | as above | 2026-11-29 | Match | High |
| LWF DL v1 | wage_ceiling | null | None. Excludes managerial staff, and supervisors earning > ₹2,500 a month. Only establishments employing 5 or more | — | as above | as above | 2026-11-29 | Match (ceiling) / Unsupported (exclusions) | High. The previous pass rated the ₹2,500 limit "Keka, unverified"; it is on the official page. |

### Tamil Nadu (TN)

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| LWF TN v1 (active) | employee_amount / employer_amount | 20 / 40 | ₹20 / ₹40 a year (Government ₹20) | 2022-12-02 | TN LWF Rules 1973 r.11-A as amended by G.O.(Ms) 161, LW&SD (G2), 02-12-2022; TN Gazette Extraordinary Part III s.1(a), 02-12-2022 (SRO A-26(b)/2022), in force from publication. s.15(1) ceilings ₹50/₹100/₹50 (TN Act of 2021) | https://www.lwb.tn.gov.in/uploads/labo_205/subpage_files/GO_161.pdf ; https://www.lwb.tn.gov.in/uploads/labo_205/subpage_files/Gazette_538.pdf | 2026-11-29 | Match | High. G.O. and gazette OCR'd; both are hosted by the TN Labour Welfare Board. |
| LWF TN v1 | effective_from | 2015-01-01 | ₹10/₹20 from 23-01-2015 (G.O.Ms.16 of 20-01-2015) to 01-12-2022; ₹20/₹40 from 02-12-2022 | 2022-12-02 | r.11-A footnotes in the Board-hosted Rules; Labour Department rate table | https://www.lwb.tn.gov.in/uploads/labo_205/subpage_files/Tamil_Nadu_Labour_Welfare_Fund_Rules_1973.PDF ; https://labour.tn.gov.in/tnlabour_welfarefund.php | 2026-11-29 | Mismatch | High. Matters for back-dated runs 2015–2022. The Labour Department page still shows ₹10/₹20/₹10 (stale). |
| LWF TN v1 | months | [12] | Conflict. r.12(1) in the Board-hosted Rules: deducted from **June** wages for employees on the register on 30 June; paid before **31 July**. Board practice reported by secondary sources: 2025 contribution payable by 31 January 2026 | — | r.12(1) (Board-hosted copy, an Indian Kanoon print); Praans and other vendor notices | Rules URL above | 2026-11-29 | Unverifiable | Medium. The only official text I could read says June. An amended r.12 (31 Dec / 31 Jan), reported from India Code, was not reachable. Needs qualified review. |
| LWF TN v1 | wage_ceiling | null | None. Supervisors above ₹15,000 excluded (TN Act 8 of 2018), plus managerial staff | — | secondary | https://calcguru.in/?p=8387 | 2026-11-29 | Match (ceiling) / Unsupported (exclusions) | Low for the ₹15,000 figure. |

### Gujarat (GJ)

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| LWF GJ v1 (active) | employee_amount / employer_amount | 6 / 12 | Act: ₹3 / ₹6 every six months. Proviso: Government may raise the employee rate up to ₹6 by notification, employer twice → ₹6 / ₹12 (the statutory maximum) | Dec 2016 (secondary) | Bombay LWF Act 1953 (Gujarat) s.6-B(2) as substituted by Guj. Act 5 of 2005 (w.e.f. 31-12-2004) | https://glwb.gujarat.gov.in/images/glwb/pdf/Bombay-labour-welfare-fund-act-1953.pdf ; https://www.simpliance.in/India/LEI/govt_notification/gujarat/amendment-to-gujarat-labour-welfare-fund-34 | 2026-11-29 | Match | Medium. GLWB's Act copy OCR'd (official). The ₹6/₹12 notification itself was not found; vendors agree on "from December 2016". |
| LWF GJ v1 | months | [6, 12] | Every six months, for employees on the register in June and December; paid before 15 July and 15 January | — | s.6-B(2), (3) | GLWB Act URL | 2026-11-29 | Match | High |
| LWF GJ v1 | wage_ceiling | null | None. Excludes managerial staff and supervisors earning > ₹3,500 a month | — | s.2(2) (Gujarat) | GLWB Act URL | 2026-11-29 | Match (ceiling) / Unsupported (exclusions) | High |
| LWF GJ v1 | effective_from | 2015-01-01 | ₹3/₹6 until the Dec 2016 notification | ~2016-12 | as above | as above | 2026-11-29 | Mismatch | Medium. Matters only for back-dated runs (June 2015 – June 2016). |

### Haryana (HR)

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| LWF HR v1 (active) | shape and amounts | flat ₹31 / ₹62 every month from 2020-01-01 | Never a flat amount after April 2019: 0.2% of salary, capped (₹25 Apr 2019–Dec 2022, ₹31 2023–2024, ₹34 2025, ₹35 from Jan 2026); employer 2× the employee. Before that, flat ₹10/₹20 (Apr 2012 – Mar 2019) | 2019-04 | Punjab LWF Act 1965 (Haryana) s.9A(1) as substituted by Haryana Act 18 of 2019; HLWB rate table | https://hrylabour.gov.in/content/cms/MTU ; https://hrylabour.gov.in/staticdocs/labourActpdfdocs/ThePunjabLabourFundACt1965.pdf | 2026-11-29 | Mismatch | High. As seeded, payroll deducts a flat ₹31/₹62 in 2026. Correct: 0.2% of wages, up to ₹35/₹70. This over-deducts below ₹15,500 of wages and under-deducts above ₹15,500, by up to ₹4/₹8 a month from ₹17,500. |
| LWF HR v2 (proposed) | rate / cap / multiplier | 0.002 / 25 / 2 | 0.2%, cap ₹25, employer 2× | **April 2019** | HLWB table row "April 2019"; Haryana Act 18 of 2019 dated 14-03-2019 | as above | 2026-11-29 | Match (amounts) / Mismatch (effective_from 2020-01-01 → 2019-04-01) | High |
| LWF HR v3 (proposed) | cap | 31 | ₹31 | Jan 2023 – Dec 2024 (no 2024 row in the table) | HLWB table; Act footnote "HLWB/REV/2023/2733-2982 dated 27-06-2023" | as above | 2026-11-29 | Match | High |
| LWF HR v4 (proposed) | cap | 34 | ₹34 | Jan 2025 – Dec 2025 | HLWB table; Act footnote "HLWB/REV/2025/1306-1530 dated 07-03-2025" | as above | 2026-11-29 | Match | High |
| LWF HR v5 (proposed) | rate / cap / multiplier | 0.002 / 35 / 2 | "zero point two percent of his salary or wages or any remuneration subject to a limit of rupees thirty-five … employer … twice" | 2026-01-01 | s.9A(1) (consolidated Act on HLWB site); HLWB table row "January 2026"; notification HLWB/REV/2026/3436 dated 08-05-2026 (secondary) | as above; https://www.scconline.com/blog/post/2026/05/11/haryana-labour-welfare-fund-contribution-revised-2026/ | 2026-11-29 | Match | High for the amounts. The notification number is from secondary sources. |
| LWF HR v2–v5 | months | 1–12 | Accrues every month; employee = on the register on the last working day of the month; paid yearly before 31 December (12% interest after one month) | — | s.9A(1) Explanation, (2), (4) | Act URL | 2026-11-29 | Match | High |
| LWF HR all | wage_ceiling | null | None. Haryana's "employee" (Haryana Act 7 of 2007) = any person employed directly or through an agency, with **no** managerial or supervisory exclusion. Establishment = factory, or a shop or commercial establishment with 10 or more employees | — | s.2(2), (4) | Act URL | 2026-11-29 | Match | High |
| — | future change | — | Proviso: the limit is "indexed annually to the consumer price index beginning from first of January each year" | — | s.9A(1) proviso | Act URL | 2026-11-29 | — | A 2027 cap is expected. Each year needs a new version. |

### Andhra Pradesh (AP)

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| LWF AP v1 (active) | employee_amount / employer_amount | 30 / 70 | ₹30 / ₹70 a year ("two rupees" → "thirty", "five rupees" → "seventy") | 2015-04-23 | AP LWF Act 1987 s.10(1) as amended by AP Act 7 of 2015 (08-04-2015); commenced by G.O.Ms. 7 of 22-04-2015 | https://www.legitquest.com/act/andhra-pradesh-labour-welfare-fund-amendment-act-2015/52A7 ; https://calcguru.in/?p=8408 | 2026-11-29 | Match | Medium. Statute transcription (not the gazette); commencement date from secondary sources. No later revision notified under the 2015 proviso. Acts 3 and 27 of 2022 changed the Board and penalties only. |
| LWF AP v1 | months | [12] | Annual; employees on the register on 31 December; paid by 31 January (Form F) | — | Rules 1988 r.6 (secondary) | as above | 2026-11-29 | Match | Medium |
| LWF AP v1 | wage_ceiling | null | None. The 2015 Act omitted the supervisory-wage limb (s.2(2)(i)(b)); managerial staff, apprentices and part-timers remain excluded | — | AP Act 7 of 2015 s.2 | legitquest URL | 2026-11-29 | Match (ceiling) / Unsupported (exclusions) | Medium |

### Chandigarh (CH)

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| LWF CH v1 (active) | employee_amount / employer_amount | 5 / 20 | ₹5 / ₹20 a month | 2018-04-10 | Punjab LWF (Amendment) Act 2014 extended to Chandigarh under s.87 Punjab Reorganisation Act by MHA G.S.R. 353(E), 10-04-2018 | https://simpliance.in/India/LEI/govt_notification/punjab/applicability-of-the-punjab-lwf-amendment-act-2014-to-chandigarh-356 ; https://www.latestlaws.com/bare-acts/state-acts-rules/chandigarh-local-acts/punjab-labour-welfare-fund-amendment-act-2014/ | 2026-11-29 | Match | Low. Gazette of India copy not retrieved. A Punjab amendment needs a separate MHA extension; none found. |
| LWF CH v1 | months | 1–12 | Monthly; paid by 15 October (Apr–Sep) and 15 April (Oct–Mar) | — | as above | https://calcguru.in/?p=8420 | 2026-11-29 | Match | Low |
| LWF CH v1 | wage_ceiling | null | None found | — | — | — | 2026-11-29 | Match | Low |

### Chhattisgarh (CG)

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| LWF CG v1 (active) | employee_amount / employer_amount | 15 / 45 | ₹15 / ₹45 every six months, per secondary sources | Rate notification under s.9(9), reportedly 21-03-2012 (not seen) | CG Shram Kalyan Nidhi Adhiniyam 1982 s.9(2); Rules 1984 | https://calcguru.in/?p=8422 ; https://www.simpliance.in/labour-welfare-fund-detail/chhattisgarh | 2026-11-29 | Unverifiable | Low. All vendors agree. The Board page (shramevjayate.cg.gov.in) publishes no rates. CG Act 34 of 2025 amends the Factories, ID and Trade Unions Acts, not this Act. |
| LWF CG v1 | employer minimum | not modelled | Employer's contribution "shall not be less than" ₹1,500 per establishment per half-year (s.9(2) proviso) | as above | as above | CalcGuru URL | 2026-11-29 | Missing / Unsupported | Low. Not in the pack or the catalogue. |
| LWF CG v1 | months | [6, 12] | Register on 30 June and 31 December; paid before 15 July and 15 January | — | s.9(3) | as above | 2026-11-29 | Match | Low |
| LWF CG v1 | wage_ceiling | null | None. Excludes managerial or administrative staff, and supervisors earning > ₹1,600 (CalcGuru) or > ₹10,000 (Simpliance) | — | s.2(3) | as above | 2026-11-29 | Match (ceiling) / Unsupported (exclusions) | Low. The two sources conflict on the limit. |
| LWF CG v1 | effective_from | 2015-01-01 | Unknown (2012 reported) | — | — | — | 2026-11-29 | Unverifiable | Placeholder date. |

### Goa (GA)

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| LWF GA v1 (active) | employee_amount / employer_amount | 60 / 180 (each half-year) | ₹120 / ₹360 a year (Government ₹240), contributed half-yearly → ₹60 / ₹180 per half-year | Assent 26-08-2015, published 28-08-2015, "shall come into force at once" | Goa LWF Act 1986 s.14(1) as substituted by **Goa Act 9 of 2015**, Official Gazette Series I No. 22 (Extraordinary No. 2), 28-08-2015 | https://labour.goa.gov.in/wp-content/uploads/2020/07/SERIES-I-No.-22.pdf | 2026-11-29 | Match | High. Previous rate ₹60/₹180/₹120 a year (Goa Act 6 of 2004, Series I No. 50, 16-03-2004). The pack's 2015-08-28 is the publication date; assent was 26-08-2015 (immaterial). |
| LWF GA v1 | months | [6, 12] | Half-yearly: January–June by 31 July, July–December by 31 January | — | Labour Department "About Labour Welfare Board" page (updated 27-11-2026); Rules 1990 r.4 | https://labour.goa.gov.in/?p=2773 | 2026-11-29 | Match | High |
| — | Board page rate | — | Page: "current rate of contribution is Rs.10/-, Rs.30/- & Rs.20/-" (employee, employer, Government). This equals the 2015 annual amounts ÷ 12, so it reads as a monthly equivalent, not a stale half-year rate | — | as above | as above | 2026-11-29 | — | Medium (interpretation). The previous pass called this page stale; the Government's ₹20 = ₹240 ÷ 12 supports the monthly reading. |
| LWF GA v1 | wage_ceiling | null | None. Excludes managerial staff and supervisors earning > ₹1,600 a month; requires 30 continuous days' employment in 12 months | — | s.2(c) (extract in Bill 14 of 2015) | https://www.goavidhansabha.gov.in/uploads/bills/1154_field_BILLNO14OF2015-AI.pdf | 2026-11-29 | Match (ceiling) / Unsupported (exclusions) | High |

### Kerala (KL)

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| LWF KL v1 (active; shops fund) | employee_amount / employer_amount | 50 / 50 a month | ₹50 employee + ₹50 employer (₹100 total), raised from ₹20 each | 2022-09-01 | Kerala S&CE Workers' Welfare Fund Act 2006 s.4(3), revised under s.4(6) by G.O.(P) 41/2022/LBR, S.R.O. 495/2022, Kerala Gazette Extraordinary No. 1624, 19-05-2022; District Executive Officer (Ernakulam) notice: payable from 01-09-2022 | https://www.datocms-assets.com/40521/1662644003-revision-in-rate-of-workers-welfare-fund-contribution-in-kerala.pdf | 2026-11-29 | Match | Medium. The digitally signed gazette (Malayalam) and the Board notice were read via a vendor-hosted copy. "Per month" rests on secondary sources; the Act text was not read. The Feb 2026 scheme amendment (S.R.O. 251/2026) changes benefits, not contributions (secondary). |
| LWF KL v1 | months | 1–12 | Monthly | — | secondary | https://calcguru.in/?p=8412 | 2026-11-29 | Match | Low |
| (none) | Kerala LWF Act 1975 fund | — | ₹45 employee + ₹45 employer every half-year (was ₹4/₹8); paid before 15 July and 15 January. Covers factories, plantations, motor transport and other notified establishments | Deemed 16-01-2020 | Kerala LWF Act 1975 s.15(1)–(2) as amended by the KLWF (Amendment) Act 2021 (Bill 70 of 2021; catalogue cites Act 27 of 2021) | https://prsindia.org/files/bills_acts/bills_states/kerala/2021/Bill%20no.%2070%20of%202021_Kerala.pdf | 2026-11-29 | Missing / Unsupported | High (amounts, Bill text). The pack has one rule per state, so establishments under the 1975 Act are charged the shops-fund amounts. The Kerala LWF Board's own page still shows ₹4/₹8 (stale). |

### Madhya Pradesh (MP)

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| LWF MP v2 (active) | employee_amount / employer_amount | 10 / 50 | Board rate table: employer ₹50 per worker per half-year; worker ₹10 per half-year; **employer minimum ₹2,500 per half-year** | 2026-01-30 (secondary) | MP Shram Kalyan Nidhi Adhiniyam 1982 s.9(2)(3) (as cited by the Board); notification F. LAB-8-0003-2025-Sec-1-XVI (LAB), 28-01-2026, Rajpatra Part 1 p.530, 30-01-2026 (secondary) | https://shramkalyanmandal.mponline.gov.in/Home/contribution | 2026-11-29 | Match | High for the amounts (the Board's own page). The notification and its date come from secondary sources (CalcGuru, Ascent). The Board's "Guidelines for employers" page still shows ₹30 (stale). |
| LWF MP v1 (active to 2026-01-29) | employee_amount / employer_amount | 10 / 30 | ₹10 / ₹30, minimum ₹1,500 | before 30-01-2026 | Board guideline page (old rate) | https://shramkalyanmandal.mponline.gov.in/Home/GuidelinesForEmployers | 2026-11-29 | Match | Medium. The start date (2015-01-01) is a placeholder. |
| LWF MP v1/v2 | months | [6, 12] | Every six months, in June and December; paid before 15 July and 15 January | — | Board guidelines, s.9(1)(2) | as above | 2026-11-29 | Match | High |
| LWF MP v2 | employer minimum | not modelled | ₹2,500 per establishment per half-year | 2026-01-30 | Board rate table | contribution URL | 2026-11-29 | Unsupported | High |
| LWF MP v1/v2 | wage_ceiling / coverage | null | No ceiling. Establishments with more than 9 workers; a worker must be on the register for 30 working days in the calendar year. Excludes managerial or administrative staff, and supervisors earning > ₹1,600 (s.2(3), secondary) | — | Board guidelines; https://calcguru.in/?p=8414 | guidelines URL | 2026-11-29 | Match (ceiling) / Unsupported (exclusions, 30-day test) | Medium |
| — | 2026 amendment | — | MP Shram Kalyan Nidhi (Sanshodhan) Adhiniyam 2026: assent 25-03-2026, gazette 26-03-2026. Adds "occupier" to "employer" and a "slate pencil contribution" (s.9-A). No change to the general rates reported | 2026-03-26 | secondary | https://teamleaseregtech.com/updates/article/54417/mp-amendment-to-shram-kalyan-nidhi-act/ | 2026-11-29 | — | Low. Not in the previous pass; gazette text not found. |

### Odisha (OD)

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| LWF OD v1 (active) | employee_amount / employer_amount | 10 / 20 (each half-year) | r.6(1): "twenty rupees per year … forty rupees per year". r.6(2): paid before 15 January and 15 July for employees on the register on 31 December and 30 June respectively. How the yearly amount splits across the two payments is not stated | 2016-01-28 | Orissa LWF Act 2005 (Orissa Act 14 of 2005) s.10(1) (more than ₹10 / more than ₹20 a year, as prescribed); Odisha LWF Rules 2015 (S.R.O. 73/2016, Odisha Gazette Extraordinary No. 224, 28-01-2016) r.6 | https://prsindia.org/files/bills_acts/acts_states/odisha/2005/Odisha%20Act%2014%20of%202005.pdf ; https://pareshram-labour.odisha.gov.in/sites/default/files/2023-05/EoDB-OLWF%20Act.pdf | 2026-11-29 | Match (annual total) / Unverifiable (half-year split) | High for ₹20/₹40 a year (also the I&PR release of 23-06-2025). The ₹10/₹20 split is an interpretation. |
| LWF OD v1 | effective_from | 2015-01-01 | Rules in force on publication, 28-01-2016 | 2016-01-28 | Rules r.1(b) | PRS URL | 2026-11-29 | Mismatch | High. Placeholder; matters only for back-dated runs. |
| LWF OD v1 | source citation | "Odisha Labour Welfare Fund Act, 1996 s.10" | Orissa Labour Welfare Fund Act, **2005** (Orissa Act 14 of 2005), assent 28-11-2005 | — | Act title page | PRS URL | 2026-11-29 | Mismatch (citation) | High. The same error is in the catalogue ("…Act, 1996 (Orissa Act 14 of 2005)"). |
| LWF OD v1 | wage_ceiling | null | None. Excludes managerial staff, supervisors doing mainly managerial work (no wage test), apprentices and part-timers; requires 30 days in 12 months. Covers factories and motor transport; shops, societies and trusts with 20 or more | — | s.2(b); EoDB note | as above | 2026-11-29 | Match (ceiling) / Unsupported (exclusions) | High |

### Punjab (PB)

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| LWF PB v1 (active) | employee_amount / employer_amount | 5 / 20 a month | ₹5 / ₹20 a month (s.9-A(1) as amended by Punjab Act 32 of 2014). The 2025 Bill clause 7 confirms the current words "five rupees" and "twenty rupees" | Punjab Act 32 of 2014, published 15-12-2014 (secondary) | Punjab LWF Act 1965 s.9-A(1); Bill 15-PLA-2025 cl. 7 | https://prsindia.org/files/bills_acts/bills_states/punjab/2025/Bill15of205PB.pdf ; https://calcguru.in/?p=8418 | 2026-11-29 | Match | Medium. The current amounts are inferred from the official Bill's amending text. |
| LWF PB (no v2) | pending change | — | Punjab LWF (Amendment) Bill 2025 (15-PLA-2025): ₹10 / ₹40 a month; half-yearly return by 15 October and 15 April; establishment = factory, motor transport with 10+, shops with 20+ (smaller ones may opt in), societies and trusts with 20+, contractors. In force on publication in the Official Gazette | Not in force (no gazette found) | Bill as passed by the Vidhan Sabha, 10-07-2025 | Bill URL; https://punjabassembly.gov.in/images/docs/AssemblyFiles/16/179/20250710/Documents/15%20PLA%20passed%20Bill%202025.pdf | 2026-11-29 | Unverifiable | Medium. No assent, Act number or gazette found by 29-11-2026. The Punjab notification withdrawn on 31-10-2026 (No. Labour-LabOLWBM/2/2024-5L/536, withdrawing /140 of 20-02-2025) was issued under s.15 (appointment of inspectors), not the rates (dcpsol, secondary). |
| LWF PB v1 | months | 1–12 | Monthly; paid by 15 October (Apr–Sep) and 15 April (Oct–Mar) | — | s.9-A(2) | CalcGuru URL | 2026-11-29 | Match | Medium |
| LWF PB v1 | wage_ceiling | null | None. The 1965 "employee" covers manual or clerical work only (supervisory and managerial excluded by function) | — | s.2(2) (1965 text on pblabour.gov.in) | https://pblabour.gov.in/pbLabourStaticSiteAdmin/uploads/5c6efb8f-d1d8-465a-b017-0064a1b1b5ad_the_punjab_labour_welfare_fund_act_1965.pdf | 2026-11-29 | Match | Medium. The Department hosts only the unamended 1965 text. |
| LWF PB v1 | effective_from | 2015-01-01 | 2014-12-15 (secondary) | — | — | — | 2026-11-29 | Match | Immaterial: one month's difference. |

### West Bengal (WB)

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| LWF WB v1 (active) | employee_amount / employer_amount | 3 / 30 | Employer ₹30 (was ₹15), employee ₹3, per half-year | Disputed (see below) | WB LWF Act 1974 s.9(2); notification Labr/576641/2024/(LC-LW/MW) dated 19-11-2024, Kolkata Gazette Extraordinary 02-12-2024 | https://www.labour.wb.gov.in/sites/default/files/upload/notice/Labr-576641%20Dated-19-11-2024.pdf (unreachable today) ; https://simpliance.in/India/LEI/govt_notification/west-bengal/notification-regarding-revision-of-lwf-contribution-rates-in-west-bengal | 2026-11-29 | Match | Medium. Amounts from search snippets of the official PDF ("thirty rupees") and vendors. The PDF could not be opened today. The Board's own LWF portal page still shows ₹15 (stale; certificate expired). |
| LWF WB v1 | effective_from | 2024-11-19 | Several summaries say "with effect from 01-01-2024"; the notification is dated 19-11-2024 and was gazetted 02-12-2024 | 2024-01-01 or 2024-11-19 / 12-02 | as above | as above | 2026-11-29 | Unverifiable | Medium. Affects only the June 2024 half (₹15 vs ₹30). From Dec 2024 the pack is right either way. |
| LWF WB v1 | months | [6, 12] | Half-years ending 30 June and 31 December; employee share deducted only from June and December wages (s.9(4) proviso); paid before 15 July and 15 January | — | s.9 (per pack evidence and vendors) | — | 2026-11-29 | Match | Medium |
| LWF WB v1 | wage_ceiling | null | None. Supervisors earning > ₹1,600 excluded. WB Act XI of 2023 (₹10,000 limit) has no commencement notification that I could confirm | — | s.2; WB LWF (Amendment) Act 2023 s.1(2) | https://calcguru.in/?p=8416 | 2026-11-29 | Match (ceiling) / Unsupported (exclusions) | Low |

---

## 2. States with a payroll LWF (all 36 states and UTs)

"Catalogue" = `reports/in.php` `states.*.lwf.applies`.

| Code | State / UT | Catalogue applies? | Verified payroll LWF on 29-11-2026? | Source | Result |
|---|---|---|---|---|---|
| AN | Andaman & Nicobar | No | No general LWF Act found | Absence in PRS index and vendor lists | Match (evidence of absence) |
| AP | Andhra Pradesh | Yes | Yes, ₹30/₹70 a year | AP Act 7 of 2015 (transcription) | Match |
| AR | Arunachal Pradesh | No | No | as AN | Match (absence) |
| AS | Assam | No | No general fund (a tea-plantation fund only) | catalogue, previous pass | Match (absence) |
| BR | Bihar | No | No | as AN; no vendor lists Bihar | Match (absence) |
| CH | Chandigarh | Yes | Yes, ₹5/₹20 a month | MHA G.S.R. 353(E) 2018 (secondary) | Match |
| CG | Chhattisgarh | Yes | Yes, ₹15/₹45 a half-year (secondary), employer floor ₹1,500 | CalcGuru, Simpliance | Match (secondary only) |
| DH | DNH & Daman-Diu | No | No workable contribution. Draft DNH&DD LWF Rules 2024 (15-03-2024: ₹0.50/₹1 a half-year, only for employees on wages up to ₹1,600). No final rules found | UT gazette draft (previous pass); 2026 search found no final rules | Match (keep "no", with note) |
| DL | Delhi | Yes | Yes, ₹0.75/₹2.25 a half-year | DLWB page | Match |
| GA | Goa | Yes | Yes, ₹120/₹360 a year, paid half-yearly | Goa Gazette Series I No. 22 (2015) | Match |
| GJ | Gujarat | Yes | Yes, ₹6/₹12 a half-year | GLWB Act copy + notification (secondary) | Match |
| HR | Haryana | Yes | Yes, 0.2% capped ₹35, employer 2× | HLWB table + Act | Match (catalogue). The payroll v1 rule is wrong. |
| HP | Himachal Pradesh | No | No | as AN | Match (absence) |
| JK | Jammu & Kashmir | No | No | as AN | Match (absence) |
| JH | Jharkhand | No | No | as AN | Match (absence) |
| KA | Karnataka | Yes | Yes, ₹50/₹100 a year; coverage 10+ from 07-01-2026 | Gazette 10-01-2025; Bill 68 of 2025 | Match. The catalogue lacks the coverage change. |
| KL | Kerala | Yes | Yes, two funds (₹45/₹45 a half-year; ₹50/₹50 a month) | Bill 70/2021; S.R.O. 495/2022 | Match |
| LA | Ladakh | No | No | as AN | Match (absence) |
| LD | Lakshadweep | No | No | as AN | Match (absence) |
| MP | Madhya Pradesh | Yes | Yes, ₹10/₹50 a half-year, employer floor ₹2,500 | MP Board rate page | Match |
| MH | Maharashtra | Yes | Yes, ₹25/₹75 a half-year | Mah. Act XXV of 2024 | Match |
| MN | Manipur | No | No | as AN | Match (absence) |
| ML | Meghalaya | No | No | Labour Department list of Acts (catalogue) | Match (absence) |
| MZ | Mizoram | No | No | as AN (secondary) | Match (absence) |
| NL | Nagaland | No | No | as AN | Match (absence) |
| OD | Odisha | Yes | Yes, ₹20/₹40 a year | Rules 2015 r.6 | Match. The Act citation in the catalogue is wrong (1996 → 2005). |
| PY | Puducherry | No | No | Labour Department list of Acts (catalogue) | Match (absence) |
| PB | Punjab | Yes | Yes, ₹5/₹20 a month (₹10/₹40 Bill not in force) | Bill 15-PLA-2025 | Match |
| RJ | Rajasthan | No | No | Labour Department list of Acts (catalogue); no vendor lists Rajasthan | Match (absence) |
| SK | Sikkim | No | No | Labour Department list of Acts (catalogue) | Match (absence) |
| TN | Tamil Nadu | Yes | Yes, ₹20/₹40 a year | G.O. 161 / gazette 02-12-2022 | Match (deduction month disputed) |
| TG | Telangana | Yes | Yes, ₹2/₹5 a year | TG Act copy on labour.telangana.gov.in | Match |
| TR | Tripura | No | No | as AN | Match (absence) |
| UP | Uttar Pradesh | No | No payroll contribution. The UP LWF Act 1965 has no employee or employer contribution; the 2024 amendment (Bill 70 of 2024) adds none | Previous pass (Bill 70/2024, official); CalcGuru "An Act With No Contribution" (secondary) | Match |
| UK | Uttarakhand | No | No (UP Act and Rules inherited, no contribution) | Labour Department list (catalogue) | Match |
| WB | West Bengal | Yes | Yes, ₹3/₹30 a half-year | Notification of 19-11-2024 | Match |

**Result:** the catalogue's 16 paying jurisdictions are right as of 29-11-2026. I found no LWF that the pack lacks in any other state or UT. Telangana and Andhra Pradesh are already in. Uttar Pradesh, Rajasthan and Bihar have no payroll contribution. Absence in the 20 "No" jurisdictions is evidence of absence (Acts indexes, labour departments' Act lists, vendor consensus), not proof.

**Catalogue details to correct** (not applicability):
- KA: no mention of the 10-or-more coverage from 07-01-2026.
- OD: "Orissa Labour Welfare Fund Act, 1996" should be the 2005 Act.
- WB: confidence `OFFICIAL_PRIMARY_SOURCE_VERIFIED`, but the PDF is now unreachable and the effective date is disputed.
- CG: no ₹1,500 employer floor.
- TN: conflict already flagged.

---

## 3. Discrepancies

| # | State / rule | Parameter | Pack → believed correct | Source | Confidence |
|---|---|---|---|---|---|
| D1 | HR v1 (active) | shape and amounts | flat ₹31/₹62 every month → 0.2% of wages up to ₹35, employer 2× (2026). Retire v1 and activate v2–v5 | HLWB rate table; Act s.9A(1) | High |
| D2 | HR v2 (proposed) | effective_from | 2020-01-01 → 2019-04-01 (₹10/₹20 flat before that, Apr 2012 – Mar 2019, not in the pack) | HLWB table "April 2019"; Haryana Act 18 of 2019 (14-03-2019) | High |
| D3 | KA v1 (active) | employee/employer | ₹20/₹40 → ₹50/₹100 from 10-01-2025 (v2 is proposed; payroll uses v1 for Dec 2025 and Dec 2026 as seeded) | Karnataka Gazette 10-01-2025; KLWB press note 05-12-2025 | High |
| D4 | MH v1 | effective_from | 2015-01-01 at ₹25/₹75 → ₹25/₹75 from the June 2024 half; before that ₹6/₹18 (wages ≤ ₹3,000) and ₹12/₹36 (> ₹3,000) | Mah. LA Bill X of 2024 (old and new s.6BB(2)) | High |
| D5 | TN v1 | effective_from | 2015-01-01 at ₹20/₹40 → from 02-12-2022; ₹10/₹20 from 23-01-2015 to 01-12-2022 | G.O. 161 + TN Gazette 02-12-2022; r.11-A footnotes | High |
| D6 | GJ v1 | effective_from | 2015-01-01 at ₹6/₹12 → ₹6/₹12 from Dec 2016; ₹3/₹6 before | GLWB Act copy s.6-B(2); Simpliance (date) | Medium |
| D7 | OD v1 | effective_from | 2015-01-01 → 2016-01-28 (Rules published) | Odisha Gazette Extraordinary No. 224, S.R.O. 73/2016 | High |
| D8 | OD v1 + catalogue | source citation | "Odisha LWF Act, 1996" → Orissa LWF Act, 2005 (Orissa Act 14 of 2005) | Act text (PRS copy of the gazette) | High |
| D9 | KL | missing rule | Kerala LWF Act 1975 fund (₹45/₹45, months [6, 12], deemed from 16-01-2020) has no rule; one-rule-per-state engine | Kerala Bill 70 of 2021 | High (amounts) |
| D10 | CG | missing parameter | Employer minimum ₹1,500 per establishment per half-year not recorded (pack note or catalogue) | CalcGuru (s.9(2) proviso as quoted) | Low |
| D11 | MP v2 note | wording | Pack note calls the ₹2,500 floor "secondary"; it is on the Board's own rate page | shramkalyanmandal.mponline.gov.in/Home/contribution | High |

**The previous pass (`2026-11-28-statutory-review/research-lwf.md`) got these wrong or is now outdated:**
1. **Goa Act number.** It said "9 of 2015" was unverified and that Act 09 is the 2022 amendment. The 28-08-2015 gazette says "Goa Act 9 of 2015".
2. **Goa Board page.** It called the page's ₹10/₹30 "stale". The page lists ₹10/₹30/₹20 (with the Government's share), which equals the 2015 annual amounts ÷ 12.
3. **Delhi ₹2,500 supervisory limit.** It was labelled "Keka, unverified"; it is on the DLWB page.
4. **Madhya Pradesh Board page.** It said the Board page still shows ₹30/₹1,500. The Board's contribution-rates page shows ₹50/₹10/₹2,500; only the employer-guidelines page is stale. The pass also missed the MP Sanshodhan Adhiniyam 2026.
5. **Haryana v2 effective date.** The pass did not flag that v2 should start April 2019, not 2020-01-01.
6. **Gujarat Act.** The pass could not read the Act. It sets ₹3/₹6, and ₹6/₹12 is the notified maximum under its proviso.
7. **Odisha citation and date.** The pass cited the 1996 Act; it is the 2005 Act. The Rules' effective date (28-01-2016) is now confirmed.
8. **Tamil Nadu r.12.** The "Indian Kanoon" copy that says June wages is also the copy the TN Board itself hosts.
9. **Punjab, new item.** A Punjab LWF notification was withdrawn on 31-10-2026; it concerns inspectors (s.15), not the rates.
10. **West Bengal sources.** labour.wb.gov.in has been redesigned, and wblwb.org looks compromised.

---

## 4. Unsupported by the engine

1. **Exclusions by role plus wage.** The state limits are not a `wage_ceiling`: they exclude *supervisory* staff above a wage, and *managerial* staff at any wage.
   - Supervisory limits: MH ₹3,500; GJ ₹3,500; DL ₹2,500; TG, GA, WB and MP ₹1,600; CG ₹1,600 or ₹10,000 (sources conflict); TN ₹15,000.
   - AP and OD exclude managerial staff only, and in OD's case supervisors with mainly managerial functions.
   - AP, TG and OD also exclude apprentices and part-timers.
   - Needs an employee-level "LWF-exempt (managerial/supervisory/apprentice)" flag. Today it is a manual switch.
2. **Establishment-level employer minimums.** MP ₹2,500 per half-year (official); CG ₹1,500 per half-year (secondary). This is a top-up across the establishment's total, not a per-employee amount.
3. **Coverage by establishment type and headcount.** These vary by state and are not modelled; the engine relies on the establishment's LWF switch.
   - KA: factories and plantations; others 10 or more from 07-01-2026.
   - HR: factories; shops 10 or more.
   - DL: 5 or more.
   - MP: more than 9.
   - OD: shops, societies and trusts 20 or more.
   - PB Bill: shops 20 or more, motor transport 10 or more.
4. **Two funds in one state, by establishment type.** Kerala: the 1975 LWF Act (₹45/₹45 a half-year) and the 2006 Shops and Commercial Establishments fund (₹50/₹50 a month). One rule per state cannot hold both.
5. **Register-date liability and minimum service.**
   - The engine deducts when the month's LWF wages are above 0. The law charges whoever is "on the register" on 30 June or 31 December (or the last working day for HR).
   - An employee on the register with zero pay that month is skipped by the engine, but still owed.
   - The 30-days-in-12-months test (TG, GA, OD, MP) is not modelled.
6. **Annual amount split over two payments.** Odisha's ₹20/₹40 a year paid in January and July: the per-half split is an interpretation the parameters must hard-code.
7. **CPI-indexed cap.** Haryana's cap needs a new version every January. There is no indexation parameter.
8. **Different amounts by establishment type within one state.** Kerala is the one case found. MP's slate-pencil contribution (2026 Act) is sector-specific and not modelled.

---

## 5. Unresolved interpretations needing qualified review

1. **TN deduction month.** The Board-hosted r.12(1) says June wages, paid before 31 July. Board practice (secondary) says the year to 31 December, paid by 31 January. The pack uses December. The latest gazetted r.12 is needed.
2. **WB effective date.** Was ₹30 employer due for the June 2024 half (w.e.f. 01-01-2024), or only from the notification (19-11-2024 / 02-12-2024)? Arrears exposure is ₹15 per employee for that half.
3. **Odisha half-year split.** Is it ₹10/₹20 in each of January and July, or the full ₹20/₹40 once? r.6 states only annual amounts.
4. **Karnataka CY2024.** The Act came into force on 10-01-2025, before the 15-01-2025 due date. Was CY2024 payable at ₹50/₹100?
5. **Karnataka coverage Act.** Confirm enactment and gazette (Karnataka Act 05 of 2026, 07-01-2026); only the Bill text is official here.
6. **Punjab Bill 2025 (₹10/₹40).** Status of assent and gazette publication. Nothing found by 29-11-2026. Chandigarh would also need its own MHA extension.
7. **Chhattisgarh.** Rates (₹15/₹45), floor (₹1,500), the rate-notification date and the supervisory limit (₹1,600 vs ₹10,000) all rest on secondary sources.
8. **Gujarat ₹6/₹12 notification.** Number and date not found (vendors say Dec 2016).
9. **Goa Board page.** It is read here as a monthly equivalent. Confirm with the Board that each half-year is ₹60/₹180.
10. **WB Act XI of 2023 (₹10,000 supervisory limit).** Commencement notification unconfirmed.
11. **Haryana wage base and rounding.** 0.2% of "salary or wages or any remuneration": which components, and whether to round to the rupee. The engine uses `lwfWages()` and rounds to paise.
12. **AP and Chandigarh.** Gazette copies of AP Act 7 of 2015 / G.O.Ms. 7 and of MHA G.S.R. 353(E) were not retrieved. Amounts are consistent across all sources.
