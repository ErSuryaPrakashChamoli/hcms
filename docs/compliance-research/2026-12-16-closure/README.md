# Statutory closure, 16 December 2026: research, decisions and changes

For: the platform administrators who verify India rule versions, and the owner.

The owner asked for the open statutory issues to be fixed ("there were certain issues with statutory as well, fix it
on your own"). This note records what was researched, what was decided, what changed and what is still open. Nothing
here verifies a rule. Verification stays a human step for a second platform administrator (worksheet:
[docs/compliance/india-statutory-verification-worksheet-2026-12.md](../../compliance/india-statutory-verification-worksheet-2026-12.md)).

## 1. Sources

### 1.1 Official sources read (local copies in `database/data/compliance/evidence/`)

| Ref | Document | URL | Retrieved | SHA-256 |
|---|---|---|---|---|
| EPF-FAQ | EPFO Wage Ceiling FAQs, 24 Sep 2026 (explanatory, not notified law) | https://pmvbry-cdn.epfindia.gov.in/wp-content/uploads/2026/09/EPFO_Wage_Ceiling_FAQs.pdf | 2026-10-01 (re-read 2026-12-16) | `47c22e56…6eb1052` |
| SO5109 | S.O. 5109(E), 17 Sep 2026: ₹25,000 ceiling for Chapter III of the Code on Social Security | https://egazette.gov.in/WriteReadData/2026/276299.pdf | 2026-10-01 | `970c2ea0…1c70df` |
| EPFO-C | EPFO circular E-1345653, 25 Sep 2026 | https://pmvbry-cdn.epfindia.gov.in/wp-content/uploads/2026/09/Wage-Ceiling-Circular-28.09.2026.pdf | 2026-10-01 | `18799245…2d10fa` |
| EPF-S, EPS, EDLI | EPF Scheme 2026 (G.S.R. 525(E)) para 18; EPS 2026 (G.S.R. 527(E)) para 4; EDLI Scheme 2026 (G.S.R. 526(E)) para 5 | egazette.gov.in (see the evidence README) | 2026-10-01 | see README |
| SO3580–3582 | EPS 8⅓%, EDLI 0.5%, EPF 12% | egazette.gov.in | 2026-10-01 | see README |
| ITA25 | Income-tax Act, 2025 as amended by the Finance Act, 2026 (Income Tax Department) | https://www.incometaxindia.gov.in/documents/d/guest/income_tax_act_2025_as_amended_by_fa_act_2026-pdf | 2026-10-01 | `d54a0ed6…cfc998b` |
| FA26 | Finance Act, 2026 (No. 4 of 2026) | https://egazette.gov.in/WriteReadData/2026/271439.pdf | 2026-09-28 | `f0113635…e9cc564f` |
| ITR26 | Income-tax Rules, 2026 (G.S.R. 198(E)): r.204 Form No. 122, r.205 Form No. 124, Form No. 130 | https://www.incometaxindia.gov.in/documents/81799/11848482/En-Notified-IT-Rules-2026-20-03-2026.pdf/… | 2026-10-01 | `f565e0f5…9c802f` |
| FAQ-T | ITD FAQs on Interplay and Transition (Q6.24) | https://www.incometaxindia.gov.in/documents/81799/11848482/FAQs-on-Interplay-and-Transition.pdf/… | 2026-10-01 | `0b21c706…968917ce` |
| AS-2006 | Assam Gazette Extraordinary No. 257, 10 Nov 2006: notification FTX.76/2006/2 (PT exemption above 60) | https://tax.assam.gov.in/circular/circular/apt/notification/aptce/FTX.76_2006_2_20001_aptce.pdf | **2026-12-16** | `9174e59d0a4b284504c2d0bf878ac0dddc2eee2c11015511c304dd767e19a4ae` |
| AS-2025 | Assam Gazette Extraordinary No. 139, 2 Apr 2025: notification eCF No.169350/124 (PT Schedule entry 1) | https://tax.assam.gov.in/AssamTimsInfo/GST/FORMATS/No.%20139%20169350-124%20Dated%2001-04-25.pdf | **2026-12-16** | `4f416870192cd4b5bd15e99e6c4fa709e2bc8db30ca0ab2ddcdca9f23e579c03` |
| AS-LIST | Commissioner of Taxes, Assam: professional tax notifications page (lists FTX.76/2006/2 with no rescission) | https://tax.assam.gov.in/AssamTimsInfo/content/assam_professional_tax.html | 2026-12-16 | not stored |

Both Assam files are scanned Gazette pages. They were read as images; the quotations below are transcribed from them.

### 1.2 Secondary sources (searched 2026-12-16, not evidence)

These were used only to find out whether anything official was issued after the FAQs. Blogs and vendors are never
evidence for a rule version.

- EPF, September 2026: [corplawupdates](https://www.corplawupdates.in/updates/epfo-wage-ceiling-rs-25000-cabinet-approval-2026),
  [payrolltool](https://www.payrolltool.in/blog/epf-wage-ceiling-25000),
  [key4comply](https://www.key4comply.com/blogposts/epfo-wage-ceiling-%E2%82%B925000-legal-faq-compliance-guide-eps-edli-impact-2026/),
  [casomu](https://casomu.com/learning/epf-wage-ceiling-25000/), [hrtailor](https://hrtailor.com/epf-wage-ceiling-25000-startups-msme-guide/),
  [KPMG flash news](https://assets.kpmg.com/content/dam/kpmgsites/in/pdf/2026/09/KPMG-Flash-News-FAQs-on-EPFO-Wage-Ceiling-Limit.pdf),
  [psuconnect](https://www.psuconnect.in/news/epfo-explains-september-2026-ecr-calculation-after-new-25-000-wage-ceiling),
  [tmservices](https://tmservices.co.in/india-hr-compliance-update-october-2026/),
  [ghrconsultancy](https://ghrconsultancy.com/calculators/epf-split-month-ecr-calculator),
  [hrmthread](https://www.hrmthread.com/epfo-ecr-filing-due-date-september-2026/),
  [masllp](https://masllp.com/epfo-ecr-due-date-extended-september-2026-guide/), [saral](https://saral.pro/blogs/epfo-ecr-deadline-extension/).
  They all repeat the FAQ Q7 method. Several report an EPFO circular of 13 Oct 2026 that extended the September 2026
  ECR due date to 31 Oct 2026; it was not found on EPFO's site and it would change a date, not the method.
- TDS: [taxmann](https://www.taxmann.com/post/blog/cbdt-notifies-circular-on-tds-for-salaries). The last CBDT circular on
  salary TDS found is Circular 3/2025 (FY 2025-26, 1961 Act); none for tax year 2026-27 was found.
- PT / LWF: [taxguru](https://taxguru.in/goods-and-service-tax/west-bengal-professional-tax-salary-slabs-rs-2-500-annual-levy.html),
  [mercans](https://mercans.com/resources/statutory-alerts/india-west-bengal-professional-tax-revised-rates-1-october-2026/),
  [TeamLease RegTech (WB)](https://teamleaseregtech.com/updates/article/60103/west-bengal-finance-department-amendment-of-professional-tax-schedule/),
  [incorpx (WB)](https://www.incorpx.io/blog/west-bengal-professional-tax-new-slabs-2026),
  [incorpx (Punjab LWF)](https://www.incorpx.io/blog/punjab-labour-welfare-fund-amendment-rates),
  [TeamLease RegTech (Punjab withdrawal of a notification)](https://teamleaseregtech.com/updates/article/61032/punjab-govt-notified-regarding-the-withdrawal-of-earlier-notification/),
  [simpliance (Manipur)](https://www.simpliance.in/professional-tax-detail/manipur), [calcguru (CG LWF)](https://calcguru.in/labour-welfare-fund-chhattisgarh/),
  [calcguru (Odisha LWF)](https://calcguru.in/labour-welfare-fund-odisha/), [cleartax (Odisha LWF)](https://cleartax.in/s/odisha-labour-welfare-fund).

## 2. Income tax (TDS): TDS v5

**Finding.** The open notice on TDS v4 is right. FAQ-T Q6.24 says: "The investment declaration for Tax Year 2026-27
should reference the provisions of the Income-tax Act, 2025. For instance, deductions under Section 80C of the old Act
will now be referenced as the Schedule XV read with section 123 of the Income Tax Act, 2025. The employer's payroll
system should be updated to reflect the new section numbering from April 2026." ITR26 r.205 replaces Form 12BB with
Form No. 124, r.204 replaces Form 12B with Form No. 122, and Form No. 130 replaces Form 16.

**Mapping used** (baseline audit D8, re-checked against ITA25 on 2026-12-16):

| Stored key (unchanged) | 1961 Act label (tax years up to 2025-26) | Income-tax Act, 2025 label (from 2026-27) |
|---|---|---|
| 80C | Section 80C | Section 123 (with Schedule XV) |
| 80CCC | Section 80CCC | Section 123, Schedule XV |
| 80CCD1B | Section 80CCD(1B) | Section 124(3) |
| 80CCD2 | Section 80CCD(2) | Section 124(1), (2) |
| 80D | Section 80D | Section 126 |
| 80E | Section 80E | Section 129 |
| 80G | Section 80G | Section 133 |
| 80TTA | Section 80TTA | Section 153(2)(a) |
| HRA | Section 10(13A) | Schedule III, Sl. No. 11 |
| 24B | Section 24(b) | Section 22(2) |
| other income | Section 192(2B) | Section 392(4) |
| chapter | Chapter VI-A | Chapter VIII |
| declaration | Form No. 12BB, rule 26C | Form No. 124, rule 205 |
| previous employer | Form No. 12B | Form No. 122 |
| certificate | Form No. 16 | Form No. 130 |

**What changed.** TDS v5 (effective 1 Apr 2026, corrects v4) carries a `section_labels` group with the 2025-Act
labels. Screens read labels through `App\Domain\Compliance\Support\TaxSections`, which takes them from the TDS
version in force on 1 April of the declaration's tax year, so tax year 2025-26 keeps the 1961 labels and 2026-27 shows
the 2025 Act's. Stored keys (`80C`, `80C.ppf` …) are unchanged.

**Other open v3/v4 items.** v4 already fixed D1–D4 (marginal relief, age slabs, 80D structure, employer NPS caps).
v5 also fixes D10: v4 had no `house_property_interest_limit`, so payroll never counted declared home-loan interest. v5
adds ₹2,00,000 for interest (ITA25 s.22(2)(a), (5)) and ₹2,00,000 for house-property loss set-off (s.109(1)(b)), old
regime only. D9 (s.125(2), the Central Government's contribution to an Agniveer's corpus, in the new regime) is still
not modelled; it is rarely relevant to private employers and is listed as open.

The interpretations already flagged for TDS v3/v4 are carried as notes in v5's evidence, because no salary-TDS circular
for tax year 2026-27 was found:

- the text by which the s.202(1) rates become the rates in force for salary TDS;
- the 25% surcharge cap for s.202 income, which appears only in FA26 s.3(12)(b) Table Sl. 10.

## 3. EPF: the September 2026 wage month (decision D64), EPF v4

**Finding.** No EPFO or MoLE instruction issued after the FAQs changes the method. The FAQs are internally
consistent once read as a whole:

- Q7 gives the worked computation for an employee earning ₹20,000 (scenario C, an existing EPF and EPS member): EPF
  wages ₹15,000 × 16/30 + ₹20,000 × 14/30 = ₹17,333.33; EE ₹2,080; EPS ₹1,443.87; EPF A/c 1 ₹636.13; EDLI ₹86.67;
  admin ₹86.67.
- Q8 says one ECR, "with the contribution calculated appropriately taking into account the two wage ceiling periods
  (See the illustration in Q7 above)".
- Q9 says "the employer should calculate contributions separately for the two periods". Its table shows the ceilings
  and monthly wages considered (₹15,000 / ₹20,000) and points to Q7 for the computation.
- Q10 and Q11 point back to Q7. Q11 adds that "validations will be relaxed to enable employers to report proportionate
  contributions for the September wage month".

**Decision D64 (for the decisions register):** *For a wage month in which an EPF wage-ceiling change takes effect,
HumIQ works out PF in two parts, each on its own version's ceilings and rates, on day-proportionate wages: September
2026 = 1–16 September at ₹15,000 and 17–30 September at ₹25,000, as EPFO's Wage Ceiling FAQs Q7 illustrate. One ECR is
filed for the month with the EPS and EDLI wages so computed. The days are the days the employee was eligible for pay in
the month (a joiner from 17 September is wholly on the new ceiling, a leaver before it wholly on the old). The split
applies only where a rule version says `change_within_month: split_by_days`; every other month is unchanged.*
**Reasoning:** Q7 is the only worked computation EPFO has published. Q8–Q11 all refer to it, and the portal relaxation
in Q11 is for "proportionate contributions". The Q9 table is consistent with it once read as the monthly wages before
the day proportion. Splitting also follows the statute: S.O. 5109(E) raises the ceiling "from the date of publication"
(17 Sep 2026), not from the start of the wage month. Using the version on the month's last day (EPF v3) over-contributes
for 1–16 September for employees above ₹15,000. The owner authorised this decision; it is recorded here and in EPF v4's
correction reason.

**What changed.**

- EPF v4 (17 Sep 2026, corrects v3): v3's figures plus `change_within_month: split_by_days`. It carries a full evidence
  block (every parameter mapped, 9 official documents).
- `StatutoryEngine` works PF out per part (`pfParts`). With one part the result is identical to before.
  - Each part caps wages at its own version's ceilings, takes its share of the eligible days, and sums the raw
    contributions; the period-end version rounds them and sets the admin scope.
  - The PF line records `eps_wages`, `edli_wages` and the `split` (version, days).
  - The earlier version is consulted and gated like any rule the month uses.
- `EpfReturns` (ECR) and the PF challan use the recorded EPS and EDLI wages when present; older entries are derived as
  before.

**Known differences, for the verifier:**

1. FAQ Q7 scenario B (an EPF-only member, not restricted to the ceiling) charges EDLI on the full ₹20,000. HumIQ
   caps EDLI wages at each part's EDLI ceiling (EDLI Scheme 2026 para 5(1): "subject to the wage ceiling specified in
   clause (89) of section 2 of the Code"), which gives ₹17,333.33 there. The Scheme text is followed; flagged for the
   verifier.
2. EPS non-membership (FAQ scenarios A and B: persons who join EPS from 17 Sep 2026) is not modelled; payroll treats
   every PF member as an EPS member, as before.
3. LOP days are spread over both parts evenly, not by date.
4. Salary-structure previews and CTC balancing take one EPF version per month (the period-end version), so in
   September 2026 the CTC breakup's employer PF can differ from payroll's split figure.
5. FAQ figures are to the paisa (EPS ₹1,443.87). HumIQ rounds each contribution to the nearest rupee (EPF Scheme 2026
   para 18(5), EDLI Scheme para 5(3)), so EPS is ₹1,444 and EPF A/c 1 ₹636.
6. EPS rate: EPS 2026 para 4(1) says 8.33%, S.O. 3580(E) says 8⅓%. The rule keeps 0.0833, noted in its evidence.

## 4. Open regulatory notices: how they are closed

Notices are immutable. A notice is resolved only by a platform administrator who links a new, non-affected version
that is in force on the notice's date (Compliance → Regulatory notices → Resolve; `RuleVerifications::resolveNotice`,
note required). The pack never resolves a notice. `StatutoryClosureTest` exercises this path for all seven.

| Notice (affects) | Resolve with | Note to enter |
|---|---|---|
| EPF wage ceiling raised to ₹25,000 (S.O. 5109(E)) (EPF v1) | EPF v4 | EPF v4 carries the ₹25,000 ceiling from 17 Sep 2026 against S.O. 5109(E) (local copy attached) and the September split (D64). |
| September 2026 intra-month treatment not established (EPF v1, v2) | EPF v4 | EPF v4 splits September 2026 by days as EPFO FAQ Q7–Q9 illustrate (D64). |
| EPF v2: EDLI ceiling and minimum admin charge; split not implemented (EPF v2) | EPF v4 | EDLI ceiling ₹25,000 and the ₹500 / ₹75 establishment minimum were corrected in v3 and carried to v4; v4 adds the split (D64). |
| EPF v3: September 2026 intra-month treatment still not established (EPF v3) | EPF v4 | As above (D64). |
| Salary TDS for 2026-27 governed by the Income-tax Act, 2025 (TDS v2) | TDS v5 | TDS v5 states the 2025 Act basis (s.392(1), s.202(1), FA26 Part III) and its section numbers. |
| TDS v3: new-regime rates and 2025-Act deduction references (TDS v3) | TDS v5 | Rates traced in v4 and carried to v5; deduction references follow the 2025 Act in v5 (FAQ-T Q6.24). |
| TDS v4: deduction sections still labelled under the 1961 Act (TDS v4) | TDS v5 | TDS v5 names deductions and forms by the 2025 Act and the 2026 Rules from tax year 2026-27. |

Resolving a notice does not verify anything. EPF v4 and TDS v5 still need a second administrator's verification.

## 4a. Decisions for the register

- **D64**, EPF wage month with a ceiling change: §3 above.
- **D65**, tax labels by tax year: deductions, forms and provisions are labelled by the TDS rule version in force on
  1 April of the declaration's tax year (`section_labels`), never by the date of viewing. Stored keys stay 1961-style
  identifiers. Reason: a 2025-26 declaration or Form 12BB must keep the 1961 Act's names, and a later Act change
  then needs only a new rule version, not a release (ITD FAQ Q6.24 asks payroll to change from April 2026).
- **D66**, Assam PT age exemption: payroll exempts a person above 60 when a year's salary at the month's rate is
  within ₹5 lakh. Reason: FTX.76/2006/2 limits the exemption by "gross income … in a financial year", which payroll
  cannot see. Salary is the employer's only reliable figure, the same approach as Punjab's `min_annual_salary`.
  When other income takes a person over the limit, payroll enters the month's PT as a statutory override (Statutory overrides, PT).

## 5. Professional tax and labour welfare fund

| Item | Result |
|---|---|
| Assam PT: exemption above 60 (v1: "title only, not modelled") | **Settled.** AS-2006 read: the Governor exempts "any person above the age of 60 years from payment of tax under this Act subject to the condition that his gross income does not exceed Rs.5.00 lakhs in a financial year", deemed in force from 1 Apr 2006, under the third proviso to s.3. AS-LIST shows no rescission. AS-2025 confirms v1's slabs. **PT AS v2** (2 Apr 2025, corrects v1) adds `exempt_above_age` 60 and `exempt_max_annual_income` 500000; the engine applies them (age from the person's date of birth on the month's last day; income read as a year's salary at the month's rate, because payroll does not know other income; a person whose other income takes them over the limit gets PT through a statutory override). Full evidence block, 2 documents. |
| West Bengal PT v2: final Schedule 1607-F.T. of 16 Sep 2026 | **Open.** Secondary sources give the same bands as the draft 1407-F.T. (nil up to ₹20,000; ₹100; ₹140; ₹170; ₹208 above ₹1,00,000) from 1 Oct 2026, and one reports that the final text is not online. The searches of 16 Dec 2026 did not find the final notification on an official site, and the 2026-11-29 audit did not retrieve it either. Needed: the Kolkata Gazette (SAR-588) or the Finance Department's copy of 1607-F.T. |
| Punjab LWF: Amendment Bill 2025 (₹10 / ₹40) | **Open.** No assent, Act number or commencement found. A secondary source (October 2026) reports none either. TeamLease reports that Punjab withdrew a notification of 20 Feb 2025 under s.15 on 31 Oct 2026; its subject is not known. Needed: the Punjab Gazette publishing the Act and its commencement. v1 (₹5 / ₹20) stays. |
| Chhattisgarh LWF v1 effective date (placeholder 1 Jan 2015) | **Open.** Rates ₹15 / ₹45 agree across sources; the s.9 notification date is unsettled (one source reads 21 Mar 2012, another ties it to C.G. Act 11 of 1996). A ₹1,500 per-establishment half-yearly employer minimum is reported but not confirmed and not modelled. Needed: the notification from cglabour.nic.in or the Shram Kalyan Mandal. |
| Odisha LWF v1 effective date (placeholder 1 Jan 2015) | **Open, history only.** The 2026-11-29 audit (labour-welfare-fund.md D7) read the Rules' r.1(b) in a PRS copy of Odisha Gazette Extraordinary No. 224 (S.R.O. 73/2016): in force on publication, 28 Jan 2016. The Board's own site (olwboard.labdirodisha.gov.in) could not be read on 16 Dec 2026 (expired TLS certificate), so no official-domain copy is held. A corrected version from 28 Jan 2016 would not stop v1 applying to 2015 (v1 would need rejecting on screen), and no payroll month HumIQ runs is affected. Needed: the Gazette on an official host.
| Madhya Pradesh LWF v1 (placeholder start; ended 29 Jan 2026) and Punjab LWF v1 (placeholder 1 Jan 2015) | **Open, low impact.** Placeholder start dates sit years before any payroll month HumIQ runs. They matter only for back-dated runs before the real date. |
| Manipur PT: Ninth Amendment Act (Manipur Act 7 of 2020, Gazette Ex. No. 431 of 6 Mar 2020) | **Open.** The 2026-11-29 audit read its text in a PRS compilation: it substitutes the whole Schedule (salary earners by total gross annual income: nil up to ₹1,00,000; ₹1,800 to ₹2,00,000; ₹2,500 above) from a date to be notified (s.1(2)). No commencement notification was found then or in the searches of 16 Dec 2026, and secondary tables still show the 2012 schedule. Needed: the commencement notification. If it is in force, publish MN v2 with the new Schedule from that date.
| Punjab State Development Tax: income-limit approximation, senior exemption | **Open.** Unchanged: the "taxable income above the exemption limit" test is approximated by annual salary, and seniors are switched off by hand. Needed: legal review of the 2025 amendment's text. |
| Bihar, Jharkhand, Nagaland, Sikkim, Tamil Nadu (secondary sources) | **Open.** No official schedule was retrieved this round; the 2026-11-29 audit's per-state tables (professional-tax.md §1) give the official URLs it found. |
| History-only date mismatches found by the 2026-11-29 audit (LWF MH, TN, GJ; PT KA February ₹300 before 1 Apr 2025 and the ₹24,999 band edge) | **Open, history only.** Current payroll is right in each case; only back-dated runs before the dates are affected. Listed in the worksheet. |

## 6. Changed and new files

- Rule pack: `database/data/compliance/in.php` (EPF v4, TDS v5, PT AS v2 appended; no existing entry changed).
- Evidence copies: `database/data/compliance/evidence/pt/` (two Assam Gazette copies) and the README rows.
- Engine and parameters:
  - `app/Domain/Compliance/Services/StatutoryEngine.php`: PF split and the PT age exemption.
  - `app/Domain/Compliance/Support/RuleParameters.php`: the new parameter keys.
- ECR, challan and report rule lists:
  - `app/Domain/Compliance/Services/Returns/EpfReturns.php` and `app/Domain/ComplianceReports/Builders/PfChallan.php`;
  - `app/Domain/ComplianceReports/Support/ReportData.php`: a split month names both versions.
- Tax labels:
  - new `app/Domain/Compliance/Support/TaxSections.php`;
  - `InvestmentCatalogue`, `DeclareInvestments` (page and review view), `Form12bbController` and `compliance/form-12bb.blade.php`;
  - the TDS investment, my investment proof and tax declaration resources, `InvestmentProofRequestType`, `MyPay`;
  - the My payslips and My salary YTD views, the website calculator block and `SiteCatalogue`;
  - `CalculatorRules`: fallback now TDS v5 and EPF v4.
- Tests: new `tests/Feature/Compliance/StatutoryClosureTest.php`, plus version expectations updated where a test
  pinned the version in force (see the report). `tests/Feature/Payroll/StructureFormulasTest.php` compares the
  breakup preview with payroll on October 2026 (a whole month on EPF v4) and checks that September 2026 is split.
