# Baseline audit, 29 Nov 2026: EPF, ESI, gratuity and "wages" under the Labour Codes

Scope: every parameter and effective date of `EPF` v1–v2, `ESI` v1, `GRATUITY` v1–v3 and `CODE_WAGES` v1 in
`database/data/compliance/in.php`, plus the EPF notices in `database/data/compliance/notices/in.php`. The law is
checked as it stands on 29 Nov 2026. This is legal research only: no code or data file was changed.

**How this was checked.** Official texts were read directly. eGazette PDFs were fetched with TLS verification on,
after adding the missing Let's Encrypt intermediate certificates (YR1 and Root YR, cross-signed by ISRG Root X1).
Digits that the text extractor dropped were read from page images. The EPF scheme texts already in
`database/data/compliance/evidence/epf/` were re-hashed (each SHA-256 matches its README) and re-read. Secondary
sources were used only to find official documents, and are labelled wherever they are the only basis.

**Confidence.** High: notified text read on an official host. Med: official explanatory guidance (FAQ, circular,
web page), or notified text seen only through a consolidation or a secondary copy. Low: secondary sources only.

---

## 1. Parameter table

Verified on 2026-11-29 for every row. Full URLs and hashes are in §6 under the short names used here:
- **Codes and rules:** SSC = Code on Social Security, 2020; CoW = Code on Wages, 2019; IRC = Industrial Relations Code, 2020; SSR = Social Security (Central) Rules, 2026 (G.S.R. 344(E)).
- **EPF schemes:** EPFS26 / EDLI26 / EPS26 = EPF Scheme, EDLI Scheme and Employees' Pension Scheme, 2026 (G.S.R. 525/526/527(E)).
- **ESI:** ESIR50 = ESI (Central) Rules, 1950; ESIGR26 = ESI (General) Regulations, 2026.
- **Guidance:** EPFO-FAQ = EPFO Wage Ceiling FAQs, 24 Sep 2026; MoLE-FAQ-C = MoLE Compilation of FAQs as on 25.10.2026; MoLE-FAQ-D = MoLE FAQs of 30.12.2025 (re-issued); MoLE-FAQ-A = MoLE Additional FAQs, 16.03.2026.

### EPF v1 (active; from 2014-09-01)

| Rule & version | Parameter | Pack value | Verified legal value | Unit | Effective from | Effective until | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|---|---|
| EPF v1 | effective_from | 2014-09-01 | ₹15,000 ceiling from 1 Sep 2014 | date | 2014-09-01 | 2026-09-16 | EPF Scheme 1952 para 2(f) as amended in 2014 (amendment text not retrieved); EPFO-FAQ Q4: "unchanged at ₹15,000 since September 2014" | egazette …/2026/276299.pdf (FAQ: pmvbry-cdn…/EPFO_Wage_Ceiling_FAQs.pdf) | 2026-11-29 | Match | Med. **Legal basis note:** the EPF & MP Act, 1952 is repealed from 21 Nov 2025 (SSC s.164(1) item 3, via S.O. 5319(E) as corrected by S.O. 5936(E)). The 1952 Scheme was saved by s.164(2)(b) until EPFS26 (29 Jun 2026). S.O. 2702(E) re-notified ₹15,000 for Chapter III from 29 May 2026. The `source` field "EPF & MP Act 1952" is outdated from 21 Nov 2025. |
| EPF v1 | employee_rate | 0.12 | 12% | fraction of PF wages | pre-2014 | open | S.O. 320(E) 1997 (pre-Code; not retrieved), superseded by S.O. 3582(E) (deemed from 21 Nov 2025); EPFS26 para 18(2) | …/2026/274112.pdf; …/2026/273957.pdf | 2026-11-29 | Match | High. The 10% rate (IBC-plan establishments; jute, beedi, brick, coir other than spinning, guar gum) is not modelled. |
| EPF v1 | employer_rate | 0.12 | 12% (EPS 8.33% within it, balance to EPF) | fraction | pre-2014 | open | as above | as above | 2026-11-29 | Match | High. Same 10% caveat. |
| EPF v1 | eps_rate | 0.0833 | 8.33% (EPS26 para 4(1): "eight and thirty-three hundredths per cent."); S.O. 3580(E): "eight and one-third per cent." | fraction | pre-2014 | open | EPS 1995 para 3(2) (pre-Code); EPS26 para 4(1); S.O. 3580(E) from 29 Jun 2026 | …/2026/273951.pdf; …/2026/274111.pdf | 2026-11-29 | Match | Med-High. The two notified texts differ. EPFO applies 8.33%: EPFO-FAQ Q13 shows ₹1,666 at ₹20,000, where 8⅓% would give ₹1,667. They also differ after rounding at ₹21,000 (₹1,749 against ₹1,750). |
| EPF v1 | eps_wage_ceiling | 15000 | ₹15,000 | ₹/month | 2014-09-01 | 2026-09-16 | EPS 1995; EPS26 para 4(1), 11(3) with S.O. 2702(E) | …/2026/273002.pdf | 2026-11-29 | Match | High |
| EPF v1 | wage_ceiling | 15000 | ₹15,000 | ₹/month | 2014-09-01 | 2026-09-16 | EPF Scheme 1952 para 2(f); EPFS26 para 18(3); S.O. 2702(E) (29 May 2026) | …/2026/273002.pdf | 2026-11-29 | Match | High |
| EPF v1 | edli_rate | 0.005 | 0.5% | fraction | pre-2014 | open | EDLI 1976 (pre-Code; not retrieved); S.O. 3581(E) from 29 Jun 2026 | …/2026/274104.pdf | 2026-11-29 | Match | High |
| EPF v1 | edli_wage_ceiling | 15000 | ₹15,000 | ₹/month | 2014-09-01 | 2026-09-16 | EDLI 1976; EDLI26 para 5(1) with S.O. 2702(E) | …/2026/273942.pdf | 2026-11-29 | Match | High |
| EPF v1 | admin_rate | 0.005 | 0.50% **only from 1 Jun 2018**. Earlier rates: 1.10% to 31 Dec 2014; 0.85% from 1 Jan 2015; 0.65% from 1 Apr 2017 to 31 May 2018 | fraction of wages on which contributions are paid | 2018-06-01 | open | S.O. 2011(E), 21 May 2018 (gazette text not retrieved). Earlier rates from EPFO's "Present rates of contribution" table, seen only in a search index (the URL now returns 404). | simpliance (secondary) / epfindia ContributionRate.pdf (404) | 2026-11-29 | Mismatch (historical) | Med on 0.50% from 1 Jun 2018; Low on the earlier rates. Matters only for reruns of Sep 2014–May 2018. |
| EPF v1 | admin_minimum | 75 | **₹500 a month per establishment with at least one contributing member in the month; ₹75 only if it has none** | ₹/month per establishment | 2015-01-01 (Low) | open | S.O. 2011(E) (2018) and its predecessor (not retrieved); EPFO-FAQ Q13: "minimum administrative charges are … ₹500 per month for such establishment, which have at least one contributing member" | pmvbry-cdn…/EPFO_Wage_Ceiling_FAQs.pdf | 2026-11-29 | Mismatch | High that ₹500 is what EPFO applies; Med on the notified text. It is a per-establishment floor, not per employee. |
| EPF v1 | round | nearest | Nearest rupee, 50 paise and above up | — | pre-2014 | open | EPFS26 para 18(5); EPS26 para 4(3); EDLI26 para 5(3) (1952-era text not re-read) | …/2026/273957.pdf | 2026-11-29 | Match | High from 29 Jun 2026; Med before |

### EPF v2 (active; from 2026-09-17)

| Rule & version | Parameter | Pack value | Verified legal value | Unit | Effective from | Effective until | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|---|---|
| EPF v2 | effective_from | 2026-09-17 | 17 Sep 2026: "with effect from the date of publication" (gazette dated Thu 17 Sep 2026) | date | 2026-09-17 | open | S.O. 5109(E) under SSC s.2(89), superseding S.O. 2702(E) | …/2026/276299.pdf | 2026-11-29 | Match | High. September 2026 split: EPFO-FAQ Q7–Q11 use one ECR with day-proportionate wages for 1–16 Sep (₹15,000) and 17–30 Sep (₹25,000). That is explanatory, not notified, and the Q9 table contradicts Q7. See §4.2. |
| EPF v2 | employee_rate | 0.12 | 12% | fraction | 2025-11-21 (S.O. 3582(E)) | open | S.O. 3582(E); EPFS26 para 18(2) | …/2026/274112.pdf | 2026-11-29 | Match | High (10% classes not modelled) |
| EPF v2 | employer_rate | 0.12 | 12% | fraction | 2025-11-21 | open | as above | as above | 2026-11-29 | Match | High |
| EPF v2 | eps_rate | 0.0833 | 8.33% (S.O. 3580(E): 8⅓%) | fraction | 2026-06-29 | open | EPS26 para 4(1); S.O. 3580(E) | …/2026/273951.pdf | 2026-11-29 | Match | Med-High (see v1) |
| EPF v2 | eps_wage_ceiling | 25000 | ₹25,000 | ₹/month | 2026-09-17 | open | EPS26 para 4(1), 11(3) with S.O. 5109(E) ("for the purposes of Chapter III") | …/2026/276299.pdf | 2026-11-29 | Match | High |
| EPF v2 | wage_ceiling | 25000 | ₹25,000 | ₹/month | 2026-09-17 | open | S.O. 5109(E); EPFS26 para 18(3) | …/2026/276299.pdf | 2026-11-29 | Match | High. Tested on SSC s.2(88) wages, not gross (EPFO-FAQ Q24–Q27; MoLE-FAQ-C 122). |
| EPF v2 | edli_rate | 0.005 | 0.5% | fraction | 2026-06-29 | open | S.O. 3581(E); EDLI26 para 5(2) | …/2026/274104.pdf | 2026-11-29 | Match | High |
| EPF v2 | edli_wage_ceiling | **15000** | **₹25,000** | ₹/month | 2026-09-17 | open | EDLI26 para 5(1): contribution on s.2(88) wages "subject to the wage ceiling specified in clause (89) of section 2"; S.O. 5109(E) sets that ceiling at ₹25,000. EPFO-FAQ Q5 ("Yes"); Q13 shows EDLI ₹125 at ₹25,000. | …/2026/273942.pdf; …/2026/276299.pdf | 2026-11-29 | **Mismatch** | High. Notified text, not only the FAQ. |
| EPF v2 | admin_rate | 0.005 | 0.50% | fraction | 2018-06-01 | open | S.O. 2011(E) saved by SSC s.164(2)(a); EPFS26 para 28(2), 29(1) leave the rate to a notification (none under the 2026 Scheme found); EPFO-FAQ Q7, Q13 | pmvbry-cdn…/EPFO_Wage_Ceiling_FAQs.pdf | 2026-11-29 | Match | Med-High. EDLI administrative charge: nil since 1 Apr 2017 (secondary only); the pack carries none, which is consistent. |
| EPF v2 | admin_minimum | **75** | **₹500** a month per establishment with at least one contributing member; ₹75 if none | ₹/month per establishment | continuing | open | as for v1; EPFO-FAQ Q13 | as above | 2026-11-29 | **Mismatch** | High (EPFO practice) / Med (notified text) |
| EPF v2 | round | nearest | Nearest rupee, 50 paise up | — | 2026-06-29 | open | EPFS26 18(5); EPS26 4(3); EDLI26 5(3) | …/2026/273957.pdf | 2026-11-29 | Match | High |

### ESI v1 (active; from 2019-07-01)

| Rule & version | Parameter | Pack value | Verified legal value | Unit | Effective from | Effective until | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|---|---|
| ESI v1 | effective_from | 2019-07-01 | 1 Jul 2019 (current rates) | date | 2019-07-01 | open | ESIR50 r.51 as amended by G.S.R. 423(E), 13 Jun 2019 (gazette not retrieved); ESIC /contribution page | esic.gov.in/contribution | 2026-11-29 | Match | High. The `source` field (2019 Amendment Rules; 2017 notification) is outdated: from 8 May 2026 the rates are in SSR r.19, and from 21 Nov 2026 the ceiling is in S.O. 6339(E). |
| ESI v1 | employee_rate | 0.0075 | 0.75% ("three-fourth per cent.") | fraction of s.2(88) wages payable | 2019-07-01 | open | ESIR50 r.51(b); SSR r.19(1)(b) from 8 May 2026 | …/2026/272366.pdf | 2026-11-29 | Match | High |
| ESI v1 | employer_rate | 0.0325 | 3.25% ("three and one-fourth per cent.") | fraction | 2019-07-01 | open | ESIR50 r.51(a); SSR r.19(1)(a) | …/2026/272366.pdf | 2026-11-29 | Match | High |
| ESI v1 | wage_ceiling | 21000 | ₹21,000 (₹25,000 for a person with disability) | ₹/month of s.2(88) wages, test "less than or equal to" | 2017-01-01 | open | ESIR50 r.50 (to 20 Nov 2026); S.O. 6339(E) from 21 Nov 2026; SSC s.2(26) 1st proviso, s.2(89); MoLE-FAQ-C 97, 114 | …/2026/278112.pdf | 2026-11-29 | Match | High on the amount. Since 21 Nov 2025 it is tested on Code wages, not gross (MoLE-FAQ-C 97, 122, 123; ESIC SRO Surat table). |
| ESI v1 | round | ceil | "rounded to the next higher rupee", each share separately | — | pre-2019 | open | ESIR50 r.51; SSR r.19(1) | …/2026/272366.pdf | 2026-11-29 | Match | High. This settles the pack's "NOT CONFIRMED". |
| ESI v1 | contribution_periods | [[4,9],[10,3]] | 1 Apr–30 Sep and 1 Oct–31 Mar. A first-time employee's first period starts on the date of employment. | months | pre-2019 | open | ESI (General) Regulations 1950 (to 20 Nov 2026); ESIGR26 reg 5(1) and proviso (published 21 Nov 2026; no commencement clause, so in force on publication) | …/2026/278125.pdf | 2026-11-29 | Match | High |
| ESI v1 | (pwd_wage_ceiling) | — absent | ₹25,000 | ₹/month | before 2017 (insertion date not verified) | open | ESIR50 r.50 2nd proviso; S.O. 6339(E) proviso from 21 Nov 2026 | …/2026/278112.pdf | 2026-11-29 | **Missing** | High |
| ESI v1 | (exempt_avg_daily_wage) | — absent | ₹176 (up to and including) average daily wages in the wage period; employee share not payable | ₹/day | 2019 (G.S.R. 638(E), secondary) | open | ESIR50 r.52; S.O. 6338(E) from 21 Nov 2026 (adopts r.52); SSC s.2(31), s.31(2); SSR r.2(1)(h) (divisors 26/13/6/1) | …/2026/278111.pdf; ESIC /contribution | 2026-11-29 | **Missing** | High on ₹176 (ESIC page plus an official state-host consolidation of r.52); Med on the legal route (incorporation by reference to a superseded rule) |
| ESI v1 | (continuation to end of contribution period) | — absent | Contributions continue to the end of the contribution period after wages cross the ceiling (MoLE-FAQ-C 124). No notified text since 21 Nov 2026. | — | — | — | ESIR50 r.50 1st proviso (old); MoLE-FAQ-C 124 | …/2026/11/da640b15….pdf | 2026-11-29 | **Missing / Unresolved** | Med. See §2. |
| ESI v1 | (PwD employer-share relief) | — absent | Employer share not payable for up to 3 years from the start of the contribution period for a person with disability; reimbursed by the Central Government | — | pre-2019 (old r.51-A) | open | SSR r.19(2)–(3) | …/2026/272366.pdf | 2026-11-29 | **Missing** | Med. How ESIC applies it on the portal was not checked. |

### GRATUITY v1 (active), v2 and v3 (proposed)

| Rule & version | Parameter | Pack value | Verified legal value | Unit | Effective from | Effective until | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|---|---|
| GRATUITY v1 | effective_from | 2018-03-29 | 29 Mar 2018 | date | 2018-03-29 | 2025-11-20 (Payment of Gratuity Act repealed) | S.O. 1419(E), S.O. 1420(E) of 29 Mar 2018 | …/2018/184299.pdf | 2026-11-29 | Match | High. v1 has no `effective_to`. While v2/v3 stay proposed, payroll keeps resolving v1 after the repeal: the numbers are right for permanent employees, but the fixed-term rule is missing (row below). |
| GRATUITY v1 | rate | 15/26/12 = 0.0480769… | 15 days' wages ÷ 26 per completed year (monthly-rated) | fraction of monthly wages per month of service | 2018-03-29 | open | PGA s.4(2); SSC s.53(2), Explanation 3 | indiacode …/aA2020-36.pdf | 2026-11-29 | Match | High. Unit note: the payout counts completed years, with a part over six months counted as a full year. The per-month rate is an accrual figure only. Not in the pack: seasonal (7 days per season) and piece-rated averages. |
| GRATUITY v1 | minimum_years | 5 | 5 years' continuous service (waived on death or disablement; 3 years for working journalists under the Code) | years | 2018-03-29 | open | PGA s.4(1); SSC s.53(1) | as above | 2026-11-29 | Match | High |
| GRATUITY v1 | ceiling | 2000000 | ₹20,00,000 | ₹ | 2018-03-29 | open | S.O. 1420(E): "shall not exceed twenty lakh rupees" | …/2018/184299.pdf | 2026-11-29 | Match | High |
| GRATUITY v1 | (fixed-term rule) | — absent | Fixed-term worker eligible after 1 year; pro rata | years | 2025-11-21 | open | IRC s.2(o)(c) (in force 21 Nov 2025, S.O. 5320(E)); SSC s.53(1) 2nd proviso, s.53(2) 3rd proviso | …/2020/222118.pdf; …/2025/267883.pdf | 2026-11-29 | **Missing** (only while v2/v3 are unverified) | High |
| GRATUITY v2 | effective_from | 2025-11-21 | 21 Nov 2025 | date | 2025-11-21 | 2026-05-07 | S.O. 5319(E) (SSC ss.17–141 incl. ss.53–58) | …/2025/267882.pdf | 2026-11-29 | Match | High |
| GRATUITY v2 | rate | 15/26/12 | as v1 | — | 2025-11-21 | — | SSC s.53(2), Expl. 3 | indiacode | 2026-11-29 | Match | High. Wage base = s.2(88) wages for every exit from 21 Nov 2025, over the whole service (MoLE-FAQ-C 106, 107, 128). |
| GRATUITY v2 | minimum_years | 5 | 5 | years | 2025-11-21 | — | SSC s.53(1) | indiacode | 2026-11-29 | Match | High |
| GRATUITY v2 | fixed_term_minimum_years | null | **1** (best supported) | years | 2025-11-21 | — | IRC s.2(o)(c): "eligible for gratuity if he renders service under the contract for a period of one year" (in force 21 Nov 2025); MoLE-FAQ-C 75, 76, 127 ("not dependent on the notification of Rules") | …/2020/222118.pdf; MoLE-FAQ-C | 2026-11-29 | **Mismatch (interpretive)** | Med. IRC binds "workers"; for fixed-term non-workers (managerial staff, supervisors above the threshold) SSC s.53 sets no minimum. See §5. |
| GRATUITY v2 | ceiling | 2000000 | ₹20,00,000 | ₹ | 2025-11-21 | — | S.O. 1420(E) saved by SSC s.164(2)(a); no s.53(3) notification found; MoLE-FAQ-C 71 ("currently ₹ 20 lakhs"), 129 ("Yes") | …/2018/184299.pdf; MoLE-FAQ-C | 2026-11-29 | Match | High. The pack mapping "NOT CONFIRMED" can now cite these. |
| GRATUITY v3 | effective_from | 2026-05-08 | 8 May 2026 (SSR "come into force on the date of their publication"; gazette dated 8 May 2026) | date | 2026-05-08 | open | G.S.R. 344(E) r.1(2) | …/2026/272366.pdf | 2026-11-29 | Match | High |
| GRATUITY v3 | rate | 15/26/12 | as above | — | 2026-05-08 | open | SSC s.53(2) | indiacode | 2026-11-29 | Match | High |
| GRATUITY v3 | minimum_years | 5 | 5 | years | 2026-05-08 | open | SSC s.53(1) | indiacode | 2026-11-29 | Match | High |
| GRATUITY v3 | fixed_term_minimum_years | 1 | 1 year; a further part over 6 months counts as one more year | years | 2026-05-08 | open | SSR r.33(1)(a) 2nd proviso (verbatim checked) | …/2026/272366.pdf | 2026-11-29 | Match | High. Central sphere; state rules were not reviewed. |
| GRATUITY v3 | ceiling | 2000000 | ₹20,00,000 | ₹ | 2026-05-08 | open | as v2 | as v2 | 2026-11-29 | Match | High |

### CODE_WAGES v1 (active; from 2025-11-21)

| Rule & version | Parameter | Pack value | Verified legal value | Unit | Effective from | Effective until | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|---|---|
| CODE_WAGES v1 | effective_from | 2025-11-21 | 21 Nov 2025 for both Codes | date | 2025-11-21 | open | S.O. 5319(E) (SSC ss.1–14, so s.2(88)); **S.O. 5322(E)** (CoW ss.1–41, so s.2(y)); MoLE-FAQ-C 46, 122 | …/2025/267882.pdf; …/2025/267885.pdf | 2026-11-29 | Match | High. The `source` field cites only S.O. 5319(E); add S.O. 5322(E) for the Code on Wages (**Missing citation**). |
| CODE_WAGES v1 | core | [basic, da, retaining] | "includes (a) basic pay; (b) dearness allowance; and (c) retaining allowance, if any" | classifications | 2025-11-21 | open | SSC s.2(88); CoW s.2(y) | indiacode; …/2019/210356.pdf | 2026-11-29 | Match | High on the text. Treating every other allowance as add-back-only follows the administrative reading (MoLE-FAQ-C 1; MoLE-FAQ-D 2; EPFO-FAQ Q26; ESIC SRO Surat table). The literal text differs (§3, §5). |
| CODE_WAGES v1 | share | 0.5 | "one-half, or such other per cent. as may be notified"; nothing else notified | fraction | 2025-11-21 | open | SSC s.2(88) 1st proviso; CoW s.2(y) 1st proviso | as above | 2026-11-29 | Match | High on 0.5. See §3 on what "all remuneration" includes. **Engine caution:** `CodeWages::of()` computes `max(core, share × total)`. That equals the statute only because one-half is its own complement. If another percentage p were notified, wages would be `max(core, (1 − p) × total)`. |

---

## 2. ESI disability ceiling, ₹176 exemption, continuation

### (a) ₹25,000 ceiling for persons with disability
- **In force, and re-notified under the Code.** S.O. 6339(E), 20 Nov 2026, in force 21 Nov 2026, under s.2(89) read with the s.2(26) first proviso, supersedes rule 50 of the 1950 Rules. The Central Government "specifies Rupees twenty-one thousand per month as the wage ceiling for the purposes of becoming a member under Chapter IV". Its proviso: for "a person with disability under the Rights of Persons with Disabilities Act, 2016 … and the National Trust … Act, 1999", it "shall be twenty-five thousand rupees per month". Gazette CG-DL-E-21112026-278112, F. No. S-38025/38/2026-SS-I, read from the page image.
- **Before 21 Nov 2026:** the second proviso to rule 50 (ESIC /coverage: "Rs.25,000/- per month in the case of Persons with Disability"). It appears in a pre-2017 consolidation that still shows ₹15,000, so it predates 2017. The exact insertion date was not verified.
- **Same "wages" test.** The proviso changes only the amount. The test remains s.2(26) first proviso: "drawing wages less than or equal to the wage ceiling", with wages as in s.2(88), including the 50% add-back.

### (b) ₹176 exemption from the employee share
- **In force.** S.O. 6338(E), 20 Nov 2026, in force 21 Nov 2026 (F. No. S-38025/37/2026-SS-I(ESIC)), defines the exempted employee for Chapter IV as one "whose wages shall be the same as specified in rule 52 of the Employees' State Insurance (Central) Rules, 1950".
- **Rule 52** (official state-host consolidation, as on 25.08.2023): average daily wages during a wage period "upto and inclusive of rupees one hundred seventy-six only". ESIC /contribution confirms "upto Rs.176/-" and "Employers will however contribute their own share".
- **Average daily wage** is defined in SSR r.2(1)(h). For a time-rated employee it is the full-period wage ÷ 26 (monthly), 13 (fortnightly), 6 (weekly) or 1 (daily): ≤ ₹4,576 a month for monthly-rated. For others it is wages earned ÷ days worked.
- **Drafting point.** Rule 52 belongs to the 1950 Rules, which G.S.R. 344(E) superseded on 8 May 2026. S.O. 6338(E) adopts it by reference.

### (c) Continuation to the end of the contribution period
- **Old rule.** Rule 50, first proviso: an employee whose wages (excluding overtime) exceed the limit "at any time after and not before the beginning of the contribution period, shall continue to be an employee until the end of that period".
- **No notified text since 21 Nov 2026.** S.O. 6339(E) supersedes rule 50 and does not repeat the proviso. SSR 2026 has no equivalent (searched "ceiling", "continue", "contribution period"), and neither does ESIGR26, whose reg 5 covers only the periods. The SSC Chapter IV text (ss.28–31) is silent too.
- **Administrative position (official, explanatory).** MoLE-FAQ-C (as on 25.10.2026, PDF created 6 Nov 2026) FAQ 124: "Whether ESIC coverage continues when wages exceed Rs. 21,000? — Contribution is payable till end of Contribution Period, once the wages exceed ceiling limit." This predates S.O. 6339(E). The compilation's disclaimer says the Code and Rules prevail. No ESIC circular after 21 Nov 2026 was found.

### What a payroll engine must do
1. **Coverage test.** Code wages (s.2(88) with the 50% add-back) for the month ≤ ₹21,000, or ≤ ₹25,000 when the employee holds a disability certificate under the RPwD Act 2016 or the National Trust Act 1999. This needs a PwD attribute with evidence.
2. **Continuation.** Once covered, keep contributing to the end of the current contribution period (Apr–Sep or Oct–Mar) even if Code wages cross the ceiling. Label this as following MoLE FAQ 124 and the former r.50, not a notified rule. Overtime now feeds the 50% pool, while the old proviso excluded it.
3. **Contributions.** Employer 3.25% and employee 0.75% of Code wages payable for the wage period, each rounded up to the next rupee. There is no contribution cap once the employee is covered.
4. **Exempted employee.** Average daily wage ≤ ₹176 means an employee share of 0. The employer's 3.25% is still paid (ESIC practice).
5. **PwD relief.** The employer share for a PwD employee is not payable for up to 3 years (SSR r.19(2)). Confirm how ESIC records this before automating it.
6. **Filing.** Monthly return in Form 2 within 15 days of month-end, with all of a period's returns within 45 days of the period end (ESIGR26 reg 16). Payment within 15 days of the month in which contributions fall due (reg 19).

---

## 3. Labour Code wages

**Statutory text.** SSC s.2(88) (India Code) and CoW s.2(y) (Gazette, 8 Aug 2019) are the same in substance. CoW (k) lacks "under any law for the time being in force", and CoW numbers the inclusions (i)–(iii).
> "wages" means all remuneration, whether by way of salaries, allowances or otherwise … and includes,— (a) basic pay; (b) dearness allowance; and (c) retaining allowance, if any, but does not include— …

**Excluded heads:**
- (a) statutory bonus not part of the terms of employment;
- (b) value of house-accommodation, light, water, medical attendance or other amenity, or a service excluded by order;
- (c) employer contribution to any pension or provident fund, and interest on it;
- (d) conveyance allowance or the value of a travelling concession;
- (e) sums to defray special expenses of the employment;
- (f) HRA;
- (g) remuneration under an award, settlement or court order;
- (h) overtime allowance;
- (i) commission;
- (j) gratuity on termination;
- (k) retrenchment compensation, other retirement benefit, or ex gratia on termination.

**The 50% add-back** (first proviso):
> "if payments made by the employer to the employee under sub-clauses (a) to (i) exceeds one-half, or such other per cent. as may be notified … of the all remuneration … the amount which exceeds such one-half … shall be deemed as remuneration and shall be accordingly added in wages"

- The second proviso brings (d), (f), (g) and (h) back only for equal wages and payment of wages.
- Explanation: remuneration in kind up to 15% of total wages is wages.
- No notification changing "one-half" was found.

**Commencement.** S.O. 5319(E), 21 Nov 2025 (SSC ss.1–14, so s.2) and S.O. 5322(E), 21 Nov 2025 (CoW ss.1–41, so s.2(y)), both read on eGazette. S.O. 5936(E), 19 Dec 2025, corrects S.O. 5319(E) so that s.15, s.16, s.164(1) (including item 3, the EPF & MP Act repeal) and s.164(2)–(3) are in force from 21 Nov 2025, apart from parts already in force since 3 May 2023 under S.O. 2060(E). India Code's footnote still shows the uncorrected list.

**Administrative position** (all official; MoLE FAQs carry a "Code prevails" disclaimer):
- **Every non-core allowance counts only through the add-back:**
  - MoLE-FAQ-D Q2: "If the payments/allowances other than Basic pay, Dearness allowance and Retaining allowance exceed 50% … then amount exceeding 50% … shall be added in the 'Wages'". Repeated in MoLE-FAQ-C 1, 2 and 6.
  - EPFO-FAQ Q26: "EPF wages (Basic + DA + Retaining Allowance)"; Q25: the ceiling is tested on s.2(88) wages, "not simply the employee's total gross salary".
  - ESIC SRO Surat circular 39/Surat/SPREE2025/2025/IC-2 (13 Dec 2025): a worked table that puts "Other Allow." in the 50% test. For example, Basic 16,000 + DA 2,000 + OA 8,000 gives CoSS wages of 18,000, so the employee is covered and pays 720.
- **Not wages:** performance incentives, ESOPs, the variable part, and reimbursements (MoLE-FAQ-C 2; MoLE-FAQ-A 4). One-time leave encashment (MoLE-FAQ-C 7, 8).
- **What counts in "all remuneration":**
  - Employer PF/pension contributions and statutory bonus count; gratuity, ESI and other retirement benefits do not (MoLE-FAQ-A Q1(b)).
  - Overtime counts (MoLE-FAQ-A Q1(a)).
  - The test is monthly (MoLE-FAQ-C 24). One definition applies across all four Codes (MoLE-FAQ-C 69).
  - Illustration MoLE-FAQ-C 9: ₹60,000 total, of which ₹20,000 is basic + DA, gives wages of ₹30,000. The older MoLE-FAQ-D Q7 put ₹16,000 of gratuity and retrenchment in the denominator.
- **Dates:** PF and ESI on the new definition from 21.11.2025 (MoLE-FAQ-C 122). ESI contributions on s.2(88) wages (MoLE-FAQ-C 123). Gratuity on Code wages for exits from 21 Nov 2025 (MoLE-FAQ-C 106, 128).

---

## 4. Discrepancies

### 4.1 Rule pack
| # | Rule | Parameter | Pack → believed correct | Source | Confidence |
|---|---|---|---|---|---|
| 1 | EPF v2 | edli_wage_ceiling | 15,000 → **25,000** from 17 Sep 2026 | EDLI26 para 5(1) + S.O. 5109(E); EPFO-FAQ Q5, Q13 | High |
| 2 | EPF v1, v2 | admin_minimum | 75 → **500** a month per establishment with at least one contributing member (75 only if none); a per-establishment floor | EPFO-FAQ Q13 (official); S.O. 2011(E) 2018 (text not retrieved) | High (practice) / Med (notified text) |
| 3 | EPF v1 | admin_rate (history) | 0.005 from 2014-09-01 → 0.50% only from 1 Jun 2018 (0.65% Apr 2017–May 2018; 0.85% Jan 2015–Mar 2017; 1.10% before) | S.O. 2011(E); EPFO rate table (index only) | Med / Low |
| 4 | ESI v1 | pwd_wage_ceiling | missing → 25,000 | S.O. 6339(E) | High |
| 5 | ESI v1 | exempted employee | missing → average daily wage ≤ ₹176, employee share 0 | S.O. 6338(E) + r.52; SSR r.2(1)(h) | High |
| 6 | ESI v1 | continuation | missing → continue to the period end (guidance only) | MoLE-FAQ-C 124 | Med |
| 7 | ESI v1 | PwD employer-share relief | missing → up to 3 years | SSR r.19(2) | Med |
| 8 | ESI v1 | source / legal basis | 2019 Amendment Rules + 2017 notification → SSR r.19 (8 May 2026), S.O. 6339(E), S.O. 6338(E), ESIGR26 reg 5 (21 Nov 2026); s.2(88) wage base from 21 Nov 2025 | as cited | High |
| 9 | EPF v1 | source | "EPF & MP Act 1952" → Code from 21 Nov 2025 (S.O. 5319(E) as corrected by S.O. 5936(E)); EPFS26 from 29 Jun 2026; S.O. 2702(E) | as cited | High |
| 10 | GRATUITY v1 | fixed-term rule / end date | v1 is open-ended under a repealed Act and has no fixed-term rule → 1 year for fixed-term workers from 21 Nov 2025 (verify v2/v3 or end v1) | IRC s.2(o)(c); S.O. 5320(E) | High |
| 11 | GRATUITY v2 | fixed_term_minimum_years | null → 1 (at least for IR-Code "workers") | IRC s.2(o)(c); MoLE-FAQ-C 75, 76, 127 | Med |
| 12 | CODE_WAGES v1 | source | add S.O. 5322(E) (Code on Wages commencement) | eGazette 267885 | High |

### 4.2 Regulatory notices (`notices/in.php`, EPF entries)
Notices are immutable, so each point below needs a new notice or the resolving rule version.
- **"EPF wage ceiling raised … (S.O. 5109(E))", affects v1.** Correct in substance. Outdated in two places:
  - it lists S.O. 5109(E) as "cited, text not retrieved", but the text has been in the repo since 1 Oct 2026 and was re-verified here;
  - it says the EDLI ceiling is "not yet established", but EDLI26 para 5(1) now settles it at ₹25,000.
- **"September 2026 intra-month treatment not established", affects v1 and v2.**
  - Partly outdated. EPFO-FAQ Q7–Q11 give a method: one ECR, two ceiling periods, day-proportionate wages, and deferred recovery of the employee share allowed.
  - That method is explanatory, not notified, and Q9's table contradicts Q7, so "not established by notified text" still holds.
  - EPS26 para 11(1), as corrected by G.S.R. 704(E), prorates only pensionable wages per "wage ceiling period".
  - The due-date extension to 31 Oct 2026 (circular of 13 Oct 2026) is seen only in secondary reports.
- **"EPF v2: EDLI ceiling and minimum admin charge contradicted …".** Correct, and stronger now: the EDLI point rests on notified text (EDLI26 5(1)), not only the FAQ. Its line that the "scheme texts … not retrieved" is outdated.
- **Missing notice for ESI.** Nothing records the s.2(88) wage base from 21 Nov 2025 or the re-basing by S.O. 6339(E), S.O. 6338(E) and ESIGR26 from 21 Nov 2026.
- **Nothing new since then.** EPFO's circulars page (checked 29 Nov 2026) shows no circular after Sep 2026 on ceiling, rates, admin charges or ECR. The 240th CBT (PIB, 19 Nov 2026) made no contribution, ceiling or admin-charge change.

### 4.3 Previous research pass (2026-11-28): corrections
- **Continuation.** `research-pf-esi.md` §2d and README "Not modelled" say no current text exists. That is incomplete: MoLE-FAQ-C 124, in the same compilation the gratuity note cites, says contributions are payable to the end of the contribution period. It is still not notified law.
- **8.33% against 8⅓%.** `research-pf-esi.md` says both give ₹2,083 at ₹25,000. True, but they differ after rounding at other wages (₹20,000: ₹1,666 against ₹1,667). EPFO's FAQ uses 8.33%.
- **s.164(2)(b).** The one-year saving of the old schemes and ESI rules is right, but rests on corrigendum S.O. 5936(E), which neither note cites. S.O. 5319(E) as published, and India Code's footnote, omit s.164(2)(b) and the EPF Act repeal.
- **Confirmed as stated:**
  - S.O. 6339(E) and S.O. 6338(E) (numbers, dates, text);
  - ESIGR26 reg 5, 16 and 19;
  - SSR r.19 and r.2(1)(h);
  - EDLI26 para 5(1);
  - MoLE FAQs 71, 75, 76, 106, 107, 127 (including its "21 November 2026" misprint), 128 and 129;
  - S.O. 1420(E): its gazette text is now read on eGazette (184299), which the gratuity note could not obtain.

---

## 5. Unresolved interpretations needing qualified compliance review
1. **Special allowance and other non-core allowances.**
   - The literal s.2(88) treats any allowance not in exclusions (a)–(k) as wages in full. Special allowance is not listed; compare *RPFC v. Vivekananda Vidyamandir* (SC, 2019) under the old Act.
   - MoLE, EPFO and ESIC count all non-core pay only through the 50% add-back, and the pack follows them.
   - The risk is that an inspector or court applies the literal text.
2. **What "all remuneration" contains.**
   - MoLE-FAQ-A puts employer PF/pension and statutory bonus in, and leaves out gratuity and ESI. Employer PF is exclusion (c), so it is also in the (a)–(i) pool.
   - ESIC's Surat table uses gross only. `CodeWages` uses gross (PF) or ESI-marked earnings (ESI). Including employer PF raises wages where the pool exceeds 50%.
   - Also open: whether excluded non-wage items (incentives, reimbursements) sit in the denominator, and whether (j)/(k) do (MoLE-FAQ-D Q7 against MoLE-FAQ-C 9).
3. **ESI continuation after 21 Nov 2026.** The FAQ 124 guidance has no notified basis since rule 50 was superseded. ESIC's portal behaviour should be confirmed.
4. **Exempted employee's share under the Code.** SSC s.31(1) makes the employer pay "both" shares, and s.31(2) bars recovery only from an exempted employee. There is no successor to old s.42(1) ("no employee's contribution shall be payable"). It is unclear whether the 0.75% is waived or borne by the employer; ESIC practice is that it is waived.
5. **Gap between 8 May 2026 and 20 Nov 2026.** G.S.R. 344(E) superseded the whole of the 1950 Rules on 8 May 2026, yet S.O. 6339(E) and S.O. 6338(E) treat rules 50 and 52 as alive until 21 Nov 2026. MoLE-FAQ-C 97 and 114 say ₹21,000 applied throughout. The ceiling, PwD ceiling, ₹176 and continuation for that window rest on this reading.
6. **Fixed-term gratuity from 21 Nov 2025 to 7 May 2026, and for non-workers.**
   - IRC s.2(o)(c) gives one year for "workers". SSC s.53 waives five years on expiry of the term and sets no minimum. SSR r.33 is central-sphere only, and state rules were not reviewed.
   - Early exit after one year is supported only by FAQ 76.
7. **EPS 8.33% against 8⅓% (S.O. 3580(E)).** One-rupee differences arise at some wages.
8. **EPF admin charges under EPFS26.** No notification under para 29(1) exists. The 2018 notification (0.50%, ₹500/₹75) applies through s.164(2)(a) only "to the extent not contrary". Its gazette text was not retrieved.
9. **September 2026 EPF split.** EPFO guidance is explanatory and internally inconsistent (FAQ Q7 against Q9).
10. **Gratuity 240/190-day deeming and "4 years 240 days".** High Courts are split (see the 2026-11-28 gratuity note). This was not re-examined here.

---

## 6. Sources (read on 29 Nov 2026 unless stated; SHA-256 first 8…last 8)

**Official, notified text:**
- **SSC.** Code on Social Security, 2020 (India Code, as on 21 Nov 2025): https://www.indiacode.nic.in/bitstream/123456789/16823/1/aA2020-36.pdf (53ad67f7…46fd7967).
- **CoW.** Code on Wages, 2019 (Gazette, 8 Aug 2019): https://egazette.gov.in/WriteReadData/2019/210356.pdf (0819c6b8…bab451bd).
- **IRC.** Industrial Relations Code, 2020 (Gazette, 29 Sep 2020): https://egazette.gov.in/WriteReadData/2020/222118.pdf (43cadbd9…8d40ce09).
- **Commencement and corrigendum:**
  - S.O. 5319(E): https://egazette.gov.in/WriteReadData/2025/267882.pdf (4f0bf613…054ee508); ESIC copy 014ba41e…2bce45c5.
  - S.O. 5320(E): …/2025/267883.pdf (6695757a…4fe37edd).
  - S.O. 5322(E): …/2025/267885.pdf (45105d4d…f92d58cc).
  - S.O. 5936(E), 19 Dec 2025: https://egazette.gov.in/WriteReadData/2025/268694.pdf (d14b088e…1e063a03).
- **SSR.** SS (Central) Rules, 2026, G.S.R. 344(E), 8 May 2026: https://egazette.gov.in/WriteReadData/2026/272366.pdf (3b8cd59a…0833bcf0).
- **ESI notifications and regulations:**
  - S.O. 6339(E): https://egazette.gov.in/WriteReadData/2026/278112.pdf (25a2a724…f6ae66cf).
  - S.O. 6338(E): …/2026/278111.pdf (d1782a58…c1d2d86f).
  - ESIGR26, No. N-12011/1/2026-P&D, Part III-4 No. 690, 21 Nov 2026: …/2026/278125.pdf (1478303a…01ad998a).
- **EPF schemes and notifications** (copies in `database/data/compliance/evidence/epf/`; hashes match its README):
  - EPFS26, EDLI26, EPS26 and their corrigenda G.S.R. 703/704/705(E);
  - S.O. 2702(E), 3580(E), 3581(E), 3582(E) and 5109(E).
- **Gratuity ceiling.** S.O. 1419(E) and S.O. 1420(E), 29 Mar 2018: https://egazette.gov.in/WriteReadData/2018/184299.pdf (279e2a3d…1783ea3e).

**Official, explanatory:**
- **MoLE FAQs:**
  - MoLE-FAQ-C, Compilation of FAQs on four Labour Codes & Central Rules (as on 25.10.2026): https://www.labour.gov.in/static/uploads/2026/11/da640b1558a315e81e22ce5ac12f463f.pdf (f6837ef4…d72ea90d).
  - MoLE-FAQ-D, FAQs on Labour Codes (30.12.2025, re-issued with disclaimer): https://www.labour.gov.in/static/uploads/2026/01/9fb60321f0028fc2fe08d3b3d8626dd7.pdf (c7ac8b5f…fb14b584).
  - MoLE-FAQ-A, Additional FAQs (16.03.2026): https://www.labour.gov.in/static/uploads/2026/03/a4ccf4c6d97c4f1f36a6d83f8c64213d.pdf (d55818a3…cf4ee2ed).
- **EPFO.** EPFO-FAQ, Wage Ceiling FAQs (24 Sep 2026): https://pmvbry-cdn.epfindia.gov.in/wp-content/uploads/2026/09/EPFO_Wage_Ceiling_FAQs.pdf (47c22e56…eb1052, in repo). EPFO circulars page: https://www.epfo.gov.in/circulars/.
- **ESIC:**
  - SRO Surat circular 39/Surat/SPREE2025/2025/IC-2, 13 Dec 2025: https://srosurat.esic.gov.in/attachments/circularfile/Change_in_ESI_compliance_subsequent_to_change_in_definition_of_term_ldquo_Wages_rdquo_after_implementation_of_the_Code_on_Social_Security_rsquo_2020_1765632604.pdf (75a821ef…0f5ab5c4).
  - Web pages https://esic.gov.in/contribution and https://esic.gov.in/coverage, "Last updated / Reviewed: 2025-04-04", so they describe the pre-Code regime.
- **ESI (Central) Rules, 1950 consolidation** (Assam Labour Dept, "As on 25.08.2023"), used for r.50 and r.52: https://labour.assam.gov.in/sites/default/files/public_utility/ESI%20Rules.pdf (6a4de921…1284e38c). Its r.51 shows unrevised rates, so it was used only for r.50 and r.52.
- **PIB.** 240th CBT meeting, 19 Nov 2026: https://www.pib.gov.in/PressReleasePage.aspx?PRID=2338667.

**Secondary (used only to locate documents):**
- S.O. 2011(E) of 21 May 2018 (EPF admin charges 0.50%): https://simpliance.in/India/LEI/govt_notification/Central/administrative-charges-revised-under-the-employees-provident-funds-scheme-pf-348. No official copy was retrieved; the labour.gov.in and epfindia.gov.in links return 404.
- G.S.R. 638(E), ₹137 to ₹176: Simpliance. G.S.R. 423(E), ESI rates 2019: Khaitan & Co / taxguru.
- Corrigendum S.O. 5936(E) located via TaxTMI / SCC Online; its text was read on eGazette.

**Not obtained:**
- the gazette texts of S.O. 2011(E) (2018), G.S.R. 423(E) (2019), G.S.R. 638(E) and the 2014 ₹15,000 amendment;
- EPFO's historical admin-charge table (now 404);
- any ESIC instruction after 21 Nov 2026;
- any notification under SSC s.53(3) (searched; none found).
