# Income tax on salary (TDS): baseline audit, 29 November 2026

Scope: the three `'code' => 'TDS'` entries in `database/data/compliance/in.php`:

- **v1**: lines 194–205, FY 2025-26, 1 Apr 2025 to 31 Mar 2026.
- **v2**: lines 206–217, from 1 Apr 2026.
- **v3**: lines 218–316, from 1 Apr 2026. v3 corrects v2.

These entries are unchanged against `HEAD`. This is legal research only: no code or data file was changed.

Method: each parameter was read against the primary text.

- **Repository copies.** Five evidence documents in `database/data/compliance/evidence/tds/` were checked. Their SHA-256 values were re-computed today and match the values recorded in the pack.
- **New today.** Four sources were retrieved:
  - the Finance Act, 2025 gazette (with the Taxation Laws (Amendment) Act, 2025 bound in the same file);
  - the Income Tax Department e-filing portal page "Salaried Individuals for AY 2026-27";
  - the Income-tax (Amendment) Ordinance, 2026 (No. 2);
  - the Income-tax Rules, 2026, rule 279 (HRA) and rule 280. The Rules come from the repository copy.
- **Not reachable.** `incometaxindia.gov.in` answers 403 to automated fetches today. eGazette serves an incomplete TLS chain. Neither was bypassed.

## Sources used

| Key | Document | URL | Retrieval / integrity |
|---|---|---|---|
| FA25 | The Finance Act, 2025 (No. 7 of 2025), assented 29 Mar 2025, Gazette CG-DL-E-29032025-262125 | Copy hosted by the High Court of Tripura (nic.in): https://thc.nic.in/Central%20Governmental%20Acts/Finance%20Act,%202025.pdf | Fetched 2026-11-29, sha256 `1b7c61b42a330291385d074c929b29f3a2bec36f3b8d395e81bcf03a8d202204`. The same file also contains TLA25 |
| TLA25 | The Taxation Laws (Amendment) Act, 2025 (No. 29 of 2025), assented 21 Aug 2025 | as FA25 | as FA25 |
| FA26 | The Finance Act, 2026 (No. 4 of 2026), Gazette 30 Mar 2026 (271439) | https://egazette.gov.in/WriteReadData/2026/271439.pdf | Repository copy, sha256 `f0113635…` (matches) |
| ITA25 | Income-tax Act, 2025 (No. 30 of 2025) as amended by FA26 (Income Tax Department compilation); enacted text Gazette 265620 | https://www.incometaxindia.gov.in/documents/d/guest/income_tax_act_2025_as_amended_by_fa_act_2026-pdf ; https://egazette.gov.in/WriteReadData/2025/265620.pdf | Repository copies, sha256 `d54a0ed6…` / `7acfb16f…` (match) |
| ITR26 | Income-tax Rules, 2026, G.S.R. 198(E), 20 Mar 2026 | https://www.incometaxindia.gov.in/documents/81799/11848482/En-Notified-IT-Rules-2026-20-03-2026.pdf/a332bf2a-da14-8b94-dde2-5a2ea1428318?t=1773990110473 | Repository copy, sha256 `f565e0f5…` (match) |
| FAQ-T | Income Tax Department, "FAQs on Interplay and Transition" | https://www.incometaxindia.gov.in/documents/81799/11848482/FAQs-on-Interplay-and-Transition.pdf/05f80c1a-073c-a5d7-fb6f-55509242be53?t=1774082865717 | Repository copy, sha256 `0b21c706…` (match) |
| PORTAL | Income Tax Department e-filing portal, "Salaried Individuals for AY 2026-27" (last reviewed 09-Jul-2026) | https://www.incometax.gov.in/iec/foportal/help/individual/return-applicable-1 | Fetched 2026-11-29. Official guidance page, not the statute |
| ORD2 | Income-tax (Amendment) Ordinance, 2026 (No. 2 of 2026), 5 Jun 2026, Gazette CG-DL-E-05062026-273164 | https://static.pib.gov.in/WriteReadData/specificdocs/documents/2026/jun/doc202665883801.pdf | Fetched 2026-11-29, sha256 `7f427cff…`. It amends only Schedule IV (exemptions for FII / BIS interest on government securities) and does not touch salary TDS |

No CBDT circular on TDS from salaries was found for FY 2025-26 or for tax year 2026-27. The last one listed in search results is Circular 3/2025 of 20 Feb 2025, which covers FY 2024-25. The CBDT circulars page itself returned 403.

Abbreviations: "1961 Act" means the Income-tax Act, 1961. "Para" means a paragraph of the First Schedule to the relevant Finance Act.

## 1. Parameter table

All rows were verified on 2026-11-29.

### TDS v1 (FY 2025-26; 1961 Act s.192; FA 2025)

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| TDS v1 | new.slabs | 0–4L 0; 4–8L 5%; 8–12L 10%; 12–16L 15%; 16–20L 20%; 20–24L 25%; >24L 30% | Same | AY 2026-27 (FY 2025-26) | 1961 Act s.115BAC(1A)(iii), inserted by FA25 s.25 | FA25 (thc.nic.in) | 2026-11-29 | Match | High. Statutory text read. PORTAL agrees |
| TDS v1 | new.standard_deduction | 75,000 | ₹75,000 (or the salary, if less) under 115BAC(1A) | FY 2025-26 | 1961 Act s.16(ia) proviso (Finance (No. 2) Act, 2024). TLA25 s.3 extends the proviso to 115BAC(1A)(iii) w.e.f. 1-4-2025 | FA25/TLA25 (thc.nic.in) | 2026-11-29 | Match | Medium-high. TLA25 confirms that the proviso applies to the FY 2025-26 slab clause. The ₹75,000 figure is in the Finance (No. 2) Act, 2024, which was not retrieved (eGazette TLS failure). ITA25 s.19(1) Sl. 2(a) carries the same figure forward |
| TDS v1 | new.rebate_income_limit / rebate_max | 12,00,000 / 60,000 | ₹12,00,000 / ₹60,000 | AY 2026-27 | 1961 Act s.87A first proviso (a), as amended by FA25 s.20 | FA25 | 2026-11-29 | Match | High. The rebate is for **resident** individuals only (see §3) |
| TDS v1 | new.marginal_relief | true | Yes: the rebate is limited to the excess of tax over (income − ₹12L) | AY 2026-27 | s.87A first proviso (b), as amended by FA25 s.20(a)(ii) | FA25 | 2026-11-29 | Match | High. FA25 s.20(b) adds that the rebate cannot exceed tax at the 115BAC(1A) rates, so there is no rebate against special-rate income |
| TDS v1 | new.allow_chapter_via | ['80CCD2'] | 80CCD(2) (14% of salary), 80CCH(2), 80JJAA | FY 2025-26 | 1961 Act s.115BAC(2); s.80CCD(2) 14% in the new regime (PORTAL) | PORTAL | 2026-11-29 | Missing (minor) | Medium. 80CCH(2) (Central Government contribution to an Agniveer) is absent. 80JJAA is business-only, so it does not matter here. The 14% cap is missing (see §3) |
| TDS v1 | old.slabs | 0–2.5L 0; 2.5–5L 5%; 5–10L 20%; >10L 30% | Same for individuals under 60. **Also:** 60–79: nil to ₹3L, 5% to ₹5L, then 20% / 30%. 80+: nil to ₹5L, 20% to ₹10L, 30% above | FY 2025-26 | FA25 s.2(9) and Part III Para A (I), (II), (III) | FA25 | 2026-11-29 | Match (under 60); Missing (senior / super-senior) | High. The pack has only the under-60 table. Para A(II) and (III) are law for salary TDS |
| TDS v1 | old.standard_deduction | 50,000 | ₹50,000 (or the salary, if less) | FY 2025-26 | 1961 Act s.16(ia) | ITA25 s.19(1) Sl. 2(b), the consolidated equivalent | 2026-11-29 | Match | Medium-high. The 1961 text was not retrieved (ITD site 403). The value is long-standing and FA25 does not amend it |
| TDS v1 | old.rebate_income_limit / rebate_max / marginal_relief | 5,00,000 / 12,500 / false | ₹5,00,000 / ₹12,500 / no marginal relief | FY 2025-26 | 1961 Act s.87A (main provision) | PORTAL; ITA25 s.156(1) | 2026-11-29 | Match | High (PORTAL plus the consolidated text). Resident individuals only |
| TDS v1 | old.allow_chapter_via | 80C, 80CCD1B, 80D, 80E, 80G, 80TTA, 80CCD2 | All are valid in the old regime. Not listed: 80CCC/80CCD(1) (inside 80C), 80CCH, 80DD, 80DDB, 80EEB, 80GG, 80TTB, 80U | FY 2025-26 | 1961 Act Chapter VI-A | PORTAL | 2026-11-29 | Match (subset) | Medium. A narrower list is a product choice, but 80TTB (seniors, ₹50,000) replaces 80TTA for seniors |
| TDS v1 | old.limits.80C | 1,50,000 | ₹1,50,000 aggregate (80C+80CCC+80CCD(1), s.80CCE) | FY 2025-26 | 1961 Act s.80C / 80CCE | FAQ-T Q8.10; PORTAL | 2026-11-29 | Match | High |
| TDS v1 | old.limits.80CCD1B | 50,000 | ₹50,000 | FY 2025-26 | 1961 Act s.80CCD(1B). FA25 s.17 adds minors within the same ₹50,000 | FA25; PORTAL | 2026-11-29 | Match | High |
| TDS v1 | old.limits.80D | 25,000 (single cap) | ₹25,000 self/spouse/children (₹50,000 if a senior is covered), **plus** ₹25,000 for parents (₹50,000 if a parent is senior). Preventive check-up ₹5,000 within these. Medical expenditure for uninsured seniors up to ₹50,000 | FY 2025-26 | 1961 Act s.80D | PORTAL | 2026-11-29 | Mismatch (structure) | High. ₹25,000 is right only for the self/family limit for a non-senior. Used as the cap on the whole 80D total, it under-allows parents and seniors (the maximum is ₹1,00,000) |
| TDS v1 | old.limits.80TTA | 10,000 | ₹10,000 (non-seniors, savings interest). 80TTB: ₹50,000 for resident seniors | FY 2025-26 | 1961 Act s.80TTA / 80TTB | PORTAL | 2026-11-29 | Match (80TTA) | High. 80TTB is not expressible |
| TDS v1 | old.limits (80CCD2) | none (uncapped) | Employer NPS deduction capped at 10% of salary (basic + DA) for private / PSU employers and 14% for Central / State Government | FY 2025-26 | 1961 Act s.80CCD(2) | PORTAL | 2026-11-29 | Missing | High |
| TDS v1 | old.hra_exempt | true | Yes. Least of: actual HRA; rent − 10% of salary; 50% (metro) / 40% of salary | FY 2025-26 | 1961 Act s.10(13A); 1962 Rules r.2A | — | 2026-11-29 | Match (flag) | Medium. The rule 2A city list (four metros) was not retrieved this pass |
| TDS v1 | new HRA (absent → false) | not exempt | Not available in the new regime | FY 2025-26 | 1961 Act s.115BAC(2) | — | 2026-11-29 | Match | High |
| TDS v1 | cess_rate | 0.04 | 4% of income-tax plus surcharge | FY 2025-26 | FA25 s.2(12), read with s.2(9) | FA25 | 2026-11-29 | Match | High |
| TDS v1 | surcharge | ≤50L 0; ≤1Cr 10%; ≤2Cr 15%; ≤5Cr 25%; >5Cr 37% | Same bands. 15% maximum on dividend / 111A / 112 / 112A income. **Marginal relief at ₹50L, ₹1Cr, ₹2Cr and ₹5Cr** | FY 2025-26 | FA25 Part III Para A, "Surcharge on income-tax", clauses (a)–(e) and provisos | FA25 | 2026-11-29 | Match (bands); Missing (marginal relief) | High |
| TDS v1 | surcharge_new_regime_cap | 0.25 | 25% for 115BAC(1A) income above ₹2 crore (no 37% band) | AY 2026-27 | Final charge: FA26 s.2(4)(b) Table Sl. 10. Advance tax: FA25 s.2(9) provisos. PORTAL | FA26; FA25; PORTAL | 2026-11-29 | Match | Medium-high. Part III Para A of FA25, which governs salary TDS, carries no 115BAC cap. See §4.2 |
| TDS v1 | legal_basis | absent | 1961 Act s.192; FA25 s.2(9) and First Schedule Part III | FY 2025-26 | — | FA25 | 2026-11-29 | Missing | Informational. v3 carries this key |
| TDS v1 | deduction_trigger | absent | Salary paid up to 31 Mar 2026 follows s.192, deducted at the time of payment | to 31 Mar 2026 | 1961 Act s.192(1); FAQ-T Q6.22–6.23 | FAQ-T | 2026-11-29 | Missing | Informational. The salary for March 2026 paid in April 2026 falls under ITA25 (FAQ-T Q6.22) |

### TDS v2 and v3 (tax year 2026-27; ITA25 s.392(1); FA26)

v2 and v3 carry identical rate parameters. The rows below apply to both unless marked.

| Rule & version | Parameter | Pack value | Verified legal value | Effective from | Legal source | Source URL | Verified on | Result | Confidence and note |
|---|---|---|---|---|---|---|---|---|---|
| TDS v2 | source / legal basis | "Finance Act 2025 rates carried forward pending Finance Act 2026 verification". No `legal_basis` or `deduction_trigger` | ITA25 s.392(1); FA26 s.3(10)(ii) and Part III; ITA25 s.202(1) for the new regime | 1 Apr 2026 | FAQ-T Q6.23 | FA26; ITA25 | 2026-11-29 | Mismatch (legal basis) | High. The values are correct (see the v3 rows); the stated basis is wrong. v3 already corrects it |
| TDS v3 | legal_basis | act ITA25, s.392(1), TY 2026-27, rates "Finance Act, 2026, Part III" | s.392(1) is correct. Part III carries only the **old-regime** rates. New-regime rates are in ITA25 s.202(1) | 1 Apr 2026 | ITA25 s.392(1), s.202(1), s.2(90); FA26 s.3(10)(ii) | ITA25; FA26 | 2026-11-29 | Mismatch (label incomplete) | High. Suggested text: "rates: FA 2026 s.3(10)(ii) and First Schedule Part III (old regime); ITA25 s.202(1) (new regime)" |
| TDS v3 | source / correction_reason citation | "Finance Act, 2026 … s.2(10), (16)" | **s.3(10)(ii)** (salary TDS under s.392) and **s.3(16)** (cess). FA26 s.2 covers AY 2026-27 under the 1961 Act | — | FA26 s.3 | FA26 | 2026-11-29 | Mismatch (citation) | High. The Phase 8 `evidence_revisions` already note this, but the top-level `source` still says s.2 |
| TDS v3 | deduction_trigger | payment_date | Salary TDS follows the Act in force on the **date of payment**. Salary paid from April 2026 falls under s.392(1) | 1 Apr 2026 | ITA25 s.392(1) ("at the time of such payment"); FAQ-T Q6.22–6.23 | FAQ-T | 2026-11-29 | Match | High |
| TDS v2/v3 | new.slabs | 0–4L 0; 4–8L 5%; 8–12L 10%; 12–16L 15%; 16–20L 20%; 20–24L 25%; >24L 30% | Same | TY 2026-27 | ITA25 s.202(1) Table | ITA25 | 2026-11-29 | Match | High. Statutory text read. Whether these are the "rates in force" for s.392 is discussed in §4.1 |
| TDS v2/v3 | new.standard_deduction | 75,000 | ₹75,000 (or the salary, if less) where tax is computed under s.202(1) | TY 2026-27 | ITA25 s.19(1) Table Sl. 2(a) | ITA25 | 2026-11-29 | Match | High |
| TDS v2/v3 | new.rebate_income_limit / rebate_max / marginal_relief | 12,00,000 / 60,000 / true | ₹12,00,000 / ₹60,000 / marginal relief above ₹12L | TY 2026-27 | ITA25 s.156(2)(a), (b) and (3) | ITA25 | 2026-11-29 | Match | High. Resident individuals only. Under s.156(3) the rebate cannot exceed tax at the s.202(1) rates |
| TDS v2/v3 | new.allow_chapter_via | ['80CCD2'] | Only s.124(1) and (2) (employer NPS, 14% in the new regime), s.125(2) (Central Government contribution to an Agniveer) and s.146 (business) | TY 2026-27 | ITA25 s.202(2)(a)(xii); s.124(2) | ITA25 | 2026-11-29 | Match (value); Mismatch (label); Missing (s.125(2)) | High. "80CCD2" is a 1961 label; the TY 2026-27 section is s.124(1)/(2). FAQ-T Q6.24 asks payroll systems to use 2025-Act numbering from April 2026 |
| TDS v2/v3 | old regime exists? | `old` block present | Yes. The new regime is the default, and an individual may opt out under s.202(4). Without business income, the option goes with the return (s.202(4)(b)). Form No. 130 Part C row A asks "Whether opting out of taxation under section 202(1)?" | TY 2026-27 | ITA25 s.202(4); ITR26 Form 130; FAQ-T Q10.1 | ITA25; ITR26; FAQ-T | 2026-11-29 | Match | High |
| TDS v2/v3 | old.slabs | 0–2.5L 0; 2.5–5L 5%; 5–10L 20%; >10L 30% | Same for individuals under 60. Seniors (60–79): nil to ₹3L. Super-seniors (80+): nil to ₹5L, then 20% / 30% | TY 2026-27 | FA26 s.3(10)(ii) and Part III Para A (I), (II), (III) | FA26 | 2026-11-29 | Match (under 60); Missing (senior / super-senior) | High |
| TDS v2/v3 | old.standard_deduction | 50,000 | ₹50,000 (or the salary, if less) | TY 2026-27 | ITA25 s.19(1) Table Sl. 2(b) | ITA25 | 2026-11-29 | Match | High |
| TDS v2/v3 | old.rebate_income_limit / rebate_max / marginal_relief | 5,00,000 / 12,500 / false | ₹5,00,000 / ₹12,500 / none | TY 2026-27 | ITA25 s.156(1) | ITA25 | 2026-11-29 | Match | High. Resident individuals only |
| TDS v2/v3 | old.allow_chapter_via (labels) | 80C, 80CCD1B, 80D, 80E, 80G, 80TTA, 80CCD2 | Map to: 80C → **s.123** with Schedule XV (80CCC / 80CCD(1) sit in Sch. XV para 1(b) and (y)); 80CCD1B → **s.124(3)–(4)**; 80D → **s.126**; 80E → **s.129**; 80G → **s.133**; 80TTA → **s.153(2)(a)** (80TTB → s.153(2)(b)); 80CCD2 → **s.124(1)** (Form 130 row 10(c) cites "124(1)(a)") | TY 2026-27 | ITA25 ss.123–153; ITR26 Form No. 130 Part C row 10; Form No. 124 item 4; FAQ-T Q6.24 | ITA25; ITR26; FAQ-T | 2026-11-29 | Mismatch (labels only) | High. Values are unaffected. Other equivalents: 80CCH → s.125; 80DD → s.127; 80DDB → s.128; 80EE/80EEA → s.130/131; 80EEB → s.132; 80GG → s.134; 80U → s.154 |
| TDS v2/v3 | old.limits.80C | 1,50,000 | ₹1,50,000 | TY 2026-27 | ITA25 s.123 | ITA25; FAQ-T Q8.10 | 2026-11-29 | Match | High |
| TDS v2/v3 | old.limits.80CCD1B | 50,000 | ₹50,000 (including a minor's account), not on amounts already claimed under s.123 | TY 2026-27 | ITA25 s.124(3), (4), (5) | ITA25 | 2026-11-29 | Match | High |
| TDS v2/v3 | old.limits.80D | 25,000 (single cap) | s.126(2): ₹25,000 self/family **plus** ₹25,000 parents; each ₹50,000 where the insured person is a senior (s.126(8)(a)); check-up ₹5,000 within (s.126(3)); medical expenditure ₹50,000 / ₹50,000 (s.126(2)(c), (d), (4), (7)) | TY 2026-27 | ITA25 s.126 | ITA25 | 2026-11-29 | Mismatch (structure) | High. Same issue as v1 |
| TDS v2/v3 | old.limits.80TTA | 10,000 | ₹10,000 (non-seniors, savings interest). Seniors: ₹50,000 on all deposits | TY 2026-27 | ITA25 s.153(2)(a), (b) | ITA25 | 2026-11-29 | Match (non-senior) | High |
| TDS v2/v3 | limits for 80CCD2 (both regimes) | none (uncapped) | Old regime: 10% of salary for a private employer (s.124(1)(b)), 14% for government (s.124(1)(a)). New regime: 14% for every employer (s.124(2)). "Salary" means basic + DA (s.124(13)(b)) | TY 2026-27 | ITA25 s.124(1), (2), (13)(b) | ITA25 | 2026-11-29 | Missing | High |
| TDS v2/v3 | old.hra_exempt | true | Yes, old regime only: ITA25 Schedule III Sl. 11. Not in the new regime (s.202(2)(a)(i)). Extent: ITR26 **rule 279**: least of actual HRA; rent − 10% of salary; **50% for Mumbai, Kolkata, Delhi, Chennai, Hyderabad, Pune, Ahmedabad, Bengaluru**, 40% elsewhere ("salary" = basic + DA) | TY 2026-27 | ITA25 Sch. III Sl. 11; ITR26 r.279 | ITA25; ITR26 | 2026-11-29 | Match (flag); see §3 | High. The 50% list grew from 4 to 8 cities from TY 2026-27. The pack has no parameter for it |
| TDS v2/v3 | cess_rate | 0.04 | 4% of income-tax plus surcharge | TY 2026-27 | FA26 s.3(16); ITR26 Form 130 Part C row 16 | FA26 | 2026-11-29 | Match | High |
| TDS v2/v3 | surcharge | ≤50L 0; ≤1Cr 10%; ≤2Cr 15%; ≤5Cr 25%; >5Cr 37% | Same bands. 15% maximum on capital gains / dividends (ss.196–198). **Marginal relief: FA26 Part III Para F, Table 2** | TY 2026-27 | FA26 Part III Para F, Table 1 Sl. 1 and Table 2 | FA26 | 2026-11-29 | Match (bands); Missing (marginal relief) | High |
| TDS v2/v3 | surcharge_new_regime_cap | 0.25 | 25% for s.202 income above ₹2 crore | TY 2026-27 | Final charge: FA26 s.3(4)(b) Table Sl. 10 and s.3(5). Advance tax: s.3(12)(b) Sl. 10 and s.3(13). **Not stated in Part III Para F**, which governs salary TDS | FA26 | 2026-11-29 | Match | Medium-high. See §4.2 |
| TDS v2/v3 | home-loan interest (`house_property_interest_limit`, `house_property_loss_setoff_limit`) | absent | Old regime: interest on self-occupied property up to ₹2,00,000 (ITA25 s.22(2)(a), (5)), and house-property loss set off against other heads up to ₹2,00,000 (s.109(1)(b)). New regime: no s.22(1)(b) deduction for self-occupied property and no cross-head set-off (s.202(2)(a)(v), (b)(ii)). The employer must take the loss into account under s.392(4)(a)(iii), (b)(i) | TY 2026-27 (FY 2025-26: the same ₹2L / ₹2L per PORTAL) | ITA25 s.22, s.109, s.202(2), s.392(4) | ITA25; PORTAL | 2026-11-29 | Missing | High. The pack does not carry these keys, although the rule schema supports them |

## 2. Discrepancies

| # | Rule / parameter | Pack | Value believed correct | Source | Confidence |
|---|---|---|---|---|---|
| D1 | v1, v2, v3 `surcharge`: marginal relief | Not expressed. A flat rate applies on the whole tax above each threshold | Tax plus surcharge must not exceed the tax (plus surcharge) at the threshold by more than the income above it, at ₹50L, ₹1Cr, ₹2Cr and ₹5Cr. Example (new regime, ₹50,10,000, tax plus surcharge before cess): without relief ₹11,91,300; with relief ₹10,90,000 | FA25 Part III Para A, third proviso; FA26 Part III Para F Table 2; FA26 s.3(5) | High |
| D2 | v1, v2, v3 `old.limits.80D` | 25,000 as the cap on all of 80D | ₹25,000 self/family (₹50,000 senior) **plus** ₹25,000 parents (₹50,000 senior parent); check-up ₹5,000 within | 1961 Act s.80D (PORTAL); ITA25 s.126 | High |
| D3 | v1, v2, v3 80CCD(2) limit | Uncapped (no `limits['80CCD2']`, in either regime) | Old regime 10% (private / PSU) or 14% (government) of basic + DA. New regime 14% for all employers | ITA25 s.124(1), (2), (13)(b); PORTAL for FY 2025-26 | High |
| D4 | v1, v2, v3 `old.slabs`: age bands | One under-60 table | Add 60–79 (nil to ₹3L, 5%, 20%, 30%) and 80+ (nil to ₹5L, 20%, 30%) | FA25 and FA26 Part III Para A (II), (III) | High |
| D5 | v2 `source` / missing `legal_basis` | "FA 2025 rates carried forward" | ITA25 s.392(1) with FA26 s.3(10)(ii) Part III (old regime) and ITA25 s.202(1) (new regime). v3 already corrects v2 | FA26; ITA25; FAQ-T Q6.23 | High |
| D6 | v3 `source` and `correction_reason` | "Finance Act, 2026 … s.2(10), (16)" | s.3(10)(ii) and s.3(16) | FA26 | High |
| D7 | v3 `legal_basis.rates` | "Finance Act, 2026, Part III" | Part III for the old regime; ITA25 s.202(1) for the new regime | ITA25 s.202(1); FA26 Part III | High |
| D8 | v3 (and v2) deduction labels | 80C, 80CCD1B, 80D, 80E, 80G, 80TTA, 80CCD2 | s.123, 124(3), 126, 129, 133, 153(2)(a), 124(1)/(2) (the mapping table in §1) | ITA25; ITR26 Form 130 row 10; FAQ-T Q6.24 | High (labels only; amounts unchanged) |
| D9 | New regime `allow_chapter_via` | ['80CCD2'] | Add s.125(2) (80CCH(2) in FY 2025-26), the Central Government contribution to an Agniveer's corpus | ITA25 s.202(2)(a)(xii); 1961 s.115BAC(2) | Medium (rarely relevant to private employers) |
| D10 | Old-regime home-loan interest | Keys absent, so 24(b) is never counted | `house_property_interest_limit` 2,00,000 and `house_property_loss_setoff_limit` 2,00,000 (old regime only) | ITA25 s.22(2), (5), s.109(1)(b); PORTAL | High |

There are no numeric mismatches in slabs, standard deductions, rebates, surcharge bands, cess or the 25% cap.

v3's own note says that the new-regime figures and deduction limits are "NOT CONFIRMED". That note is now out of date: every value was found in the ITA25 text (s.202(1), s.19(1) Sl. 2, s.156, ss.123/124/126/153) and matches.

## 3. Parameters the engine cannot express

The engine is `app/Domain/Compliance/Services/TaxComputer.php`. Its schema keys are listed in `RuleParameters.php:102`. This section lists only what the parameter model cannot carry; it is not a review of the code.

1. **Marginal relief on surcharge** (FA25 Part III Para A; FA26 Part III Para F Table 2). There is no parameter for it, and `annualTax()` applies the surcharge rate to the whole tax.
2. **Age-based old-regime slabs** (60–79 and 80+). Each regime has a single `slabs` list. Nothing links a slab set to an age or residency status.
3. **Rebate residency condition.** s.87A (1961) and s.156 (ITA25) apply to resident individuals only. There is no residency flag.
4. **Per-section sub-limits.** These cannot be expressed:
   - 80D / s.126 (self vs parents, senior ₹50,000, check-up ₹5,000);
   - 80TTB / s.153(2)(b) (₹50,000 for seniors);
   - the 80CCD(1) cap of 10% of salary inside 80C;
   - 80G / s.133 categories (100% / 50%, with or without the qualifying limit; no cash donations over ₹2,000).
   
   `limits` is one number per section.
5. **Employer NPS caps as a percentage of salary.** s.124(1)/(2): 10% / 14% by regime and employer type, on basic + DA. `limits` holds amounts only, not percentages of a pay base.
6. **HRA city list and percentages.** ITR26 r.279 gives 50% for eight cities and 40% elsewhere. Rule 2A gave 50% for four metros up to FY 2025-26. The percentages and city list are fixed in code, and a yes/no "metro" flag is declared by the employee. There is no rule parameter, so the change from 4 to 8 cities cannot be versioned.
7. **Family-pension deduction.** ITA25 s.93(1)(d), formerly 1961 s.57(iia): one-third, up to ₹25,000 (new regime) or ₹15,000 (old regime). This matters only if family pension is paid through payroll.
8. **Perquisite valuation.** ITR26 r.15, formerly 1962 r.3 (motor car, accommodation, ₹200 per meal, gifts, ESOP fair market value). Perquisite amounts are entered as values; no valuation parameters exist.
9. **Employer retirement contributions above ₹7,50,000.** Contributions to PF, NPS and superannuation above that amount are a taxable perquisite (ITA25 s.17(1)(h); 1961 s.17(2)(vii), (viia)). There is no parameter.
10. **Relief for arrears or advance salary.** ITA25 s.157, formerly 1961 s.89; Form 39, formerly Form 10E. The employer may take it into account under s.392(4)(a)(ii). There is no parameter.
11. **Gratuity and leave-encashment exemption limits.** ITA25 s.19(1) Sl. 5–6 and 13–14 (notified amounts). The engine reads these from rule limits (PriorExemptions), but the TDS pack carries none. The notified figures were not verified in this pass.
12. **Higher rate where PAN is missing** (ITA25 s.397(2)(b)(i); 1961 s.206AA). The 20% is fixed in code, not a rule parameter.
13. **Rounding.** ITA25 s.516 and 1961 s.288A/288B round to the nearest ₹10, half up. There is no parameter (see §4.3).
14. **The 15% surcharge maximum on dividend and capital-gains income.** It cannot be expressed, but it matters only if such income is declared as "other income".
15. **Professional-tax deduction by regime.** It is old regime only (ITA25 s.202(2)(a)(iv) excludes s.19(1) Sl. 1). This is fixed in code, not a parameter, although it is correct today.

## 4. Unresolved interpretations needing qualified review

1. **New-regime rates for salary TDS.** ITA25 s.2(90) defines the "rates in force" for s.392 as the Finance Act rates. FA26 Part III Para A carries only the old-regime slabs; the new-regime rates are in ITA25 s.202(1) ("irrespective of anything contained in this Act"). The 1961 position under s.115BAC was the same, and CBDT circulars resolved it in practice.
   - Form 130 Part C row A and FAQ-T Q6.23(iii) ("considering … tax regime for TY 2026-27") assume the new regime governs salary TDS by default.
   - No CBDT circular on salary TDS for TY 2026-27 was found.
2. **The 25% surcharge cap for salary TDS.** FA25 Part III Para A and FA26 Part III Para F, which govern salary TDS, have no 115BAC / s.202 carve-out. FA26 Para F applies on its face to tax "computed in accordance with Paragraphs A to E", and s.202 tax is not computed under those paragraphs.
   - The cap does appear in the final-charge provisions (FA26 s.2(4)(b) Sl. 10 for AY 2026-27; s.3(4)(b) Sl. 10 for TY 2026-27) and the advance-tax provisions.
   - PORTAL shows a 25% maximum for the new regime.
   - Applying 25% is consistent with the employee's final liability, and s.392(1) uses the estimated income for the year. Even so, the TDS-specific text should be confirmed.
3. **Rounding of the estimate.** It is open whether s.516 (nearest ₹10, half up) applies to total income estimated for s.392, and to monthly TDS. The Rules prescribe no TDS rounding; the only rounding rule found, r.269, concerns interest.
4. **ITR26 rule 280(3) wording.** It limits exempt allowances for an employee "who has exercised an option under section 202(4)", which means one who has opted *out* of the new regime. The 1962 Rule 2BB(3) applied the restriction to new-regime (115BAC) employees, so the new wording looks inverted. Check whether a later amendment rule corrected it; the Income-tax (Second Amendment) Rules, 2026 exist but were not reviewed. This affects old-regime exempt allowances.
5. **How a salaried employee states their regime to the employer in TY 2026-27.** For the 1961 Act, CBDT Circular 04/2023 governed this. No 2025-Act equivalent was found, and s.202(4)(b) speaks only of an option exercised with the return.
6. **Form 130 row 10(c).** It labels employer NPS as "section 124(1)(a)", the government-employer clause. Private employers fall under s.124(1)(b), or s.124(2) in the new regime. It needs to be decided how Form 130 should be filled for private employers.
7. **s.126(2)(c) (medical expenditure).** On its face it does not say "senior citizen"; s.126(7) conditions it for seniors. Confirm whether medical expenditure for non-seniors qualifies in TY 2026-27. Under the 1961 s.80D it did not.
8. **FY 2025-26 sources not read directly** (ITD site 403; eGazette TLS):
   - the ₹75,000 figure in the Finance (No. 2) Act, 2024 proviso to s.16(ia);
   - the 1961 text of s.16(ia), 80C, 80D and 80TTA, and Rule 2A.

   The values were confirmed through PORTAL, FAQ-T and the ITA25 consolidation. A qualified reviewer should confirm them against the 1961 text if the v1 rule is to be verified.
9. **Coverage of mid-year amendments.** ORD2 (No. 2 of 2026) does not touch salary TDS. Ordinance No. 1 of 2026, if it exists, and any amendments to ITR26 after 20 Mar 2026 were not located or reviewed.
