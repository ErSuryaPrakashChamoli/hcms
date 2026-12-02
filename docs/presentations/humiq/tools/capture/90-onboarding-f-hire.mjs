// Deck 4 stage 5: hire the first employees with the Hire employee wizard (Person → Employment → Position → Manager → Review),
// including the duplicate-person check. EXECUTED on the disposable training database (Northwind Retail). Re-runnable.
import { start, open, go, shot, finish, idle, toasts, closeToasts, setForm, dump } from './lib.mjs';
import './d-accounts.mjs';

const s = await start('90-onboarding-f-hire');
const D = { deck: [4, 3], workflow: 'Employee data: hire with the wizard', prereq: 'Organisation, designations and levels configured; employee.create permission' };
const pg = await open(s, 'nwadmin', '/admin/employees');
const field = (label) => pg.locator('main label').filter({ hasText: new RegExp(`^\\s*${label.replace(/[()&]/g, '\\$&')}\\s*\\*?\\s*$`) }).first().locator('xpath=ancestor::div[.//button][1]');
async function pick(label, text, search = text) {
    await field(label).locator('button').first().click();
    await idle(pg, 500);
    await pg.keyboard.type(search.slice(0, 10), { delay: 30 });
    await idle(pg, 1200);
    await pg.locator('[role=option]:visible, .fi-select-input-option:visible').filter({ hasText: text }).first().click();
    await idle(pg, 700);
}
const next = async () => { await pg.locator('main').getByRole('button', { name: /^\s*Next/ }).filter({ visible: true }).last().click(); await idle(pg, 1500); };

async function hire(p, shots = {}) {
    await go(pg, '/admin/employees');
    if (!p.duplicate && await pg.locator('main').getByText(`${p.first} ${p.last}`).count()) { console.log('    exists', p.first); return; }
    await go(pg, '/admin/employees/create');
    await pg.setViewportSize({ width: 1440, height: 1250 });
    await pg.locator('[id="form.first_name"]').fill(p.first);
    await pg.locator('[id="form.last_name"]').fill(p.last);
    await setForm(pg, 'date_of_birth', p.dob);
    await pg.locator('[id="form.personal_email"]').fill(p.personal);
    await idle(pg, 1200);
    if (shots.person) await shot(s, pg, shots.person, { ...D, screen: 'Hire employee › 01 Person', action: 'Name, date of birth, personal details and personal e-mail',
        expected: 'The person is checked against existing people before you continue', callouts: [{ loc: pg.getByRole('button', { name: /Person Who is joining/ }), n: 1, label: 'Step 1 of 12' }, { loc: pg.locator('[id="form.first_name"]'), n: 2, label: 'Name' }, { loc: pg.locator('[id="form.personal_email"]'), n: 3, label: 'Personal e-mail' }] });
    await next();
    if (p.duplicate) {
        await pg.evaluate(() => window.scrollTo(0, 0));
        if (shots.dup) await shot(s, pg, shots.dup, { ...D, deck: [4, 3, 7], workflow: 'Person matching and duplicate prevention', screen: 'Hire employee › 01 Person (duplicate check)',
            action: 'Enter a person who already exists (same name, date of birth and personal e-mail) and press Next', expected: 'HumIQ matches the existing person and stops or warns before a duplicate is created',
            callouts: [{ sel: '.fi-no-notification', n: 1, label: 'This person already exists' }, { loc: field('Existing person (re-use instead of creating a new one)'), n: 2, label: 'Re-use the existing person' }] });
        await dump(pg, 'main', 30);
        return;
    }
    // Today: 01 Person, 02 Identity numbers, 03 Employment, 04 Position, 05 Manager, 06 Address, 07 Family, 08 Bank,
    // 09 Previous employment, 10 Other details, 11 Sign-in, 12 Review.
    await next();   // 02 Identity numbers (optional) → 03 Employment
    const company = pg.locator('[id="form.company_id"]');
    if (await company.evaluate((e) => e.tagName) === 'SELECT') await company.selectOption({ label: 'Northwind Retail' }); else await pick('Company', 'Northwind Retail', 'Northwind');
    await idle(pg, 800);
    await setForm(pg, 'joining_date', p.joining);
    await pg.locator('[id="form.work_email"]').fill(p.work);
    await idle(pg, 800);
    if (shots.employment) await shot(s, pg, shots.employment, { ...D, screen: 'Hire employee › 03 Employment', action: 'Company, joining date, probation end, employee code, work e-mail and phone',
        expected: 'Employee code is generated when left blank', callouts: [{ loc: company, n: 1, label: 'Company' }, { loc: pg.locator('[id="form.joining_date"]'), n: 2, label: 'Joining date' }, { loc: pg.locator('[id="form.work_email"]'), n: 3, label: 'Work e-mail' }] });
    await next();   // 04 Position
    for (const [label, text, search] of [['Location', 'Bengaluru HQ', 'Bengaluru'], ['Business unit', 'Retail Operations', 'Retail'], ['Department', p.dept, p.dept.slice(0, 6)], ...(p.team ? [['Team', p.team, p.team.slice(0, 6)]] : []),
        ['Designation', p.designation, p.designation.slice(0, 6)], ['Level', p.level, p.level], ['Employment type', 'Full-time', 'Full'], ['Employee category', 'Permanent', 'Perm'], ['Work mode', 'Office', 'Office']]) {
        await pick(label, text, search).catch((e) => console.log(`    ${label} pick failed`, String(e).split('\n')[0].slice(0, 100)));
    }
    if (shots.position) await shot(s, pg, shots.position, { ...D, screen: 'Hire employee › 04 Position', action: 'Location, business unit, department, team, designation, level, employment type, category and work mode',
        expected: 'Places the person in the structure built earlier', callouts: [{ loc: field('Department'), n: 1, label: 'Department' }, { loc: field('Designation'), n: 2, label: 'Designation' }, { loc: field('Level'), n: 3, label: 'Level' }] });
    await next();   // 05 Manager
    if (p.manager) await pick('Line manager', p.manager, p.manager.split(' ')[0]).catch((e) => console.log('    manager pick failed', String(e).slice(0, 120)));
    await idle(pg, 800);
    if (shots.manager) await shot(s, pg, shots.manager, { ...D, screen: 'Hire employee › 05 Manager', action: p.manager ? `Reporting line: ${p.manager}` : 'Reporting line (none for the first hire)',
        expected: 'The line manager decides approvals for this person', callouts: [{ loc: field('Line manager'), n: 1, label: 'Line manager' }] });
    if (process.env.PROBE) { return; }
    // 06–11 are optional; a new joiner with no earlier employer is marked as a fresher on Previous employment.
    for (let k = 0; k < 10; k++) {
        const fresher = pg.locator('[id="form.is_fresher"]').filter({ visible: true });
        if (await fresher.count() && !(await fresher.isChecked().catch(() => true))) { await fresher.check().catch(() => {}); await idle(pg, 600); }
        if (await pg.locator('main').getByRole('button', { name: /Create employee/ }).filter({ visible: true }).count()) break;
        await next();
    }
    const reason = pg.locator('[id="form.audit_reason"]').filter({ visible: true });
    if (await reason.count()) await reason.fill(`New hire, offer ${p.offer} accepted (training example)`);
    await idle(pg, 800);
    if (shots.review) await shot(s, pg, shots.review, { ...D, screen: 'Hire employee › 12 Review', action: 'Check every detail, then Create employee',
        expected: 'Every detail listed by step with Edit; nothing is saved until Create employee', callouts: [{ loc: pg.getByRole('button', { name: /Create employee/ }), n: 1, label: 'Create employee' }] });
    await pg.getByRole('button', { name: /Create employee/ }).first().click();
    await idle(pg, 3000);
    if (await pg.locator('.fi-modal-window:visible').count()) { await pg.locator('.fi-modal-window:visible').last().getByRole('button').filter({ hasText: /Create|Confirm|Submit/ }).last().click(); await idle(pg, 3000); }
    console.log('    hired', p.first, pg.url(), (await toasts(pg)).join(' / '));
    await pg.setViewportSize({ width: 1440, height: 900 });
    if (shots.created) await shot(s, pg, shots.created, { ...D, screen: 'Employee hired (outcome page)', action: 'Create employee', expected: 'What the hire created, what was left for later and the next steps (Open the Employee 360 …); record, reports to',
        callouts: [{ sel: '.fi-no-notification', n: 1, label: 'Confirmation' }, { loc: pg.getByText('Open the Employee 360').first(), n: 2, label: 'Next steps' }] });
    await closeToasts(pg);
}

const VIVEK = { first: 'Vivek', last: 'Rao', dob: '1988-03-14', personal: 'vivek.rao.home@example.test', joining: '2026-11-02', work: 'vivek.rao@northwind.example', dept: 'Store Operations', designation: 'Store Manager', level: 'L4', offer: 'NW-OF-001' };
const ISHITA = { first: 'Ishita', last: 'Sen', dob: '1999-07-21', personal: 'ishita.sen.home@example.test', joining: '2026-11-09', work: 'ishita.sen@northwind.example', dept: 'Store Operations', team: 'Store Excellence', designation: 'Retail Associate', level: 'L2', manager: 'Vivek Rao', offer: 'NW-OF-002' };
const ROHIT = { first: 'Rohit', last: 'Menon', dob: '1994-01-05', personal: 'rohit.menon.home@example.test', joining: '2026-11-02', work: 'rohit.menon@northwind.example', dept: 'People & Culture', designation: 'HR Executive', level: 'L3', offer: 'NW-OF-003' };

await hire(VIVEK, { person: 'client-onboarding/90-onb-38-hire-person', employment: 'client-onboarding/90-onb-39-hire-employment', position: 'client-onboarding/90-onb-40-hire-position',
    manager: 'client-onboarding/90-onb-41-hire-manager', review: 'client-onboarding/90-onb-42-hire-review', created: 'client-onboarding/90-onb-43-hire-created', probe: !!process.env.PROBE });
if (!process.env.FIRST_ONLY) {
    await hire(ISHITA, { manager: 'client-onboarding/90-onb-44-hire-with-manager' });
    await hire(ROHIT);
    await hire({ ...ISHITA, duplicate: true }, { dup: 'client-onboarding/90-onb-45-duplicate-person' });
}
await finish(s);
