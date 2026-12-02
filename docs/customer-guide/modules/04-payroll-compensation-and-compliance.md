# Pay: payroll, compensation and statutory compliance

> **In this chapter:** how HumIQ calculates monthly pay, issues payslips, manages salary changes and prepares statutory returns, and what is still blocked before payroll can be used for real pay. **Who should read it:** business owners and buyers, payroll administrators, HR administrators and HR managers, auditors, and employees who want to see their pay.

Pay is where HumIQ turns people records into money. Payroll staff open a monthly payroll run, check every employee's result, have it approved by a second person and then issue payslips. HR proposes salary changes, which three more people must review, approve and apply before payroll uses them. Employees see their own pay, payslips and tax declarations. The compliance screens hold India's statutory rules (provident fund, state insurance, professional tax, labour welfare fund and income tax) and prepare the statutory returns from finished payroll. Every step records who did what and when.

> **Important — read this before you plan to run payroll in HumIQ.**
> - **No statutory rule is verified yet.** HumIQ ships its statutory rules as versioned data: 62 rule versions for nine laws (India: provident fund, ESI, gratuity, statutory bonus, wages under the Labour Codes, income tax on salary, professional tax for 19 states and labour welfare fund for 16 states; UAE: one pension rule). In the demonstration, **none of them is verified** against an official source (11 are in review, 51 are draft) and **7 regulatory notices are open**.
> - **Payroll cannot be finalised while it relies on an unverified rule.** "Verified-rule enforcement" is always on in production (and is on in the demonstration). Any employee whose pay uses an unverified rule, or a rule with an open regulatory notice, gets a *blocking issue*. The run cannot be validated or finalised, and no payslips are issued. You can see this in the demonstration screenshots below.
> - **Payroll is blocked in countries without rules.** HumIQ holds statutory rules only for India and one rule for the UAE. For any other country (for example the USA, the UK or EU countries) pay is blocked rather than paid with no tax or contributions.
> - **Gratuity is calculated on rules that are not verified either.** The salary breakup on an employee's record shows a monthly **gratuity provision** (inside or over the CTC, as the company chooses). At exit, the full and final settlement works out the gratuity and adds a **Gratuity** line by itself when the person is eligible — but only once the gratuity rule is verified; until then it shows a provisional amount for HR to check and add by hand.
> - **Statutory returns depend on all of the above.** Returns are built only from finalised payroll, and exporting a return is refused until the rules, registrations, establishments and file layouts it uses are verified. HumIQ never files anything with an authority; you file on the authority's portal and record the reference.
> - HumIQ is not yet generally released. **Confirm with Markedge (your provider)**: which statutory rules will be verified for your states before go-live and when; whether your country is supported for payroll; when the gratuity rule will be verified, so that the final settlement adds gratuity by itself; whether the return file layouts you need are verified; and how a parallel-run month (HumIQ beside your current payroll) will be organised. Prices, timelines and support terms are to be confirmed with the SaaS provider.

## Modules in this area

All Pay modules are under **People › Pay**. The area bar at the top shows the everyday modules — **Payroll overview**, **Payroll desk**, **Expense desk**, **Payroll runs**, **Payslips**, **Compensation changes**, **Tax declarations** and **Compliance control room** — and the **All in Pay** menu lists every module you may open (55 for a Payroll Admin and 70 for a Tenant HR Admin in the demonstration). An employee sees only **Declare investments**, **Compensation changes** and **Tax declarations**.

| Module | What it is for | Where to find it | Who uses it | Status |
|---|---|---|---|---|
| Payroll overview (payroll control room) | One-page view of payroll readiness, this month's runs and the checks before you run payroll | People › Pay › Payroll overview | Payroll Admin, Tenant HR Admin, Auditor (view) | Available |
| Payroll runs | Calculate, check, approve and finalise monthly pay | People › Pay › Payroll runs | Payroll Admin, Tenant HR Admin; Auditor views | Available with limitations (finalising blocked by unverified rules) |
| Payslips | Employees' payslips | People › Pay › Payslips | Everyone with an employee record (own only); payroll staff (all in scope) | Available with limitations (issued only after finalising; on-screen only) |
| Adjustments | One-off earnings, deductions, reimbursements, arrears and loss-of-pay days for a month | People › Pay › All in Pay › Adjustments | Payroll Admin, Tenant HR Admin | Available |
| Salary components | The building blocks of pay (Basic, HRA, allowances) and their formulas | People › Pay › All in Pay › Salary components | Payroll Admin, Tenant HR Admin | Available |
| Payroll Auditor | Automatic checks that flag unusual results in a run | People › Pay › All in Pay › Payroll Auditor | Payroll Admin, Tenant HR Admin | Available |
| Tax declarations, Declare investments | Employee's tax regime and investment declarations | People › Pay › Tax declarations; People › Pay › Declare investments | Employees (own); payroll staff verify | Available with limitations |
| Company statutory profiles (older setup) | Older per-company statutory settings | People › Pay › All in Pay › Company statutory profiles (older setup) | Payroll Admin, Tenant HR Admin | Available (older method) |
| Compensation changes | Salary changes moving through four people | People › Pay › Compensation changes | HR Manager, Tenant HR Admin, Payroll Admin, Auditor | Available |
| Pay review cycles | Annual increment, promotion or market adjustment for many people at once | People › Pay › All in Pay › Pay review cycles | Tenant HR Admin prepares; HR Manager reviews | Available |
| Pay budgets | Money set aside for salary increases | People › Pay › All in Pay › Pay budgets | Tenant HR Admin | Available |
| Pay ranges | Minimum, midpoint and maximum pay per grade | People › Pay › All in Pay › Pay ranges | Tenant HR Admin | Available |
| Salary structures | Which components make up pay, versioned by date | People › Pay › All in Pay › Salary structures | Tenant HR Admin (others view) | Available |
| Pay analytics | Pay totals and averages with small-group protection | People › Pay › All in Pay › Pay analytics | Tenant HR Admin, HR Manager, Payroll Admin, Executive, Auditor | Available |
| My compensation | An employee's own approved pay | Avatar menu › My compensation | Employees | Available |
| Compliance control room | Statutory readiness, rules and returns on one page | People › Pay › Compliance control room | Tenant HR Admin, Payroll Admin, Auditor (view) | Available |
| Compliance rules, Rule verification, Regulatory notices | The statutory rule library, its verification history and open notices | People › Pay › All in Pay › (Compliance) | Tenant HR Admin, Payroll Admin, Auditor (read only) | Available, read only for customers |
| Statutory registrations, Statutory profiles | Your registration numbers and which statutes apply to each establishment | People › Pay › All in Pay › (Compliance) | Tenant HR Admin | Available |
| EPF returns (ECR), ESI returns, Professional tax returns, LWF returns | Monthly statutory returns built from finalised payroll | People › Pay › All in Pay › (Compliance) | Tenant HR Admin | Available with limitations (gate blocks export; layouts unverified) |
| TDS statements (Form 138), TDS certificates (Form 130), TDS investment proofs, TDS deductor profiles | Income tax on salary: quarterly statement, annual certificate, proofs and the deductor | People › Pay › All in Pay › (Compliance) | Tenant HR Admin | Available with limitations |
| Export layouts | File formats used for statutory exports | People › Pay › All in Pay › Export layouts | Tenant HR Admin, Payroll Admin, Auditor (read only) | Available, none verified yet |
| Parallel payroll | Compare a finalised HumIQ month with your current payroll system | People › Pay › All in Pay › Parallel payroll | Tenant HR Admin | Available |

*Tenant Super Admin can open every module. Opening a module does not mean every button is available: each action has its own permission, explained in each section.*

---

## Payroll overview (payroll control room)

**Status:** Available

### Overview
The payroll overview is the starting page for payroll staff. It shows, in one place, how ready your data is for payroll, where each company's run stands this month, and a set of read-only checks to look at before you run payroll.

### Where to find it
- **Menu path:** People › Pay › Payroll overview
- **Who can open it:** Payroll Admin, Tenant HR Admin, Tenant Super Admin, Auditor
- **Set-up needed first:** companies, employees with an approved salary (see *Compensation changes*), bank accounts and PAN on employee records.

### The screen at a glance
![Payroll overview with readiness figures and the Demo Technologies card](../../assets/screenshots/pay-01-payroll-control-room.png)
*Figure 4.1 — The payroll overview for Arjun Bose, Payroll Admin, with the banner that payroll cannot be finalised while the statutory rules in force are unverified. Demonstration data (fictional).*

1. **Statutory banner** — "Payroll cannot be finalised yet: statutory rules are not verified", with the laws whose rules in force are not yet checked against official sources (here BONUS, CODE_WAGES, EPF, ESI, GRATUITY, LWF, PT and TDS). Runs can be calculated and reviewed; finalising waits until two platform administrators verify the rules a run uses. The banner disappears once every rule in force is verified.
2. **Run payroll** — opens the guided monthly run for a company and pay month. Its steps are **Pay month**, **Attendance**, **Pre-payroll checks**, **Run payroll**, **Review and approve**, **Close payroll**, **Publish payslips** and **Pay**.
3. **Pay cycle** — opens the pay cycle settings.
4. **Compliance control room** — opens the statutory side (see *Compliance control room*).
5. **Readiness figures** — **Employees without a salary**, **Without a primary bank account**, **Without PAN** and **Statutory rules in force**. Numbers that need attention before you run payroll are marked in amber.
6. **Company card** — one card per company for the current month, for example "Payroll for Dec 2026 · 1 Dec – 31 Dec 2026": the run's status, **Headcount**, **Without salary**, **Statutory profile**, **Net pay**, **Exceptions** and an **Open run** link.
7. **Before you run payroll** — "Read-only checks for each company's pay month. They inform and never stop a run; statutory thresholds come only from verified rules." Choose a **Company** (or **Every company**) and **Active employees only**. The checks are grouped **Needs a look**, **All clear** and **Not checked**; each shows how many employees it concerns, what it means, and a **CSV** download. Examples: "Attendance not processed", "Salary structure missing", "PAN missing", "UAN missing".

Below is the run register: **Period**, **Company**, **Status**, **Employees**, **Net pay**, **Exceptions** and an **Open** action for each run.

### Tasks
#### Task: Check readiness before the monthly run
**Purpose:** find gaps that would stop or distort payroll.
**Before you start:** you need payroll view access.
1. Open **People › Pay › Payroll overview**.
2. Look at **Employees without a salary**. Employees without an approved salary are not paid; ask HR to complete their compensation change.
3. Look at **Without a primary bank account** and **Without PAN**. Without a bank account payment will fail; without PAN, tax is deducted at the higher rate.
4. On each company card, check **Without salary** and **Statutory profile** ("Configured" or "Defaults (not configured)").
5. Under **Before you run payroll**, open each check in **Needs a look** and download its **CSV** to see who is affected.

**Expected result:** you know which records to fix before you calculate.
**How to verify:** after HR fixes records, the figures go down when you reload the page.
**Common mistakes:** treating "Statutory rules in force" as "verified". It counts rules that are in effect, verified or not.
**If it fails:** if the page does not open, ask your administrator for payroll access.

### Related modules
- **Payroll runs** — open and work through a run.
- **Compliance control room** — statutory readiness and returns.

---

## Payroll runs

**Status:** Available with limitations — finalising is refused while the run uses unverified statutory rules (all rules today), and payroll is blocked for countries without rules. Payroll is calculated monthly only.

### Overview
A payroll run is one month's pay for one company. HumIQ works out each employee's paid days (calendar days less days before joining or after leaving, absences and unpaid leave from attendance and leave, and manual loss-of-pay days), calculates each salary component, adds approved adjustments, applies the statutory deductions (EPF, ESI, professional tax, labour welfare fund, TDS) and records how every line was worked out. A run moves through fixed steps, and the person who opened the run cannot approve it.

**Loss of pay (LOP)** means days that are not paid, such as absence without leave. **Net pay** is what the employee receives after deductions. **Employer cost** is earnings plus employer contributions.

### Where to find it
- **Menu path:** People › Pay › Payroll runs
- **Who can open it:** Payroll Admin, Tenant HR Admin, Tenant Super Admin, Auditor (view only)
- **Who can do what (standard roles):**
  - Open, calculate, validate and set the payment date: Payroll Admin, Tenant HR Admin
  - Approve: Payroll Admin, Tenant HR Admin — but **never the person who opened the run**
  - Finalise, download the bank file, mark as paid, reopen: Payroll Admin, Tenant HR Admin
- **Set-up needed first:** salary components and a salary structure; an approved compensation for each employee; attendance processed for the month; statutory set-up (establishments, statutory profiles, registrations) — and, for production use, verified statutory rules.

### The screen at a glance
![A calculated payroll run with Recalculate, Validate and the run cockpit](../../assets/screenshots/pay-03-payroll-run.png)
*Figure 4.2 — A calculated run for November 2026, Demo Technologies. Demonstration data (fictional).*

1. **Recalculate** (called **Calculate** on a new run) — runs every employee through the calculation again. Earlier results for this run are replaced.
2. **Recalculate in background** — runs the same calculation in the background.
3. **Validate** — checks that no employee has a blocking issue.
4. **More** — further actions, such as **Set payment date**: it records the salary payment date, which decides which tax rule and tax year apply. A calculated run goes back to Draft and must be recalculated.
5. **Run cockpit** — "Where this payroll month stands, step by step." Six cards: **Inputs**, **Calculate**, **Verify** (optional), **Approve**, **Finalize and publish** and **Pay**. Each is marked **Done**, **Now** or **Next** and shows its counters, for example arrears, overtime, claims and holds under Inputs, or **Calculated**, **Not calculated yet**, **Blocking exceptions** and **Warnings** under Calculate.
6. **The current step** — here **Verify**: **Checked** (how many results someone has marked as checked) and **Validated**.

Further down the page: **Step tables** (the tables behind each step, to open or download as CSV), **Reminders** (what still waits on payroll, such as loan approvals or salary holds to release), **Run activity** (from the run's audit trail: calculations, approvals, finalization, payment, downloads and salary checks), the **Run** section (**Period**, **Covers**, **Company**, **Status**, **Employees with exceptions**, **Prepared by**, **Calculated at**, **Approved by**, **Finalized at**, **Paid at**, **Notes**) and the **Totals** section (**Employees**, **Gross**, **Total earnings**, **Total deductions**, **Net pay**, **Employer cost**, **PF (employee)**, **PF (employer incl. charges)**, **ESI (both)**, **Professional tax**, **TDS**, **LOP days**).

Other buttons appear in the page header when the run reaches the right step: **Approve**, **Finalize & generate payslips**, **Bank file**, **Mark as paid** and **Reopen**.

![Employees table of the run, every row marked exception](../../assets/screenshots/pay-04-run-employees.png)
*Figure 4.3 — The employees table at the bottom of the run page. Every employee has blocking issues because the statutory rules are not verified. Demonstration data (fictional).*

1. **Status** — **ok**, **warning** or **exception**. An exception blocks the run.
2. **Issues** — the reasons by name, each kind once (explained in the table below).
3. **Breakdown** (eye icon) — opens the detail for one employee.
4. **Mark as checked** (tick icon) — records that you have looked at this result; the **Verify** card counts them.

The other columns are **Code**, **Employee**, **Paid days**, **LOP**, **Gross**, **Deductions**, **Net**, **Pay mode**, **Hold** and **Checked**. On a normal screen the table is wider than the window: it scrolls sideways (**Pay mode**, **Hold** and **Checked** are to the right), and the row actions stay at the right edge as icons — point at an icon to see its name.

![Breakdown dialog showing the basis of each line and the list of exceptions](../../assets/screenshots/pay-05-entry-breakdown.png)
*Figure 4.4 — Breakdown for Priya Nair: each line keeps its basis (formula, days, rule version and source), and the Exceptions section lists the blocking reasons in full. Demonstration data (fictional).*

**What the issues mean**

| Shown as | Meaning | Blocks the run? |
|---|---|---|
| Statutory rule not yet verified | A statutory rule used for this employee is not verified against an official source | Yes, with enforcement on (always in production) |
| Statutory rule affected by a regulatory change | An open regulatory notice says the rule is out of date from a date in this period | Yes, with enforcement on |
| No statutory rule in force | A statute applies but HumIQ has no rule for that state and date; nothing was deducted | Yes, with enforcement on |
| No statutory rules for this country | HumIQ holds no statutory rules for the employee's country | Yes, with enforcement on |
| No state for professional tax | Professional tax applies but the establishment has no state | Yes, with enforcement on |
| No salary assignment / Salary structure has no components / Formula error / Negative net pay | Missing or broken pay set-up | Yes |
| Attendance not processed | No processed attendance this month; no attendance LOP applied | No (warning) |
| PAN missing (TDS applies) | Tax deducted at the higher rate | No (warning) |
| No primary bank account | Payment will fail | No (warning) |

### Tasks
#### Task: Open and calculate a payroll run
**Purpose:** produce this month's results for one company.
**Before you start:** attendance for the month is processed, adjustments are entered, and employees have approved compensation.
1. Open **People › Pay › Payroll overview** (or **Payroll runs**) and click **Run payroll**.
2. Choose the **Company** and the **Pay month**, then click **Next: Attendance**.
3. Work through the steps in order: **Attendance**, **Pre-payroll checks** and **Run payroll**.
4. On the run page, click **Calculate** and confirm.
5. HumIQ shows "Calculated for *N* employee(s); *M* with exceptions". The run is now **Calculated**.

**Expected result:** every employee of the company who was employed during the month appears on the **Employees** tab with paid days, gross, deductions and net.
**How to verify:** compare **Employees** in Totals with the company headcount on the payroll overview; open **Breakdown** for a few people.
**Common mistakes:** opening a second run for the same month — HumIQ simply opens the existing unfinished run. People who have not joined yet (pre-employees, onboarding) are never included.
**If it fails:** "*Month* is closed. Reopen the finalized run to change it." means the month was already finalised. "A *status* run cannot be recalculated. Reopen it first." means the run is approved or finalised.

#### Task: Fix exceptions and validate
**Purpose:** clear blocking issues so the run can be approved.
1. In the employees table, filter **Status** to **Exception**.
2. Click **Breakdown** and read the **Exceptions** section. Click **Mark as checked** on each result you have looked at.
3. Fix the cause (for example ask HR to complete a salary, process attendance, add an adjustment).
4. Click **Recalculate**, then **Validate**.

**Expected result:** "Run validated; ready for approval". The run is **Validated**.
**If it fails:** "*N* employee(s) have blocking exceptions. Fix the inputs and recalculate." If the exceptions are statutory (unverified rule, change pending, rule missing, unsupported country), you cannot fix them yourself: the rules must be verified by Markedge. Contact your administrator.

#### Task: Approve, finalise and pay
**Purpose:** lock the month, issue payslips and record payment.
**Before you start:** the run is Validated. The approver must be a different person from the one who opened the run.
1. The approver opens the run and clicks **Approve**, optionally adds a **Note**, and confirms. The run is **Approved**.
2. A person with finalise rights clicks **Finalize & generate payslips** and confirms.
3. HumIQ re-checks everything: the run was calculated on the current calculation version, every statutory rule used is verified and unchanged with no open notice, there are no blocking issues, totals reconcile and no employee's approved compensation changed since calculation. It then locks attendance for the month, closes the period and issues payslips.
4. Click **Bank file** to download the salary payment file (CSV). Make the payment through your bank, outside HumIQ.
5. Click **Mark as paid**, choose **Paid on** and confirm. The run is **Paid**.

**Expected result:** "Run finalized; payslips generated"; employees are notified in HumIQ and see their payslip.
**How to verify:** **Finalized at** and **Paid at** are filled in; the **Payslips** list shows the new payslips.
**Common mistakes:** sharing the bank file by e-mail. It contains full account numbers and its download is recorded in the audit trail.
**If it fails:**
- "The person who prepared the run cannot approve it." — ask a second payroll person.
- "Statutory rules are not verified for production finalization: …" — the run used unverified rules. This is expected today; see the Important note.
- "Compensation changed for *N* employee(s) since the run was calculated; recalculate before finalizing." — a salary change was applied; reopen and recalculate.
- "Run totals do not reconcile with its entries; recalculate before finalizing."

#### Task: Reopen a run
**Purpose:** correct a run after approval or finalisation.
1. Open the run and click **Reopen**.
2. Enter a **Reason** (required) and confirm.
3. An approved run returns to **Draft** for recalculation. A finalised, unpaid run returns to **Draft**: payslips are withdrawn, attendance is unlocked and the month reopens.

**Common mistakes:** trying to reopen a **Paid** run — this is not allowed. Pay the difference next month as an **Arrear** or **Recovery** adjustment.

### Statuses explained
| Status | Meaning | What happens next |
|---|---|---|
| Draft | Run opened, not calculated (or reopened) | Calculate |
| Calculated | Results exist; may have exceptions | Fix, recalculate, then Validate |
| Validated | No blocking issues | A second person approves |
| Approved | Approved by someone other than the preparer | Finalise, or reopen to Draft |
| Finalized | Period closed, attendance locked, payslips issued | Bank file, Mark as paid, or reopen (with reason) |
| Paid | Payment recorded | Final; corrections go into a later month |

**Flowchart — Monthly payroll run.** The real steps of a run and who may act. *Roles:* Payroll Admin or Tenant HR Admin (preparer, finaliser), a second payroll person (approver). *Starts:* a run is opened for a company and month. *Ends:* the run is Paid.

```mermaid
flowchart TD
    A["Preparer clicks Run payroll and chooses the company and month"] --> B["Run is Draft"]
    B --> C["Calculate or Recalculate"]
    C --> D["Run is Calculated"]
    D --> E{{"Any employee with a blocking issue, including an unverified statutory rule?"}}
    E -- "Yes" --> F["Fix inputs. Statutory issues need verified rules from Markedge"]
    F --> C
    E -- "No" --> G["Validate: run is Validated"]
    G --> H{{"Approver is a different person from the preparer?"}}
    H -- "No" --> I["Approval refused"]
    H -- "Yes" --> J["Approve: run is Approved"]
    J --> K{{"Every statutory rule used verified, unchanged and without an open notice?"}}
    K -- "No" --> L["Finalising refused. Reopen returns the run to Draft"]
    L --> B
    K -- "Yes" --> M["Finalize: period closed, attendance locked, payslips issued"]
    M --> N["Mark as paid: run is Paid and cannot be reopened"]
    M -- "Reopen with a reason" --> B
```

### Example from everyday work
*Illustrative scenario.* At the end of November, Arjun Bose (Payroll Lead, Demo Technologies) opens the November run and calculates it. The payroll overview had already warned him that 15 employees have no salary yet, so he asks Kavya Menon's HR team to complete their compensation. After recalculating, every employee still shows **exception**: the Breakdown lists "not verified against an official source" for the EPF, ESI, professional tax, labour welfare fund and TDS rules. Arjun knows this is expected until Markedge verifies the rules, so he records the November figures as a trial and does not try to finalise.

### Related modules
- **Adjustments** — one-off amounts for the month.
- **Compensation changes** — the approved salaries a run uses.
- **Payroll Auditor** — automatic checks on a run.
- **Compliance control room** — returns built from finalised runs.

---

## Payslips

**Status:** Available with limitations — payslips are created only when a run is finalised (blocked today while rules are unverified). Payslips are shown on screen; there is no PDF download. The demonstration has no payslips yet for this reason.

### Overview
A payslip is a fixed copy of the employee's result taken at finalisation. It does not change if records change later; it is withdrawn only if the run is reopened. Each payslip has a number in the form PS-YYYYMM-*employee code*. Every time someone opens a payslip, HumIQ records it in the audit trail.

### Where to find it
- **Menu path:** People › Pay › Payslips. Employees also see their latest payslip on **My Day** (button **View payslip** when one exists) and get a notification when a payslip is issued. Former employees with the Alumni role see recent payslips in the alumni portal.
- **Who can open it:** every person with an employee record (own payslips only); Payroll Admin, Tenant HR Admin and Auditor see all payslips within their organisation scope. A manager sees nothing through the reporting line alone.
- **Set-up needed first:** a finalised payroll run.

### The screen at a glance
The list shows **Number**, **Period**, **Code**, **Employee**, **Gross**, **Net pay** and **Generated at**, with a search box. Opening a payslip shows:
- a header "*Company* · Payslip for *period*" with **Number**, **Employee**, **Code**, **Designation**, **Department**, **Joined**, **PAN**, **UAN**, **Bank**, **Account**, **Paid days** and **LOP days**;
- **Earnings** and **Deductions** with their totals;
- **Net pay** and **In words**;
- **Employer contributions** and **Tax computation** (folded sections).

![My Day for an employee: Latest payslip card and the Tax declaration reminder](../../assets/screenshots/pay-11-my-day-pay.png)
*Figure 4.5 — Priya Nair's My Day: (1) the Latest payslip card, which shows "No payslip yet." until a run is finalised; (2) the Tax declaration reminder. Demonstration data (fictional).*

### Tasks
#### Task: View my payslip (employee)
1. Open **My Day** from the avatar menu and click **View payslip**, or open **People › Pay › Payslips**.
2. Click the payslip for the month.
3. Open **Tax computation** to see how tax was estimated.

**Expected result:** you see only your own payslips.
**If it fails:** "No payslips yet" means the month's payroll has not been finalised. Ask your payroll team. If the **Bank account missing** or **PAN not on file** items show on My Day, ask HR to add them.

### Related modules
- **Payroll runs** — payslips are issued at finalisation and withdrawn on reopen.
- **Tax declarations** — affect the tax shown on the payslip.

---

## Adjustments

**Status:** Available

### Overview
Adjustments are one-off amounts for one employee in one month: an extra earning, a deduction, a non-taxable reimbursement, an arrear for an earlier month, a recovery, a correction, or loss-of-pay days. Only adjustments in an **open** month can be added, changed or deleted. Your administrator can switch on a setting so that new adjustments wait for approval by a second person.

### Where to find it
- **Menu path:** People › Pay › All in Pay › Adjustments
- **Who can open it:** Payroll Admin, Tenant HR Admin, Tenant Super Admin, Auditor (view)
- **Set-up needed first:** the employee and an open payroll month.

### The screen at a glance
![Create Payroll Adjustment form filled with a fictional referral bonus](../../assets/screenshots/pay-09-adjustment-form.png)
*Figure 4.6 — The Create Payroll Adjustment form at its second step, filled with fictional values and cancelled. Demonstration data (fictional).*

1. **Steps** — **Employee and period**, **Adjustment** and **Review**.
2. **Type** — the kind of adjustment (see the task below).
3. **Amount** — in rupees; for loss of pay the field is **Days**.

List columns: **Period**, **Code**, **Employee**, **Status** (approved or pending), **Type**, **Name**, **Amount**, **Note**; filter by **Type**. Row actions: **Approve** (only for pending adjustments, by someone other than the creator), **Edit** and **Delete** (open months only).

### Tasks
#### Task: Add an adjustment
1. Open **People › Pay › All in Pay › Adjustments** and click **New payroll adjustment**.
2. **Employee and period:** choose the **Employee** and the **Period** ("Only open periods are listed"), both required. Click **Next**.
3. **Adjustment:** choose the **Type** (required): **Additional earning**, **Additional deduction**, **Loss of pay (days)**, **Reimbursement (non-taxable)**, **Arrear (earning for an earlier period)**, **Recovery (deduction for an earlier period)** or **Correction**.
4. Optionally choose a **Component** (or leave **Ad hoc**). Statutory components cannot be chosen.
5. Enter **Name** and **Amount** (required; for loss of pay the field is **Days**). For an earning, set **Taxable**. Add a **Note**. Click **Next**.
6. On **Review**, check every detail and create the adjustment.

**Expected result:** the adjustment appears with status **approved** (or **pending** if your organisation requires approval) and is included the next time the run is calculated.
**Common mistakes:** forgetting to recalculate the run after adding an adjustment.
**If it fails:** "The payroll period is closed; record an arrear or recovery in an open period instead."

---

## Salary components and the formula engine

**Status:** Available

### Overview
Salary components are the building blocks of pay: Basic, House rent allowance, Conveyance allowance, Special allowance, Bonus, Salary advance recovery and any you add. Each component is an earning, deduction, employer contribution or reimbursement, and is either a **fixed amount** taken from the employee's compensation or a **formula**. Formulas use simple arithmetic only, for example `basic * 0.50`. Statutory lines (provident fund, state insurance, professional tax, labour welfare fund and TDS) are never configured here: they come from the statutory rules, and their codes are reserved.

### Where to find it
- **Menu path:** People › Pay › All in Pay › Salary components
- **Who can open it:** Payroll Admin, Tenant HR Admin, Tenant Super Admin, Auditor (view). Creating and editing needs payroll management rights (Payroll Admin, Tenant HR Admin).

### The screen at a glance
![New salary component form with a formula](../../assets/screenshots/pay-07-salary-component-form.png)
*Figure 4.7 — A new component with a formula, step 1 of 5, not saved. Demonstration data (fictional).*

1. **Code** — referenced in formulas as its lowercase name (for example `basic`). HumIQ shows **Available** when the code is free. Codes reserved for statutory lines are refused.
2. **Calculated** — **Fixed amount from the salary assignment**, **Formula**, or **Employee input used by formulas, never paid**.
3. **Formula** — "The default formula for every structure; a structure can override it." Variables: `ctc_annual`, `ctc_monthly`, `paid_days`, `lop_days`, `days_in_period`, `pf_employer` and any earlier component code in lowercase. Functions include `min`, `max`, `round`, `floor`, `ceil`, `abs`, `if(cond, a, b)` and `lookup` (for example `lookup(grade, "G1", 1600, 2400)`). Each structure checks the names it uses when its draft is saved.
4. **Properties** — the second step: **Taxable**, **PF wages**, **ESI wages**, **Part of CTC**, **Part of gross**, **Recurring** ("Off = paid only through adjustments"), **Prorated for LOP**, **Arrear eligible**, **Transfer allowance** and **Status**.
5. **Formula guide** — explains the names and functions you can use.

The third step, **Statutory wages, display and processing**, sets **Professional tax wages** and **LWF wages** (as part of gross, yes or no), **Counts for the ESI ceiling**, **Nature of payment** (Fixed or Variable), **Show on the payslip**, **Show on the salary register**, **Pay in the joining month**, **Pay in the exit month** and **Rounding**. **Applies to** decides which companies use the component, and **Review** lists every detail.

The list shows **#** (sort order), **Name**, **Code**, **Type**, **Method**, **Formula**, **Taxable**, **PF**, **ESI**, **Prorate**, **Statutory** and **Status**.

### Tasks
#### Task: Add a salary component
1. Click **New salary component**.
2. On **Component**, enter **Name**, **Code**, **Type**, **Classification**, **Calculated** (all required) and a **Sort order** — "in a structure, a formula uses only the rows above it".
3. If **Calculated** is **Formula**, enter the **Formula**. Click **Next**.
4. Set the **Properties**, then **Statutory wages, display and processing** and **Applies to**.
5. On **Review**, check every detail and create the component.
6. Add the component to a salary structure (see *Salary structures*) so that payroll uses it.

**Common mistakes:** referring in a formula to a component that comes later in the sort order.
**If it fails:** "This code is reserved for a statutory line." Choose another code. When you edit an existing component, enter a **Reason for change**; if your organisation requires approval for configuration changes, the change waits in the Configuration Change Centre and the component stays unchanged until approved.

---

## Payroll Auditor

**Status:** Available

### Overview
The Payroll Auditor checks a calculated run against fixed rules and thresholds and lists anything unusual for a person to review: bank accounts shared by several employees (possible duplicate payment), blocking exceptions, zero or negative net pay, deductions above 60% of gross, more than 10 loss-of-pay days, a missing bank account, missing PAN while tax is deducted, net pay changing by more than 30% from the last finalised run, TDS more than doubling, salary revisions above 50% in the month, employees missing from the previous finalised run, and employees who left before the month started. It only reads; it never changes pay. Despite the name "AI Payroll Auditor", the checks are fixed rules computed inside HumIQ.

### Where to find it
- **Menu path:** People › Pay › All in Pay › Payroll Auditor
- **Who can open it:** Payroll Admin, Tenant HR Admin, Tenant Super Admin (the feature can be switched off by your administrator).

### The screen at a glance
![Payroll Auditor showing high, medium and low findings](../../assets/screenshots/pay-06-payroll-auditor.png)
*Figure 4.8 — Findings for the November run. Demonstration data (fictional).*

1. **Choose run** — pick any calculated, validated, approved, finalised or paid run.
2. **Payroll run** — the run (for example "Nov 2026 · Demo Technologies"), its employees, net pay and status, and the thresholds used ("System-generated indicators for a reviewer.").
3. **Counts** — how many **High**, **Medium** and **Low** findings.
4. **Findings** — most severe first, each with its severity, the employee, what looks unusual and the evidence.

### Task: Review a run before approval
1. Open **Payroll Auditor**, click **Choose run** and select the run.
2. Work through **high** findings first, then **medium** and **low**.
3. Fix causes in the source records and recalculate the run.

---

## Tax declarations and TDS investment proofs

**Status:** Available with limitations — proof records are kept for checking but do not change the tax calculation; the tax estimate uses the declared amounts.

### Overview
For income tax on salary (TDS — tax deducted at source), each employee chooses a **tax regime** for the financial year and declares investments and deductions in a guided form, **Declare investments**. The **new regime** is the default. Chapter VI-A deductions (such as 80C) and the HRA (house rent allowance) exemption apply only in the **old regime**. The employee can save a draft and finish later, then submits the declaration to payroll. Payroll staff check the proofs and mark the declaration **Verified**; after that the employee can no longer change it.

### Where to find it
- **Tax declarations — menu path:** People › Pay › Tax declarations (the list) and People › Pay › **Declare investments** (the guided form; also the **Declare investments** button on the list). **Who can open it:** every person with an employee record (own declaration only); Payroll Admin, Tenant HR Admin and Auditor see everyone's. Only Payroll Admin and Tenant HR Admin can set the status or click **Verify**. My Day shows a **Tax declaration** reminder ("Choose your regime and declare investments for 2026-27").
- **TDS investment proofs — menu path:** People › Pay › All in Pay › TDS investment proofs. **Who can open it:** Tenant HR Admin, Tenant Super Admin.

### The screen at a glance
![Declare investments, first step, for Priya Nair](../../assets/screenshots/pay-10-tax-declaration-form.png)
*Figure 4.9 — Priya Nair starting her declaration, with the old regime chosen (not saved). Demonstration data (fictional).*

1. **Financial year** — for example 2026-27 ("April to March"), with the declaration's status ("Status: not started yet.").
2. **Steps** — **Start** (tax regime), **Rent** (HRA), **80C savings**, **NPS**, **Health insurance**, **Education loan**, **Donations**, **Savings interest**, **Home loan**, **Other income**, **Previous job** and **Review**.
3. **Which tax regime do you choose?** — **New regime (default)** or **Old regime**, each with a plain explanation. "You can change your choice until payroll verifies your declaration."
4. **Save and finish later** — keeps what you entered as a draft.
5. **Next** — goes to the next step.

In each step you tick what applies to you this year and enter the amount, for example **Public Provident Fund (PPF)** or **Life insurance premium** under 80C. Under the new regime most steps show "You chose the new regime" with a reminder that the section does not reduce your tax. **Previous job** asks for the salary and tax from another employer earlier in the year. The last step, **Check and submit**, lists every answer, shows **What payroll counts when you submit**, and asks you to confirm "I declare that these amounts are true, and I will give payroll the proofs when asked." It has **Save as draft** and **Submit to payroll**.

The **Tax declarations** list shows **FY**, **Code**, **Employee**, **Regime**, **Declared total** and **Status**. Payroll staff also see saved views (**Proposed investments to verify**, **Verified**, **Draft (not yet submitted)**) and **Submit proof for an employee**.

### Tasks
#### Task: Declare my regime and investments (employee)
1. Open **People › Pay › Declare investments** (or click **Go** next to **Tax declaration** on My Day, or **Declare investments** on the Tax declarations list).
2. Choose the **Financial year**.
3. On **Start**, choose your regime and click **Next**.
4. In each step, tick what applies to you and enter the annual amount; leave a step empty if nothing applies. For the HRA exemption, fill in **Rent**. If you joined from another employer this year, fill in **Previous job**.
5. Click **Save and finish later** at any time to keep a draft.
6. On **Check and submit**, check every answer, tick the declaration and click **Submit to payroll** (or **Save as draft**).

**Expected result:** your declaration appears in **Tax declarations** and is used from the next payroll calculation.
**Common mistakes:** declaring 80C amounts under the new regime — they do not reduce your tax there. You can change your declaration until payroll verifies it.

#### Task: Record and verify a proof (payroll)
1. Open **People › Pay › All in Pay › TDS investment proofs** and click **New tds employee investment**.
2. Enter **Employee** (search by employee code), **Financial year** (for example 2026-27), **Section**, **Description** and **Declared amount**, then create.
3. When the evidence arrives, click **Verify proof** on the row, enter **Proof amount**, set **Proof status** to **Verified** or **Rejected**, add **Notes** and confirm.
4. If the verified amount differs from the declaration, edit the employee's declaration amount so payroll uses the right figure.
5. In **Tax declarations**, click **Verify** on the declaration.

**If it fails:** "You cannot verify your own investment proof." — another person must verify it.

### Statuses explained
| Item | Statuses |
|---|---|
| Tax declaration | Draft → Submitted (by the employee with **Submit to payroll**) → Verified (locked for the employee) |
| Investment proof | Pending → Verified or Rejected |

**Flowchart — Employee tax declaration and proof.** *Roles:* Employee, Payroll Admin, Tenant HR Admin. *Starts:* the employee opens Tax declarations. *Ends:* the declaration is Verified.

```mermaid
flowchart TD
    A["Employee opens People, Pay, Declare investments"] --> B["Choose the financial year"]
    B --> C["Start: choose the regime"]
    C --> D{{"Old regime chosen?"}}
    D -- "Yes" --> E["Tick what applies and enter annual amounts, for example 80C or rent"]
    D -- "No" --> F["Previous job: earlier employer's salary and tax, if any"]
    E --> F
    F --> G["Check and submit: Submit to payroll, or Save as draft"]
    G --> H["Next payroll calculation uses the declaration in the tax estimate"]
    G --> I["Tenant HR Admin records each proof in TDS investment proofs"]
    I --> J{{"Proof checked by someone other than the employee"}}
    J -- "Verified" --> K["Proof amount recorded. Declaration corrected if the amount differs"]
    J -- "Rejected" --> L["Payroll tells the employee, who corrects the declaration while it is not verified"]
    K --> M["Payroll Admin clicks Verify on the declaration"]
    M --> N["Verified: the employee can no longer edit it"]
```

---

## Compensation changes (four-person approval)

**Status:** Available

### Overview
An employee's salary in HumIQ is changed only through an approved **compensation change**. **CTC** (cost to company) is the total annual cost of the employee's pay. Four different people must act on every change: a **proposer**, a **reviewer**, an **approver** and an **executor** who writes the approved change into the salary history. Nobody can act on their own compensation, whatever their role. Payroll then uses only approved, applied compensation. Changes are visible to people with full compensation access and to the people with a duty on that change — never to the employee concerned, who sees only the result on **My compensation**.

With the standard roles: **HR Manager** can propose and review; **Tenant HR Admin** can propose, review, approve and execute (but only one step per change); **Payroll Admin** can execute. So you need at least four people, for example two HR Managers, one Tenant HR Admin and one Payroll Admin. Your administrator can adjust roles.

### Where to find it
- **Menu path:** proposals start on the employee's record: **People › Lifecycle › Employees** (or the search bar at the top) → open the employee → **Rewards** → **Revise salary**. The list of all changes is **People › Pay › Compensation changes**.
- **Who can open the list:** HR Manager, Tenant HR Admin, Payroll Admin, Tenant Super Admin, Auditor (all changes in scope). Ordinary employees can open the page but see only changes where they have a duty, so it is normally empty for them.

### The screen at a glance
![Rewards on Priya Nair's employee record](../../assets/screenshots/pay-18-employee-compensation-tab.png)
*Figure 4.10 — Rewards on an employee record: the current salary, seen by Neha Kapoor (HR Manager). Demonstration data (fictional).*

1. **Rewards** — the part of the employee's record that holds pay: the salary in force and its breakup, how it moved since joining, the salary requests and the payslips.
2. **Revise salary** — starts a compensation change (see below).
3. **Edit salary in force** — corrects the salary currently in force.
4. **Print breakup** — a printable salary breakup.
5. **Salary history** — next to it, **Audit trail**. Opening Rewards is recorded in the audit trail.

The **Current salary** card shows **Annual CTC**, the monthly amount, the structure and the date it applies from, and where the monthly CTC goes (**Take-home**, **Deductions**, **Employer contributions**). **Breakup a month** lists **Earnings**, **Deductions** and **Employer contributions**, with amounts over and above the CTC (for example PF admin and EDLI charges, and the gratuity provision). A deduction made only in some months is not part of the monthly figures: the notes under the breakup name it with its months, for example "Deducted only in Dec: 50 from the employee and 100 by the employer (Labour welfare fund – Karnataka …), so it is not in the monthly figures." Further down: **Statutory**, **Checks and payment**, **Revisions since joining**, the **Salary history** table (**From**, **To**, **Type**, **Structure**, **Annual CTC**, **Change**, **Monthly**, **Variable target**, **Fixed components (monthly)**, **Range position**, **Reason**, **Approved by**, with **Compare** on each row and **Propose from position** above it — it prefills a draft from the approved pay range of a position and moves nobody) and **Compensation changes** for this employee.

![Revise salary form, Salary details step](../../assets/screenshots/pay-19-propose-compensation-change.png)
*Figure 4.11 — The Revise salary form at its Salary details step, filled with fictional values (a 10% hike on CTC) and cancelled. Demonstration data (fictional).*

The form has four steps: **Employee statutory**, **Salary details**, **Compare** and **Review**. On **Salary details**, **The salary in force → with this change** shows the annual CTC, gross pay a month and net pay a month (take-home) before and after, with the change in rupees and per cent. The figures are worked out the same way as the breakup on **Rewards**, so the take-home in force here (68,800 for Priya Nair) is the take-home shown on her Rewards; a deduction made only in some months, such as the Karnataka labour welfare fund in December, is left out of both and named with its months in the notes.

![Compensation changes list](../../assets/screenshots/pay-20-compensation-changes.png)
*Figure 4.12 — The Compensation changes list for Kavya Menon (Tenant HR Admin). Demonstration data (fictional).*

1. **Status** — see the table below.
2. **Proposed CTC** — with **From CTC** and **Annual increase**.
3. **Proposed by** — with **Approved by** and **Request date**.
4. **Views** — saved lists such as **Waiting for review**, **Reviewed, waiting for approval**, **Approved, to execute**, **Scheduled** and **In force (revisions)**.

Tabs above the list: **All**, **Pending**, **Approved** and **Rejected**. The toolbar also has **Report**, **Upload** and the filters (**Status** and **Type**). Names in **Proposed by** and **Approved by** wrap; the table scrolls sideways to its last columns, and the row actions stay at the right edge as icons (point at one to see its name). Each row has **Print breakup**, and the steps you may take on that change: **Submit for review**, **Mark reviewed**, **Approve**, **Reject**, **Return to proposer**, **Execute (schedule)**, **Cancel**.

### Tasks
#### Task: Propose a salary change (proposer)
1. Open **People › Lifecycle › Employees**, open the employee, then click **Rewards**.
2. Click **Revise salary**.
3. **Employee statutory:** read the statutory details payroll will apply (PF, ESI, PT, LWF and the tax regime) and click **Next**.
4. **Salary details:** fill in the required fields: **Change type** (for example **Annual increment**, **Promotion-related increase**, **Market adjustment**, **Correction**), **Salary effective from**, **Salary structure (pay group)** (or keep the structure in force), **Revise on** (**CTC**, **Gross pay** or **Net pay (take-home)**), **How** (**Hike %**, **New amount**, or **Keep the salary in force (structure change only)**), the hike or amount, and **Reason (shown with the change)**. Optional: **Variable pay target (a year)**, **Fixed amounts and inputs** (for example CONV = 1600) and **Internal notes (never shown to the employee)**.
5. Leave **Submit for review now** on (or switch it off to save a draft): "Either way a reviewer, an approver and an executor (other people) decide it."
6. Check **Compare** (every component, before and after) and **Review**, then submit.

**Expected result:** "Compensation change submitted for review" with a reference. Reviewers are notified in HumIQ.
**If it fails:** messages explain the problem, for example "Structure STANDARD has no approved version in force on *date*.", "Annual CTC must be positive.", "Compensation cannot start after the employee's exit date (…)", "No one proposes, reviews, approves or executes their own compensation."

#### Task: Review, approve and execute
1. **Reviewer** (not the proposer): in **Compensation changes**, open the row's actions and click **Mark reviewed** (optional note). Status becomes **Under review**.
2. **Approver** (neither proposer nor reviewer, with approval rights): click **Approve**. If the change is linked to a budget, the increase is charged to it; an increase larger than what is left is refused.
3. **Executor** (none of the three before): click **Execute (schedule)**. If the effective date is today or earlier the change is **Effective** at once; otherwise it is **Scheduled** and becomes **Effective** automatically on its date (a daily process).
4. At any pending step, a reviewer or approver can **Reject** (reason required) or **Return to proposer** (note required).

**Expected result:** the new row appears in the employee's **Salary history** and payroll uses it from the effective date.
**Common mistakes:** choosing an effective date inside a month whose payroll is already finalised — this is refused; pay the difference as an arrear adjustment instead.
**If it fails:** "The compensation in force on *date* has changed since this change was submitted; return it to the proposer." means someone else changed the salary in the meantime.

### Statuses explained
| Status | Meaning | What happens next |
|---|---|---|
| Draft | Saved by the proposer, not submitted | Proposer submits or cancels |
| Submitted | Waiting for review | A reviewer marks it reviewed, rejects or returns it |
| Under review | Reviewed, waiting for approval | An approver approves, rejects or returns it |
| Approved | Decided, not yet applied | An executor executes it; an approver may cancel |
| Scheduled | Written to the salary history with a future date | Becomes Effective on its date; an approver may cancel until then |
| Effective | In force | Final; later changes create a new row |
| Rejected / Cancelled | Stopped, with a reason | Nothing further |

**Flowchart — Compensation change approval.** *Roles:* proposer, reviewer, approver and executor — four different people. *Starts:* a proposal on the employee record. *Ends:* the change is Effective.

```mermaid
flowchart TD
    A["Proposer: HR Manager or Tenant HR Admin opens Rewards"] --> B["Revise salary"]
    B --> C{{"Submit for review now?"}}
    C -- "No" --> D["Draft: proposer edits, then Submit for review"]
    D --> E["Submitted"]
    C -- "Yes" --> E
    E --> F["Reviewer, a second person: Mark reviewed"]
    F --> G["Under review"]
    G --> H["Approver, a third person with approval rights: Approve"]
    H --> I["Approved: budget charged if one is linked"]
    I --> J["Executor, a fourth person such as the Payroll Admin: Execute"]
    J --> K{{"Effective date today or earlier?"}}
    K -- "Yes" --> L["Effective: payroll uses the new pay"]
    K -- "No" --> M["Scheduled: becomes Effective on its date"]
    M --> L
    E -- "Reject or Return to proposer" --> N["Rejected, or back to Draft with a note"]
    G -- "Reject or Return to proposer" --> N
```

### Example from everyday work
*Illustrative scenario.* Neha Kapoor (HR Business Partner, Demo Technologies) proposes an annual increment for Priya Nair from 1 November. A second HR manager reviews it, Kavya Menon (Head of People) approves it, and Arjun Bose (Payroll Lead) executes it. Because the date is in the future, the change shows **Scheduled** until 1 November, then **Effective**. Priya sees the new figure on **My compensation** from the effective date, but never the proposal, the reason or the internal notes.

---

## Compensation cycles, budgets, pay ranges and salary structures

**Status:** Available

These screens let HR plan pay for many people at once. Each one is created by one person and approved by another.

| Screen | What you store there | Path | Who |
|---|---|---|---|
| Pay review cycles | A bulk round of changes (**Annual increment cycle**, **Promotion cycle**, **Market adjustment cycle**) for a company, optionally a unit or location, with a **Default increase %** or **Increase % by finalized rating label** from a finalised performance cycle | People › Pay › All in Pay › Pay review cycles | Tenant HR Admin prepares; HR Manager or Tenant HR Admin reviews; Tenant HR Admin approves; Payroll Admin or Tenant HR Admin executes — four people |
| Pay budgets | An amount of annual CTC increase for a company and period, in one currency. **Planned vs actual** shows budget, planned, approved, committed, actual and variance | People › Pay › All in Pay › Pay budgets | Tenant HR Admin creates and closes; another person with approval rights approves |
| Pay ranges | **Minimum**, **Midpoint**, **Maximum** for a **Grade**, optionally narrowed by structure, company, job family or designation; used to show range position and compa-ratio (pay divided by midpoint) | People › Pay › All in Pay › Pay ranges | Tenant HR Admin drafts and submits; a second person approves |
| Salary structures | Which salary components make up pay, in which order, from which date. Each structure has dated **Versions**; an approved version never changes — a correction is a new version. **Change components** opens the salary structure builder in five steps (**Name and company**, **How pay is set**, **Components**, **Check**, **Save**) | People › Pay › All in Pay › Salary structures | Tenant HR Admin creates and edits drafts; a second person approves. Payroll Admin, HR Manager and Auditor view |

![Versions of the Standard salary structure](../../assets/screenshots/pay-08-salary-structure-versions.png)
*Figure 4.13 — The Versions tab of the Standard structure, seen by Kavya Menon. (1) **Change components** opens the salary structure builder for this structure; (2) the version status; (3) **Components** lists the components in that version; (4) **Preview** shows that version. Above, the structure itself is a three-step form: **Salary structure**, **Applies to** and **Review**. Demonstration data (fictional).*

**Statuses:** cycles — Draft, Submitted, Under review, Approved, Executed, Rejected, Cancelled; budgets — Draft, Approved, Closed; pay ranges — Draft, Pending approval, Approved, Superseded, Archived; structure versions — Draft, Pending approval, Approved — scheduled, Active, Superseded, Archived.

#### Task: Run an annual increment cycle (generic steps)
1. Open **Pay review cycles** and click **New cycle**. Enter **Code**, **Name**, **Cycle type**, **Company**, **Effective from** and **Default increase %** (required); optionally a unit, location, **Budget (optional)** and a finalised performance cycle with **Increase % by finalized rating label**.
2. Open the cycle and click **Populate**. HumIQ takes a snapshot of eligible employees (never the preparer) and proposes each line.
3. On the **Employees and proposed compensation** tab, click **Adjust** to change a line while the cycle is a draft.
4. Click **Submit for review**. A second person clicks **Mark reviewed**, a third clicks **Approve**, and a fourth clicks **Execute**. Execution applies every line, or none if any line fails.

**Common mistakes:** expecting a performance rating to change pay by itself. Ratings only prefill proposals; people still review, approve and execute every line.
**Note:** salary structure versions cannot start inside a month whose payroll is finalised, and payroll supports monthly pay only.

---

## Compensation analytics and My compensation

**Status:** Available

**Pay analytics** (People › Pay › All in Pay › Pay analytics; Tenant HR Admin, HR Manager, Payroll Admin, Executive, Auditor, Tenant Super Admin) shows totals and averages of approved annual CTC on an **As of** date, filtered by **Company**, **Department**, **Location**, **Grade** and **Employment type**, with breakdowns by grade, department, location and employment type, **Range penetration** and counts of changes. Any group smaller than the minimum group size (five people by default) shows "Suppressed", and a filter that leaves fewer people than that shows nothing. The page states: "Facts only: no recommendation, pay-fairness verdict, performance inference or attrition prediction is made." People with export rights (Tenant HR Admin) can click **Export compensation (CSV)**; the export is recorded in the audit trail.

> **Note:** comparing two filters that differ by fewer than five people can still reveal individual pay. Give analytics access only to people who need it.

**My compensation** (avatar menu › **My compensation**) shows an employee their own approved pay: **In force today** (**Annual CTC**, **Monthly**, **Variable target (annual)**, **Since**, fixed monthly components) and **History and scheduled changes** (**From**, **To**, **Annual CTC**, **Type**). It never shows proposals, reasons, internal notes or pay ranges. Opening it is recorded in the audit trail. Your organisation can switch self-service off.

![My compensation for Priya Nair](../../assets/screenshots/pay-21-my-compensation.png)
*Figure 4.14 — My compensation: (1) pay in force today; (2) approved history and scheduled changes. Demonstration data (fictional).*

> **Note:** people whose role gives them full compensation access (for example HR Manager, Payroll Admin, Tenant HR Admin) do not see **My compensation**; their own salary is visible on their employee record, and they can never act on their own changes. Managers see their team's approved pay only if the organisation gives them team compensation access (not part of the standard Manager role).

---

## Compliance control room

**Status:** Available

### Overview
The compliance control room is the statutory counterpart of the payroll overview. It shows how many rule versions are verified, the rules your organisation needs, open regulatory notices, export layouts, establishment and registration verification, and every statutory return with its **production gate** — the set of controls that must all pass before a return can be exported for filing. An exported file is not a filing.

### Where to find it
- **Menu path:** People › Pay › Compliance control room, or the **Compliance control room** button on the payroll overview.
- **Who can open it:** Tenant HR Admin, Payroll Admin, Tenant Super Admin, Auditor.

### The screen at a glance
![Compliance control room showing 0 rule versions verified](../../assets/screenshots/pay-12-compliance-control-room.png)
*Figure 4.15 — The compliance control room. Demonstration data (fictional); the rule counts are the real state of the shipped rule library.*

1. **Returns** — **Rule versions verified** (with counts in review and draft), **Returns with blocking issues**, **Awaiting approval**, **Exported, not yet filed**, **Reconciliation required** and TDS certificates to issue.
2. **Readiness** — **Required rules verified** (for your active establishments), **Open regulatory notices**, **Export layouts verified**, **Establishments / registrations verified** and **Returns passing the production gate** (with parallel runs reconciled and in progress).
3. **Rules this tenant needs** — "Derived from active establishments, their statutory profiles and states."

![Rules this tenant needs and establishment cards](../../assets/screenshots/pay-13-rules-tenant-needs.png)
*Figure 4.16 — (1) **Rules this tenant needs**, derived from your active establishments, with each rule's status (draft, review, notice open); (2) an establishment card with **Statutes**, **Verification** and **Missing registrations**. Below is the return register. Demonstration data (fictional).*

The page then lists **Challans** and the return register: **Type**, **Form**, **Period**, **Establishment**, **Status**, **Blocking**, **Reconciliation** and **Production gate** (hover the icon to see failing controls), with an **Open** action. When there are none it says "No statutory returns yet".

### Task: Daily compliance check
1. Open the compliance control room.
2. Resolve red figures first: blocking issues and reconciliation required.
3. Check **Missing registrations** on each establishment card and add them in **Statutory registrations**.
4. Approve validated returns you did not generate.
5. After filing on the authority's portal, record the submission and acknowledgement on the return.

---

## The statutory rule library: Compliance rules, Rule verification and Regulatory notices

**Status:** Available, read only for your organisation. Verification is done by Markedge.

### Overview
Statutory rates and limits are not entered by customers. They live in a versioned rule library maintained by Markedge. Each law has its own rule; a rule has versions, one for each period the law set different figures. "A version is never edited. When the law changes, a new version takes over from the date the change applies; months before it keep the version that applied then." Each version has its dates, an authority, an official source and a **verification status**. A version is **Verified** only when it has been "checked against an official source by a second platform administrator". A **regulatory notice** records that a rule is out of date from a certain date; while it is open, the rule cannot be verified and payroll using it is blocked. In the demonstration no rule version is verified and seven notices are open (for example the EPF September 2026 intra-month treatment and the TDS deduction sections still labelled under the Income-tax Act, 1961).

### Where to find it
- **Menu path:** People › Pay › All in Pay › Compliance rules / Rule verification / Regulatory notices
- **Who can open it:** Tenant HR Admin, Payroll Admin, Tenant Super Admin, Auditor (read only).

### The screen at a glance
![Compliance rules by law, with the Today and Verification columns](../../assets/screenshots/pay-14-compliance-rules.png)
*Figure 4.17 — Compliance rules: every version is Draft or In review. Demonstration data (fictional); the statuses are the real state of the shipped library.*

1. **Laws** — **All rules** (9 laws, 62 versions), then **Central laws** ("One rule for the whole of India": provident fund, ESI, gratuity, bonus, Code wages, income tax), **State-wise laws** ("One rule for each state that charges it": professional tax, labour welfare fund) and **Other countries** (UAE pension). Choose a law to see what it is for and its versions.
2. **Today** — **In force** (payroll uses this version today), **Starts** (from its start date), **Replaced** (a later version applies today; this one still covers the months before it) or **Proposed** (prepared for review; payroll does not use it until it is accepted).
3. **Verification** — **Draft** (figures entered; the official document has not been checked yet), **In review** (evidence submitted; waiting for a second platform administrator) or **Verified**.
4. **Open** — opens the version.

The other columns are **Rule** (name, version and authority), **Applies in**, **Dates** and **Official source**. Above the table: **All**, **Active** and **Proposed** counts, **Group by** (law or state), a search box and **State PT & LWF**. **Hide details** folds the explanation panel.

![One rule version opened](../../assets/screenshots/pay-15-rule-evidence.png)
*Figure 4.18 — EPF version 2 opened: Replaced by v3, In review, and the dates and places it applies to; then the law it belongs to, **Figures in this version**, **Where it comes from** (authority, official source, publication date, legal basis, checksum) and, further down, the **Verification trail**. Demonstration data (fictional).*

**Rule verification** lists every verification step across rules (**Created at**, **Rule**, **State**, **Version**, **Action**, **Status**, **By**, **Source**, **Notes**). **Regulatory notices** lists **Code**, **State**, **Affects**, **Effective date**, **Title**, **Status** (open or resolved) and **Resolved by**, with **Details**.

### Statuses explained
| Verification | Meaning |
|---|---|
| Draft | Figures entered; the official document has not been checked yet. Blocks payroll under enforcement |
| In review | Evidence submitted; waiting for a second Markedge platform administrator to check it. Blocks payroll under enforcement |
| Verified | Checked against an official source by a second platform administrator. Usable for production payroll; never edited |

| Today | Meaning |
|---|---|
| In force | Payroll uses this version today |
| Starts | Payroll starts using this version on its start date |
| Replaced | A later version of the same rule applies today; this one still covers the months before it |
| Proposed | Prepared for review; payroll does not use it until it is accepted |

> **Tip:** use **Compliance control room › Rules this tenant needs** to see which rules matter for your establishments, then ask Markedge for the verification plan for exactly those rules.

---

## Statutory set-up: Statutory registrations, Statutory profiles, TDS deductor profiles and the legacy company profile

**Status:** Available

Statutory set-up tells HumIQ which statutes apply where and records your registration numbers. It builds on legal entities, establishments and employee establishment assignments, which your Tenant Super Admin (or Account Owner) sets up under **Organisation** (see the Organisation chapter). Employees must be explicitly assigned to an establishment, because professional tax and labour welfare fund follow the establishment's state.

| Screen | What you store there | Path | Who |
|---|---|---|---|
| Statutory registrations | Registration numbers per legal entity or establishment: **EPF establishment code**, **ESIC employer code**, **TAN**, **PAN (deductor)**, **PT registration certificate (employer)**, **Labour welfare fund registration**, **Shops & establishments registration** and others. Numbers are stored encrypted and shown masked | People › Pay › All in Pay › Statutory registrations | Tenant HR Admin |
| Statutory profiles | Which statute (**EPF**, **ESI**, **PT**, **LWF**, **TDS**) applies to each establishment from which date, the linked registration and, for EPF, **Restrict PF to the statutory wage ceiling**. Profiles hold no rates | People › Pay › All in Pay › Statutory profiles | Tenant HR Admin |
| TDS deductor profiles | The deductor for each legal entity: **Deductor category**, **TAN**, **Deductor PAN**, responsible person name, designation and PAN, contact details | People › Pay › All in Pay › TDS deductor profiles | Tenant HR Admin |
| Company statutory profiles (older setup) | The older per-company settings (applicability switches, PT and LWF state, registration numbers). Used only for establishments that have no statutory profiles; returns built on a legacy-profile state are blocked | People › Pay › All in Pay › Company statutory profiles (older setup) | Payroll Admin, Tenant HR Admin |

![Statutory registrations with Verify, Correct and New number actions](../../assets/screenshots/pay-16-statutory-registrations.png)
*Figure 4.19 — Statutory registrations, with the table scrolled to its last columns: (1) **New registration**; (2) the **Verification** status, here unverified; (3) **Verify** (tick icon), which must be done by someone other than the person who recorded the registration. The pencil and arrows icons next to it are **Correct** and **New number**; point at an icon to see its name. Long legal entity and establishment names wrap. Demonstration data (fictional).*

#### Task: Add and verify a registration
1. Open **Statutory registrations** and click **New registration**.
2. Fill in **Legal entity**, **Registration type**, **Registration number**, **Effective from** and **Reason** (required); choose the **Establishment** (or leave it at entity level for PAN or TAN), **Registration name**, **Jurisdiction / office** and **State**.
3. Save. The registration is **active** and **unverified**.
4. A different person compares it with the certificate, clicks **Verify**, enters **Certificate / portal reference checked** and optional **Notes**.

**Common mistakes:** editing a registration number. Use **New number** to replace it; use **Correct** only for the name, jurisdiction, closing date and notes.
**If it fails:** "A registration cannot be verified by the person who recorded it."; "This registration number is already active for another establishment."

---

## Statutory returns: EPF, ESI, professional tax, LWF and TDS

**Status:** Available with limitations — returns are built only from finalised payroll (blocked today); export is refused by the production gate until rules, registrations, establishments and export layouts are verified; no export layout is verified; HumIQ never files with an authority.

### Overview
HumIQ prepares five kinds of statutory return from finalised payroll:
- **EPF returns (ECR)** — the provident fund Electronic Challan-cum-Return, per establishment and wage month (**Regular**, **Supplementary (new members)**, and revisions through **Revise members**).
- **ESI returns** — state insurance monthly contributions, per establishment and month.
- **Professional tax returns** and **LWF returns** — state levies, per establishment, state and month.
- **TDS statements (Form 138)** — the quarterly statement of tax deducted on salary (formerly Form 24Q), per legal entity and quarter, with the tax deposit (challan) details you enter.
- **TDS certificates (Form 130)** — the annual certificate to employees (formerly Form 16), prepared only after all four quarterly statements are acknowledged and the annual ledger is verified.

Every return follows the same steps, with separation of duties: the person who generates a return cannot approve it, and the person who records the filing must be neither the generator nor the approver. Approval freezes the content. Exporting produces a file but **nothing is filed**: you upload the file on the authority's portal and record the reference in HumIQ.

### Where to find it
- **Menu path:** People › Pay › All in Pay › **EPF returns (ECR)**, **ESI returns**, **Professional tax returns**, **LWF returns**, **TDS statements (Form 138)**, **TDS certificates (Form 130)**
- **Who can open it:** Tenant HR Admin, Tenant Super Admin (Payroll Admin does not have these by default).
- **Set-up needed first:** finalised payroll for the period; legal entity and establishment verified; registrations recorded and verified; statutory profiles; employees assigned to establishments; and, for export, verified rules and export layouts.

### The screen at a glance
Each return list shows **Period**, **Establishment**, **Legal entity**, **State**, **Kind**, **Status**, **Lines**, **Blocking** and **Portal ref.**, with a generate button: **Generate ECR**, **Generate ESI return**, **Generate PT return**, **Generate LWF return** or **Generate Form 138 statement**. A return's page shows its details (**Form**, **Period**, **Status**, **Export layout**, **File structure**, **Portal validation**, **Reconciliation**, **Generated by**, **Approved by**, **Portal reference**, **Acknowledgement**) and sections for **Totals**, **Validation**, **Reconciliation**, **Entries (masked)** and **Actions** (the step log).

![Generate ECR form](../../assets/screenshots/pay-17-generate-ecr.png)
*Figure 4.20 — The Generate ECR form (cancelled), step 1 of 2 (**Details**, then **Review**): **Establishment**, **Year**, **Month**, **Kind** and an optional **Reason**. Demonstration data (fictional).*

Steps on a return page: **Validate & reconcile**, **Approve** (with an **Approval note**), **Export file**, **Record portal validation**, **Record submission** (**Portal reference (e.g. TRRN / token / ack no.)**, **Filed at**), **Record acknowledgement**, **Reconcile filing** and **Cancel** (before submission, with a reason).

### Tasks
#### Task: Prepare and record a monthly return (EPF example)
1. Open **EPF returns (ECR)** and click **Generate ECR**. Choose **Establishment**, **Year**, **Month** and **Kind**, click **Next**, check the **Review** step and confirm. The return is **Calculated** ("ECR generated from finalized payroll").
2. Open the return and click **Validate & reconcile**. With no blocking issues and a balanced reconciliation it becomes **Validated**; otherwise read the **Validation** section, fix the cause and generate again.
3. A second person clicks **Approve**. The content is frozen.
4. Click **Export file**. If the production gate passes, the file downloads ("Exported — not filed").
5. Upload the file on the authority's portal, outside HumIQ.
6. A third person clicks **Record submission** and enters the portal reference, then **Record acknowledgement** when the authority acknowledges it, and finally **Reconcile filing** with the acknowledged amounts.

**Expected result:** the return moves to **Submitted (filing recorded)**, **Acknowledged** and **Reconciled**.
**If it fails:**
- "*Return* is already *status*; create a revision instead of regenerating it." — use **Revise members** (EPF) after correcting payroll.
- "Separation of duties: the person who generated a return cannot approve it."
- "A return with blocking issues or an unbalanced reconciliation cannot be approved."
- "The production gate blocks this export: …" — the listed controls are failing; there is no override.
- "Submission needs the external reference issued by the portal (e.g. TRRN or acknowledgement number)."

#### Task: Prepare TDS certificates (Form 130)
1. In **TDS certificates (Form 130)**, click **Verify annual ledger**, choose **Legal entity** and **Financial year**. This needs all four Form 138 statements acknowledged and matching the ledger.
2. Click **Prepare Form 130** for the same legal entity and year.
3. A different person clicks **Issue** on each certificate and enters the **TRACES certificate number** (Part A is downloaded from the income tax TRACES portal, outside HumIQ).

**If it fails:** "Form No. 130 is prepared only from a verified annual ledger; …"; "Separation of duties: the person who prepared the certificate cannot issue it."

### Statuses explained
| Status | Meaning | What happens next |
|---|---|---|
| Draft / Calculated | Built from finalised payroll; may have blocking issues | Validate & reconcile |
| Validated | No blocking issues; reconciliation balanced | Approve (not the generator) |
| Reconciliation required | Totals differ from payroll or from what the authority acknowledged | Fix and validate, or reconcile filing |
| Approved | Content frozen | Export file |
| Exported (not filed) | A file was produced; nothing filed | File on the portal, then Record submission |
| Submitted (filing recorded) | A person recorded the portal reference | Record acknowledgement |
| Acknowledged | Authority's reference recorded | Reconcile filing |
| Reconciled | Acknowledged amounts match | Done |
| Revised / Cancelled | Replaced by an approved revision / withdrawn before submission | Nothing further |

**Flowchart — Preparing a statutory return.** Shows where the verified-rule gate stops the process. *Roles:* Tenant HR Admin (generator), a second person (approver), a third person (filer). *Starts:* a payroll month. *Ends:* the return is Reconciled.

```mermaid
flowchart TD
    A{{"Payroll for the month finalised?"}} -- "No" --> B["Stopped: finalising is blocked while statutory rules are unverified"]
    A -- "Yes" --> C["Generator opens the return screen and clicks Generate"]
    C --> D["Return is Calculated"]
    D --> E["Validate and reconcile"]
    E --> F{{"Blocking issues or reconciliation mismatch?"}}
    F -- "Yes, for example an unverified rule" --> G["Stays Calculated or Reconciliation required. Fix and generate again"]
    G --> C
    F -- "No" --> H["Validated"]
    H --> I["Approver, not the generator, approves: content frozen"]
    I --> J{{"Production gate passes? Rules, layout, registration and establishment verified"}}
    J -- "No" --> K["Export refused: failing controls listed, no override"]
    J -- "Yes" --> L["Export file: Exported, not filed"]
    L --> M["File on the authority portal outside HumIQ"]
    M --> N["Filer, neither generator nor approver, records submission and acknowledgement"]
    N --> O["Reconcile filing: Reconciled"]
```

> **Note — current limitations of returns:** export layouts are published by Markedge and none is verified yet (all five are draft); the PT and LWF exports are generic working schedules, not state forms; the Form 138 export is a working schedule, not the official utility (FVU) file; there is no TRACES integration, no Form 12BA and no lower-deduction certificates; EPF's 10% contribution option, EPS eligibility by age, and refunds of advances are not modelled; ESI's disability wage limit and daily-wage exemption are not modelled; payments, challans, interest and damages stay on the authorities' portals.

---

## Export layouts and Parallel payroll

**Status:** Available — export layouts are read only for your organisation and none is verified; parallel payroll needs a finalised run.

| Screen | What it does | Path | Who |
|---|---|---|---|
| Export layouts | The versioned file formats used for statutory exports (**EPF_ECR**, **ESI_MC**, **PT_RETURN**, **LWF_RETURN**, **TDS_FORM_138**) with their status and **Specification**. Markedge verifies a layout against the authority's own specification (two different administrators) | People › Pay › All in Pay › Export layouts | Tenant HR Admin, Payroll Admin, Auditor, Tenant Super Admin (read only) |
| Parallel payroll | Compares one finalised HumIQ month with values from your current payroll system or portal, line by line, before you rely on HumIQ | People › Pay › All in Pay › Parallel payroll | Tenant HR Admin, Tenant Super Admin |

#### Task: Run a parallel payroll month
1. Finalise one month in HumIQ (possible only once the rules you use are verified).
2. Open **Parallel payroll** and click **Import reference values**. Choose the **Finalized payroll run**, name the **Reference source (payroll system / portal)**, upload the **Reference CSV (level,employee_code,scope,component,amount)** and add a **Description**.
3. Click **Compare**. Every value becomes a line: matched, difference, missing reference, missing in HumIQ, or not compared.
4. A different person clicks **Review** on each difference and records **Why the values differ** and the **Resolution (never "changed the rule to match")**.
5. A person other than the importer clicks **Reconcile**. This is allowed only when every difference is resolved and at least one statutory return total matched.

**If it fails:** "The person who imported the reference values cannot sign off the reconciliation."; "*N* difference(s) are not explained and resolved."; "Compare at least one statutory return total; employee-level matching alone is not a reconciled parallel run."

---

## Limitations and what to confirm with Markedge

> **Important:** the list below summarises what is not yet available or not yet verified in this area. Ask Markedge (your provider) about each item that matters to you before you commit to a go-live date.

- **Statutory verification:** none of the 62 rule versions is verified (11 in review, 51 draft); 7 regulatory notices open. Payroll cannot be finalised in production until the rules your establishments need are verified. Confirm the plan and dates for your states.
- **Countries:** payroll is blocked outside India and the UAE (one UAE pension rule only, also unverified). USA, UK and EU payroll rules do not exist in HumIQ.
- **Gratuity:** calculated on rules that are not verified — a monthly provision in the salary breakup and, at exit, a gratuity line in the final settlement when the person is eligible. While the rule is unverified, the settlement shows the amount as provisional and HR adds it by hand.
- **Returns and filing:** export layouts unverified; no official utility files; HumIQ never files and never pays tax or contributions.
- **Payroll scope:** monthly pay only; payslips on screen only (no PDF); automatic arrears from back-dated changes are not calculated (use arrear adjustments); loan and advance schedules are not built; ESI coverage continuity across a contribution period is detected, not applied; payroll approval is the in-app step with separation of duties, not routed through the workflow engine.
- **Tax declarations:** proof records do not change the tax estimate.
- **Compensation:** salary changes cannot be made through the integration interface (API) — only on screen, through the four-person chain; the four-person chain needs at least four suitably authorised people; managers see team pay only if granted.
- **Release:** HumIQ is not yet generally released; commercial terms, hosting and support are to be confirmed with the SaaS provider.

## Related chapters
- **Organisation** — legal entities, establishments and establishment assignments that statutory calculations depend on.
- **Time & leave** — attendance and unpaid leave feed loss-of-pay days.
- **Lifecycle (exit)** — final settlements, including gratuity (provisional until its rule is verified).
- **Admin** — roles, settings (such as adjustment approval and compensation self-service) and the audit trail.
