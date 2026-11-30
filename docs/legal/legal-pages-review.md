# Legal pages: compliance review and approval register

**Date:** 29 November 2026. **For:** Markedge management and the qualified Indian legal counsel who will approve the
texts. **Status:** DRAFT FOR LEGAL REVIEW. This is a drafting and implementation record, not legal advice.

The public website now has two CMS pages:
- **Terms & Conditions** at `/terms-and-conditions` (23 sections);
- **Privacy Policy** at `/privacy-policy` (18 sections).

Both are linked from the footer of every page, in a navigation landmark labelled "Legal". The texts are in
`App\Domain\Website\Support\SiteLegal`. The facts they depend on are kept once, in **Website → Legal details**:
- the legal name;
- the registered office;
- the Grievance Officer;
- the contact e-mails;
- the hosting location;
- the city for disputes.

A required fact that is not set is shown on the page as "to be confirmed". It is never invented.

Before the site is made public, someone must:
1. fill in the open Legal details (§4.A);
2. decide the business terms (§4.B);
3. have counsel answer the questions in §4.D;
4. close or accept the operational items in §4.E.

---

## 1. Law in force on 29 November 2026 (verified)

| Instrument | Status today | Effect on the texts | Source (checked 29 Nov 2026) |
|---|---|---|---|
| **Information Technology Act, 2000**, s.43A, and the **SPDI Rules, 2011** (G.S.R. 313(E)) | **In force** until s.44(2) of the DPDP Act commences (13 May 2027) | The privacy policy must meet r.4. Rule 5(9) requires the Grievance Officer's name and contact details on the website, and resolution within one month. Rule 8 requires reasonable security practices | WIPO Lex copy of the Rules (Gazette text not re-read) |
| **DPDP Act, 2023**: commencement notification G.S.R. 843(E), 13 Nov 2025 | **Since 13 Nov 2025:** ss.1(2), 2, 18–26, 35, 38–43, 44(1), 44(3), which set up the Board. **Since 13 Nov 2026:** s.6(9) and s.27(1)(d), on consent managers. **From 13 May 2027:** ss.3–17, the remaining duties and rights, s.44(2) and the rest | The texts give the DPDP notice now and say that most duties apply from 13 May 2027. The text is written to remain compliant from that date | Gazette PDF, dpbi.gov.in |
| **DPDP Rules, 2025** (G.S.R. 846(E), 13 Nov 2025; corrigenda G.S.R. 892(E)) | **Now:** r.1, r.2 and rr.17–21. **Since 13 Nov 2026:** r.4. **From 13 May 2027:** rr.3, 5–16, 22 and 23 | The texts follow these rules: r.3 (notice), r.6 (safeguards and one-year logs), r.7 (breach), r.8(3) (one-year minimum retention of logs), r.9 (contact person), r.10 (children), r.14 (rights and a published grievance period of ≤ 90 days) and r.15 (transfers) | Gazette PDF, dpbi.gov.in |
| DPDP (Removal of Difficulties) Order 2026, S.O. 5458(E), 5 Oct 2026 | In force | It changes only wording in s.9(1) and s.10(2)(c)(ii). There is no change to dates | Gazette PDF, dpbi.gov.in |
| Proposal to shorten the 18-month phase-in | Not notified; it was a consultation only (Jan 2026) | Dates are left as notified | dpbi.gov.in FAQ (secondary for the proposal) |
| **Data Protection Board of India** (G.S.R. 844(E)) | Established, but **not yet functional**: no Chairperson or Members had been appointed by mid-November 2026 | Complaints to the Board are described as available "from when the relevant provisions are in force". The texts cite https://dpbi.gov.in and not the portal's staging link | dpbi.gov.in; secondary news |
| **IT (Intermediary Guidelines) Rules, 2021**, as amended by G.S.R. 120(E) (Feb 2026) | In force | **Precaution:** they may apply if a court treats a B2B SaaS as an intermediary. So the Terms carry the r.3(1)(b) prohibited-content list. Grievances are acknowledged within 24 hours and resolved within 7 days, which meets the strictest timeline of every regime | Secondary (law-firm notes) for the 2026 amendment |
| **CERT-In Directions**, 28 Apr 2022 | In force | Incidents are reported to CERT-In within 6 hours, and logs are kept for 180 days. The 5-year subscriber records rule is not claimed (see §4.D) | cert-in.org.in |
| Aadhaar Act s.29(4) and Sharing of Information Regulations r.6 (as amended Aug 2025) | In force | Customers must not display Aadhaar numbers publicly. Numbers are encrypted and masked | uidai.gov.in |
| Labour codes (in force 21 Nov 2025) | In force | Statutory record-keeping overrides erasure; the retention text points to it | Secondary |

## 2. Requirement → where the pages meet it

| Requirement | Where it is met |
|---|---|
| SPDI r.4: a privacy policy on the website covering practices, the types of personal and sensitive data, the purposes, disclosures and security | Privacy Policy, sections 3, 4, 6 and 9; sensitive data is covered under section 3, "Sensitive personal data" |
| SPDI r.5(3): the person is told the purpose, the recipients, and who collects and keeps the data | Sections 1, 2, 4 and 6; the contact card (company, registered office, office) |
| SPDI r.5(7): withdrawal of consent; r.5(6): review and correction | Section 12 (Your rights) |
| SPDI r.5(9): Grievance Officer name and contact details on the website; resolution within one month | Contact card in Privacy section 18 and Terms section 23. Section 13 commits to 24 hours and 7 days. **The name is still to be filled in** |
| SPDI r.7: transfer only with the same level of protection | Section 8 |
| SPDI r.8: reasonable security practices | Section 9 (only implemented controls are listed; see §3) |
| DPDP s.5 and r.3: an itemised notice, purposes, how to withdraw consent, exercise rights and complain to the Board | Sections 3, 4, 12, 13 and 14 ("Cookie settings"); the dpbi.gov.in link |
| DPDP s.7: legitimate uses | Section 4 table: s.7(a) for enquiries, s.7(i) for the customer's employee data, s.7(d)/(e) for authority requests |
| DPDP s.8(2): a valid contract with each Data Processor | Terms section 12, "Customer Data and data protection", which works as the data processing terms. It includes the r.6(1)(f) security clause, sub-processors, breach notice, deletion, audit information and transfers |
| DPDP s.8(6) and r.7: breach notice | Privacy section 16; Terms section 12, item 6 |
| DPDP s.8(7) and r.8(3): erasure, and a one-year minimum retention of logs | Privacy sections 10 and 11 |
| DPDP s.8(9) and r.9: a published contact person who answers questions | Privacy section 18 ("also answers questions about our processing") |
| DPDP s.8(10), s.13 and r.14(3): grievance redressal and a published response period | Privacy section 13 (7 days, within the 90-day maximum) |
| DPDP s.9 and r.10: children | Privacy section 15; Terms sections 5 and 6 (the customer's duty for nominees and dependants) |
| DPDP ss.11–14: access, correction, erasure, grievance and nomination | Privacy section 12 |
| DPDP s.15: duties of the Data Principal | Privacy section 12 (last paragraph); Terms section 7 |
| DPDP r.14(1): publish how to make a request and which identifiers are needed | Privacy section 12, "How to make a request" |
| Consent for non-essential cookies (s.6 from May 2027; MeitY CMS guidance, non-binding) | Privacy section 14. The site loads trackers only after Accept ("asks first", the default). The editor warns if the banner is switched to "informs only" or "off" |
| Intermediary Rules r.3(1)(a)–(b) and r.3(2) (precaution) | Terms sections 9 and 23; Privacy section 13 |
| IT Act s.10A: electronic contracts | Terms section 1 |

## 3. Product statements and their evidence in the code

Every factual statement about PeopleOS was checked against the code on 29 November 2026.

| Statement on the pages | Evidence |
|---|---|
| Bank, PAN, Aadhaar, UAN, PF, ESI and government ID numbers, and MFA secrets, are encrypted in the database | `encrypted` casts: `EmployeeStatutoryDetail`, `EmployeeBankAccount`, `CompanyBankAccount`, `PersonIdentityDocument`, `User` (MFA) |
| Masked by default; revealing a full number needs permission and is recorded | `PersonIdentityDocument` (last four characters); the audited bank "Reveal" with a purpose; "Show numbers" on `ViewEmployee` |
| Customers can require two-step verification and set allowed IP addresses; operators must use MFA | `security.mfa_required`; the tenant IP allow-list; platform operator MFA, which production refuses to run without |
| Tamper-evident audit chain, checked daily | Per-tenant hash chain; daily verification in `routes/console.php` |
| Support access needs a reason, is time-limited and appears in the customer's audit trail | `PlatformTenantAccess` (reason of at least 10 characters, 60 minutes by default, audited on both chains) |
| Exports are encrypted packages, links are short-lived, and packages are deleted after 7 days | Offboarding export (AES-256 ZIP, 5-minute links, 7-day expiry) |
| Deletion: export first, two approvals, 14-day cooling-off, legal hold, deletion record | SaaS.9 offboarding. **The switch is OFF by default** (see §4.E) |
| No biometric templates; device punch records only; location, Wi-Fi and photos only when the employer turns them on (mobile API) | `BiometricAdapter`; `WebPunch`; `Api/V1/AttendanceController` |
| AI is off by default; "none" sends nothing; the default policy withholds restricted data; secrets are never sent; requests are audited | `PEOPLEOS_AI_PROVIDER=none`; `AiDataPolicy` |
| Enquiry IP stored only as an HMAC; the phone code is valid for 10 minutes and stored hashed | `Enquiries::submit`; `PhoneVerifications` |
| Cookies and storage: session (120 min), XSRF-TOKEN, `remember_web_*` (about 400 days), `peopleos_workspace` (1 year, encrypted), `ps-consent`, `ps-attribution` (session storage, kept longer only after consent), `ps-announce:*`, `peopleos.device`, `pos-*` | `config/session.php`; `RememberedWorkspace`; `resources/js/site.js` |
| Bunny Fonts on every page; YouTube no-cookie or Vimeo `dnt` loaded only on play; the six tracking tools only after Accept | `layout.blade.php`; `VideoEmbed`; `site.js` |
| Sign-up records the accepted versions, the time and the IP address | `SignupApplications` |
| Commercial terms: net 15 days, prices exclude tax, 30 days' notice of a price increase, business customers only, refunds by credit note, no refund of annual commitments, trials not charged | `config/peopleos.php` `commercial.policy_defaults` (B-5, B-11, B-15); SaaS-7 decisions B-1 and B-12 |
| Payroll refuses unverified statutory rules | The verified-rules gate (`enforce_verified_rules`) |

**Deliberately not stated**, because nothing verifies them:
- certifications (ISO 27001, SOC 2);
- data-centre locations or data residency;
- encryption of storage at rest, or of backups;
- uptime or support service levels;
- backup retention;
- named hosting, e-mail or SMS providers.

## 4. Approval register

### A. Facts to fill in (Website → Legal details), the only edits the pages need

| Item | Today | Needed from |
|---|---|---|
| Registered office address | "to be confirmed" (the Noida office from markedgetechnologies.com is shown as "Office") | Company records (MCA) |
| City of the registered office (arbitration seat and courts) | Blank, so the text reads "the city in which our registered office is situated" (valid as it stands) | Management (owner's choice: the registered office's city) |
| CIN | Blank (optional) | MCA record |
| Grievance Officer's name and title | "to be confirmed" | Management. It must be a real person, and a monitored mailbox is needed |
| Grievance / privacy e-mail | Falls back to connect@markedgetechnologies.com | Management (a dedicated mailbox such as grievance@ is recommended) |
| Hosting location | Blank, so the text reads "with a third-party cloud infrastructure provider" | Hosting decision O-7 / D10-11. Enter it only once the contract confirms it |
| Legal name | Markedge Technologies Private Limited (confirmed by the owner on 29 Nov 2026) | — |

### B. Business terms written as market-standard defaults (approve or change)

These are standard B2B SaaS positions, written so that the pages need no edits. Each is open to management approval.

| Clause | Default in the text |
|---|---|
| Terms 18: liability cap | Fees paid and payable in the previous 12 months; ₹10,000 for free services. Exclusions: fees, indemnities, fraud or wilful misconduct, and liability that cannot be limited |
| Terms 18: exclusion of indirect loss | Mutual, including loss of profits |
| Terms 19: indemnities | We cover third-party IP claims in India. The customer covers claims from Customer Data, breach of use rules and its employment decisions |
| Terms 20: disputes | 30 days of negotiation, then a sole arbitrator under the Arbitration and Conciliation Act, 1996, seat and venue at the registered office's city, in English; exclusive jurisdiction of that city's courts |
| Terms 16: cure period and export window | 30 days to cure a material breach; 30 days after termination to export |
| Terms 21: notice of adverse changes | 30 days (the same as the approved price-increase notice) |
| Terms 12, item 4: sub-processors | General authorisation; a list on request; notice before a new sub-processor, with a chance to object |
| Terms 12, item 6: breach notice to the customer | "Without undue delay … in time for the Customer to meet its own obligations" (no hour count) |
| Privacy 13: grievance timeline | Acknowledge within 24 hours and resolve within 7 days. This is the strictest regime (Intermediary Rules 2026), and it requires a staffed mailbox |
| Terms 11: confidentiality | For as long as the information remains confidential |

### C. Taken from approved commercial decisions (confirm they are still current)

Net 15 days (B-11); prices exclude tax (B-5); B2B only (B-5); 30 days' notice of a price increase (B-15); refunds
only by credit note, and none for unused annual commitment (B-1, B-12); trials not charged (SaaS.6). Where an Order Form
says otherwise, the Order Form prevails.

### D. Questions for qualified Indian legal counsel

1. Is Markedge a Data Processor for customers' employee data and a Data Fiduciary for its own data (the split the texts
   use)? Is Terms section 12 sufficient as the s.8(2) contract, or should a separate DPA be offered?
2. Intermediary status under IT Act s.2(1)(w) and safe harbour under s.79. Should the r.3(1)(c) periodic reminder to
   users (now every three months) be implemented?
3. Does the DPDP commencement fall on 13 May 2027 or 14 May 2027? How do SPDI obligations carry over once s.43A is
   omitted?
4. Does the MeitY press note of 24 Aug 2011 exempt a contract processor from SPDI r.5 and r.6? Is SPDI written consent
   needed for any data Markedge collects directly?
5. Children: young employees and nominees or dependants under 18. Is verifiable parental consent workable for the
   customer? The Fourth Schedule has no employment exemption.
6. Aadhaar: whether customers should store full numbers at all, whether masking is enough, and reg. 6(5) retention.
7. CERT-In direction (v): do the 5-year subscriber records apply to a SaaS provider? Can logs be kept for 180 days
   "within Indian jurisdiction" with the chosen hosting?
8. Liability caps against DPDP penalties (up to ₹250 crore), and the arbitration seat and venue.
9. A retention schedule: labour-code, tax, PF and ESI periods against DPDP erasure and the one-year log minimum.

### E. Operational items the texts depend on

| Item | State today | Recommended before the site goes public |
|---|---|---|
| Tenant deletion (Privacy section 11) | Built, but switched **off**; retention periods are not configured (D8-1). Customer data is kept until deletion is switched on | Decide D8, then switch on deletion with the two-operator process. Required for DPDP s.8(7) from 13 May 2027 |
| Website enquiries | No automatic purge. **Added now:** an operator can erase an enquiry (Enquiries → Delete, audited with the reason only) | Set a review routine, or a purge, for old enquiries |
| Unconverted sign-up applications | Kept indefinitely (D10-6) | Decide a retention period before opening registration |
| Grievance mailbox | Not set up | Staff it to meet 24 hours and 7 days |
| Sub-processor list | Not written down (no hosting, mail or SMS provider chosen) | Prepare it, so that "available on request" holds |
| CERT-In | Point of contact, NTP sync, 180-day logs (in India) | Infrastructure checklist (SaaS.12) |
| Cookie banner | "Asks first" by default; no trackers set | Keep "asks first". The editor warns otherwise |
| Sign-up terms | `signup.terms` and `signup.privacy_notice` have no value (D10-4) | Once approved, set them (Platform → Commercial policies) to `2026.1 https://<host>/terms-and-conditions` and `2026.1 https://<host>/privacy-policy` |
| In-app notice to employees | Not present; the policy relies on the employer's own notice | Optionally link the Privacy Policy from the sign-in page and from My profile |
| Session encryption | `SESSION_ENCRYPT=false`; the production check recommends turning it on | Turn it on in production |
| Backups | Not verified in production (SaaS.11) | The policy makes no backup promise beyond "overwritten in the normal cycle" |

## 5. Social profiles (footer)

The footer's social profiles were taken from the company's own website (markedgetechnologies.com, read on 29 Nov 2026):
- LinkedIn: https://www.linkedin.com/company/markedge-technologies-private-limited/home/
- X: https://x.com/MarkedgeTech
- YouTube: https://www.youtube.com/@MARKEDGE-TECHNO
- Instagram: https://www.instagram.com/markedgetechnologies/
- Facebook: https://www.facebook.com/markedgetechnologies

They are editable in Website → Footer → Legal and social, and they also feed the Organization `sameAs` structured data.

## 6. Keeping the texts current

The texts are ordinary CMS pages, so later edits are made in Website → Pages, and Publish puts them live. When a text
changes:
1. raise the block's **Version** and **Last updated**;
2. update `signup.terms` / `signup.privacy_notice` to the new version, so that applicants accept the current text;
3. for a material change, give customers the notice that Terms section 21 promises.

Re-check this register on **13 May 2027**, when most DPDP duties start, and whenever the DPDP Rules are amended.
