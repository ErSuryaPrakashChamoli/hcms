# EPF and ESI under the Code on Social Security — position on 28 Nov 2026

Research for PeopleOS (statutory pack `database/data/compliance/in.php`). Nothing in the repository
was edited. Official texts were downloaded into the scratchpad (`scratchpad/dl/…`) and hashed.
eGazette still serves an incomplete TLS chain; it was fetched **with verification on**, after
fetching the missing Let's Encrypt intermediates (YR1 ← Root YR, cross-signed by ISRG Root X1, which is
in the system store) and checking the chain with `openssl verify`.

"Official" = government publisher (gazette, Ministry, ESIC, EPFO, PIB, India Code). "Official doc,
secondary host" = a government letter whose only retrievable copy is on a consultant's site.
"Secondary" = law firm, payroll vendor, news.

---

## Summary table

| # | Question | Answer | Main source (official?) | Confidence |
|---|---|---|---|---|
| 1 | What is "wages" (s.2(88))? | All remuneration, **includes** basic pay, DA, retaining allowance; **excludes** (a) statutory bonus not part of terms, (b) value of housing/amenities, (c) employer PF/pension contribution + interest, (d) conveyance / travel concession, (e) special-expense reimbursement, (f) HRA, (g) award/settlement remuneration, (h) overtime, (i) commission, (j) gratuity on termination, (k) retrenchment compensation / retirement benefit / ex gratia on termination. **First proviso:** if (a)–(i) together exceed 50% of all remuneration, the excess is added back to wages. In-kind remuneration up to 15% of total wages is wages. | Code text, India Code (official) | High (text) |
| 1b | Special allowance — wages or exclusion? | **Not in the exclusion list**, so a literal reading makes it wages. **But** the Ministry FAQ (30 Dec 2025, Q2/Q4/Q7), EPFO's FAQ (Q26: "EPF wages (Basic + DA + Retaining Allowance)") and ESIC SRO Surat's worked table all treat *every* allowance other than basic/DA/RA as part of the 50% pool. The administrative position is therefore: special allowance counts only through the 50% add-back. Litigation risk remains (literal text; SC *Vivekananda Vidyamandir*, 2019, on universally-paid special allowance). | MoLE FAQ, EPFO FAQ, ESIC SRO (official); AscentHR (secondary, contrary) | Medium on what regulators apply; low-medium that it survives a challenge |
| 2a | ESI coverage ceiling | **₹21,000/month; ₹25,000 for persons with disability.** It is re-notified under the Code by **S.O. 6339(E), 20 Nov 2026, in force 21 Nov 2026** (supersedes old rule 50). It is tested against **Code wages** (s.2(88), including the 50% add-back), **not gross**. | S.O. 6339(E) gazette; Code s.2(26) proviso, s.2(89); MoLE FAQ 16 Mar 2026 Q12; ESIC HQ letter 11 Dec 2025; ESIC SRO Surat 13 Dec 2025 (all official) | High |
| 2b | ESI contribution base | **Code wages** (s.2(88)) "payable" for the wage period. Employee **0.75%**, employer **3.25%**, each **rounded up to the next rupee**. There is no contribution ceiling once the employee is covered. | Social Security (Central) Rules 2026, r.19 + r.2(2) (official); ESIC SRO Surat table (official) | High |
| 2c | ESIC guidance after 21 Nov 2025 | ESIC HQ letter P-11/12/MinistryMoL&E/2024-RevII (11 Dec 2025) tells field offices to cover employees "as per the new wage definition". ESIC SRO Surat circular (13 Dec 2025) gives a worked table: coverage and 4% contribution computed on CoSS wages. ESIC BEC Mumbai letter (10 Dec 2025). MoLE FAQs of 30 Dec 2025 (Q17) and 16 Mar 2026 (Q12). | official (HQ letter is official but only found on a secondary host) | High |
| 2d | Periods, rounding, ₹176 | Contribution periods are **1 Apr–30 Sep and 1 Oct–31 Mar** (ESI (General) Regulations 2026, reg 5, in force 21 Nov 2026). Rounding is **next higher rupee** (r.19). **₹176 exemption:** an employee whose average daily wage is ≤ ₹176 pays no employee share; the employer still pays 3.25%. Basis: S.O. 6338(E) (in force 21 Nov 2026), which adopts rule 52 of the 1950 Rules; the ₹176 figure is from ESIC's own page. **Continuation to the end of the contribution period: no notified text found from 21 Nov 2026.** It lived in the first proviso to old rule 50. S.O. 6339(E) supersedes rule 50 without repeating it, and neither the new Rules nor the new Regulations contain it. | gazettes (official) | High on periods, rounding and ₹176. Continuation gap: high that the text is absent, unknown what ESIC will do |
| 2e | 2026 change to ₹21,000 or the rates? | **No.** ₹21,000 is re-notified unchanged. A ₹30,000 proposal was discussed in Aug 2026 but not adopted. Rates are unchanged (r.19, in force 8 May 2026). | S.O. 6339(E); SS(C) Rules r.19 | High |
| 3 | EPF ceiling | **₹25,000 from 17 Sep 2026** (S.O. 5109(E)). It applies to EPF, EPS **and EDLI** (EDLI para 5(1) uses the s.2(89) ceiling). | gazette; EPFO FAQ (official) | High |
| 3b | EPF rates | Employer 12% and employee 12% (S.O. 3582(E)). The employer's share splits into **EPS 8.33%** (S.O. 3580(E) says 8⅓%) up to the ceiling and **EPF 3.67%** (the rest; the full 12% if the employee is not an EPS member). **EDLI 0.5%** up to ₹25,000 (max ₹125). **Admin 0.5%**, minimum ₹500/month for an establishment with ≥1 contributing member (₹75 if none). That admin figure comes from the EPFO FAQ only: no 2026 notification under EPF Scheme para 29(1) was found. | gazettes; EPFO FAQ Q13 | High on the rates; medium on admin (not re-notified) |
| 3c | PF wages = Code wages? | **Yes.** EPFO FAQ Q25 says the ceiling is tested on "wages as defined under section 2(88)", not gross. The 50% add-back therefore applies, per MoLE FAQ Q6/Q7 ("single definition… applies uniformly for statutory calculations"). No EPFO-specific circular on the mechanics was found. | EPFO FAQ, MoLE FAQ (official) | High |
| 3d | Employer PF on full wages? | **Capped by default.** EPF Scheme 2026 para 18(3): where wages exceed the ceiling, both shares are "limited to the contribution payable on the wage ceiling". Higher wages only apply by joint option (para 9(4)) or as voluntary contribution (para 19), and the employer has no duty to match. | EPF Scheme 2026 (official) | High |
| 3e | 10% rate | The Code's base rate is 10% (s.16(1)(a)). S.O. 3582(E) raises it to 12% for every establishment **except** (i) establishments with an IBC resolution or repayment plan, and (ii) jute, beedi, brick, coir (other than spinning) and guar gum — these stay at **10%**. Deemed in force from 21 Nov 2025. | S.O. 3582(E) (official) | High |
| 4 | Oct–Nov 2026 changes | **ESI:** S.O. 6339(E) (ceiling), S.O. 6338(E) (exempted employee), and the ESI (General) Regulations 2026 (monthly return Form 2 within 15 days; pay within 15 days) — all made 20 Nov and in force 21 Nov 2026. **EPF:** EPFO circular of 13 Oct 2026 moves the September 2026 ECR and payment due date to 31 Oct 2026 (secondary reports only). The 240th CBT meeting (19 Nov 2026) approved SWP, a 10% minimum balance and EDLI exemption relief; there is **no contribution or rate change**. | gazettes, PIB (official); 13 Oct circular secondary | High, except the 13 Oct circular (medium) |

---

## 0. What is new compared with the repository's evidence (to 1 Oct 2026)

1. **ESI ceiling re-notified under the Code: S.O. 6339(E), 20 Nov 2026, in force 21 Nov 2026.**
   ₹21,000, or ₹25,000 for persons with disability. ESI v1 currently cites only esic.gov.in web pages.
2. **ESI "exempted employee" notified: S.O. 6338(E), 20 Nov 2026, in force 21 Nov 2026.**
   It adopts rule 52 of the ESI (Central) Rules 1950, which is ₹176 average daily wage.
3. **ESI (General) Regulations 2026: No. N-12011/1/2026-P&D, 20 Nov 2026, Gazette Part III-4 No. 690 (21 Nov 2026).**
   They supersede the 1950 Regulations. Reg 5 sets the contribution and benefit periods; reg 16 the
   monthly return; reg 19 payment within 15 days.
4. **ESI rates and rounding are now in the Social Security (Central) Rules 2026, r.19 (G.S.R. 344(E), 8 May 2026).**
   These rules are official text for the `round = ceil` parameter that ESI v1 marks "NOT CONFIRMED".
5. **The ESI base is Code wages from 21 Nov 2025, not gross.** Several official sources confirm this:
   the MoLE FAQs, an ESIC HQ letter and an ESIC SRO circular with a worked table.
6. **Gap: continuation to the end of the contribution period.** No express text has existed since
   21 Nov 2026 (see §2d).
7. **EPF:** no new notification on rates, admin charges or the EDLI ceiling since 1 Oct 2026.
   - The September 2026 due date was extended to 31 Oct 2026 (EPFO circular 13 Oct 2026, seen only
     in secondary reports).
   - The 240th CBT made no contribution change.

---

## 1. "Wages" — section 2(88), Code on Social Security, 2020

**Source:** India Code text "as on 21 Nov 2025", `aA2020-36.pdf`, SHA-256 `53ad67f7…46fd7967`. It is
reproduced identically in the ESIC circulars of 10 and 13 Dec 2025. Sections 1–14 and 17–141 (which
include s.2 and Chapters III and IV) came into force on 21 Nov 2025 by S.O. 5319(E) of 21 Nov 2025.

Verbatim:

> (88) "wages" means all remuneration, whether by way of salaries, allowances or otherwise, expressed
> in terms of money or capable of being so expressed which would, if the terms of employment, express or
> implied, were fulfilled, be payable to a person employed in respect of his employment or of work done in
> such employment, and includes,— (a) basic pay; (b) dearness allowance; and (c) retaining allowance, if any,
> but does not include— (a) any bonus payable under any law for the time being in force, which does not form
> part of the remuneration payable under the terms of employment; (b) the value of any house-accommodation,
> or of the supply of light, water, medical attendance or other amenity or of any service excluded from the
> computation of wages by a general or special order of the appropriate Government; (c) any contribution paid
> by the employer to any pension or provident fund, and the interest which may have accrued thereon; (d) any
> conveyance allowance or the value of any travelling concession; (e) any sum paid to the employed person to
> defray special expenses entailed on him by the nature of his employment; (f) house rent allowance;
> (g) remuneration payable under any award or settlement between the parties or order of a court or Tribunal;
> (h) any overtime allowance; (i) any commission payable to the employee; (j) any gratuity payable on the
> termination of employment; (k) any retrenchment compensation or other retirement benefit payable to the
> employee or any ex gratia payment made to him on the termination of employment, under any law for the time
> being in force:
> Provided that for calculating the wages under this clause, if payments made by the employer to the employee
> under sub-clauses (a) to (i) exceeds one-half, or such other per cent. as may be notified by the Central
> Government, of the all remuneration calculated under this clause, the amount which exceeds such one-half, or
> the per cent. so notified, shall be deemed as remuneration and shall be accordingly added in wages under
> this clause:
> Provided further that for the purpose of equal wages to all genders and for the purpose of payment of wages,
> the emoluments specified in sub-clauses (d), (f), (g) and (h) shall be taken for computation of wage.
> Explanation.—Where an employee is given in lieu of the whole or part of the wages payable to him, any
> remuneration in kind by his employer, the value of such remuneration in kind which does not exceed fifteen
> per cent. of the total wages payable to him, shall be deemed to form part of the wages of such employee;

Notes:

- No notification has changed the "one-half" percentage. None was found.
- The **second proviso** covers equal pay and payment of wages, not social-security contributions.
  It does not put HRA, conveyance or overtime into PF/ESI wages.
- **(j) and (k) are outside the 50% pool.** Only payments under (a)–(i) are compared with 50%.

### Component treatment (what payroll needs)

| Component | Statute | Official guidance | Treat as |
|---|---|---|---|
| Basic, DA, retaining allowance | included | — | core wages |
| HRA | excl. (f) | — | excluded → 50% pool |
| Conveyance / travel concession | excl. (d) | — | excluded → 50% pool |
| Overtime | excl. (h) | MoLE FAQ 16 Mar 2026 Q1(a), Q8: OT "forms a part of the 50 percent wage calculation"; the excess over 50% is added back | excluded → 50% pool |
| Commission | excl. (i) | — | excluded → 50% pool |
| Statutory bonus (not part of terms) | excl. (a) | MoLE FAQ 16 Mar 2026 Q1(b): statutory bonus is included in remuneration for the 50% test | excluded → 50% pool |
| Employer PF/pension contribution | excl. (c) | MoLE FAQ 16 Mar 2026 Q1(b)(3): employer PF/pension share falls under clause (c) and counts in the 50% computation (it is circular for PF itself) | excluded → 50% pool (see the open point below) |
| Employer ESI contribution | not listed | MoLE FAQ 16 Mar 2026 Q1(b): "Gratuity, ESI and other retirement benefits are not included" | outside remuneration |
| Value of housing / amenities | excl. (b) | — | excluded → 50% pool |
| Special-expense reimbursement | excl. (e) | MoLE FAQ 30 Dec 2025 Q3: "reimbursement-based payments… shall not be part of the wages" | excluded |
| Gratuity on termination | excl. (j) | outside the pool | excluded, outside the pool |
| Retrenchment / retirement benefit / ex gratia on termination | excl. (k) | outside the pool | excluded, outside the pool |
| Leave encashment | not listed | MoLE FAQ 30 Dec 2025 Q5: "leave encashment is not a part of allowances" | outside the pool (practice: not wages) |
| Performance incentives, ESOPs, "variable part", reimbursements | not listed | MoLE FAQ 30 Dec 2025 Q3; FAQ 16 Mar 2026 Q4: "Annual performance-based incentives do not form a part of 'wages'" | not wages |
| Remuneration in kind (food coupons, ration, mobile recharge — FAQ 16 Mar 2026 Q18) | Explanation | — | wages up to 15% of total wages |
| **Special allowance / "other allowance"** | **not listed in the exclusions** | MoLE FAQ 30 Dec 2025 Q2: "If the payments/allowances other than Basic pay, Dearness allowance and Retaining allowance exceed 50%… of all remuneration, then amount exceeding 50%… shall be added in the 'Wages'". The Q7 illustration, the EPFO FAQ Q26 ("EPF wages (Basic + DA + Retaining Allowance)") and the ESIC SRO Surat table ("Other Allow." tested at 50%) say the same. | **Regulators' position: in the 50% pool.** Literal text: wages. Make it a per-component switch. |

**Special allowance — the decision.** The Code's text supports treating a fixed, universally paid
special allowance as wages:
- it is "remuneration… by way of… allowances";
- it is not in (a)–(k);
- *RPFC v. Vivekananda Vidyamandir* (SC, 28 Feb 2019) held that universally paid special allowances
  are "basic wages" under the old EPF Act;
- AscentHR (Nov 2025, secondary) argues the same under the Codes.

Every official interpretation published since 21 Nov 2025 nonetheless computes wages as Basic + DA + RA
+ (all other pay − 50% of total), with special allowance inside the pool:
- the Ministry FAQs;
- EPFO's ceiling FAQs;
- ESIC SRO Surat's worked table.

Best-practice recommendation:
- Default special allowance to "allowance — 50% pool", following the official guidance.
- Provide a per-component override, "treat as core wages", for clients who want the conservative
  literal reading.
- Record the reasoning on the component.

**50% test — open details** (no official resolution found):
- **What counts as "all remuneration".** The MoLE FAQ (16 Mar 2026) puts employer PF/pension and
  statutory bonus inside and leaves gratuity, ESI and retirement benefits out. ESIC SRO Surat uses
  monthly gross salary (Basic + DA + other allowances), with no employer contributions.
- **The FAQ's own worked example (30 Dec 2025 Q7) is inconsistent.** Total ₹76,000 = basic+DA
  ₹20,000 + allowances ₹40,000 + gratuity/retrenchment ₹16,000. Then 50% = ₹38,000 and excess =
  ₹2,000 (40,000 − 38,000). So the excluded (j)/(k) items count in the denominator but not in the
  pool, while the FAQ also prints "Total allowance paid: ₹56,000".
- **Employer PF inside the pool is circular for PF**, because PF depends on wages. In practice PF is
  capped at the ceiling, so iterating once, or using employer PF on the ceiling, converges.

Practical formula, matching ESIC's own table:

    core      = basic + DA + retaining
    pool      = Σ components in clauses (a)–(i) + "other allowances" (per the switch)
    total     = core + pool          [+ (j)/(k) only if following MoLE FAQ Q7]
    add_back  = max(0, pool − 0.5 × total)
    wages     = core + add_back (+ in-kind up to 15%)

ESIC SRO Surat's worked cases (monthly, ₹). OA = other allowances:

| Basic | DA+RA | OA | Gross | 50% | OA excess | CoSS wages | ESI? | 4% |
|---|---|---|---|---|---|---|---|---|
| 21,500 | 0 | 0 | 21,500 | 10,750 | 0 | 21,500 | No | 0 |
| 16,000 | 2,000 | 8,000 | 26,000 | 13,000 | 0 | 18,000 | **Yes** (not covered under the old Act) | 720 |
| 18,000 | 2,000 | 30,000 | 50,000 | 25,000 | 5,000 | 25,000 | No | 0 |
| 15,000 | 3,000 | 6,000 | 24,000 | 12,000 | 0 | 18,000 | **Yes** | 720 |
| 20,000 | 0 | 20,000 | 40,000 | 20,000 | 0 | 20,000 | **Yes** | 800 |
| 15,000 | 0 | 6,000 | 21,000 | 10,500 | 0 | 15,000 | Yes | 600 (old Act: 840) |

---

## 2. ESI (Chapter IV of the Code)

### Legal timeline

- **21 Nov 2025** — Code in force (S.O. 5319(E)).
  - The ESI Act's rules and regulations "remain in force, to the extent they are not inconsistent with
    the provisions of this Code for a period of one year" (s.164(2)(b)), i.e. to 20 Nov 2026.
  - From this date "wages" is s.2(88) (MoLE FAQ 16 Mar 2026 Q12: "With effect from 21.11.2025, the
    definition of wages under the CoSS, 2020 shall apply. At present, Rs 21,000 per month wages notified
    for ESI coverage will be applicable.").
- **8 May 2026** — Social Security (Central) Rules 2026 (G.S.R. 344(E)) in force on publication.
  - They supersede, among others, the **ESI (Central) Rules 1950**.
  - r.19 sets the rates.
- **20 Nov 2026 (made), 21 Nov 2026 (in force):**
  - S.O. 6339(E) (ceiling), which supersedes rule 50 of the 1950 Rules "in so far as they relate to
    rule 50".
  - S.O. 6338(E) (exempted employee = rule 52 of the 1950 Rules).
  - ESI (General) Regulations 2026, superseding the 1950 Regulations.
- **Drafting oddity:** S.O. 6339(E) and 6338(E) refer to rules 50 and 52 of the 1950 Rules, which
  G.S.R. 344(E) had already superseded on 8 May 2026. No legal conclusion is drawn here. The
  practical values are unaffected: ₹21,000 / ₹25,000 and ₹176.

### (a) Coverage ceiling and what it is tested against

- **S.O. 6339(E)**, verbatim:

  > "…in exercise of powers conferred by clause (89) read with first proviso to clause (26) of section 2
  > of the Code… and in supersession of the Employees' State Insurance (Central) Rules, 1950, in so far as
  > they relate to rule 50… the Central Government hereby specifies Rupees twenty-one thousand per month as
  > the wage ceiling for the purposes of becoming a member under Chapter IV of the Code: Provided that the
  > wage ceiling… in respect of a person with disability under the Rights of Persons with Disabilities Act,
  > 2016… and the National Trust… Act, 1999, shall be twenty-five thousand rupees per month. 2. This
  > notification shall come into force on the 21st day of November, 2026."

  F. No. S-38025/38/2026-SS-I; signed by Ashutosh A.T. Pednekar, Jt. Secy.

- **The test is on Code wages.** s.2(26), first proviso: for Chapter IV, "employee" means an employee
  "drawing **wages** less than or equal to the wage ceiling". "Wages" is the s.2(88) definition, and
  s.2(89) defines the ceiling "for the purposes of becoming a member under Chapter III and Chapter IV".
  Regulators read it the same way:
  - the ESIC HQ letter of 11 Dec 2025: "A new wages definition u/s 2(88) has been defined for purpose
    under the Code including ESIC… a large no. of exempted employees… is likely to be brought back/covered
    under ESIC coverage with this new wage definition… ensure employer make compliance accordingly by
    covering all the employees as per the new wage definition";
  - the ESIC SRO Surat table above;
  - MoLE FAQ Q12.
- **Effect:** employees with gross above ₹21,000 but Code wages ≤ ₹21,000 are now coverable.
- s.2(26) second proviso: employees above the ceiling still count towards the 10-employee threshold.

### (b) Contribution base and rates

- **SS (Central) Rules 2026, r.19(1):**

  > "(a) employer's contribution, a sum (rounded to the next higher rupee) equal to three and one-fourth
  > per cent. of the wages payable to an employee; and (b) employee's contribution, a sum (rounded to the
  > next higher rupee) equal to three-fourth per cent. of the wages payable to an employee."

- r.2(2): undefined words take the Code's meaning, so "wages" is s.2(88).
- No separate ESI wage definition exists in the Code, the Rules or the 2026 Regulations.
- MoLE FAQ 30 Dec 2025 Q6: "This single definition of wages applies across all four Labour Codes. The
  same definition applies uniformly for statutory calculations."
- The ESIC SRO table charges 4% on CoSS wages, not gross.
- **Practical consequence:** HRA, conveyance, OT and commission no longer attract ESI unless the
  (a)–(i) pool exceeds 50% of remuneration. Under the old ESI Act s.2(22) they did.
- r.19(2)/(3): for a person with disability the employer share is not payable for up to 3 years from
  the start of the contribution period (reimbursed by the Central Government). This was old r.51-A.
- **Stale pages:** ESIC's own web pages (`/contribution`, `/coverage`, `/wages`, last reviewed
  4 Apr 2025) still describe the ESI Act s.2(22) regime. `/wages` lists "Personnel/Special allowance"
  as wages under the old Act. They are not current law.

### (c) ESIC / Ministry guidance after 21 Nov 2025

| Date | Issuer | Ref | Gist | Status |
|---|---|---|---|---|
| 10 Dec 2025 | ESIC Big Employer Cell, Marol (Mumbai) | 35/BEC/MISC-FILE/23-24/CoSS2020 | Reproduces s.2(88); "coverage of employees under ESI Scheme is expected to extend to many excluded employees" | official doc, secondary host (unitedconsultancy.com) |
| 11 Dec 2025 | ESIC HQ, Revenue (approved by DG) | P-11/12/MinistryMoL&E/2024-RevII | Field units to run awareness and ensure coverage "as per the new wage definition"; target units where EPFO headcount ≫ ESIC | official doc, secondary host |
| 13 Dec 2025 | ESIC SRO Surat | 39/Surat/SPREE2025/2025/IC-2 | Reproduces s.2(88); worked table: coverage and contribution on CoSS wages | **official (srosurat.esic.gov.in)** |
| 18 Dec 2025 | ESIC (reported) | — | "communications were intended to create awareness"; old framework until Rules notified | **secondary only (oboxhr), unverified**; overtaken by the 2026 Rules and Regulations |
| 30 Dec 2025 | MoLE | FAQs on Labour Codes | Q2–Q7 wages and 50%; Q17 ESI: "The definition of wage has come into force… w.e.f. 21st Nov, 2025" | official (disclaimer: the Code prevails) |
| 16 Mar 2026 | MoLE | Additional FAQs | Q12 ESI ceiling ₹21,000 on CoSS wages; Q1/Q8 OT; Q4 incentives; Q18 in-kind | official |

### (d) Contribution period, continuation, rounding, ₹176

- **Contribution and benefit periods.** ESI (General) Regulations 2026, reg 5(1):

  | Contribution period | Benefit period |
  |---|---|
  | 1 Apr – 30 Sep | 1 Jan – 30 Jun following |
  | 1 Oct – 31 Mar | 1 Jul – 31 Dec |

  Proviso: for a first-time employee, the first contribution period starts on the date of employment
  and the benefit period starts 9 months later. (Matches the app.)
- **Continuation after crossing the ceiling — NOT FOUND in current text.**
  - The old ESI (Central) Rules 1950 r.50, first proviso, said: "an employee whose wages (excluding
    remuneration for overtime work) exceed [the limit] at any time after and not before the beginning
    of the contribution period, shall continue to be an employee until the end of that period".
  - S.O. 6339(E) supersedes rule 50 and contains no such proviso.
  - Searches of the Code, the SS (Central) Rules 2026 and the ESI (General) Regulations 2026 found no
    equivalent ("beginning of the contribution", "continue to be an employee", "end of the
    contribution period").
  - It applied to 20 Nov 2026 at the latest (s.164(2)(b)).
  - From 21 Nov 2026 continuation is **unregulated in the published text**. The ESIC portal will
    probably keep its existing behaviour, but no ESIC instruction was found.
  - One commentator (Lexcomply) also flags that the Regulations have no transition rule for the
    period that began 1 Oct 2026.
  - **Recommendation:** keep the app's continuation behaviour as a *practice* setting with a visible
    notice ("no notified basis since 21 Nov 2026"). Don't present it as verified. Note also that
    overtime now feeds the 50% pool, so an OT-heavy month can push Code wages above ₹21,000. The old
    proviso excluded OT from this test.
- **Rounding:** next higher rupee for each share (r.19(1)). This confirms the app's `round = ceil`.
- **₹176 exemption:**
  - S.O. 6338(E): "the exempted employee means an employee whose wages shall be the same as specified
    in rule 52 of the Employees' State Insurance (Central) Rules, 1950", in force 21 Nov 2026.
  - Rule 52 sets the average daily wage at ₹176. ESIC's contribution page says: "Employees in receipt
    of a daily average wage upto Rs.176/- are exempted from payment of contribution. Employers will
    however contribute their own share". The amendment from ₹137 to ₹176 is G.S.R. 638(E)
    (Simpliance, secondary).
  - Code s.2(31) and s.31(2): no employee-share deduction for an exempted employee.
  - Average daily wage for a wage period (SS(C) Rules r.2(1)(h)): monthly-rated = full-month wages ÷ 26,
    so the threshold is ₹4,576 a month. Fortnightly ÷ 13, weekly ÷ 6, daily ÷ 1; other bases = wages
    earned ÷ days worked.
- **Returns and payment** (Regulations 16 and 19):
  - Monthly return in Form 2 on the portal within 15 days from month-end.
  - All monthly returns for a contribution period within 45 days of its end.
  - Contributions paid within 15 days of the last day of the calendar month in which they fall due.
  - Interest is "as notified under section 127"; damages 1% per month of delay, capped at the
    contribution (reg 22).

### (e) 2026 changes to the ₹21,000 ceiling or the rates

- No change. ₹21,000 (₹25,000 PwD) is re-notified unchanged by S.O. 6339(E).
- The Ministry discussed ₹30,000 at a meeting on 4 Aug 2026 (newsbytes, secondary). Nothing was
  notified.
- Rates are unchanged at 3.25% / 0.75% (r.19).

---

## 3. EPF (Chapter III) — position today

The repository already holds the scheme texts: EPF Scheme 2026 G.S.R. 525(E), EDLI 526(E), EPS 527(E),
S.O. 3580/3581/3582(E), S.O. 2702(E) and S.O. 5109(E). What follows is the answer, plus anything not in
the repo.

- **Ceiling.** ₹25,000/month from 17 Sep 2026 (S.O. 5109(E), clause (89), "for the purposes of
  Chapter III"). This is confirmed.
  - EPFO FAQ Q5: it applies to EPF, EPS and EDLI.
  - EDLI Scheme 2026 para 5(1) charges EDLI on "wages as defined in clause (88)… subject to the wage
    ceiling specified in clause (89)", so the **EDLI ceiling is ₹25,000**. EPF v2's `edli_wage_ceiling`
    of 15,000 is wrong. The EPFO FAQ Q13 table shows EDLI ₹125 at ₹25,000.
- **Rates.**
  - Employer 12%, employee 12% (EPF Scheme para 18(2); S.O. 3582(E), deemed from 21 Nov 2025).
  - Employer share = EPS 8.33% of wages up to the ceiling (EPS para 4(1); S.O. 3580(E) says
    8⅓% — both give ₹2,083 at ₹25,000) + EPF 3.67%, which is the balance.
  - If the employee is not an EPS member, the whole 12% goes to EPF. Not an EPS member means wages
    above the ceiling on joining or on 17 Sep 2026 (FAQ footnote), or age 58+.
  - EDLI 0.5% (S.O. 3581(E)) on wages up to ₹25,000.
  - **Admin 0.5%**, minimum ₹500/month for an establishment with ≥1 contributing member, ₹75 for one
    with none (EPFO FAQ Q13, 24 Sep 2026). EPF Scheme 2026 para 29(1) leaves the percentage to a
    notification, and **none under the 2026 Scheme was found as of 28 Nov 2026**. The pre-Code
    notification continues through s.164(2)(a) "to the extent… not contrary".
  - EDLI admin charges: none found under the 2026 EDLI Scheme (pre-Code practice was nil from 2017;
    not re-checked).
  - Rounding: nearest rupee, 50 paise up (EPF 18(5), EPS 4(3), EDLI 5(3)).
- **PF wages = Code wages.**
  - EPFO FAQ Q25: "The wage ceiling is determined with reference to wages as defined under section
    2(88) of the Code on Social Security, 2020 and not simply the employee's total gross salary."
  - Q24: PF is not on gross.
  - Q26/Q27 call "EPF wages (Basic + DA + Retaining Allowance)" the test value. Both examples sit at
    exactly 50% of gross, so no add-back arises.
  - The 50% add-back applies through the single definition (MoLE FAQ Q6). EPFO has not issued a
    PF-specific circular on the mechanics; none was found.
  - The add-back only changes contributions where Basic+DA+RA is below ₹25,000, because contributions
    are capped. It also changes **eligibility**: an "excluded employee" is one whose wage on joining
    exceeds the ceiling (EPF Scheme para 2(f)(i)).
  - Contributions use "wages actually drawn or payable during the month" (para 18(4)), i.e. earned
    Code wages after loss of pay.
- **Capped by default.**
  - EPF Scheme 2026 para 18(3) proviso: "where the monthly wage of such a member exceeds the wage
    ceiling, the employer and employee's contribution shall be limited to the contribution payable on
    the wage ceiling", subject to para 9(4), where employer and employee may jointly opt to contribute
    on wages above the ceiling.
  - Para 19: the employee may make voluntary contributions above the ceiling; the employer "shall be
    under no obligation to match"; additional admin charges apply on those wages.
  - EPS on wages above the ceiling only for cases permitted under EPS 1995 (higher-wage option)
    (para 18(3), second proviso).
  - The Ministry (X post, Dec 2025, reported by Outlook Money, Republic and Zee — secondary) said: "PF
    deductions remain based on the wage ceiling… contributions beyond this limit are voluntary, not
    mandatory."
- **10% rate.**
  - Code s.16(1)(a) sets 10%. The first proviso allows a notified 12%.
  - S.O. 3582(E) (1 Jul 2026, deemed from 21 Nov 2025, superseding S.O. 320(E) of 1997) specifies 12%
    for every establishment except:
    - (i) any establishment with an IBC resolution or repayment plan;
    - (ii) jute, beedi, brick, coir (other than spinning) and guar gum.
  - Those remain at 10%.
  - The old EPF Act's other 10% classes (fewer than 20 employees, sick or loss-making establishments)
    are **not** in the Code's exception list.
- **September 2026.** The EPFO FAQ prorates by days (1–16 Sep at ₹15,000, 17–30 Sep at ₹25,000).
  This is already in the repo as an open notice. No EPFO ECR technical instruction was found after
  25 Sep 2026.
  - The EPFO circular of 13 Oct 2026, ref. Compliance/AnnAcPlan/2022-23/RationalizationofECR-Part(1)/
    e-704368, signed by P. B. Verma, ACC (Compliance), is reported by corplawupdates.in, masllp.com,
    caclubindia and Deccan Herald (all secondary).
  - It extends the **September 2026** ECR and payment due date from 15 Oct to **31 Oct 2026**, for
    A/c 1, 2, 10, 21 and 22, and is described as one-time. October 2026 remained due 15 Nov 2026.
  - The official PDF was not found on epfo.gov.in. Its circulars page lists only 2 items for 2026, and
    guessed CDN paths return 403.

---

## 4. Other changes, Oct–Nov 2026

| Date | What | Effect on payroll | Source |
|---|---|---|---|
| 13 Oct 2026 | EPFO: Sept 2026 ECR + payment due date → 31 Oct 2026 | Due-date only (damages/interest relief) | secondary (several) |
| 12 Nov 2026 | EPFO reminder: Oct 2026 ECR by 15 Nov | none | secondary (Angel One) |
| 19 Nov 2026 | 240th CBT: SWP; minimum balance 25%→10%; final-withdrawal wait 12→2 months; EDLI 2026 amendment for legacy/expired exemptions (6-month renewal window); AIF investment | **No contribution, rate, ceiling or admin change.** Scheme amendments still to be notified. | PIB PRID 2338667, 19 Nov 2026 (official) |
| 20/21 Nov 2026 | S.O. 6339(E) ESI ceiling ₹21,000 / ₹25,000 PwD | Re-bases the rule; same values | gazette (official) |
| 20/21 Nov 2026 | S.O. 6338(E) ESI exempted employee (r.52, ₹176) | Same value; new legal basis | gazette (official) |
| 20/21 Nov 2026 | ESI (General) Regulations 2026 | Contribution periods unchanged; monthly return Form 2 within 15 days; payment within 15 days; damages 1%/month; **no continuation proviso** | gazette (official) |

Not found (searched): any notification changing EPF, EPS or EDLI rates; an EPF administrative-charge
notification under the 2026 Scheme; an EPFO circular on applying the 50% rule to PF; an ESIC HQ
circular after 21 Nov 2026 on continuation or transition; any change to the 50% ("one-half")
percentage.

---

## 5. Implications for the PeopleOS pack (suggestions only; nothing edited)

- **ESI.** Publish a new version, effective **2026-11-21**:
  - Source: Code s.2(26)/(88)/(89); SS(C) Rules 2026 r.19; S.O. 6339(E); S.O. 6338(E); ESI (General)
    Regulations 2026 reg 5.
  - Parameters: `employee_rate 0.0075`, `employer_rate 0.0325`, `round ceil` (now notified, r.19),
    `wage_ceiling 21000`, a new `pwd_wage_ceiling 25000`, a new `exempt_avg_daily_wage 176` with
    divisor 26/13/6/1, `contribution_periods [[4,9],[10,3]]`, and a new
    `wage_base = code_2_88_with_50pct_addback`.
  - Mark continuation-to-period-end as **NOT NOTIFIED since 21 Nov 2026**.
  - Separately, **the wage base changed on 21 Nov 2025.** Any ESI computed on gross from 21 Nov 2025
    is on the wrong base: arrears or refunds may arise. Under reg 28, a refund of excess contributions
    must be claimed before the corresponding benefit period starts.
- **EPF v2.**
  - `edli_wage_ceiling` should be 25,000 (EDLI para 5(1) + S.O. 5109(E)).
  - `admin_minimum` 500, with 75 when there are no contributing members (EPFO FAQ only, not notified).
  - Also needed: a PF wage base on Code wages, the default cap, the opt-in for higher wages, and the
    10% class flag for IBC-plan establishments and jute/beedi/brick/coir/guar gum.
- **Wages engine.** One shared s.2(88) calculator, used by PF, ESI, gratuity and bonus, with:
  - component classes: core / pool clause (a)–(i) / outside-pool (j)(k) / not-wages (incentive, ESOP,
    reimbursement, leave encashment) / in-kind;
  - a per-component switch for special allowance;
  - a choice of "total remuneration" basis (ESIC table = gross; MoLE FAQ = + employer PF and statutory
    bonus).

---

## 6. Sources

Each entry gives the publisher, date, whether it is official, and the SHA-256 where downloaded
(first 8…last 8 hex).

### Official — statute, rules, notifications

1. The Code on Social Security, 2020 (as on 21 Nov 2025).
   - Legislative Dept / India Code. Official.
   - https://www.indiacode.nic.in/bitstream/123456789/16823/1/aA2020-36.pdf — `53ad67f7…46fd7967`
   - Provisions used: s.2(26), (31), (88), (89); s.16; ss.28–31; s.164.
2. S.O. 5319(E), 21 Nov 2025 (commencement).
   - MoLE, copy on ESIC. Official.
   - https://esic.gov.in/attachments/actfile/MINISTRY_OF_LABOUR_AND_EMPLOYMENT_NOTIFICATION_1787043012.pdf — `014ba41e…2bce45c5`
3. Social Security (Central) Rules, 2026, G.S.R. 344(E), 8 May 2026 (CG-DL-E-08052026-272366).
   - MoLE. Official.
   - https://egazette.gov.in/WriteReadData/2026/272366.pdf — `3b8cd59a…0833bcf0`
   - Rules used: r.1 (in force on publication), r.2(1)(g)(h)(q)(zf), r.2(2), r.19; supersedes the ESI
     (Central) Rules 1950.
4. S.O. 6339(E), 20 Nov 2026, in force 21 Nov 2026 (CG-DL-E-21112026-278112): ESI wage ceiling.
   - MoLE. Official.
   - https://egazette.gov.in/WriteReadData/2026/278112.pdf — `25a2a724…f6ae66cf`
5. S.O. 6338(E), 20 Nov 2026, in force 21 Nov 2026 (CG-DL-E-21112026-278111): ESI exempted employee.
   - MoLE. Official.
   - https://egazette.gov.in/WriteReadData/2026/278111.pdf — `d1782a58…c1d2d86f`
6. ESI (General) Regulations, 2026, No. N-12011/1/2026-P&D, 20 Nov 2026, Gazette Part III-4 No. 690,
   21 Nov 2026 (CG-DL-E-21112026-278125).
   - ESIC. Official.
   - https://egazette.gov.in/WriteReadData/2026/278125.pdf — `1478303a…01ad998a`
   - Regulations used: reg 2, 5, 16, 19, 21, 22, 26–28.
7. EPF Scheme 2026 (G.S.R. 525(E)), EDLI Scheme 2026 (526(E)), EPS 2026 (527(E)), S.O. 3580/3581/3582(E)
   of 1 Jul 2026, S.O. 5109(E) of 17 Sep 2026.
   - MoLE. Official.
   - Already in the repo: `database/data/compliance/evidence/epf/` (hashes in its README).
   - Re-read here: EPF paras 2(f), 9(4), 18(2)–(5), 19, 29; EDLI para 5(1); S.O. 3582(E).

### Official — explanatory guidance

8. MoLE, "FAQs on Labour Codes", 30 Dec 2025. Official, with a disclaimer that the Code prevails.
   - https://www.labour.gov.in/static/uploads/2026/01/de4758d5bfeffc456d7de97a801891b0.pdf — `cadd78f9…13cdec5c`
   - Re-issued with the disclaimer (modified 10 Feb 2026): https://www.labour.gov.in/static/uploads/2026/01/9fb60321f0028fc2fe08d3b3d8626dd7.pdf — `c7ac8b5f…fb14b584`
9. MoLE, "Additional FAQs on Labour Codes (As on 16.03.2026)". Official.
   - https://www.labour.gov.in/static/uploads/2026/03/a4ccf4c6d97c4f1f36a6d83f8c64213d.pdf — `d55818a3…cf4ee2ed`
10. ESIC SRO Surat circular No. 39/Surat/SPREE2025/2025/IC-2, 13 Dec 2025, "Change in ESI compliance
    subsequent to change in definition of term 'Wages'…". Official (regional office).
    - https://srosurat.esic.gov.in/attachments/circularfile/Change_in_ESI_compliance_subsequent_to_change_in_definition_of_term_ldquo_Wages_rdquo_after_implementation_of_the_Code_on_Social_Security_rsquo_2020_1765632604.pdf — `75a821ef…0f5ab5c4`
11. ESIC HQ letter No. P-11/12/MinistryMoL&E/2024-RevII, 11 Dec 2025, "New wage definition u/s 2(88)…".
    - Official document, **secondary host** (not found on esic.gov.in).
    - https://unitedconsultancy.com/wp-content/uploads/2025/12/ESI-Circular-11122025.pdf
12. ESIC Big Employer Cell, Marol, letter 35/BEC/MISC-FILE/23-24/CoSS2020, 10 Dec 2025.
    - Official document, **secondary host**.
    - https://unitedconsultancy.com/wp-content/uploads/2025/12/ESIWageSS.pdf
13. ESIC web pages, all last reviewed 4 Apr 2025, so they describe the pre-Code regime. Official.
    - https://esic.gov.in/contribution (₹176, rates, periods)
    - https://esic.gov.in/coverage (₹21,000 / ₹25,000)
    - https://esic.gov.in/wages (old ESI Act s.2(22) list)
    - https://esic.gov.in/esi-acts (Code, Rules and S.O. 5319(E) posted 18 Aug 2026)
14. EPFO "Wage Ceiling FAQs", 24 Sep 2026. Official, explanatory.
    - https://pmvbry-cdn.epfindia.gov.in/wp-content/uploads/2026/09/EPFO_Wage_Ceiling_FAQs.pdf (copy in the repo)
    - Questions used: Q5, Q13, Q14, Q24–Q27.
15. EPFO home page "What's New" and the circulars listing, checked 28 Nov 2026. Official.
    - https://www.epfo.gov.in/ and https://www.epfo.gov.in/circulars/
    - Nothing on wages, ceiling or ECR after 28 Sep 2026.
16. PIB, "Dr. Mansukh Mandaviya chairs 240th meeting of CBT, EPF", 19 Nov 2026, 6:28 PM. Official.
    - https://www.pib.gov.in/PressReleasePage.aspx?PRID=2338667

### Secondary (corroboration only)

17. SCC Online blog, 23 Nov 2026 — ESI ceiling notification.
    - https://www.scconline.com/blog/post/2026/11/23/esi-wage-ceiling-social-security-code-2026/
18. StudyCafe — S.O. 6339(E).
    - https://studycafe.in/labour-and-employment-ministry-sets-monthly-wage-ceiling-to-avail-esi-membership-under-chapter-iv-427880.html
19. United Consultancy — S.O. 6338/6339(E), with a copy of both gazettes.
    - https://unitedconsultancy.com/esi-wage-ceiling-and-exempted-employee-notifications-effective-21-november-2026/
20. SGCMS — ESI (General) Regulations 2026.
    - https://www.sgcms.com/regulatory-updates/esic-general-regulations-2026-the-1950-regulations-are-replaced-what-employers-must-do-now/
21. Business Standard, 24 Nov 2026 — ESIC regulations in force 21 Nov.
    - https://www.business-standard.com/amp/finance/personal-finance/esic-benefits-simplified-check-new-claim-rules-and-payment-deadlines-126112400391_1.html
22. corplawupdates.in — EPFO circular 13 Oct 2026.
    - https://www.corplawupdates.in/updates/epfo-september-2026-ecr-deadline-extended-31-october-2026
    - Also masllp.com, caclubindia and Deccan Herald on the same circular.
23. payrolltool.in — one September ECR with a two-period computation.
    - https://www.payrolltool.in/blog/epf-wage-ceiling-25000
24. Outlook Money / Republic / Zee News, Dec 2025 — Ministry X post that PF stays on the ceiling and
    higher contributions are voluntary.
    - https://www.outlookmoney.com/retirement/plan/financial-planning/retirementplanfinancial-planningwill-your-take-home-salary-reduce-under-the-new-labour-codes-labour-ministry-issues-clarification
25. AscentHR, Nov 2025 — "Special Allowance as Part of 'Wages' Under the New Labour Codes" (argues it
    is wages).
    - https://ascent-hr.com/wp-content/uploads/2025/12/11-AHR-Labour-Codes-Special-Allowance-as-Part-of-Wages-Under-the-New-Labour-Codes.pdf
26. *RPFC (II) West Bengal v. Vivekananda Vidyamandir*, Supreme Court, 28 Feb 2019 (case law under
    the old EPF Act).
    - https://indiankanoon.org/doc/126246109/
27. OBOX HR — the reported ESIC 18 Dec 2025 "awareness" clarification. **Unverified.**
    - https://oboxhr.com/dashboard/public/blogs/esics-new-wage-definition-is-here-but-should-employers-change-their-payroll-today
28. Simpliance — G.S.R. 638(E) amending rule 52 from ₹137 to ₹176.
    - https://simpliance.in/India/LEI/govt_notification/Central/average-wage-limit-increased-for-certain-cases-under-exemption-from-payment-of-employee-s-contribution-545
29. newsbytes — ESIC ₹30,000 proposal discussed 4 Aug 2026.
    - https://www.newsbytesapp.com/news/business/centre-considers-raising-esic-wage-cap-from-rs21000-to-rs30000/tldr
30. Lexcomply — no transition rule in the 2026 ESI Regulations for the period from 1 Oct 2026.
    - https://lexcomply.com/feeds/esic-applicability-contribution-rates
