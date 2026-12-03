// Deck 1 — Employee user training (plain language).
'use strict';
const common = require('./common');
const flows = require('./flows');

module.exports = (lib) => {
    const { Deck, has } = lib;
    const d = new Deck({
        num: 1, file: '01-HumIQ-Employee-User-Training.pptx', short: 'Employee training',
        title: 'Employee User Training',
        subtitle: 'Use HumIQ for your own work: find your way, ask for leave, fix attendance, get help from HR, and follow your goals and learning.',
        audience: 'Every employee with a HumIQ account',
    });
    const E = (n) => `employee/${n}`;
    const shot = (name, o) => { if (has(name)) d.shot({ img: name, ...o }); else lib.WARN.push(`deck 1: missing ${name}`); };
    const cmp = (o) => { if (has(o.left.img) && has(o.right.img)) d.compare(o); else lib.WARN.push(`deck 1: missing ${o.left.img} / ${o.right.img}`); };
    const SRC = 'Captured on the training database on 1 Dec 2026 (a fresh fictional seed) as Priya Nair and Rahul Sharma, fictional employees of the fictional Demo Group (tools/capture/30-employee.mjs, 10-leave-flow.mjs, 20-attendance-flow.mjs).';

    d.cover({ shot: E('30-self-04-home'), notes: `SAY: Welcome. In about an hour you will know how to do the everyday things in HumIQ yourself. Everything you see is the real application with invented people.\nEVIDENCE: ${SRC}\nAVOID in a shared training tenant: submitting real leave or real personal details.` });
    d.statusLegend('SAY: Each picture is a real HumIQ screen. The green label means we tried it and it worked. A red label means there is a known problem; the slide tells you what to do instead.');
    common.statusSimple(d);
    d.numbered({ title: 'What you will be able to do', eyebrow: 'Learning objectives', items: [
        ['Sign in and find your way', 'Home, menus, search'],
        ['Look after your own record', 'details, documents, letters'],
        ['Ask for leave and fix attendance', 'and see your manager\'s answer'],
        ['Get help from HR', 'requests, policies, announcements'],
        ['See pay and tax information', 'what is available today'],
        ['Follow your goals and learning', 'check-ins, reviews, courses'],
    ], notes: 'ASK: "What do you most often need from HR?" Point to the section that answers it.' });

    // ---- Getting started
    d.section(1, 'Getting started', 'Sign in, read your Home, and find anything in a few keystrokes.');
    cmp({ title: 'Sign in', eyebrow: 'Getting started',
        left: { label: 'Sign-in page', img: E('30-self-01-sign-in'), callouts: ['1', '2', '4'], caption: 'Your work e-mail and password, then Sign in. Forgot password? sends a reset link.' },
        right: { label: 'If it does not work', tone: 'bad', img: E('30-self-02-sign-in-failed'), callouts: ['1'], caption: '"These credentials do not match our records." Check your password or use Forgot password?. If it still fails, ask HR.' },
        notes: 'SAY: The message never says exactly what is wrong, on purpose: it protects your account.\nIF YOUR ORGANISATION REQUIRES IT: you will also enter a 6-digit code from an authenticator app.' });
    shot(E('30-self-03-first-home-welcome'), { title: 'Your first visit', eyebrow: 'Getting started', steps: ['A short welcome note.', 'Got it hides the note.', 'Search anything (Ctrl K).', 'Request leave.'], result: 'HumIQ puts your work on Home, each item with the reason it is there.' });
    shot(E('30-self-04-home'), { title: 'Read your Home', eyebrow: 'Getting started', steps: ['For you: things about you, such as probation or an expiring passport.', 'Need attention: reminders such as missing bank details.', 'HumIQ Intelligence: short facts with their source.', 'Start something: common requests.'], result: 'Not now hides a reminder for a while; Open takes you to the place to act.' });
    shot(E('30-self-05-home-full'), { title: 'Further down Home', eyebrow: 'Getting started', steps: ['Your day: check in and out.', 'My requests and their status.', 'Your momentum: from joining to confirmation.', 'Start something.'], result: 'Scroll for your day, your requests, what changed and your people.' });
    shot(E('30-self-06-navigation'), { title: 'Menus', eyebrow: 'Getting started', steps: ['Sidebar sections.', 'The area you are in.', 'Area bar: pages in this area.', '"All in …" lists everything in the area.'], result: 'You only see menus your role allows.' });
    cmp({ title: 'Search: Ctrl K', eyebrow: 'Getting started',
        left: { label: 'Find a person', img: E('30-self-07-search-person'), callouts: ['1', '2'], caption: 'Type a name: Preview or see them in the org map.' },
        right: { label: 'Find a page', img: E('30-self-08-search-payslip'), callouts: ['1'], caption: 'Type "payslip": pages and actions you are allowed to open.' } });
    cmp({ title: 'Start something and My day', eyebrow: 'Getting started',
        left: { label: '+ New', img: E('30-self-09-quick-launch'), callouts: ['1'], caption: 'Everything you can start: leave, attendance correction, HR request…' },
        right: { label: 'My day (avatar menu)', img: E('30-self-10-my-day'), callouts: ['1', '2', '3'], caption: 'Apply leave, Regularise attendance, Ask HR; today\'s attendance and balances.' } });
    shot(E('30-self-11-my-work'), { title: 'My work: everything waiting', eyebrow: 'Getting started', steps: ['Show: Everything, Decisions, Tasks, Follow-ups, My requests.', 'Coming up: due later, nothing to do yet.'], result: '"Do this next" suggests the most urgent item first (here "Bank account missing").' });
    cmp({ title: 'Notifications', eyebrow: 'Getting started',
        left: { label: 'Notifications page', img: E('30-self-12-notifications'), callouts: ['1', '2', '3'], caption: 'Grouped; Open, Mark read, Snooze. Preferences decide e-mail or in-app.' },
        right: { label: 'Bell', img: E('30-self-13-bell-panel'), callouts: ['1'], caption: 'Unread notifications in a side panel.' },
        notes: 'SAY: Some notices depend on rules your HR team sets up; not every event sends an e-mail.' });

    // ---- Your record
    d.section(2, 'Your record', 'See your details and documents; ask HR to change anything that is wrong.');
    shot(E('30-self-14-my-record-now'), { title: 'Your record', eyebrow: 'Your record', steps: ['Your record (open it from the avatar menu › My profile).', 'Views: Now, Profile, Journey, Work, Time, Growth, Rewards, Documents.', 'Who you report to.'], result: 'Read only. Changes go through HR so they are recorded properly.' });
    shot(E('30-self-16-my-profile'), { title: 'Profile: every detail, by area', eyebrow: 'Your record', steps: ['The Profile view.', 'Details not recorded yet: open an area to see which.', 'Areas: Personal, Contact & addresses, Employment, Family & nominees, Education & experience, Other details.'], result: 'Read only for you. To correct or add a detail, raise an HR request (Ask HR).',
        notes: `OBSERVE: "9 key details are not recorded yet" for this fictional employee, for example date of birth, gender and nationality under Personal.\nEVIDENCE: ${SRC}` });
    cmp({ title: 'Employment details and work history', eyebrow: 'Your record',
        left: { label: 'Profile › Employment', img: E('30-self-17-my-profile-employment'), callouts: ['1'], caption: 'Employee code, status, joining date, probation end, company, department, team, designation and location as they stand today.' },
        right: { label: 'Work', img: E('30-self-15-my-record-work'), callouts: ['1'], caption: 'Reporting lines with their dates, the policies that apply to you, onboarding, exit and workflows.' } });
    cmp({ title: 'Documents and letters', eyebrow: 'Your record',
        left: { label: 'Documents', img: E('30-self-18-my-documents'), callouts: ['1'], caption: 'Your documents and letters by type, with what is pending or expiring soon. HR uploads them; send renewals to HR.' },
        right: { label: 'My letters', img: E('30-self-19-my-letters'), callouts: ['1'], caption: 'Letters HR issued to you, to open and download. Empty here: none had been issued to Priya.' } });

    // ---- Leave and attendance
    d.section(3, 'Leave', 'Request leave, follow it, and see your balance change.');
    flows.leaveEmployee(d);
    d.section(4, 'Attendance', 'Check in, and correct a day when a punch is missing.');
    flows.attendanceEmployee(d);

    // ---- HR services
    d.section(5, 'Help from HR', 'Ask a question, read policies, follow announcements.');
    shot(E('30-self-35-my-hr'), { title: 'My HR', eyebrow: 'Help from HR', steps: ['Ask HR.', 'Tabs: Overview, Requests, Tasks, Approvals, Documents, Policies, Services, Surveys…', 'Needs you: what waits for you.'], result: 'Services › My HR ("How can HR help?") is where you start anything with HR.' });
    shot(E('30-self-36-ask-hr-form'), { title: 'Ask HR', eyebrow: 'Help from HR', steps: ['What is it about? (for example Letters & certificates).', 'Subject.', 'Description.', 'Priority.', 'Next: then Who approves this and Review, where you submit.'], result: 'Do not put bank numbers or ID numbers in the text: HR will ask through a secure route.' });
    cmp({ title: 'Your request gets a number', eyebrow: 'Help from HR',
        left: { label: 'Submitted', tone: 'good', img: E('30-self-37-ask-hr-submitted'), callouts: ['1'], caption: '"Request TKT-2026-00002 raised", with Follow this request.' },
        right: { label: 'My HR tickets', img: E('30-self-38-my-requests'), callouts: ['1', '2'], caption: 'Status Submitted and the date HR aims to answer by (SLA due).' } });
    shot(E('30-self-39-request-detail'), { title: 'Follow the conversation', eyebrow: 'Help from HR', steps: ['Your request.'], result: 'Status, target date and messages with HR in one place.' });
    shot(E('30-self-40-knowledge-base'), { title: 'Knowledge base', eyebrow: 'Help from HR', steps: ['A published article.'], result: 'HR articles; those you must acknowledge are marked.' });
    cmp({ title: 'Acknowledge a policy', eyebrow: 'Help from HR',
        left: { label: 'Leave policy', img: E('30-self-41-policy-acknowledge'), callouts: ['1'], caption: '"I have read and understood" records your acknowledgement of this version.' },
        right: { label: 'Acknowledged', tone: 'good', img: E('30-self-42-policy-acknowledged'), callouts: ['1'], caption: 'Confirmation; the policy leaves "Policies to acknowledge".' } });
    cmp({ title: 'Announcements', eyebrow: 'Help from HR',
        left: { label: 'Announcements', img: E('30-self-46-announcements'), callouts: ['1', '2'], caption: 'Some ask you to acknowledge them.' },
        right: { label: 'Acknowledged', tone: 'good', img: E('30-self-47-announcement-acknowledged'), callouts: ['1'], caption: 'Confirmation; the announcement shows it is acknowledged.' } });
    cmp({ title: 'Give feedback', eyebrow: 'Help from HR',
        left: { label: 'Give feedback', img: E('30-self-44-give-feedback-form'), callouts: ['1', '2', '3'], caption: 'Identified, confidential or anonymous; a category; your feedback.' },
        right: { label: 'After Submit', tone: 'good', img: E('30-self-45-give-feedback-error'), callouts: ['1'], caption: '"Thank you — your feedback was sent." It goes to HR\'s feedback inbox.' },
        notes: 'SAY: Confidential keeps your name apart; anonymous means nobody can reply. For a complaint that needs investigation, raise a grievance; for a request, use Services (the form says so).\nOBSERVE: earlier captures showed an error after Submit (finding F17); on 1 Dec 2026 the confirmation appeared instead.\nAVOID: asking employees to resubmit; it creates duplicates.' });
    shot(E('30-self-43-surveys'), { title: 'Surveys', eyebrow: 'Help from HR', steps: ['Surveys tab.'], result: 'Surveys open to you appear here (none were open in the training data).' });

    // ---- Pay
    d.section(6, 'Pay and tax', 'What you can see today, and what is not available yet.');
    shot(E('30-self-20-payslips-none'), { title: 'Payslips: not yet', eyebrow: 'Pay and tax', steps: ['Empty state.'], result: '"No payslips yet". Payslips appear here once payroll publishes them; none had been published in the training data.' });
    shot(E('30-self-21-tax-declaration-form'), { title: 'Declare investments', eyebrow: 'Pay and tax', steps: ['Financial year (2026-27).', 'Tax regime: New regime is the default; the Old regime lets you declare the items in the next steps.', 'Save and finish later keeps a draft.', 'Next.'],
        result: '12 steps: Start (tax regime), Rent, 80C savings, NPS, Health insurance, Education loan, Donations, Savings interest, Home loan, Other income, Previous job, Review. Submit on the Review step.',
        notes: `SAY: Tick what applies to you in each step and enter the amount; leave a step empty if nothing applies. Payroll uses the declaration for the tax deducted every month and asks for proofs later in the year.\nEVIDENCE: ${SRC}` });
    shot(E('30-self-22-tax-declaration-saved'), { title: 'Your declaration as a draft', eyebrow: 'Pay and tax', steps: ['The 2026-27 declaration: New regime (default), status draft, with Open and Form 12BB.'], result: 'Saved as a draft. Open it to continue; it stays a draft until you submit it from the Review step.' });
    shot(E('30-self-23-my-compensation'), { title: 'My compensation', eyebrow: 'Pay and tax', steps: ['Pay in force today.', 'History of approved changes.'], result: 'Read only (figures are fictional). Every view is recorded.' });

    // ---- Growth
    d.section(7, 'Goals, reviews, career and learning', 'Keep your goals current, complete your review, grow your skills.');
    shot(E('30-self-24-goals'), { title: 'Your goals', eyebrow: 'Goals', steps: ['A goal linked to a team goal.', 'Check in.'], result: 'Weight, progress and the goal each one supports.' });
    shot(E('30-self-25-goal-check-in'), { title: 'Check in on a goal', eyebrow: 'Goals', steps: ['Key result.', 'Current value.', 'Confidence.', 'Goal status (shown on the goal and in its filters).'], result: 'Three steps: Details, More details, Review; Submit on Review records it. Progress is recalculated from the key result (here 40 → 80 target; 68 = 70%).' });
    shot(E('30-self-26-goal-updated'), { title: 'Progress updated', eyebrow: 'Goals', steps: ['Confirmation.', 'New progress.'], result: '"Progress updated": 55% → 70%. Tip: check in on the key result; a check-in on the goal itself does not change progress when it has key results.' });
    shot(E('30-self-27-appraisal'), { title: 'Your appraisal', eyebrow: 'Reviews', steps: ['Cycle stage: Self review.', 'Self review.'], result: 'Complete your self review before the stage closes.' });
    shot(E('30-self-28-self-review-form'), { title: 'Self review', eyebrow: 'Reviews', steps: ['Rate each goal from 1 to 5, with an optional comment.', 'Next: competencies, then the overall rating, then Review.'], result: 'Submit on the Review step sends it ("Review submitted"). Then your manager reviews.' });
    shot(E('30-self-29-self-review-submitted'), { title: 'Self review submitted', eyebrow: 'Reviews', steps: ['Self: submitted, overall 4.00.'], result: 'You see your own review; your manager\'s review is not shown to you here.' });
    cmp({ title: 'Your career', eyebrow: 'Career',
        left: { label: 'Career passport', img: E('30-self-30-career-passport'), callouts: ['1', '2'], caption: 'Skills, certifications, performance history, aspirations and next step.' },
        right: { label: 'My career', img: E('30-self-31-my-career'), callouts: ['1', '2'], caption: 'Choose what to share, record aspirations and mobility interest.' } });
    shot(E('30-self-32-my-learning'), { title: 'My learning', eyebrow: 'Learning', steps: ['An assigned course.', 'Request learning.'], result: 'Assigned learning, certificates, skills and development plans.' });
    cmp({ title: 'Start a course', eyebrow: 'Learning',
        left: { label: 'Enrolment', img: E('30-self-33-enrolment'), callouts: ['1', '2'], caption: 'Status Assigned, due date and modules; Start.' },
        right: { label: 'Started', tone: 'good', img: E('30-self-34-enrolment-started'), callouts: ['1', '2'], caption: '"Started": In progress; mark modules complete as you go.' } });

    // ---- Account
    d.section(8, 'Your account', 'Security, preferences, devices and limits.');
    cmp({ title: 'Account security and preferences', eyebrow: 'Your account',
        left: { label: 'Account security', img: E('30-self-48-account-security'), callouts: ['1', '2'], caption: 'Change your password; set up an authenticator app (2FA).' },
        right: { label: 'Preferences', img: E('30-self-49-preferences'), callouts: ['1', '2'], caption: 'Density, pinned people, Home and notification preferences.' },
        notes: 'SAY: Never share your password or authenticator codes, not even with HR or support.' });
    cmp({ title: 'Phone and dark mode', eyebrow: 'Your account',
        left: { label: 'Phone', img: E('30-self-50-phone-home'), maxAspect: 2.2, callouts: ['1'], caption: 'The same Home with a bottom bar. Use your phone\'s browser (there is no app).' },
        right: { label: 'Dark theme', img: E('30-self-51-dark-home'), callouts: false, caption: 'Avatar menu › theme: light, dark or system.' } });
    shot(E('30-self-52-restricted-page'), { title: 'Pages you cannot open', eyebrow: 'Your account', steps: ['Not available.', 'Go to Home.'], result: '"This page is not available to you" means the page is for another role, not that something is broken.' });
    cmp({ title: 'If you resign', eyebrow: 'Your account',
        left: { label: 'My exit', img: E('30-self-53-my-exit'), callouts: ['1'], caption: 'You › My exit shows any exit case and Resign.' },
        right: { label: 'Resign (shown, then cancelled)', img: E('30-self-54-resign-form'), maxAspect: 1.3, callouts: ['1', '2'], caption: 'Reason and requested last day (blank = end of notice); then Who approves this and Review. HR takes it from there.' },
        notes: 'AVOID: submitting this in a shared training tenant. In the capture the form was cancelled.' });

    d.cards({ title: 'Common mistakes and how to avoid them', eyebrow: 'Tips', cards: [
        { head: 'Leave type not allowed', body: 'Some types are refused during probation even if a balance shows. Read the message and pick another type.', tone: 'warn' },
        { head: 'Editing a submitted request', body: 'You cannot edit it. Cancel while it is pending and submit a new one.' },
        { head: 'Waiting for an e-mail', body: 'Check My work and Leave requests instead; e-mails depend on your organisation\'s settings.' },
        { head: 'Personal data in messages', body: 'Never type bank or ID numbers into Ask HR or feedback.', tone: 'bad' },
        { head: 'Wrong details on your record', body: 'Use Ask HR; you cannot edit your record yourself.' },
        { head: 'A page says not available', body: 'It belongs to another role. Ask your manager or HR if you think you need it.' },
    ] });
    d.exercise({ title: 'Try it yourself (practice tenant only)', tasks: [
        'Find your Casual leave balance and how many days are pending.',
        'Request one day of Casual leave next month, then cancel it while it is pending.',
        'Raise an HR request asking where to find the holiday list. Note the request number.',
        'Check in on one of your goals and see the new progress.',
    ], notes: 'ANSWER KEY: (1) People › Time & leave › Balances, Casual leave row: Pending and Available. (2) Home › Request leave, then Submit request on the Review step; then Leave requests › Cancel on the pending row. (3) Services › My HR › Ask HR; number shown in the confirmation and in My HR tickets. (4) People › Growth › Goals › Check in on the key result.' });
    d.table({ title: 'Answer key', eyebrow: 'Practice', columns: ['#', 'Where and how'], colW: [0.6, 11.53], rows: [
        ['1', 'People › Time & leave › Balances: the Casual leave row shows Pending and Available.'],
        ['2', 'Home › Request leave › Casual leave, one day, reason; Submit request on the Review step. Then Leave requests › Cancel on that row.'],
        ['3', 'Services › My HR › Ask HR: what it is about, subject, description, Next; Submit on the Review step. The number appears in the confirmation and in My HR tickets.'],
        ['4', 'People › Growth › Goals › Check in: choose the key result, enter the current value and confidence, Next, Submit. Progress updates.'],
    ] });
    d.closing({ next: ['Your HR team: My HR › Ask HR', 'Your manager, for approvals', 'Ask HumIQ (sidebar): explains with sources, never decides', 'Your organisation\'s support contacts (shared at go-live)'], points: ['Home and My work show what needs you, with the reason.', 'Request leave and fix attendance from Home; your manager decides.', 'Ask HR from My HR; follow the request number.', 'Payslips appear once payroll publishes them; declare investments step by step and submit from Review.', 'Keep goals current and finish your self review on time.'] });
    return d;
};
