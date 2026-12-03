// Deck 3 — HR administrator training.
'use strict';
const common = require('./common');
const flows = require('./flows');

module.exports = (lib) => {
    const { Deck, has, find, entry } = lib;
    const d = new Deck({
        num: 3, file: '03-HumIQ-HR-Administrator-Training.pptx', short: 'HR administrator training',
        title: 'HR Administrator Training',
        subtitle: 'Run people operations: records, hiring, changes, documents, time and leave, payroll inputs, growth, compensation, letters, requests, exits and audit.',
        audience: 'HR administrators, HR managers and payroll administrators of a customer tenant',
    });
    const H = (n) => `hr-admin/${n}`;
    const shot = (name, o) => { if (has(name)) d.shot({ img: name, ...o }); else lib.WARN.push(`deck 3: missing ${name}`); };
    const wide = (name, o) => { if (has(name)) d.wide({ img: name, ...o }); else lib.WARN.push(`deck 3: missing ${name}`); };
    const cmp = (o) => { if (has(o.left.img) && has(o.right.img)) d.compare(o); else lib.WARN.push(`deck 3: missing ${o.left.img} / ${o.right.img}`); };
    const SRC = 'Executed on the training database on 1 Dec 2026 (a fresh fictional seed) as Kavya Menon (Tenant HR Admin), Neha Kapoor (HR Manager) and Arjun Bose (Payroll Admin), fictional people at the fictional Demo Group (tools/capture/20-, 50-, 55-, 60-, 62-, 65-, 70-, 75-).';
    const DEBUG = 'Shown here as the local debug page (development mode). In production the user sees a generic server-error dialog; the cause is the same.';

    d.cover({ shot: H('50-360-01-header-now'), notes: `SAY: This deck is for the people who run HR operations day to day. Every step was performed in a practice tenant with invented people.\nEVIDENCE: ${SRC}` });
    d.statusLegend();
    common.statusDetailed(d, 'Release status');
    d.numbered({ title: 'What you will be able to do', eyebrow: 'Learning objectives', items: [
        ['Find and read any employee record', 'Directory, register, Employee 360'],
        ['Hire without duplicates; change jobs and managers', 'guided, effective-dated, audited'],
        ['Run onboarding and verify documents', 'with separation of duties'],
        ['Administer attendance and leave', 'processing, balances, policies, apply on behalf'],
        ['Run payroll step by step', 'and understand what blocks validation'],
        ['Handle growth, compensation, letters, requests and exits', 'and prove it in the audit trail'],
    ], notes: 'SAY: HR administrators do not automatically see every field: sensitive data and some modules need specific permissions. When a menu is missing, it is usually the role, not a fault.' });
    d.table({ title: 'Who can do what in HR (system roles)', eyebrow: 'Roles',
        columns: ['Task', 'Tenant HR Admin', 'HR Manager', 'Payroll Admin'], colW: [4.73, 2.5, 2.5, 2.4],
        rows: [
            ['Hire, change job or manager, lifecycle state', 'Yes', 'Yes', 'No'],
            ['Upload / verify documents', 'Yes / Yes (not own upload)', 'Yes / Yes (not own upload)', 'No'],
            ['Process attendance, manual punches', 'Yes', 'No', 'No'],
            ['Payroll runs, components, adjustments', 'Yes', 'View structures only', 'Yes'],
            ['Statutory returns screens (EPF, ESI, PT, LWF, TDS)', 'Yes', 'No', 'No (F15)'],
            ['Propose / review / approve / execute compensation', 'Propose, review, approve', 'Propose, review', 'Execute'],
            ['Employee imports (once Markedge switches imports on)', 'Yes', 'No (page not available)', 'No'],
            ['Edit role permissions', 'No (F5)', 'No', 'No'],
        ], fontSize: 12,
        notes: 'SOURCE: config/humiq.php role templates as summarised in docs/reports/feature-inventory.md and implementation-status.md; F5, F15 from documentation-gaps.md. Only a Tenant Super Admin edits role permissions. Customers can change role templates.' });

    // ---- 1. People records
    d.section(1, 'People records', 'Directory, register and the Employee 360: one lifetime record per person.');
    shot(H('50-dir-01-directory-cards'), { title: 'People Directory', eyebrow: 'People records', steps: ['Search.', 'Filters.', 'Cards / Table.', 'Employee register.'], result: 'Everyone you may see, with department, location, status and grouping filters.' });
    cmp({ title: 'Preview and register', eyebrow: 'People records',
        left: { label: 'Person preview', img: H('50-dir-02-person-preview'), callouts: ['1', '2'], caption: 'Role, manager and quick actions: Open profile, Message, Org map, Start a change.' },
        right: { label: 'Employees register', img: H('50-dir-03-employee-register'), callouts: ['1', '4'], caption: 'Table with ID, designation, department, manager, status; Hire employee; View and Edit.' } });
    shot(H('50-360-01-header-now'), { title: 'Employee 360: the header and Now', eyebrow: 'Employee 360', callouts: false, steps: [], result: 'Status, tenure, manager; Summarise, Message, Request, Action, Sign-in and More; views Now, Profile, Journey, Work, Time, Growth, Rewards, Documents and Activity. Now shows what is next for the person.',
        notes: 'OBSERVE: Priya Nair, Probation, "One lifetime record", reports to Amit Verma. The Identity and access panel shows sign-in status, roles and organisation scope.' });
    cmp({ title: 'Action and More menus', eyebrow: 'Employee 360',
        left: { label: 'Action', img: H('50-360-02-action-menu'), callouts: false, caption: 'Transfer / promote, Change manager, Change lifecycle state, Download all documents, Start onboarding, Initiate background check, Assign work schedule…' },
        right: { label: 'More', img: H('50-360-03-more-menu'), callouts: false, caption: 'Edit profile, All changes, Print profile. Menus depend on your permissions.' },
        notes: 'KNOWN VISUAL ISSUE F27: the dropdown can open under the sticky view bar; scroll slightly if an item is hidden.' });
    shot(H('50-360-04-journey'), { title: 'Journey: the effective-dated history', eyebrow: 'Employee 360', steps: [], result: 'Joining, onboarding, probation, assets, leave and manager assignment in order. Select a stage to see what happened in it.' });
    shot(H('50-360-05-profile-employment'), { title: 'Profile: every detail by area', eyebrow: 'Employee 360', steps: ['Profile › Employment: code, status, dates, company, unit, department, team, designation, location and reporting as they stand today.', 'Transfer / promote.', 'Change manager.'],
        result: 'Edit employment details changes the area itself. The banner counts the key details not recorded yet (13 here) and links to their areas.',
        notes: 'SAY: The Profile replaces the old Records tabs: one place per detail. Each area has its own Edit; guided changes (transfer, manager) keep the history.' });
    cmp({ title: 'Time and Rewards views', eyebrow: 'Employee 360',
        left: { label: 'Time', img: H('50-360-06-time'), caption: 'Attendance records with Regularise and Reprocess per day; leave balances (EL, CL, SL) and Apply for leave on their behalf.' },
        right: { label: 'Rewards', img: H('50-360-07-rewards'), caption: 'Current salary and its breakup a month; Revise salary, Edit salary in force, Print breakup; salary history and audit trail. Only with the pay permissions.' } });
    cmp({ title: 'Documents and Activity views', eyebrow: 'Employee 360',
        left: { label: 'Documents', img: H('50-360-08-documents'), caption: 'Documents by type and letters by type, with what is pending or expiring; Upload and the full list below.' },
        right: { label: 'Activity', img: H('50-360-10-activity'), caption: 'Every audited change to this person: when, what, module, by whom and the reason; Open in Change Intelligence.' } });
    cmp({ title: 'Different HR roles, different Profile areas', eyebrow: 'Employee 360',
        left: { label: 'Tenant HR Admin', img: 'security-compliance/50-sec-01-360-profile-tenant-hr-admin', caption: 'Personal, Contact & addresses, Employment, Statutory, Bank & payment, Government IDs, Family & nominees, Education & experience, Other details.' },
        right: { label: 'HR Manager', img: 'security-compliance/50-sec-02-360-profile-hr-manager', caption: 'No Statutory, Bank & payment or Government IDs: those areas need the sensitive permissions.' },
        notes: 'SAY: HR administrators do not all see the same fields. Sensitive data needs the sensitive permission.' });
    shot(H('50-360-09-profile-bank'), { title: 'Bank & payment: sensitive and permission-controlled', eyebrow: 'Employee 360', steps: ['Profile › Bank & payment.'], result: 'How salary and reimbursements are paid and the bank accounts (none recorded for this fictional employee: "Not recorded yet: Salary bank account"). Sensitive fields need *.sensitive.* permissions and are masked otherwise.' });

    // ---- 2. Hire
    d.section(2, 'Hire and person matching', 'A guided page with twelve steps; the person is matched before anything is created.');
    d.purpose({ title: 'Hire an employee', eyebrow: 'Hire', goal: 'Create one lifetime record for a new joiner, placed in the organisation with a manager, without duplicating a person who already exists.',
        who: 'Tenant HR Admin, HR Manager, HR Executive (employee.create)', where: 'People › Lifecycle › Employees › Hire employee', before: 'Organisation, designations and the manager\'s record exist (Deck 4, stages 4–8).',
        flow: [['START', 'Employees › Hire employee'], ['PERSON', 'duplicate check'], ['EMPLOYMENT', 'company, dates, code'], ['POSITION, MANAGER', 'placement'], ['REVIEW', 'Create employee']], status: 'VERIFIED IN RUNNING APPLICATION',
        notes: 'STEPS: Person, Identity numbers, Employment, Position, Manager, Address, Family, Bank, Previous employment, Other details, Sign-in (optional: create a sign-in and send the invitation), Review. Steps after Manager can be skipped and completed later on the Employee 360.' });
    shot(H('50-hire-01-duplicate-refused'), { title: 'The duplicate check stops a second record', eyebrow: 'Hire', callouts: ['1', '2'], steps: [], result: '"This person already exists: Priya Nair (EMP00004), same personal email." The wizard does not move on. Re-use the existing person or correct the details.', notes: 'SAY: Definite duplicates (same e-mail, phone or work e-mail) are refused; possible duplicates are warned. One person, one lifetime record.' });
    for (const [n, t] of [['50-hire-02-person-step', 'Step 1: Person'], ['50-hire-03-employment-step', 'Step 3: Employment'], ['50-hire-04-position-step', 'Step 4: Position'], ['50-hire-05-manager-step', 'Step 5: Manager']]) {
        if (has(H(n))) shot(H(n), { title: t, eyebrow: 'Hire', steps: (entry(H(n)).callouts ?? []).map((c) => c.label ?? ''), result: entry(H(n)).expected });
    }
    shot(H('50-hire-06-review'), { title: 'Step 12: Review, then Create employee', eyebrow: 'Hire', steps: [['·', 'Every step listed with Edit; details not given show "Not filled in".'], [2, 'Create employee (at the end of the page).']], result: 'Nothing is saved until Create employee. Optional identity numbers left blank can be added later on the Employee 360.' });
    shot(H('50-hire-07-created-record'), { title: 'Employee hired: what was created and what is next', eyebrow: 'Hire', steps: ['"Created", and "Hired. Some employment data is missing".', 'The new record: Tanvi Joshi, EMP00023.', 'Left for later: the skipped steps.', 'Next steps: Open the Employee 360, Add another employee, Complete employee details…'],
        result: 'The second message names the employment data the company still requires (here the employment type). Onboarding starts automatically; the hire is audited.' });

    // ---- 3. Job and manager changes
    d.section(3, 'Job, manager and lifecycle changes', 'Guided changes with Before → After, an effective date and a reason.');
    shot(H('50-chg-01-transfer-context'), { title: 'Transfer / promote: 1 Context', eyebrow: 'Changes', steps: ['Kind of change (Transfer).', 'Effective from.', 'Next.'], result: 'Three guided steps: Context, Change, Review. Today\'s position comes first (Senior Software Engineer, in role since 30 Nov 2026). Only change what is different.' });
    shot(H('50-chg-02-transfer-change'), { title: 'Transfer / promote: 2 Change', eyebrow: 'Changes', steps: ['New team.'], result: 'Only the field that changes is edited.' });
    shot(H('50-chg-03-transfer-review'), { title: 'Transfer / promote: 3 Review', eyebrow: 'Changes', crop: { x: 0, y: 1650, w: 1344, h: 633 }, steps: [['·', 'Before → After: team Platform → Mobile; takes effect Tue, 01 Dec 2026.'], [2, 'Reason (audited).'], [3, 'Confirm change.']], result: 'Above this, the Review lists every field with Edit. This walk-through was cancelled; the next slide shows a refused effective date and a recorded transfer.' });
    cmp({ title: 'Effective date: refused or recorded', eyebrow: 'Changes',
        left: { label: 'Same day as the current position', tone: 'bad', img: H('50-chg-04-transfer-refused-same-day'), crop: { x: 1500, y: 20, w: 640, h: 180 }, caption: '"Not allowed: The new position must start after the current one (2026-11-30)." Nothing changes.' },
        right: { label: 'After the current position (14 Dec 2026)', tone: 'good', img: H('50-chg-04b-transfer-done'), crop: { x: 1500, y: 20, w: 640, h: 300 }, status: 'VERIFIED IN RUNNING APPLICATION', caption: '"Position assigned." Recently on the Employee 360 lists Transfer · Position · 14 Dec 2026; the move takes effect on that date.' },
        notes: 'SAY: A new position must start after the current one. Tanvi\'s position started on 30 Nov 2026, so a transfer effective that day (or earlier) is refused; effective 14 Dec 2026 it is recorded and takes effect that day.\nOBSERVE: the second message, "Saved. Some employment data needs attention", is the company\'s employment data requirements asking for the employment type; the transfer is still recorded.' });
    shot(H('50-chg-05-manager-context'), { title: 'Change manager: 1 Context', eyebrow: 'Changes', steps: (has(H('50-chg-05-manager-context')) ? entry(H('50-chg-05-manager-context')).callouts ?? [] : []).map((c) => c.label ?? ''), result: 'Choose which relationship changes: line, dotted, project, mentor…' });
    shot(H('50-chg-06-manager-change'), { title: 'Change manager: 2 Change', eyebrow: 'Changes', steps: [], result: 'New line manager Ravi Kumar and the date it takes effect. Only employed people are offered.' });
    shot(H('50-chg-07-manager-review'), { title: 'Change manager: 3 Review', eyebrow: 'Changes', steps: [], result: 'Amit Verma → Ravi Kumar, with the reason. Confirm reporting change.' });
    shot(H('50-chg-08-manager-done'), { title: 'Recorded on the record', eyebrow: 'Changes', callouts: false, steps: [], result: 'Header: Reports to Ravi Kumar. History is never overwritten: the previous line stays with its end date.' });
    shot(H('50-chg-09-lifecycle-modal'), { title: 'Change lifecycle state', eyebrow: 'Changes', steps: [], result: 'Only allowed next states; effective date and reason required. Opened and cancelled here. Exit uses the exit case, not this dialog.' });

    // ---- 4. Onboarding
    d.section(4, 'Onboarding', 'A plan starts on hire; tasks go to HR, the manager and the new joiner.');
    shot(H('50-onb-01-plans'), { title: 'Onboarding plans', eyebrow: 'Onboarding', steps: [], result: 'Plans in progress with joining date, progress, open and overdue tasks. The new hire\'s plan started automatically.' });
    shot(H('50-onb-02-template'), { title: 'Onboarding template', eyebrow: 'Onboarding', steps: [], result: 'Editing is a four-step wizard: Template (name, key, description, priority (lower wins), status, kind, start before joining), Applies to, Applies to (2), Review. Checklist items list each task with its phase, owner and due days.' });
    shot(H('50-onb-03-plan-tasks'), { title: 'Tasks on the plan', eyebrow: 'Onboarding', steps: [], result: 'Employee 360 › Work › Onboarding: tasks by phase (Preboarding, Day 1, First week, 30 days), with type, owner, due date and status; Done or Skip (note required) per task.' });
    cmp({ title: 'Complete a task', eyebrow: 'Onboarding',
        left: { label: 'Done', img: H('50-onb-04-task-done-confirm'), callouts: false, caption: 'Confirm completion; document tasks require the document.' },
        right: { label: 'Completed', tone: 'good', img: H('50-onb-05-task-completed'), callouts: false, caption: '"Task completed": status completed with who and when (the plan\'s progress figure updates after a refresh).' } });
    shot('manager/50-onb-06-manager-onboarding-tasks', { title: 'The manager\'s onboarding tasks', eyebrow: 'Onboarding', steps: [], result: 'My work › Task inbox › Onboarding tasks: meet your manager and team, set 30-day goals, 30-, 60- and 90-day check-ins for Tanvi Joshi, each with Done.',
        notes: 'OBSERVE: these tasks stayed with Amit Verma after Tanvi\'s manager changed to Ravi Kumar. Reassign open tasks after a manager change.' });

    // ---- 5. Documents
    d.section(5, 'Employee documents', 'Upload by one person, verification by another.');
    shot(H('50-doc-01-upload-form'), { title: 'Upload a document', eyebrow: 'Documents', steps: ['Document type.', 'Title (defaults to the type name).', 'File.', 'Next.'], result: 'Employee 360 › Documents › Upload: two steps, Details then Review, where you give the reason and Submit. Issued on and Expires on are optional.' });
    shot(H('50-doc-02-uploaded-pending'), { title: 'Pending verification', eyebrow: 'Documents', steps: ['The uploaded document.', 'Category of its type (Education).', 'Verify.'], result: '"Document uploaded": status Pending, with Download, Verify, Reject and Delete.' });
    shot('security-compliance/50-doc-03-uploader-cannot-verify', { title: 'The uploader cannot verify', eyebrow: 'Documents', place: { 1: 'belowL', 2: 'below' },
        steps: ['Verify is switched off for the person who uploaded the document.', 'Reject too.', 'Point at it for the reason: "You uploaded this document, so someone else verifies it."'],
        result: 'Separation of duties: a second HR person with document verification verifies or rejects it. (Kavya uploaded the degree certificate again here, so it is version 2, pending; version 1 is archived.)',
        notes: 'SAY: Whoever uploads a document never verifies it. HumIQ switches Verify and Reject off for the uploader and says why; another HR person checks the document against the original.\nEVIDENCE: re-captured 2 Dec 2026 (security-compliance/50-doc-03-uploader-cannot-verify), Kavya Menon (Tenant HR Admin). Until 2 Dec 2026 the click ended on a server error; that defect is fixed. The same rule is enforced on the server (Documents::review).' });
    cmp({ title: 'A second HR person verifies', eyebrow: 'Documents',
        left: { label: 'Verify', img: H('50-doc-04-verify-confirm'), callouts: false, caption: 'Neha Kapoor (HR Manager) verifies a document Kavya uploaded.' },
        right: { label: 'Verified', tone: 'good', img: H('50-doc-05-verified'), callouts: false, caption: 'Status Verified, with who verified it.' },
        notes: 'SAY: The uploader saw Verify switched off (previous slide); Neha, a different HR person, verifies.' });

    // ---- 6. Attendance
    d.section(6, 'Attendance administration', 'Punches become records when the day is processed.');
    flows.attendanceHr(d);

    // ---- 7. Leave
    d.section(7, 'Leave administration', 'Balances, ledger, types, policies, requests, and applying on an employee\'s behalf.');
    shot(H('55-lv-01-balances'), { title: 'Balances', eyebrow: 'Leave', steps: [], result: 'Per person, type and year: opening, accrued, adjusted, used, pending, encashed, lapsed, closing, available. Search by name; Credit leave, Run accrual now; Adjust and Encash per row.' });
    cmp({ title: 'Adjust a balance', eyebrow: 'Leave',
        left: { label: 'Adjust', img: H('55-lv-02-adjust-form'), callouts: false, caption: 'Days (+ or −, halves allowed) and a note, then Submit. Posted to the ledger.' },
        right: { label: 'Adjusted', tone: 'good', img: H('55-lv-03-adjusted'), callouts: false, caption: '"Balance adjusted": Zoya Khan\'s Casual leave row, found by searching her name; Adjusted and Available updated.' } });
    shot(H('55-lv-04-ledger'), { title: 'The ledger records the adjustment', eyebrow: 'Leave', steps: [], result: 'Append-only: the adjustment is its own entry with the note. Nobody edits past entries.' });
    cmp({ title: 'Leave types', eyebrow: 'Leave',
        left: { label: 'Leave types', img: H('55-lv-05-leave-types'), callouts: false, caption: 'Category, paid, half day, encashable, unit, approval, eligibility.' },
        right: { label: 'Edit Casual leave', img: H('55-lv-06-leave-type-edit'), callouts: false, caption: 'Four steps: Leave type, Requests and approval, Validity and display, Review. The code is locked on edit.' } });
    cmp({ title: 'Policies and the leave policy', eyebrow: 'Leave',
        left: { label: 'Policies', img: H('55-lv-07-policies'), callouts: false, caption: 'Versioned policies (exit, attendance, working hours, leave) with effective dates.' },
        right: { label: 'Standard leave', img: H('55-lv-08-leave-policy'), callouts: false, caption: 'Six steps: Policy, General, Entitlements per leave type, Applicability, Advance applicability, Review. v1 in force from 30 Nov 2026; saving starts a new draft.' } });
    shot(H('55-lv-09-requests-hr'), { title: 'Everyone\'s leave requests', eyebrow: 'Leave', steps: [], result: 'Status tabs; Approve, Reject, Cancel per row; Apply on behalf opens the leave wizard for any employee; a link to the Approval Center.' });
    shot(H('55-lv-10-360-time-apply'), { title: 'Or from the Employee 360 › Time view', eyebrow: 'Leave', steps: [], result: 'The Time view shows attendance, the leave balances and Apply for leave for that person.' });
    cmp({ title: 'Apply for leave on the employee\'s behalf', eyebrow: 'Leave',
        left: { label: 'Apply for leave', img: H('55-lv-11-apply-form'), callouts: false, caption: 'A six-step wizard like the employee\'s own: leave type (Casual leave, 8.0 available), dates with Before → After, who else is away, reason, who approves this, Review.' },
        right: { label: 'Applied', tone: 'good', img: H('55-lv-12-applied'), callouts: false, caption: '"Leave requested: 1.0 day(s)" for Zoya Khan (8 Dec 2026). The request goes to her approver like any other.' } });
    shot(H('55-lv-13-leave-calendar'), { title: 'Leave calendar', eyebrow: 'Leave', steps: [], result: 'Approved and pending leave this month to the end of next; reasons are never shown.' });

    // ---- 8. Payroll
    d.section(8, 'Payroll operations', 'Run payroll step by step: the checks come first, and a run with blocking exceptions cannot be validated.');
    wide(H('60-pay-01-control-room'), { title: 'Payroll overview', eyebrow: 'Payroll', caption: 'Employees without a salary (16), without a primary bank account (20) or PAN (20); statutory rules in force (56); the company card (Payroll for Dec 2026: not started); read-only checks before you run payroll (7 need a look).',
        notes: 'SAY: People › Pay › Payroll overview is the starting point. Its header opens Run payroll, Pay cycle and the Compliance control room. The checks only inform: they never stop a run, and statutory thresholds come only from verified rules.' });
    shot(H('60-pay-03-open-run-form'), { title: 'Run payroll: one guided page', eyebrow: 'Payroll', steps: [[1, 'Company and pay month (here Nov 2026, 1 Nov – 30 Nov).'], ['·', 'The eight steps down the left: Pay month, Attendance, Pre-payroll checks, Run payroll, Review and approve, Close payroll, Publish payslips, Pay.'], [3, 'Pre-payroll checks: new joiners, transfers, employment data and more.']],
        result: 'Step 2 here: "Attendance needs a look": 20 of 20 people have days without processed attendance (551 days). Each step says what to do next.' });
    shot(H('60-pay-04-run-view'), { title: 'The run and its cockpit', eyebrow: 'Payroll', steps: ['Run status: Calculated.', 'Recalculate (or Recalculate in background).', 'Validate.', 'Totals.'],
        result: 'Run cockpit: Inputs, Calculate, Verify, Approve, Finalize and publish, Pay. Here 5 calculated, 15 not calculated yet, 5 with blocking exceptions; 0 of 5 checked.' });
    cmp({ title: 'Runs and their history', eyebrow: 'Payroll',
        left: { label: 'Payroll runs', img: H('60-pay-02-runs-list'), callouts: false, caption: 'One run per company and month: Nov 2026, Demo Technologies, Calculated, 5 employees, net pay 600,489.00, 5 exceptions.' },
        right: { label: 'History tab', img: H('60-pay-10-run-history'), callouts: false, caption: 'Every audited event of the run (started, calculated, totals and reconciliation) with when and by whom.' } });
    cmp({ title: 'Employees and the breakdown', eyebrow: 'Payroll',
        left: { label: 'Employees tab', img: H('60-pay-05-employee-issues'), callouts: false, caption: 'Paid days, gross, deductions, net and status per person (here exception); Mark as checked and Breakdown per row.' },
        right: { label: 'Breakdown', img: H('60-pay-06-breakdown'), callouts: false, caption: 'Each line with its basis; the exceptions explain the status: no processed attendance, rules not yet verified against an official source, PAN or bank account missing.' } });
    cmp({ title: 'Recalculate waits for the Run payroll steps', eyebrow: 'Payroll',
        left: { label: 'Confirm', img: H('60-pay-07-recalculate-confirm'), callouts: false, caption: '"Runs every employee of the company through the pipeline. Existing results for this run are replaced."' },
        right: { label: 'Refused', tone: 'bad', img: H('60-pay-08-recalculated'), callouts: false, caption: '"Not allowed: Finish the steps before the run in Run payroll first: Attendance… New joiners: not checked yet…" (and 4 more).' },
        notes: 'SAY: Recalculate is refused until the steps before the run (attendance, new joiners, transfers and moves, employment data and the other checks) are finished in Run payroll.' });
    shot(H('60-pay-09-validate-blocked'), { title: 'Validate is refused: blocking exceptions', eyebrow: 'Payroll', steps: [], result: '"Not allowed: 5 employee(s) have blocking exceptions. Fix the inputs and recalculate." The exceptions are listed per person (Breakdown, Payroll Auditor). Approve, Finalize, payslips and bank files wait until Validate passes.', notes: 'SAY: This is the payroll safeguard working, not a fault. Blocking exceptions include statutory rules that are not yet verified against an official source (release gate 5), missing attendance and missing PAN or bank details.' });
    shot(H('60-pay-11-payroll-auditor'), { title: 'Payroll Auditor', eyebrow: 'Payroll', steps: [], result: 'Findings for the chosen run, most severe first (here 6 high, 5 medium, 5 low), each with the employee and its evidence. System-generated indicators with fixed thresholds; they never change the run.' });
    cmp({ title: 'Salary components', eyebrow: 'Payroll',
        left: { label: 'Components', img: H('60-pay-12-salary-components'), callouts: false, caption: 'Formula, order and flags (Basic = ctc_monthly × 0.40); statutory codes are reserved.' },
        right: { label: 'New component', img: H('60-pay-13-new-component-form'), callouts: false, caption: 'Five steps: Component, Properties, Statutory wages, display and processing, Applies to, Review (not saved here).' } });
    cmp({ title: 'Salary structures', eyebrow: 'Payroll',
        left: { label: 'Structures', img: H('60-pay-14-salary-structures'), callouts: false, caption: 'Standard structure: in use, 5 employees; Change, Versions and Companies per row.' },
        right: { label: 'Change Standard structure', img: H('60-pay-15-structure-versions'), callouts: false, caption: 'Five steps: Name and company, How pay is set, Components, Check, Save; the change starts from a date (here 1 Dec 2026).' } });
    cmp({ title: 'Adjustments and tax declarations', eyebrow: 'Payroll',
        left: { label: 'New payroll adjustment', img: H('60-pay-16-new-adjustment'), callouts: false, caption: 'Three steps: Employee and period (only open periods), Adjustment, Review (cancelled here).' },
        right: { label: 'Tax declarations', img: H('60-pay-17-tax-declarations'), status: 'VERIFIED IN RUNNING APPLICATION', callouts: false, caption: 'Priya\'s 2026-27 declaration as a draft, with Open, Form 12BB and Verify; Declare investments and Submit proof for an employee.' } });

    // ---- 9. Statutory
    d.section(9, 'Statutory configuration', 'The tenant records registrations; the platform verifies rules.');
    wide(H('60-stat-01-compliance-control-room'), { title: 'Compliance control room', eyebrow: 'Statutory', caption: 'Rule versions verified: 0 (11 in review, 51 draft); required rules verified 0 of 5; 7 open regulatory notices; registrations verified 0 of 2; then the rules this tenant needs.' });
    cmp({ title: 'Rules and verification', eyebrow: 'Statutory',
        left: { label: 'Compliance rules', img: H('60-stat-02-compliance-rules'), callouts: false, caption: 'Rules by law (62 rules, 9 laws), each with its versions and verification: Draft, In review, Verified. Read only for tenants.' },
        right: { label: 'Rule verification', img: H('60-stat-03-rule-verifications'), callouts: false, caption: 'None verified. Two platform administrators verify each rule with official evidence.' } });
    cmp({ title: 'Registrations and establishment profiles', eyebrow: 'Statutory',
        left: { label: 'Statutory registrations', img: H('60-stat-05-statutory-registrations'), callouts: false, caption: 'Registration numbers (here the EPF establishment code and TAN) with Verify, Correct and New number.' },
        right: { label: 'Statutory profiles', img: H('60-stat-06-establishment-profiles'), callouts: false, caption: 'Which statutes apply at each establishment.' } });
    cmp({ title: 'Notices and returns', eyebrow: 'Statutory',
        left: { label: 'Regulatory notices', img: H('60-stat-04-rule-notices'), callouts: false, caption: 'Open notices about statutory changes (EPF, TDS…) to review and resolve.' },
        right: { label: 'EPF returns', img: H('60-stat-07-epf-returns-empty'), callouts: false, caption: 'Empty: returns need finalised payroll.' } });

    // ---- 10. Growth and workforce
    d.section(10, 'Performance, learning and workforce', 'Cycles, appraisals, calibration, courses and positions.');
    cmp({ title: 'Performance cycles', eyebrow: 'Growth',
        left: { label: 'Cycles', img: H('65-grow-01-performance-cycles'), callouts: false, caption: 'FY 2026-27 annual review in the Self review stage.' },
        right: { label: 'New cycle', img: H('65-grow-02-new-cycle-form'), callouts: false, caption: 'A five-step wizard starting with Cycle and Stages (not saved). Scheduled cycles do not launch on their own (F21).' } });
    cmp({ title: 'Appraisals and calibration', eyebrow: 'Growth',
        left: { label: 'Appraisals', img: H('65-grow-03-appraisals'), callouts: false, caption: 'Each employee\'s appraisal with stage and status.' },
        right: { label: 'Calibration board', img: H('65-grow-04-calibration-board'), callouts: false, caption: 'Rating distribution against targets (0 of 5 rated in the Self review stage); Normalise rating before finalising.' } });
    cmp({ title: 'Goals and learning', eyebrow: 'Growth',
        left: { label: 'Goals (HR view)', img: H('65-grow-05-goals-hr-view'), callouts: false, caption: 'Company → department → individual cascade with progress.' },
        right: { label: 'Learning assignments', img: H('65-learn-02-assignments'), callouts: false, caption: 'PoSH for everyone (annual, mandatory).' } });
    shot(H('65-wf-02-new-position-form'), { title: 'New position: a five-step wizard', eyebrow: 'Workforce', steps: ['Code.', 'Effective from.', 'Title.', 'Next.'],
        result: 'Details, then More details (career track, company, unit, location, employment type), More details (2) (worker type, grade, cost centre, parent position, occupancy), More details (3) (seats, FTE per seat, standard hours, reason), Review.' });
    shot(H('65-wf-03-position-created'), { title: 'Created as a draft', eyebrow: 'Workforce', steps: ['"Position POS-TRN-001 created as a draft."', 'The draft: 1 seat, FTE 1.00, from 1 Dec 2026.'], result: 'A whole-number FTE such as 1 is accepted. The position is proposed, approved and opened before it can be filled.' });
    cmp({ title: 'Org map and position hierarchy', eyebrow: 'Workforce',
        left: { label: 'Org map', img: H('65-wf-05-org-map'), callouts: false, caption: 'Units and people by primary reporting line.' },
        right: { label: 'Position hierarchy', img: H('65-wf-07-position-hierarchy'), callouts: false, caption: 'Positions by reporting position.' } });

    // ---- 11. Compensation
    d.section(11, 'Compensation changes', 'Four different people: propose, review, approve, execute.');
    d.purpose({ title: 'Change an employee\'s pay', eyebrow: 'Compensation', goal: 'Propose a pay change with a reason and take it through review, approval and execution by four different people.',
        who: 'Propose, review: HR Manager or Tenant HR Admin. Approve: a third person (Tenant HR or Super Admin). Execute: Payroll Admin.', where: 'Employee 360 › Rewards › Revise salary; People › Pay › Compensation changes', before: 'The employee is employed (not alumni) and has a salary in force.',
        flow: [['PROPOSE', 'Neha (HR Manager)'], ['REVIEW', 'Kavya (Tenant HR Admin)'], ['APPROVE', 'Demo Admin'], ['EXECUTE', 'Arjun (Payroll Admin)'], ['RESULT', 'Scheduled']], status: 'VERIFIED IN RUNNING APPLICATION',
        notes: `EVIDENCE: ${SRC} Amit Verma's annual CTC 24,00,000 → 26,40,000 (a 10% hike from 1 Jan 2027) was taken through all four steps.` });
    shot(H('62-comp-01-employee-compensation'), { title: 'Start from the Rewards view', eyebrow: 'Compensation', steps: ['Revise salary.', 'Propose from position.'], result: 'Employee 360 › Rewards: the current salary, its breakup a month, salary history and compensation changes; Edit salary in force and Print breakup.' });
    shot(H('62-comp-02-propose-form'), { title: 'Revise salary: salary details', eyebrow: 'Compensation', crop: { x: 0, y: 250, w: 1536, h: 1400 }, steps: ['Change type (Annual increment).', 'Hike on CTC (%): 10.', 'Reason (shown with the change).'],
        result: 'Four steps: Employee statutory, Salary details, Compare, Review. The table shows the salary in force → with this change (24,00,000 → 26,40,000 a year). Internal notes are never shown to the employee; Submit for review now sends it on.' });
    cmp({ title: 'Submitted, then reviewed', eyebrow: 'Compensation',
        left: { label: 'Submitted', img: H('62-comp-04-list-submitted'), callouts: false, caption: '"Salary proposed and submitted for review"; listed as Submitted.' },
        right: { label: 'Reviewed', img: H('62-comp-06-reviewed'), callouts: false, caption: '"Mark reviewed: done" (Kavya); status Under review.' } });
    shot('security-compliance/62-comp-07-reviewer-cannot-approve', { title: 'The reviewer cannot also approve', eyebrow: 'Compensation', steps: [], result: 'After reviewing, Kavya\'s menu offers only Reject, Return to proposer and Cancel: no Approve, although her role holds the approve permission.' });
    cmp({ title: 'Approve, then execute', eyebrow: 'Compensation',
        left: { label: 'Approved (third person)', img: H('62-comp-09-approved'), callouts: false, caption: '"Approve: done": Demo Admin (Tenant Super Admin) approves.' },
        right: { label: 'Executed (fourth person)', tone: 'good', img: H('62-comp-10-executed'), callouts: false, caption: '"Execute (schedule): done": Arjun (Payroll Admin) executes; status Scheduled for 1 Jan 2027.' } });

    // ---- 12+. Sections that depend on the remaining captures
    require('./hr-part2')(d, lib, { H, shot, wide, cmp, SRC, DEBUG });
    return d;
};
