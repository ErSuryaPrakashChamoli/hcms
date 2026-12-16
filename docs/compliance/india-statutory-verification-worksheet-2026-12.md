# India statutory verification worksheet (M14), December 2026

For: the second platform administrator who verifies India rule versions, and the owner who assigns the work.

Payroll in production refuses to finalise a month that uses an unverified rule version
(`payroll.enforce_verified_rules`, on by default). This worksheet lists every version payroll would use for a month
run today (16 Dec 2026), plus the two earlier versions still used for September 2026 and tax year 2025-26. For each,
it gives the evidence state and what the verifier must check and attach. The research behind it is in
[docs/compliance-research/2026-12-16-closure/](../compliance-research/2026-12-16-closure/README.md); the general
procedure is in [india-statutory-rule-verification.md](india-statutory-rule-verification.md).

## 1. Before you start

1. **Resolve the seven open notices** (Compliance → Regulatory notices → Resolve). A notice blocks verification of the
   versions it names. Any platform administrator can resolve one; a note is required.

   | Notice | Resolve with |
   |---|---|
   | EPF wage ceiling raised to ₹25,000 (S.O. 5109(E)) — EPF v1 | EPF v4 |
   | September 2026 intra-month treatment not established — EPF v1, v2 | EPF v4 |
   | EPF v2: EDLI ceiling and minimum admin charge … — EPF v2 | EPF v4 |
   | EPF v3: September 2026 intra-month treatment still not established — EPF v3 | EPF v4 |
   | Salary TDS for 2026-27 is governed by the Income-tax Act, 2025 … — TDS v2 | TDS v5 |
   | TDS v3: new-regime rates and 2025-Act deduction references … — TDS v3 | TDS v5 |
   | TDS v4: deduction sections still labelled under the Income-tax Act, 1961 — TDS v4 | TDS v5 |

   Suggested notes are in the research note, §4. Resolving a notice verifies nothing.
2. **Who may verify.** You must be a platform administrator, and not the person who submitted the version's evidence.
   Pack evidence has no submitter, so any administrator may verify it. You cannot rely only on documents you uploaded
   yourself.
3. **What blocks the Verify button.** The version must be in REVIEW, with at least one stored evidence document, no
   parameter "not confirmed" or "not traced", and no open notice. A parameter marked "not applicable" needs a
   justification.
4. **For each version:**
   - open it (Compliance → Compliance rules, by law, then Open sheet);
   - read the official source yourself and compare every figure in "Figures in this version";
   - then Verify, with notes saying what you compared.

   If a figure is wrong, Reject it with the reason; a corrected version is then published in the pack.

Evidence states below are as the rule pack sets them. Evidence submitted on screen in an environment may differ. Check
the sheet's Evidence and Verification trail.

## 2. Central rules

| # | Version | Used for | Evidence state | What you check and attach | Open |
|---|---|---|---|---|---|
| C1 | **EPF v4** (17 Sep 2026; corrects v3) | Every PF month from September 2026 | REVIEW. All 13 parameters mapped; 9 official documents attached (S.O. 5109(E), the EPFO circular and FAQs, the EPF, EPS and EDLI Schemes 2026, S.O. 3580(E)–3582(E)). | Ceiling ₹25,000 (S.O. 5109(E)); 12% (EPF Scheme para 18(2), S.O. 3582(E)); EPS 8.33% (EPS para 4(1)); EDLI 0.5% on wages up to ₹25,000 (EDLI para 5(1), S.O. 3581(E)); rounding to the rupee (para 18(5), EDLI para 5(3)); `change_within_month: split_by_days` against FAQ Q7–Q9 (decision D64). | Four notes in the evidence for you to accept or reject: (a) S.O. 3580(E) says 8⅓%, the Scheme 8.33%; (b) the 0.5% admin rate and the ₹500 / ₹75 minimum rest on S.O. 2011(E) of 2018, not retrieved, and on EPFO's FAQ; (c) the 10% rate for the classes in S.O. 3582(E) para 2 is not modelled; (d) EDLI in a split month follows the Scheme ceiling, while FAQ Q7 scenario B charges EDLI on ₹20,000. Resolve the four EPF notices first. |
| C2 | **EPF v1** (2014) | 1–16 Sep 2026 in a split September, and any month before it | DRAFT (no evidence block; its notes say no official source confirmed the ceiling, EPS, EDLI or admin figures). | Needed only if September 2026, or an earlier month, is calculated again in production: submit evidence (S.O. 2702(E) of 29 May 2026 for ₹15,000; the Scheme texts above), then verify. | Two notices name v1; both are resolved with EPF v4. |
| C3 | **TDS v5** (1 Apr 2026; corrects v4) | Salary TDS for tax year 2026-27; the labels on Declare investments, declarations, Form No. 124, payslips and the website calculator | REVIEW. All 9 parameters mapped; 4 documents attached (ITA25 as amended, Finance Act 2026, Income-tax Rules 2026, ITD transition FAQs). | Slabs: s.202(1) and FA26 Part III Para A (I)–(III). Standard deduction: s.19(1) Sl. 2. Rebate and marginal relief: s.156. Surcharge and its marginal relief: FA26 Part III Para F. Cess: s.3(16). Limits: ss.123, 124, 126, 153. Home-loan interest ₹2,00,000: s.22(2)(a), (5); set-off ₹2,00,000: s.109(1)(b). Section labels: FAQ Q6.24, Rules r.204, r.205, Form No. 130. | Two interpretations noted in the evidence (baseline audit income-tax.md §4 items 1–2): how the s.202(1) rates apply to salary TDS, and the 25% surcharge cap for s.202 income. Accept them or ask for qualified tax advice. No CBDT salary-TDS circular for 2026-27 was found. Agniveer (s.125(2)) is not modelled. Resolve the three TDS notices first. |
| C4 | TDS v1 (FY 2025-26) | Back-dated runs and declarations for 2025-26 only | DRAFT | Only if 2025-26 is recalculated: FA 2025 and the 1961 Act text (baseline audit §4 item 8). | — |
| C5 | **ESI v2** (1 Jul 2019; corrects v1) | Every ESI month | DRAFT in the pack (no evidence block). | Submit and attach: SS (Central) Rules 2026 r.19 (0.75% / 3.25%, rounding up, disability relief) and r.2(1)(h) (÷26); S.O. 6339(E) and 6338(E) of 20 Nov 2026 (₹25,000 for persons with disability, ₹176); ESI (General) Regulations 2026 reg 5 (contribution periods); ESIC coverage page (₹21,000). | — |
| C6 | **GRATUITY v3** (8 May 2026) | Gratuity provision and exits from 8 May 2026 | REVIEW, but blocked: `ceiling` is NOT CONFIRMED. | ₹20 lakh needs a notification under s.53(3) of the Code; none was found. The 2018 notification is saved by s.164(2)(a). Accept the saving with a corrected mapping, or keep it in review. Attach the SS (Central) Rules 2026 (r.33). | Ceiling. |
| C7 | GRATUITY v4 (21 Nov 2025 to 7 May 2026) | Exits in that window | DRAFT (no evidence block) | Code on Social Security ss.53–58, IR Code s.2(o)(c), S.O. 5319(E) and 5320(E). | Ceiling, as C6. |
| C8 | **BONUS v2** (21 Nov 2025) | Statutory bonus (Code on Wages) | REVIEW, blocked: `eligibility_ceiling` NOT CONFIRMED; no document attached. | ₹21,000 (S.O. 4711(E), Gazette CG-DL-E-25082026-275747) was read only on a mirror. Attach the egazette.gov.in copy and re-map. | Eligibility ceiling; no stored document. |
| C9 | **CODE_WAGES v1** (21 Nov 2025) | PF wages, ESI and gratuity on wages under the Codes | DRAFT (no evidence block) | Code on Social Security s.2(88), Code on Wages s.2(y), S.O. 5319(E); MoLE FAQs of 30 Dec 2025 (Q2, Q4, Q7). | — |

## 3. Professional tax (by state)

The state matters only where a client has an establishment there. Verify those states first.

| # | Version | Evidence state | What you check and attach | Open |
|---|---|---|---|---|
| P1 | **AS v2** (2 Apr 2025; corrects v1) | REVIEW. 3 of 3 mapped; 2 Gazette copies attached. | Slabs: eCF No.169350/124 (Gazette Ex. No.139, 2 Apr 2025). Exemption above 60 with gross income up to ₹5 lakh: FTX.76/2006/2 (Gazette Ex. No.257, 10 Nov 2006). | The income limit is on gross income from every source; payroll reads a year's salary (note in the evidence); PT for someone over it through other income goes in as a statutory override. |
| P2 | WB v2 (1 Oct 2026) | REVIEW, blocked: slabs NOT CONFIRMED | The final Schedule 1607-F.T. of 16 Sep 2026 (Kolkata Gazette); the bands match the official draft 1407-F.T. | Final notification not retrieved. |
| P3 | KL v2 (1 Oct 2024) | REVIEW, blocked: slabs NOT CONFIRMED | G.O.(Rt) No.1149/2024/LSGD; local bodies fix rates within the maximum. | Local-body variation. |
| P4 | KA v1 | DRAFT | Karnataka Act 14 of 2023 (₹200 from ₹25,000) and Act 33 of 2025 (₹300 February from 1 Apr 2025), URLs in the baseline audit professional-tax.md §1. | Before 1 Apr 2025 v1 charges ₹300 in February (history only); band edge 24,999 vs "less than 25,000". |
| P5 | MH v1, GJ v1, TG v1, AP v1, MZ v1, NL v1, PY v1, TR v1, MP v2, TN v2 | DRAFT | The official URLs recorded per state in the baseline audit professional-tax.md §1 (all read 2026-11-29 and found to match current payroll). | MH disability exemption not modelled; MP and GJ part-year reductions not modelled; TN rates are Chennai's. |
| P6 | BR v1, JH v1, SK v1 | DRAFT | Bihar Act 10 of 2011 (PRS copy) and Rules r.5; Jharkhand Act 2011 (official host serves the Bill); Sikkim Schedule ("Proposal" column). | Official final texts not held; Bihar's 2018 change unverified. |
| P7 | MN v1 | DRAFT | Manipur Act 1 of 2012 Schedule. | The Ninth Amendment Act 2020 replaces the Schedule from a date to be notified; that notification is not found. |
| P8 | PB v1 (Punjab State Development Tax) | DRAFT | PSDT Act 2018 s.4 and Schedule. | The income-limit test is approximated by salary; the senior exemption is switched off by hand; the 2025 amendment needs legal review. |

## 4. Labour welfare fund (by state)

| # | Version | Evidence state | What you check and attach | Open |
|---|---|---|---|---|
| L1 | HR v5 (1 Jan 2026) | REVIEW; 4 mapped, wage ceiling justified not applicable; **no document attached** | Attach the HLWB notice HLWB/REV/2026/3436 (8 May 2026) and s.9A text. | — |
| L2 | KA v2 (10 Jan 2025) | REVIEW; 3 mapped, 1 justified not applicable; **no document attached** | Attach the Karnataka Act 05 of 2025 Gazette copy (KLWB). | Whether ₹50 / ₹100 applies to CY2024 dues paid in Jan 2025. |
| L3 | MP v2 (30 Jan 2026) | DRAFT | Notification F. LAB-8-0003-2025 of 28 Jan 2026 (MP Rajpatra, 30 Jan 2026). | Employer minimum ₹2,500 a half-year per establishment is a return-level top-up, not modelled. |
| L4 | AP, CH, GA, KL, WB, DL, GJ, MH, TG, TN (v1) | DRAFT | The URLs in the baseline audit labour-welfare-fund.md. | MH, TN, GJ start dates are wrong for back-dated runs only (D4–D6). |
| L5 | CG v1, OD v1, PB v1 | DRAFT, start dates are placeholders | CG: the s.9 rate notification. OD: Odisha Gazette Ex. No.224, S.R.O. 73/2016 (Rules from 28 Jan 2016). PB: Punjab Act 32 of 2014. | Placeholder dates affect only back-dated runs. The Punjab LWF Amendment 2025 (₹10 / ₹40) is not yet notified. |

## 5. What stays open after verification

- EPS non-membership (persons who join EPS from 17 Sep 2026, FAQ scenarios A and B) is not modelled.
- Salary-structure previews use one EPF version per month; in September 2026 the CTC breakup's employer PF can differ
  from payroll's split figure.
- The September 2026 ECR due date: EPFO's FAQs say 15 Oct 2026. Secondary sources report an extension to 31 Oct 2026
  that is not on EPFO's site.
- The items marked "Open" in the tables above.
