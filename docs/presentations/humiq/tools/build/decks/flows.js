// Reusable workflow sequences built on the executed captures (10-leave-flow, 20-attendance-flow).
'use strict';

const LEAVE_SRC = 'Executed on the training database on 1 Dec 2026 (tools/capture/10-leave-flow.mjs; fresh fictional seed): Priya Nair (Employee) requested Casual leave 21–22 Dec 2026 (14–15 Dec already held a seeded request); Amit Verma (Manager) approved it; Amit rejected Rohan Pillai\'s request with a reason.';
const ATT_SRC = 'Executed on the training database on 1 Dec 2026 (tools/capture/20-attendance-flow.mjs; fresh fictional seed): Priya checked in, corrected a missed punch for Thu 26 Nov (corrections are allowed within 7 days), Amit approved it, Kavya Menon (Tenant HR Admin) recorded a manual punch and processed the day.';

/** Employee side of leave (Deck 1, 11). */
function leaveEmployee(d, { eyebrow = 'Leave', withManager = true } = {}) {
    d.purpose({
        title: 'Request leave and follow it to a decision', eyebrow,
        goal: 'Ask for time off, see your balance before and after, and follow the request until your manager decides.',
        who: 'Any employee with a HumIQ account. Your line manager decides.',
        where: 'Home › Request leave (or + New › Request leave). Status: People › Time & leave › Leave requests.',
        before: 'Know your dates and the leave type. Some types are not allowed during probation.',
        flow: [['START', 'Home'], ['ACTION', 'Request leave wizard'], ['REVIEW', 'Before → After, then Review'], ['APPROVAL', 'Manager decides'], ['RESULT', 'Status and balance']],
        status: 'VERIFIED IN RUNNING APPLICATION',
        notes: `SAY: This is the most common thing employees do in HumIQ. We will follow one real request from start to finish.\nEVIDENCE: ${LEAVE_SRC}\nDEMO LIVE: Only on a practice tenant. In a shared environment do not submit real leave.`,
    });
    d.shot({ title: 'Start from Home', eyebrow, img: 'employee/10-leave-01-home-request-leave',
        steps: ['Select Request leave: it is the main button on your Home.', 'HumIQ Intelligence reminds you of your next leave and its status.'],
        result: 'The Request leave wizard opens: six short steps, ending with Review.',
        notes: `SAY: Request leave is always the first button on an employee Home.\nOBSERVE: The panel on the right says "Your next leave: Casual leave · 14 Dec → 15 Dec (pending)".\nASK: "Where else could you start?" (Answer: + New, or Ctrl K and type "leave".)\nEVIDENCE: ${LEAVE_SRC}` });
    d.shot({ title: 'Step 1: choose the leave type', eyebrow, img: 'employee/10-leave-02-validation',
        steps: ['Next without a leave type: "The leave type field is required."'],
        result: 'The wizard stays on the step until the required field is filled in. Steps: Details, More details, More details (2), Who approves this, Your open requests, Review.',
        notes: 'SAY: Fields with a red asterisk are required. Next checks the step before moving on; nothing is sent until Submit request on the last step.\nOBSERVE: "The leave type field is required." under Leave type, on step 1 of 6.' });
    d.shot({ title: 'Step 2: the dates and your balance', eyebrow, img: 'employee/10-leave-04-form-completed',
        steps: ['First day.', 'Last day.', 'Before → After: working days and the balance left.'],
        result: 'Weekends and holidays are not counted. Here: 2 working days; Casual leave 5 → 3. Start and End allow half days.',
        notes: `SAY: Read the Before → After box before you go on. It shows how many working days the request uses and what will be left.\nOBSERVE: 21–22 Dec 2026 = 2 working days; Casual leave available 5 → 3.\nCOMMON QUESTION: Half days use Start and End (Full day, First half, Second half).\nNEXT STEPS: More details (2) asks for the reason, an optional supporting document and whether colleagues may see the leave; then Who approves this and Your open requests.\nEVIDENCE: ${LEAVE_SRC}` });
    d.shot({ title: 'Review, then Submit request', eyebrow, img: 'employee/10-leave-04b-review', crop: { x: 0, y: 560, w: 1344, h: 1123 },
        steps: ['Leave type, with what is available.', 'Reason: your manager sees it.', 'Submit request.'],
        result: 'Every step is listed with Edit to go back and change it. Nothing is sent until Submit request.',
        notes: `SAY: The last step shows everything you entered, step by step: type, dates, start and end, reason, document and visibility.\nOBSERVE: Casual leave (CL) · 5.0 available; 21–22 Dec 2026, full days; reason "Family visit (training example)".\nEVIDENCE: ${LEAVE_SRC}` });
    d.compare({ title: 'Refused or accepted: read the message', eyebrow,
        left: { label: 'Refused by your leave policy (the message)', tone: 'bad', img: 'employee/10-leave-03-policy-refusal', crop: { x: 1500, y: 20, w: 640, h: 180 }, callouts: ['1'], caption: '"Cannot apply. Earned leave is not available during probation." The list still offers Earned leave; the policy refuses it at Submit request. Choose another type.' },
        right: { label: 'Accepted (the message)', tone: 'good', img: 'employee/10-leave-05-submitted', crop: { x: 1500, y: 20, w: 640, h: 180 }, callouts: ['1'], caption: '"Leave requested: 2.0 day(s)", with Follow this request, Raise another and View my requests.' },
        notes: `SAY: If HumIQ refuses a request, the message says why. The most common reason is a type you are not eligible for yet.\nOBSERVE (real behaviour): Earned leave is still offered in the list during probation, but Submit request is refused. Tell learners this so they are not surprised.\nEVIDENCE: ${LEAVE_SRC}` });
    d.shot({ title: 'Check the status while you wait', eyebrow, img: 'employee/10-leave-06-status-pending',
        steps: ['Your new request is listed under Leave requests.', 'Status shows pending until your manager decides; Cancel is on the right of the row while it is pending.'],
        result: 'You cannot edit a submitted request. Cancel it and submit a new one if something is wrong.',
        notes: 'SAY: Open People › Time & leave › Leave requests. Each row shows type, dates, days, reason, status and who reviewed it.\nAVOID: telling learners they will get an e-mail. E-mail and in-app notices depend on notification rules set by HR.' });
    if (withManager) {
        d.shot({ title: 'Meanwhile, your manager decides', eyebrow, img: 'manager/10-leave-08-decision-card', place: { 4: 'left', 5: 'right' },
            steps: [[1, 'Your manager sees your reason,'], [2, 'whether anyone else in the team is away,'], [3, 'your balance before → after,'], [4, 'and can Approve…'], [5, '…or Reject (a reason is required).']],
            result: 'Deck 2 shows the manager side in full.',
            notes: 'SAY: Your manager sees the same Before → After balance you saw, plus whether others in the team are away on those dates.' });
    }
    d.compare({ title: 'See the decision and your new balance', eyebrow,
        left: { label: 'Leave requests: approved', tone: 'good', img: 'employee/10-leave-13-status-approved', callouts: ['1'], caption: 'Status approved; Reviewed by Amit Verma.' },
        right: { label: 'Balances', img: 'employee/10-leave-14-balances', callouts: ['1'], caption: 'Casual leave: Used 2.0, Pending 2.0 (the 14–15 Dec request), Available 3.0.' },
        notes: `SAY: After the decision, check Leave requests for the status and Balances for what is left. Pending days are already held back from Available.\nEVIDENCE: ${LEAVE_SRC}` });
    d.shot({ title: 'Every balance movement is recorded', eyebrow, img: 'employee/10-leave-15-ledger',
        steps: ['The newest entry: usage −2.00 for the approved request, with its note.'],
        result: 'Monthly accruals and every usage appear as separate entries. Nobody edits this ledger; corrections are new entries.',
        notes: 'SAY: If your balance looks wrong, open Transactions (heading "Leave ledger entries") before asking HR: it explains every change.' });
}

/** Manager side of leave (Deck 2, 9, 11). */
function leaveManager(d, { eyebrow = 'Approvals' } = {}) {
    d.purpose({
        title: 'Decide leave requests', eyebrow,
        goal: 'Approve or reject your team\'s leave with the context you need: reason, overlap with others, and the balance after.',
        who: 'Line managers (any reporting type effective today).',
        where: 'My work › Approvals (the Approval Center). Home shows how many decisions wait.',
        before: 'Nothing to configure. E-mail notices depend on notification rules set by HR.',
        flow: [['START', 'My work › Approvals'], ['REVIEW', 'Decision card'], ['DECIDE', 'Approve or Reject'], ['CONFIRM', 'Note or reason'], ['RESULT', 'Requester sees status']],
        status: 'VERIFIED IN RUNNING APPLICATION',
        notes: `EVIDENCE: ${LEAVE_SRC}\nSAY: One place for every decision: leave, cancellations, attendance corrections, letters, workflow steps.` });
    d.wide({ title: 'The Approval Center', eyebrow, img: 'manager/10-leave-07-approval-center',
        caption: 'Decisions are grouped Urgent, This week and Later, most urgent first; the new request is further down under Later. Keyboard: J/K move, A approve, R reject.',
        legend: [[1, 'How many decisions wait'], [2, 'Summarise what is pending']],
        notes: 'SAY: Urgent means overdue, starting within a day, or flagged.\nOBSERVE: 7 decisions at the time of capture.\nAVOID: using A or R without reading the card: they only open the confirm box; nothing is decided without Confirm.' });
    d.shot({ title: 'Read the context before you decide', eyebrow, img: 'manager/10-leave-08-decision-card', place: { 4: 'left', 5: 'right' },
        steps: [[1, 'The employee\'s reason.'], [2, 'Team overlap: "No one else in the team is away on these dates".'], [3, 'Balance before → after.'], [4, 'Approve.'], [5, 'Reject.']],
        result: 'The card also shows the dates (21 Dec → 22 Dec) and the effective date. Here Casual leave 7 → 5 days.',
        notes: 'SAY: Leave cannot be "sent back" for changes. If you need more information, ask the employee first, or reject with a reason they will see.' });
    d.shot({ title: 'Approve: add an optional note, then Confirm', eyebrow, img: 'manager/10-leave-09-approve-confirm',
        steps: ['Write an optional note.', 'Select Confirm: Approve.'], result: 'Nothing is decided until you confirm. Esc cancels.' });
    d.compare({ title: 'Rejecting needs a reason the employee will see', eyebrow,
        left: { label: 'Reason missing', tone: 'bad', img: 'manager/10-leave-11-reject-reason-required', callouts: ['2'], caption: 'Confirm: Reject without a reason is stopped: "Please fill out this field."' },
        right: { label: 'Rejected with a reason', tone: 'good', img: 'manager/10-leave-12-rejected', callouts: ['1'], caption: '"Leave rejected." The item leaves your queue; the employee sees your reason.' },
        notes: `EVIDENCE: ${LEAVE_SRC}\nSAY: Write the reason for the employee, not for HR: what should they do next?` });
    d.shot({ title: 'After the decision', eyebrow, img: 'manager/10-leave-10-approved',
        steps: ['"Leave approved" confirms the decision.', 'The count of decisions waiting drops.'],
        result: 'The employee sees Approved and "Reviewed by" your name on their Leave requests.',
        notes: 'AVOID: telling the requester "you have been notified": notification depends on rules configured by HR (finding F6).' });
}

/** Employee side of attendance (Deck 1, 11). */
function attendanceEmployee(d, { eyebrow = 'Attendance' } = {}) {
    d.purpose({
        title: 'Check in and correct a missed punch', eyebrow,
        goal: 'Record your day from Home and fix it when a punch is missing or wrong.',
        who: 'Employees whose attendance is tracked. Corrections go to your manager.',
        where: 'Home › Your day › Check in. Home › Fix my attendance (or + New). People › Time & leave.',
        before: 'Your organisation decides whether web check-in is used; devices may record punches instead.',
        flow: [['START', 'Home › Your day'], ['ACTION', 'Check in / Fix (wizard)'], ['APPROVAL', 'Manager approves'], ['PROCESS', 'Day reprocessed'], ['RESULT', 'Attendance record']],
        status: 'VERIFIED IN RUNNING APPLICATION',
        notes: `EVIDENCE: ${ATT_SRC}` });
    d.compare({ title: 'Check in from Home', eyebrow,
        left: { label: 'Before: Your day panel', img: 'employee/20-att-01-your-day-check-in', crop: { x: 400, y: 900, w: 1150, h: 330 }, callouts: ['1', '2'], caption: 'Your day says "Not checked in yet". Select Check in.' },
        right: { label: 'After: the message', tone: 'good', img: 'employee/20-att-02-checked-in', crop: { x: 1500, y: 20, w: 640, h: 180 }, callouts: ['1', '2'], caption: '"Checked in" with the time. The button changes to Check out.' },
        notes: 'SAY: A web check-in records a punch. Attendance records are built when the day is processed.\nAVOID: checking in on behalf of someone else.' });
    d.shot({ title: 'Fix my attendance: 1 Details', eyebrow, img: 'employee/20-att-03-fix-my-attendance',
        steps: ['Date of the day to correct (within the last 7 days).', 'Type, for example Missed punch.', 'Actual in time.', 'Next.'],
        result: 'Five short steps: Details, More details, Who approves this, Your open requests, Review.',
        notes: `OBSERVE: Thu 26 Nov 2026, Missed punch, in 09:05.\nEVIDENCE: ${ATT_SRC}` });
    d.shot({ title: 'Fix my attendance: 2 More details', eyebrow, img: 'employee/20-att-03b-more-details',
        steps: ['Actual out time.', 'Reason (required): your manager reads it.'],
        result: 'Supporting documents are optional. Next shows who approves the correction and your open requests.',
        notes: `OBSERVE: out 18:10, "Badge not read at the gate in the evening (training example)".\nEVIDENCE: ${ATT_SRC}` });
    d.shot({ title: 'Fix my attendance: Review and Submit', eyebrow, img: 'employee/20-att-03c-review', crop: { x: 0, y: 300, w: 1344, h: 1044 },
        steps: ['Check the reason and the times.', 'Submit.'],
        result: 'Edit goes back to a step. Nothing is sent until Submit; then the correction goes to your manager and the day is reprocessed once approved.',
        notes: `KNOWN LIMIT: you cannot withdraw a correction after submitting (finding F42).\nEVIDENCE: ${ATT_SRC}` });
    d.compare({ title: 'Submitted, then waiting', eyebrow,
        left: { label: 'Confirmation', tone: 'good', img: 'employee/20-att-04-correction-submitted', crop: { x: 1500, y: 20, w: 640, h: 180 }, callouts: ['1'], caption: '"Correction sent to your manager", with Follow this request, Raise another and View my requests.' },
        right: { label: 'Regularisations', img: 'employee/20-att-05-regularisation-pending', callouts: ['1'], caption: 'People › Time & leave › Regularisations: the 26 Nov correction is pending.' } });
    d.shot({ title: 'After approval: your corrected day', eyebrow, img: 'employee/20-att-16-my-attendance', callouts: false,
        steps: [['·', 'Each day with shift, status, in/out, worked time and any exception; Regularise on every row.']],
        result: 'Thu 26 Nov (second row) now shows Present, 09:05–18:10, 8:05 worked, with no exception.',
        notes: `EVIDENCE: ${ATT_SRC}\nOBSERVE: the first row is the capture day (Mon 30 Nov), shown as Absent with the exception "Absent without leave".\nSAY: Exceptions such as late, missing punch or absent without leave are calculated; HR sees them in the Exception centre.` });
}

/** Manager side of attendance (Deck 2). */
function attendanceManager(d, { eyebrow = 'Team attendance' } = {}) {
    d.shot({ title: 'Approve an attendance correction', eyebrow, img: 'manager/20-att-06-correction-card', place: { 2: 'left' },
        steps: ['Read the reason; the Before → After box shows the requested in/out times.', 'Approve, then Confirm.'],
        result: '"Approved and attendance reprocessed": the day is recalculated straight away.',
        notes: `EVIDENCE: ${ATT_SRC}` });
    d.compare({ title: 'Your team\'s corrections and exceptions', eyebrow,
        left: { label: 'Regularisations (team)', img: 'manager/20-att-08-team-regularisations', callouts: ['1'], caption: 'Filter by status; pending ones can be decided here or in the Approval Center.' },
        right: { label: 'Exception centre', img: 'manager/20-att-09-exception-centre', callouts: ['1'], caption: 'Missing punch, late, absent and overtime counts for the last 30 days.' },
        notes: 'SAY: Use the Exception centre weekly to spot missing punches before payroll cut-off.' });
}

/** HR side of attendance (Deck 3, 4). */
function attendanceHr(d, { eyebrow = 'Attendance administration' } = {}) {
    d.shot({ title: 'Attendance records and the two HR actions', eyebrow, img: 'hr-admin/20-att-10-records-before',
        steps: ['Manual punch: record a punch when a device was offline.', 'Process day: turn punches and approved corrections into attendance records.'],
        result: 'Both need the attendance.manage permission (Tenant HR Admin, Attendance Admin).' });
    d.shot({ title: 'Record a manual punch', eyebrow, img: 'hr-admin/20-att-11-manual-punch',
        steps: ['Punched at: when the punch happened.', 'Direction (Auto, In or Out).', 'Note (required): why the punch is recorded by hand.'],
        result: 'Two steps: Details, then Review with Submit. The punch is stored with source "manual" and the day is reprocessed.',
        notes: `EVIDENCE: ${ATT_SRC}\nAVOID: using manual punches to fix systematic device problems; raise those with your administrator.` });
    d.compare({ title: 'Process a day', eyebrow,
        left: { label: 'Process day dialog', img: 'hr-admin/20-att-12-process-day', callouts: ['1'], caption: 'Choose the date and Submit.' },
        right: { label: 'Result', tone: 'good', img: 'hr-admin/20-att-13-day-processed', callouts: ['1', '2'], caption: '"21 employee(s) processed for 2026-11-26". Records show shift, status, in/out, worked time and exceptions.' },
        notes: `EVIDENCE: ${ATT_SRC}` });
    d.compare({ title: 'Check exceptions and raw punches', eyebrow,
        left: { label: 'Exception centre', img: 'hr-admin/20-att-14-exception-centre', callouts: ['1'], caption: 'Counts for 30 days; rows that need action.' },
        right: { label: 'Punches', img: 'hr-admin/20-att-15-punches', callouts: ['1'], caption: 'Every punch with its source (web, manual, device) and processing status.' } });
}

module.exports = { leaveEmployee, leaveManager, attendanceEmployee, attendanceManager, attendanceHr, LEAVE_SRC, ATT_SRC };
