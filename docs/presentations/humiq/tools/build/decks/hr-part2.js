// Deck 3, sections 12–15: letters, assets and HR requests; exit and alumni; imports; audit.
'use strict';
module.exports = (d, lib, { H, shot, wide, cmp, SRC, DEBUG }) => {
    const { has } = lib;
    const E = (n) => `employee/${n}`;

    // ---- 12. Letters, assets, HR requests
    d.section(12, 'Letters, assets and HR requests', 'Issue letters with approval where needed, track assets, answer employees.');
    shot(H('52-let-02-generate-form'), { title: 'Generate a letter', eyebrow: 'Letters', steps: ['Employee.', 'Template.'], result: 'Signing authority and second signatory come from the template unless you choose others. Then More details and Review, where you see the letter before Submit. Merge fields come from the employee record.' });
    shot(H('52-let-03-pending'), { title: 'Waiting for approval', eyebrow: 'Letters', steps: ['The new letter: LTR-2026-00002, a no-objection certificate for Priya Nair.', 'Status: waiting for approval.'], result: '"Letter LTR-2026-00002 sent for approval". Templates that need approval wait for a second HR person; the list also shows an issued letter (tabs All 2, Waiting for approval 1, Issued 1).' });
    cmp({ title: 'The requester cannot approve', eyebrow: 'Letters',
        left: { label: 'Requester tries to approve', tone: 'bad', img: 'security-compliance/52-let-04-requester-cannot-approve', callouts: ['1'], caption: '"Not allowed: The person who requested a letter cannot approve it."' },
        right: { label: 'A second HR person approves', img: H('52-let-05-approver-view'), callouts: ['1'], caption: 'Preview with Approve / Reject.' } });
    cmp({ title: 'Issued, and the employee\'s copy', eyebrow: 'Letters',
        left: { label: 'Issued', tone: 'good', img: H('52-let-06-issued'), callouts: ['1'], caption: '"Approved", then "Letter issued": status Issued; Download available.' },
        right: { label: 'My letters (employee)', img: E('52-let-07-my-letters'), callouts: ['1'], caption: 'The employee sees only their own issued letters (here LTR-2026-00002), with Open.' } });
    shot(H('52-ast-01-register'), { title: 'Asset register', eyebrow: 'Assets', steps: ['Receive asset.', 'A spare laptop in stock.', 'Status tabs.'], result: 'Tag, category, serial, status, custodian, location and warranty.' });
    cmp({ title: 'Assign an asset', eyebrow: 'Assets',
        left: { label: 'Assign', img: H('52-ast-02-assign'), callouts: ['1', '2', '3'], caption: 'Employee, condition and a note: custody is recorded.' },
        right: { label: 'Assigned', tone: 'good', img: H('52-ast-03-assigned'), callouts: ['1', '2'], caption: '"Asset assigned": LT-0004 to Tanvi Joshi; custody history from today.' } });
    shot(E('52-ast-04-my-assets'), { title: 'The employee\'s My assets', eyebrow: 'Assets', steps: ['My laptop.'], result: 'Only the assets in their own custody (here Priya\'s LT-0002); the employee acknowledges receipt.' });
    cmp({ title: 'An employee raises a request', eyebrow: 'HR requests',
        left: { label: 'Ask HR', img: E('52-tkt-01-ask-hr'), callouts: false, caption: 'What is it about? (Payroll & tax query), subject, description, priority; then Who approves this and Review. The SLA comes from the category.' },
        right: { label: 'Raised', tone: 'good', img: E('52-tkt-02-raised'), callouts: false, caption: '"Request TKT-2026-00003 raised", with Follow this request.' } });
    shot(H('52-tkt-03-hr-queue'), { title: 'The HR queue', eyebrow: 'HR requests', steps: ['New request.', 'SLA due.'], result: 'Category, requester, priority, status, assignee and SLA due date.' });
    cmp({ title: 'Take it, reply, resolve', eyebrow: 'HR requests',
        left: { label: 'Reply', img: H('52-tkt-04-reply'), callouts: ['1'], caption: 'Message, attachment and who sees it: visible to the employee, or an internal HR note. "Assigned to you", then "Reply posted".' },
        right: { label: 'Resolved', tone: 'good', img: H('52-tkt-05-resolved'), callouts: ['1', '2'], caption: 'Resolve is a short wizard. Assignee, SLA and conversation stay on the request.' } });
    cmp({ title: 'What the employee sees', eyebrow: 'HR requests',
        left: { label: 'My requests (Resolved tab)', img: E('52-tkt-06-my-requests'), callouts: ['1', '2'], caption: 'Tip: My requests opens with a status filter that hides Resolved; clear it to see answered requests.' },
        right: { label: 'The answer', img: E('52-tkt-07-request-answer'), callouts: ['1', '2'], caption: 'HR\'s resolution and the conversation; the employee can close and rate, or reopen.' } });

    // ---- 13. Exit
    d.section(13, 'Exit, full & final, alumni', 'From resignation to a lifetime alumni record.');
    d.purpose({ title: 'Take a leaver through exit', eyebrow: 'Exit', goal: 'Record the resignation, clear every stage, settle full & final, complete the exit and keep the person as an alumnus.',
        who: 'The employee resigns; the manager and HR clear stages; HR settles and completes.', where: 'You › My exit; People › Lifecycle › Exit cases; Alumni', before: 'Assets in the leaver\'s custody must be taken back first.',
        flow: [['RESIGN', 'employee'], ['CLEAR', 'manager, assets, HR'], ['SETTLE', 'full & final'], ['COMPLETE', 'Exited'], ['ALUMNI', 'portal']], status: 'VERIFIED IN RUNNING APPLICATION',
        notes: `EVIDENCE: ${SRC} Rahul Sharma (fictional) resigned and was taken through every step on 1 Dec 2026.` });
    cmp({ title: 'The employee resigns', eyebrow: 'Exit',
        left: { label: 'Resign', img: E('70-exit-01-resign'), maxAspect: 1.3, caption: 'A three-step wizard: Details (reason, requested last day; blank = end of notice), Who approves this, Review.' },
        right: { label: 'My exit', img: E('70-exit-02-my-exit'), caption: '"Resignation submitted": EXIT-2026-00003, last working day 18 Dec 2026, Serving notice, clearance 0 of 5.' } });
    d.cards({ title: 'Check the notice before clearance', eyebrow: 'Exit', cards: [{ head: 'Observed in training', body: 'Rahul asked for 18 Dec as his last day. The case uses it and records the notice: 60 days, 17 served, shortfall 43 days, recovered on gross pay ÷ 30.', tone: 'warn' }, { head: 'What to do', body: 'Check the last working day and the notice shortfall on the exit case; agree any relaxation before the full & final is calculated.', tone: 'info' }] });
    cmp({ title: 'HR picks up the case', eyebrow: 'Exit',
        left: { label: 'Exit cases', img: H('70-exit-03-exit-cases'), callouts: ['1', '2'], caption: 'The resignation appears as a new case; HR can also initiate an exit.' },
        right: { label: 'The case', img: H('70-exit-04-case'), callouts: false, caption: 'Type, status, dates, notice and a relieving review; Start clearance, Record exit interview, Generate letter, More.' } });
    cmp({ title: 'Clearance', eyebrow: 'Exit',
        left: { label: 'Started', img: H('70-exit-05-clearance-started'), callouts: ['1', '2'], caption: '"Clearance started; owners notified": stages from the exit checklist.' },
        right: { label: 'Stages', img: H('70-exit-06-clearance-stages'), callouts: ['1', '2', '3'], caption: 'Manager, IT, finance, asset, HR. Per row: Clear, Block, Not applicable, Expected date, Attach evidence, Cancel stage.' } });
    cmp({ title: 'Assets block clearance until returned', eyebrow: 'Exit',
        left: { label: 'Asset stage refused', tone: 'bad', img: H('70-exit-08a-asset-stage-blocked'), callouts: ['1', '2'], caption: '"Not allowed: Assets still in custody: LT-0001. Take them back, or record a recoverable amount."' },
        right: { label: 'Take back', img: H('70-exit-08b-take-back-asset'), callouts: false, caption: 'Condition on return and a note: "Asset back in stock"; then the stage clears.' } });
    cmp({ title: 'All stages cleared; exit interview', eyebrow: 'Exit',
        left: { label: 'Cleared', tone: 'good', img: H('70-exit-08-clearance-done'), callouts: ['1'], caption: 'Every stage cleared, with who and when (the manager cleared his own stage).' },
        right: { label: 'Record exit interview', img: H('70-exit-09-exit-interview'), callouts: false, caption: 'A four-step wizard: reason for leaving, ratings, comments, Review ("Exit interview saved"). Averages use employee answers only.' } });
    cmp({ title: 'Full & final: start the settlement', eyebrow: 'Exit',
        left: { label: 'Full & final tab', img: H('70-exit-10-ff-tab'), callouts: false, caption: 'Start settlement calculates it; Add line for anything extra.' },
        right: { label: 'Calculated', img: H('70-exit-11-ff-calculated'), callouts: false, caption: '"Calculated: net -31,008.76": the 43-day notice shortfall recovery is larger than the salary due.' } });
    cmp({ title: 'Full & final: approved and paid', eyebrow: 'Exit',
        left: { label: 'Settlement', img: H('70-exit-11-ff-settlement'), crop: { x: 380, y: 1300, w: 1780, h: 500 }, caption: 'Earnings 40,222.43, deductions 71,231.19, net -31,008.76; approved by Neha Kapoor; Paid with a reference ("Settlement approved", "Settlement paid").' },
        right: { label: 'Breakdown', img: H('70-exit-12-ff-breakdown'), callouts: false, caption: 'Each line with type, name, amount and its basis (shown as raw technical values).' },
        notes: 'OBSERVATIONS: the same HR person calculated and approved the settlement (no separation of duties enforced here); statutory deductions use rules that are not yet verified. A negative net means the leaver owes the recovery.' });
    cmp({ title: 'Complete the exit', eyebrow: 'Exit',
        left: { label: 'Complete exit', img: H('70-exit-14-complete-exit'), callouts: false, caption: 'Exited on the last working day; login disabled. Needs every clearance stage cleared ("All clearance stages must be cleared first.") and an approved settlement.' },
        right: { label: 'Completed', tone: 'good', img: H('70-exit-15-completed'), callouts: ['1'], caption: '"Exit completed". Completed cases leave the default exit-case list; Create alumni profile follows.' } });
    cmp({ title: 'Alumni: the record continues', eyebrow: 'Alumni',
        left: { label: 'Alumni list', img: H('70-exit-17-alumni-list'), callouts: ['1'], caption: '"Alumni profile created" (a two-step wizard): Rahul Sharma, exited 18 Dec 2026, with the earlier seeded alumnus.' },
        right: { label: 'Employee 360 after exit', img: H('70-exit-18-employee-exited'), callouts: ['1'], caption: 'Exited / Alumni; one lifetime record keeps the whole journey.' } });
    cmp({ title: 'Alumni portal (verified live)', eyebrow: 'Alumni',
        left: { label: 'Former employee signs in', img: E('70-alumni-01-portal'), callouts: ['1', '2'], caption: 'My requests, My documents, Payslips; Request a document or reference.' },
        right: { label: 'HR receives the request', img: H('70-alumni-04-hr-requests'), callouts: ['1'], caption: 'ALR-2026-00001: Verify identity, Approve & generate, Mark delivered, Reject.' },
        notes: 'SAY: The former employee signs in again (a fresh sign-in shows the organisation\'s branded sign-in page; the old session ended at exit) and requests a document: "Request ALR-2026-00001 submitted". HR verifies identity before issuing.' });

    // ---- 14. Imports
    d.section(14, 'Employee imports', 'Upload, inspect, map, validate, approve, run: the whole flow works end to end.');
    d.cards({ title: 'Before you import', eyebrow: 'Imports', cards: [
        { head: 'Switched on per organisation', body: 'Employee import is an operator switch (employee.import_export), off by default. Markedge switched it on for Demo Group with a reason ("Data migration agreed with the customer"). Without it, Employee imports is "not available".', tone: 'info' },
        { head: 'Who may import', body: 'Tenant HR Admin and Account Owner. The HR Manager role does not include employee.import.', tone: 'info' },
        { head: 'The file', body: 'A CSV with a header row; start from Download sample file. Company is required; use names, not codes.', tone: 'info' },
        { head: 'Nothing is written early', body: 'No employee is created until the file is mapped, validated, approved and run.', tone: 'good' },
    ], notes: 'SOURCE: captures 75-imp-01 to 75-imp-10 (1 Dec 2026). Defect F25 (Map columns failing) is fixed.' });
    shot(H('75-imp-01-imports'), { title: 'Employee imports', eyebrow: 'Imports', steps: ['Upload CSV.'], result: 'Import batches with their status. File format and Download sample file explain the columns.' });
    shot(H('75-imp-02-upload'), { title: 'Upload the file', eyebrow: 'Imports', steps: ['CSV file.'], result: 'What is this file for? Add new employees, Update existing employees (matched by employee code), or both. The file format and an example are listed below.' });
    cmp({ title: 'Uploaded, then inspected', eyebrow: 'Imports',
        left: { label: 'Uploaded', img: H('75-imp-03-uploaded'), caption: '"Created": status Uploaded; next: Inspect file reads the rows and matches the columns by name.' },
        right: { label: 'Inspected', img: H('75-imp-04-inspected'), caption: '"3 row(s) staged; 8 column(s) mapped automatically"; next: Map columns.' } });
    cmp({ title: 'Map columns, then validate', eyebrow: 'Imports',
        left: { label: 'Map columns', img: H('75-imp-05-map-columns'), caption: 'Choose the HumIQ field for each column (* = required, such as Company); then More details and Review.' },
        right: { label: 'Mapped', tone: 'good', img: H('75-imp-06-mapped'), caption: '"Mapping saved"; the next step is Validate rows. A missing required field is refused ("Required fields are not mapped: Company.").' } });
    cmp({ title: 'Validate, then approve', eyebrow: 'Imports',
        left: { label: 'Validated', img: H('75-imp-07-validated'), caption: '"3 valid, 0 with errors, 0 to review": 3 to add, 0 to update; next: Approve import.' },
        right: { label: 'Approved', tone: 'good', img: H('75-imp-08-approved'), caption: '"Import approved" under the organisation\'s approval rule (here the uploader may approve); next: Run import.' } });
    cmp({ title: 'Run, and check the result', eyebrow: 'Imports',
        left: { label: 'Run', tone: 'good', img: H('75-imp-09-run'), caption: '"Created 3, updated 0, skipped 0, failed 0". The batch keeps File, Rows, Choices and Columns; More › Download file, Download results.' },
        right: { label: 'In the register', img: H('75-imp-10-imported-employees'), caption: 'Ishita Banerjee (EMP00024) and the others are employees with company, department and designation.' } });
    shot('security-compliance/75-imp-08-hr-manager-not-available', { title: 'Who may import', eyebrow: 'Imports', steps: ['Not available.'], result: '403 "This page is not available to you": employee.import is not in the HR Manager role.' });

    // ---- 15. Audit
    d.section(15, 'Audit history', 'Prove who changed what, when and why.');
    shot(H('50-aud-01-change-history'), { title: 'Change history', eyebrow: 'Audit', callouts: false, steps: [], result: 'Every audited event, newest first, with action, module, record, who and reason.' });
    shot('security-compliance/80-ins-11-audit-event-detail', { title: 'One event in detail', eyebrow: 'Audit', steps: [], result: 'View on a row opens the event: action, module, record, when, reason and the field-level before → after (masked when sensitive). Who and where and Integrity (the hash chain) open below. Here: the CSV export of "Headcount by department".' });
    shot(H('50-aud-03-all-changes-person'), { title: 'All changes for one person', eyebrow: 'Audit', steps: [], result: 'Employee 360 › More › All changes opens Change intelligence for that person (here Tanvi Joshi: joined, onboarding plan auto-started, the line-manager change), each with who, why and Explain. The 360\'s Activity view lists the same audited changes.' });
    d.cards({ title: 'Common mistakes in HR operations', eyebrow: 'Tips', cards: [
        { head: 'Same-day changes', body: 'A transfer effective today is refused ("must start after the current one"): use tomorrow\'s date.', tone: 'warn' },
        { head: 'One person doing two steps', body: 'Letters, documents and pay need a second person; plan who holds each role.', tone: 'info' },
        { head: 'Exits with assets out', body: 'Take assets back first; clearance refuses otherwise.', tone: 'info' },
        { head: 'Onboarding after a manager change', body: 'Open onboarding tasks stay with the previous manager: reassign them.', tone: 'warn' },
        { head: 'Imports', body: 'Check the file against the sample (Company is required) and review the Validate result before you approve and run.', tone: 'info' },
        { head: 'Self-verifying a document', body: 'Verify is greyed out for whoever uploaded the document. Ask a second HR person to verify it.', tone: 'info' },
    ], notes: 'SOURCE: observations during the 1 Dec 2026 capture: transfer refusals, onboarding tasks kept by the previous manager, F&F calculated and approved by the same person; the uploader\'s switched-off Verify (re-captured 2 Dec 2026; until then a server error).' });
    d.exercise({ title: 'Practice (practice tenant only)', tasks: [
        'Hire a fictional employee; first try an existing person\'s e-mail and read the message.',
        'Change the new hire\'s manager effective tomorrow. Where does the change appear?',
        'Generate a letter that needs approval. Try to approve it yourself, then ask a colleague.',
        'Run an exit for a fictional employee with a laptop assigned. What blocks clearance?',
    ], notes: 'ANSWERS: (1) "This person already exists…". (2) Header Reports to, the Journey, Profile › Employment, the Activity view and Change history. (3) "The person who requested a letter cannot approve it."; a second HR person approves and issues. (4) The asset stage: "Assets still in custody…"; take the laptop back first.' });
    d.table({ title: 'Answer key', eyebrow: 'Practice', columns: ['#', 'Answer'], colW: [0.6, 11.53], rows: [
        ['1', 'The wizard stops: "This person already exists… same personal email." Re-use the person or correct the details.'],
        ['2', 'Header (Reports to), Journey, Profile › Employment, the Activity view and Insights › Audit › Change history.'],
        ['3', '"Not allowed: The person who requested a letter cannot approve it." A second HR person approves, then Issue.'],
        ['4', 'Asset clearance: "Assets still in custody: … Take them back, or record a recoverable amount."'],
    ] });
    d.closing({ points: ['The Employee 360 is the record: Profile holds every detail; every change is effective-dated and audited.', 'Duplicates are stopped at hire; managers and jobs change through guided steps.', 'Documents, letters and pay changes need a second person.', 'Run payroll guides the month; runs with blocking exceptions (including unverified statutory rules) cannot be validated.', 'Imports work end to end once Markedge switches them on; the uploader of a document sees Verify greyed out, with the reason.'],
        next: ['Deck 07: troubleshooting', 'Deck 08: access and audit controls', 'Deck 12: reports and analytics', 'Your Tenant Super Admin for role changes'] });
};
