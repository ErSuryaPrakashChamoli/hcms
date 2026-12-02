// Services and communication chapter screenshots (prefix svc; 07-services-and-communication.md).
// Usage: node svc.mjs [NN ...]   (no arguments = every image svc-01 … svc-25; 'seed' must be asked for explicitly)
// Read-only: forms are opened, filled with example text and cancelled; nothing seeded is changed.
// The one exception is the opt-in step 'seed' (node svc.mjs seed): on a disposable showcase database without them, it
// creates the two example records two images need: a DRAFT survey "Sample pulse survey (guide example)" (never opened
// or sent) and one ANONYMOUS feedback item from Rahul Sharma. Run it once before 21, 22 and 24.
import { start, open, annotate, clearCallouts, shot, record, finish, settle } from './lib.mjs';

const only = process.argv.slice(2);
const want = (k) => (only.length === 0 && k !== 'seed') || only.includes(k);
const s = await start('svc');
const problems = [];
const miss = (name, m) => { if (m.length) { problems.push(`${name}: MISSING ${m.join(', ')}`); console.log('MISSING in', name, m); } };
const modal = (p) => p.locator('.fi-modal-window:visible').last();
const rec = (name, persona, path, caption) => record(s, { name, persona, path, caption });
const stepLabel = (root, name) => root.locator('.fi-sc-wizard-header-step-label').filter({ hasText: new RegExp(`^\\s*${name}\\s*$`) }).first();
const label = (root, text) => root.locator('.fi-fo-field-label-content').filter({ hasText: text }).first();
const modalClip = async (p, m) => { const b = await m.boundingBox(); const vp = p.viewportSize(); return { x: b.x, y: Math.max(0, b.y), width: b.width, height: Math.min(vp.height - Math.max(0, b.y), b.height) }; };
// Clip the page from the top of `top` to just below `bottom` (both locators), full width of `top`.
async function clipBetween(top, bottom, pad = 24) {
    const a = await top.boundingBox(); const b = await bottom.boundingBox();
    return { x: a.x, y: Math.max(0, a.y), width: a.width, height: b.y + b.height + pad - Math.max(0, a.y) };
}
async function step(name, fn) {
    if (!want(name)) return;
    try { await fn(); console.log('OK', name); } catch (e) { problems.push(`${name}: ${e.message.split('\n')[0]}`); console.log('FAIL', name, e.message.split('\n')[0]); }
}
// Pick an option in a Filament searchable select (not a native <select>) inside root, by the field's label.
async function pick(p, root, fieldLabel, option) {
    const field = root.locator('.fi-fo-field').filter({ hasText: fieldLabel }).first();
    const native = field.locator('select');
    if (await native.count()) { await native.first().selectOption({ label: option }); await p.waitForTimeout(800); return; }
    await field.locator('.fi-select-input-btn').first().click();
    await p.waitForTimeout(800);
    const search = p.locator('.fi-select-input-search-ctn input:visible').last();
    if (await search.count()) { await search.fill(option); await p.waitForTimeout(1500); }
    await p.locator('[role=option]:visible').filter({ hasText: option }).first().click();
    await p.waitForTimeout(900);
}

// ---- Employee: My HR, Ask HR, preferences, grievance, announcements feed, feedback ----
await step('01', async () => {
    const p = await open(s, 'employee', '/admin/my-hr');
    miss('01', await annotate(p, [
        { loc: p.locator('nav.pos-sectnav'), n: 1 },
        { loc: p.getByRole('button', { name: 'Ask HR' }).first(), n: 2 },
        { loc: p.getByRole('button', { name: 'Give feedback' }).first(), n: 3 },
        { loc: p.getByRole('link', { name: 'Your record' }).first(), n: 4 },
        { loc: p.locator('h2.pos-sec-title').filter({ hasText: 'Start a request' }).first(), n: 5 },
        { loc: p.locator('h2.pos-sec-title').filter({ hasText: 'My requests' }).first(), n: 6 },
        { loc: p.locator('h2.pos-sec-title').filter({ hasText: 'Needs you' }).first(), n: 7 },
    ]));
    await shot(p, 'svc-01-my-hr-overview');
    rec('svc-01-my-hr-overview', 'employee', '/admin/my-hr', 'My HR front door for Priya Nair');
    await p.close();
});

await step('02', async () => {
    const p = await open(s, 'employee', '/admin/my-hr');
    await p.getByRole('button', { name: 'Ask HR' }).first().click();
    await modal(p).waitFor();
    await settle(p, 800);
    const m = modal(p);
    await pick(p, m, 'What is it about?', 'Letters & certificates');
    await m.getByLabel('Subject').fill('Address proof letter for a new bank account');
    await m.getByLabel('Description').fill('Please issue a letter confirming my employment and current address. My bank needs it to open a salary account.');
    await p.waitForTimeout(500);
    miss('02', await annotate(p, [
        { loc: label(m, 'What is it about?'), n: 1 },
        { loc: label(m, 'Subject'), n: 2 },
        { loc: label(m, 'Description'), n: 3 },
        { loc: label(m, 'Priority'), n: 4 },
        { loc: m.getByRole('button', { name: /^(Submit|Next)$/ }).first(), n: 5 },
    ]));
    await shot(p, 'svc-02-ask-hr-form', { element: m });
    rec('svc-02-ask-hr-form', 'employee', '/admin/my-hr (Ask HR)', 'Ask HR form, filled with example text and then cancelled');
    await p.keyboard.press('Escape');
    await p.close();
});

await step('03', async () => {
    const p = await open(s, 'employee', '/admin/my-hr?tab=preferences');
    miss('03', await annotate(p, [
        { loc: p.getByRole('tab', { name: 'Preferences' }).or(p.locator('nav.pos-sectnav').getByText('Preferences', { exact: true })).first(), n: 1 },
        { loc: p.locator('main table tbody tr').first(), n: 2 },
        { loc: p.getByText('Always delivered (mandatory)').first(), n: 3 },
    ]));
    await shot(p, 'svc-03-my-hr-preferences', { clip: { x: 262, y: 0, width: 1178, height: 700 } });
    rec('svc-03-my-hr-preferences', 'employee', '/admin/my-hr?tab=preferences', 'Communication preferences');
    await p.close();
});

await step('11', async () => {
    const p = await open(s, 'employee', '/admin/grievances');
    await p.getByRole('button', { name: 'Raise a grievance' }).first().click();
    await modal(p).waitFor(); await settle(p, 800);
    const g = modal(p);
    await pick(p, g, 'Category', 'Workplace conduct');
    await p.waitForTimeout(1200);
    await g.getByLabel('Subject').fill('Repeated interruptions in team meetings').catch((e) => console.log('subject', e.message.split('\n')[0]));
    await g.locator('textarea:visible').first().fill('Example text for this guide. Describe what happened, when, where, who was involved and any witnesses.').catch((e) => console.log('details', e.message.split('\n')[0]));
    miss('11', await annotate(p, [
        { loc: label(g, 'Category'), n: 1 },
        { loc: g.getByText('Raise anonymously').first(), n: 2 },
        { loc: label(g, 'Subject'), n: 3 },
        { loc: label(g, 'Details'), n: 4 },
        { loc: label(g, 'Severity'), n: 5 },
    ]));
    await shot(p, 'svc-11-raise-grievance-form', { element: g });
    rec('svc-11-raise-grievance-form', 'employee', '/admin/grievances (Raise a grievance)', 'Raise a grievance form, filled and then cancelled');
    await p.keyboard.press('Escape');
    await p.close();
});

await step('15', async () => {
    const p = await open(s, 'employee', '/admin/announcements-feed');
    miss('15', await annotate(p, [
        { loc: p.locator('.fi-sidebar').getByText('Communication', { exact: true }).first(), n: 1 },
        { loc: p.getByText('pinned · unread').first(), n: 2 },
        { loc: p.getByRole('button', { name: 'Mark as read' }).first(), n: 3 },
        { loc: p.getByRole('button', { name: 'I acknowledge' }).first(), n: 4 },
    ]));
    await shot(p, 'svc-15-announcements-feed');
    rec('svc-15-announcements-feed', 'employee', '/admin/announcements-feed', 'Announcements feed for Priya Nair');
    await p.close();
});

await step('23', async () => {
    const p = await open(s, 'employee', '/admin/my-hr?tab=feedback');
    await p.getByRole('button', { name: 'Give feedback' }).first().click();
    await modal(p).waitFor(); await settle(p, 800);
    const f = modal(p);
    await f.getByLabel('Anonymous').check().catch((e) => console.log('anon radio', e.message.split('\n')[0]));
    await pick(p, f, 'Category', 'Idea / suggestion').catch((e) => console.log('cat', e.message.split('\n')[0]));
    await f.getByLabel('Your feedback').fill('A quiet room for focused work on the second floor would help the whole team.').catch((e) => console.log('text', e.message.split('\n')[0]));
    miss('23', await annotate(p, [
        { loc: f.getByText('How do you want to send it?').first(), n: 1 },
        { loc: label(f, 'Category'), n: 2 },
        { loc: label(f, 'Your feedback'), n: 3 },
    ]));
    await shot(p, 'svc-23-give-feedback-form', { element: f });
    rec('svc-23-give-feedback-form', 'employee', '/admin/my-hr (Give feedback)', 'Give feedback form, filled and then cancelled');
    await p.keyboard.press('Escape');
    await p.close();
});

// Article reader view (Rahul, so Priya's read state is untouched)
await step('13', async () => {
    const p = await open(s, 'employee2', '/admin/articles/3');
    miss('13', await annotate(p, [
        { loc: p.getByRole('button', { name: 'I have read and understood' }).first(), n: 1 },
        { loc: p.getByText(/Version 1 · published/).first(), n: 2 },
    ]));
    await shot(p, 'svc-13-article-reader');
    rec('svc-13-article-reader', 'employee2', '/admin/articles/3', 'A published policy article as an employee sees it');
    await p.close();
});

// ---- HR: queue and case ----
await step('04', async () => {
    const p = await open(s, 'hr', '/admin/tickets');
    miss('04', await annotate(p, [
        { loc: p.getByRole('button', { name: 'Ask HR' }).first(), n: 1 },
        { loc: p.locator('.fi-ta-filters-trigger-action-ctn, button[title="Filter"], .fi-ta-filters-dropdown button').first(), n: 2 },
        { loc: p.getByText('Active filters').first(), n: 3, pad: 6 },
        { loc: p.getByRole('columnheader', { name: /SLA due/i }).first(), n: 4 },
        { loc: p.getByRole('link', { name: 'Open' }).first(), n: 5 },
    ]));
    await shot(p, 'svc-04-hr-queue');
    rec('svc-04-hr-queue', 'hr', '/admin/tickets', 'HR queue for Neha Kapoor');
    await p.close();
});

await step('05', async () => {
    const p = await open(s, 'hr', '/admin/tickets/1');
    await p.setViewportSize({ width: 1440, height: 1100 });
    await settle(p, 800);
    miss('05', await annotate(p, [
        { loc: p.getByRole('button', { name: 'Acknowledge' }).first(), n: 1 },
        { loc: p.getByRole('button', { name: 'Take it' }).first(), n: 2 },
        { loc: p.getByRole('button', { name: 'Reply' }).first(), n: 3 },
        { loc: p.getByRole('button', { name: 'More' }).first(), n: 4 },
        { loc: p.getByText('Assignment and SLA', { exact: true }).first(), n: 5 },
        { loc: p.getByText(/service hours left|Breached by/).first(), n: 6 },
    ]));
    await shot(p, 'svc-05-ticket-detail');
    rec('svc-05-ticket-detail', 'hr', '/admin/tickets/1', 'Case detail of TKT-2026-00001 for an HR agent');
    await p.close();
});

// ---- HR: service catalogue ----
let bankPath = null;
async function bankService() {
    if (bankPath) return bankPath;
    const p = await open(s, 'hr', '/admin/service-definitions');
    const href = await p.getByRole('row').filter({ hasText: 'Bank account change' }).getByRole('link', { name: 'Open' }).first().getAttribute('href');
    await p.close();
    bankPath = new URL(href, 'http://x').pathname;
    return bankPath;
}

await step('06', async () => {
    const p = await open(s, 'hr', '/admin/service-definitions');
    miss('06', await annotate(p, [
        { loc: p.getByRole('link', { name: 'New service' }).first(), n: 1 },
        { loc: p.getByRole('columnheader', { name: /Version in force/i }).first(), n: 2 },
        { loc: p.getByText('Not available').first(), n: 3 },
        { loc: p.getByRole('link', { name: 'Open' }).first(), n: 4 },
    ]));
    await shot(p, 'svc-06-service-catalogue');
    rec('svc-06-service-catalogue', 'hr', '/admin/service-definitions', 'Service catalogue with the 13 starter services (all still drafts)');
    await p.close();
});

await step('07', async () => {
    const path = await bankService();
    const p = await open(s, 'hr', path);
    const vt = p.locator('.fi-resource-relation-manager').first();
    await vt.scrollIntoViewIfNeeded();
    await p.waitForTimeout(500);
    miss('07', await annotate(p, [
        { loc: vt.getByRole('button', { name: 'New version' }).first(), n: 1 },
        { loc: vt.getByText('Draft', { exact: true }).first(), n: 2 },
        { loc: vt.getByText('Bank account change (Employment)').first(), n: 3 },
        { loc: vt.getByRole('button', { name: 'Details' }).first(), n: 4 },
        { loc: vt.locator('td .fi-ta-actions .fi-dropdown button').first(), n: 5 },
    ]));
    await shot(p, 'svc-07-service-versions', { element: vt });
    rec('svc-07-service-versions', 'hr', path, 'Versions of the Bank account change service');
    await p.close();
});

async function openEditDraft(p, vt) {
    await vt.locator('td .fi-ta-actions .fi-dropdown button').first().click();
    await p.waitForTimeout(800);
    await p.getByRole('button', { name: 'Edit draft' }).first().click();
    await modal(p).waitFor({ timeout: 15000 });
    await settle(p, 1200);
    return modal(p);
}

await step('08', async () => {
    const path = await bankService();
    const p = await open(s, 'hr', path);
    const vt = p.locator('.fi-resource-relation-manager').first();
    const em = await openEditDraft(p, vt);
    miss('08', await annotate(p, [
        { loc: em.getByText('Hands off to (domain action)').first(), n: 1 },
        { loc: label(em, 'Confidentiality'), n: 2 },
        { loc: stepLabel(em, 'Who may use it'), n: 3 },
        { loc: stepLabel(em, 'Review'), n: 4 },
    ]));
    await shot(p, 'svc-08-service-draft-form', { clip: await modalClip(p, em) });
    rec('svc-08-service-draft-form', 'hr', path, 'Edit draft wizard of a service version, step 1 Service (not saved)');
    await p.keyboard.press('Escape');
    await p.close();
});

await step('09', async () => {
    const path = await bankService();
    const p = await open(s, 'hr', path);
    const vt = p.locator('.fi-resource-relation-manager').first();
    const em = await openEditDraft(p, vt);
    for (let i = 0; i < 2; i++) { await em.getByRole('button', { name: 'Next' }).click(); await settle(p, 1200); }
    miss('09', await annotate(p, [
        { loc: em.getByText('Needs approval (existing workflow engine)').first(), n: 5 },
        { loc: label(em, 'SLA policy'), n: 6 },
        { loc: label(em, 'Team (role)'), n: 7 },
        { loc: stepLabel(em, 'Field classification'), n: 8 },
    ]));
    await shot(p, 'svc-09-service-draft-approval', { clip: await modalClip(p, em) });
    rec('svc-09-service-draft-approval', 'hr', path, 'Edit draft wizard, step 3 Approval, SLA and assignment (not saved)');
    await p.keyboard.press('Escape');
    await p.close();
});

await step('10', async () => {
    let p = await open(s, 'hr', '/admin/service-sla-policies');
    const slaHref = await p.getByRole('link', { name: 'Edit' }).first().getAttribute('href');
    await p.close();
    const path = new URL(slaHref, 'http://x').pathname;
    p = await open(s, 'hr', path);
    const main = p.locator('main');
    await main.getByRole('button', { name: 'Next' }).click(); // to step 2 (nothing is saved; the page saves only from Review)
    await settle(p, 1200);
    await p.evaluate(() => window.scrollTo(0, 0));
    await p.waitForTimeout(600);
    miss('10', await annotate(p, [
        { loc: stepLabel(main, 'Policy'), n: 1 },
        { loc: label(main, 'Warn when'), n: 2 },
        { loc: label(main, 'Escalate to (role)'), n: 3 },
        { loc: label(main, 'SLA paused while'), n: 4 },
    ]));
    await shot(p, 'svc-10-sla-policy', { clip: await clipBetween(main, main.getByRole('button', { name: 'Next' })) });
    rec('svc-10-sla-policy', 'hr', path, 'The starter SLA policy, step 2 Warnings, escalation and pauses (viewed, not changed)');
    await p.close();
});

// ---- HR: resolver rules (a new rule's first step, filled with example values and cancelled; nothing is saved) ----
await step('25', async () => {
    const p = await open(s, 'hr', '/admin/service-resolver-rules/create');
    await p.setViewportSize({ width: 1440, height: 1250 });
    const main = p.locator('main');
    await p.getByLabel('Rule name').first().fill('Payroll questions at Bangalore (example)');
    await p.getByLabel('Priority').first().fill('50');
    await pick(p, main, 'Applicable categories', 'Payroll & tax query').catch((e) => console.log('cat', e.message.split('\n')[0]));
    await pick(p, main, 'Only for employees at these locations', 'Bangalore').catch((e) => console.log('loc', e.message.split('\n')[0]));
    await pick(p, main, 'Assigned to (role)', 'HR Manager').catch((e) => console.log('role', e.message.split('\n')[0]));
    await p.locator('body').click({ position: { x: 5, y: 300 } }).catch(() => {});
    await p.evaluate(() => window.scrollTo(0, 0));
    await settle(p, 800);
    console.log('RESOLVER FORM:', (await main.innerText()).replace(/\n+/g, ' | ').slice(0, 1500));
    miss('25', await annotate(p, [
        { loc: label(main, 'Priority'), n: 1 },
        { loc: label(main, 'Applicable categories'), n: 2 },
        { loc: label(main, 'Only for employees of these companies'), n: 3 },
        { loc: label(main, 'Assigned to (role)'), n: 4 },
        { loc: label(main, 'Default resolver (optional)'), n: 5 },
        { loc: label(main, 'Intimate this role when a request is assigned'), n: 6 },
        { loc: stepLabel(main, 'Define SLA'), n: 7 },
    ]));
    const box = await main.boundingBox();
    const next = await main.getByRole('button', { name: 'Next' }).first().boundingBox();
    await shot(p, 'svc-25-resolver-rule-form', { clip: { x: box.x, y: 60, width: box.width, height: next.y + next.height + 28 - 60 } });
    rec('svc-25-resolver-rule-form', 'hr', '/admin/service-resolver-rules/create', 'New resolver rule wizard, step 1 Resolver details, filled with example values (not saved)');
    await p.close();
});

// ---- HR: grievance categories, articles, announcements ----
await step('12', async () => {
    const p = await open(s, 'hr', '/admin/grievance-categories');
    miss('12', await annotate(p, [
        { loc: p.getByRole('button', { name: 'New grievance category' }).or(p.getByRole('link', { name: 'New grievance category' })).first(), n: 1 },
        { loc: p.getByRole('columnheader', { name: /Confidential/i }).first(), n: 2 },
        { loc: p.getByRole('columnheader', { name: /Anonymous/i }).first(), n: 3 },
        { loc: p.getByText('Not set — assign manually').first(), n: 4 },
        { loc: p.getByRole('columnheader', { name: /^SLA$/i }).first(), n: 5 },
    ]));
    await shot(p, 'svc-12-grievance-categories');
    rec('svc-12-grievance-categories', 'hr', '/admin/grievance-categories', 'Grievance categories with confidentiality, anonymity and handlers');
    await p.close();
});

await step('14', async () => {
    const p = await open(s, 'hr', '/admin/articles');
    await p.setViewportSize({ width: 1920, height: 900 });
    await settle(p, 800);
    miss('14', await annotate(p, [
        { loc: p.getByRole('link', { name: 'New article' }).first(), n: 1 },
        { loc: p.getByRole('columnheader', { name: /Published/i }).first(), n: 2 },
        { loc: p.getByRole('columnheader', { name: /Read \/ ack/i }).first(), n: 3 },
        { loc: p.getByRole('button', { name: 'Start a revision' }).first(), n: 4 },
    ]));
    await shot(p, 'svc-14-articles-writer');
    rec('svc-14-articles-writer', 'hr', '/admin/articles', 'Knowledge articles as an author sees them');
    await p.close();
});

await step('16', async () => {
    const p = await open(s, 'hr', '/admin/announcements');
    const row = p.getByRole('row').filter({ hasText: 'Welcome to MY HUMIQ' }).first();
    miss('16', await annotate(p, [
        { loc: p.getByRole('link', { name: 'Compose' }).or(p.getByRole('button', { name: 'Compose' })).first(), n: 1 },
        { loc: p.getByRole('columnheader', { name: /Audience/i }).first(), n: 2 },
        { loc: p.getByRole('columnheader', { name: /Sent \/ failed/i }).first(), n: 3 },
        { loc: row.locator('td .fi-ta-actions .fi-dropdown button').first(), n: 4 },
    ]));
    await shot(p, 'svc-16-announcements-admin');
    rec('svc-16-announcements-admin', 'hr', '/admin/announcements', 'Announcements management list');
    await p.close();
});

await step('17', async () => {
    const p = await open(s, 'hr', '/admin/announcements/create');
    await p.getByLabel('Title').first().fill('Office closed for the regional holiday');
    await pick(p, p.locator('main'), 'Type', 'Circular').catch((e) => console.log('type', e.message.split('\n')[0]));
    const ed = p.locator('.fi-fo-markdown-editor, .fi-fo-rich-editor').first();
    await ed.locator('.CodeMirror, [contenteditable=true]').first().click().catch((e) => console.log('ed click', e.message.split('\n')[0]));
    await p.keyboard.type('All Demo Technologies offices are closed on Friday. For anything urgent, use Ask HR in My HR.');
    await p.evaluate(() => window.scrollTo(0, 0));
    await p.waitForTimeout(700);
    const main = p.locator('main');
    miss('17', await annotate(p, [
        { loc: label(main, 'Title'), n: 1 },
        { loc: label(main, 'Type'), n: 2 },
        { loc: label(main, 'Body'), n: 3 },
        { loc: stepLabel(main, 'Audience & options'), n: 4 },
        { loc: stepLabel(main, 'Audience criteria'), n: 5 },
    ]));
    await shot(p, 'svc-17-compose-announcement');
    rec('svc-17-compose-announcement', 'hr', '/admin/announcements/create', 'New announcement wizard, step 1 Message, filled with example text (not created)');
    await p.close();
});

// ---- Administrator: notification rules and delivery log ----
await step('18', async () => {
    const p = await open(s, 'admin', '/admin/notification-rules');
    miss('18', await annotate(p, [
        { loc: p.getByRole('columnheader', { name: /Event/i }).first(), n: 1 },
        { loc: p.getByRole('columnheader', { name: /Audience/i }).first(), n: 2 },
        { loc: p.getByRole('columnheader', { name: /Channels/i }).first(), n: 3 },
        { loc: p.getByRole('columnheader', { name: /Template/i }).first(), n: 4 },
        { loc: p.getByRole('button', { name: 'Edit' }).first(), n: 5 },
    ]));
    await shot(p, 'svc-18-notification-rules');
    rec('svc-18-notification-rules', 'admin', '/admin/notification-rules', 'Notification rules');
    await p.close();
});

await step('19', async () => {
    const p = await open(s, 'admin', '/admin/notification-rules');
    await p.getByRole('button', { name: 'Edit' }).first().click();
    await modal(p).waitFor({ timeout: 15000 });
    await settle(p, 1200);
    const m = modal(p);
    console.log('RULE EDIT:', (await m.innerText()).slice(0, 1500).replace(/\n+/g, ' | '));
    miss('19', await annotate(p, [
        { loc: label(m, 'Event'), n: 1 },
        { loc: label(m, 'Template'), n: 2 },
        { loc: stepLabel(m, 'Who is told, and how'), n: 3 },
        { loc: stepLabel(m, 'Conditions'), n: 4 },
        { loc: stepLabel(m, 'Review'), n: 5 },
    ]));
    await shot(p, 'svc-19-notification-rule-edit', { clip: await clipBetween(m, m.getByRole('button', { name: 'Next' })) });
    rec('svc-19-notification-rule-edit', 'admin', '/admin/notification-rules', 'A notification rule opened for editing (not saved)');
    await p.keyboard.press('Escape');
    await p.close();
});

await step('20', async () => {
    const p = await open(s, 'admin', '/admin/notification-deliveries');
    miss('20', await annotate(p, [
        { loc: p.getByRole('columnheader', { name: /Channel/i }).first(), n: 1 },
        { loc: p.getByRole('columnheader', { name: /Event/i }).first(), n: 2 },
        { loc: p.getByRole('columnheader', { name: /Status/i }).first(), n: 3 },
        { loc: p.getByRole('button', { name: 'View' }).first().or(p.getByRole('link', { name: 'View' }).first()).first(), n: 4 },
    ]));
    await shot(p, 'svc-20-delivery-log');
    rec('svc-20-delivery-log', 'admin', '/admin/notification-deliveries', 'Delivery log');
    await p.close();
});

// ---- Opt-in: the two example records (see the header) ----
await step('seed', async () => {
    let p = await open(s, 'hr', '/admin/surveys');
    if (!(await p.getByText('Sample pulse survey (guide example)').count())) {
        await p.close();
        p = await open(s, 'hr', '/admin/surveys/create');
        console.log('SURVEY FORM:', (await p.locator('main').innerText()).slice(0, 1200).replace(/\n+/g, ' | '));
        await p.getByLabel('Code').first().fill('GUIDE-PULSE');
        await p.getByLabel('Name').first().fill('Sample pulse survey (guide example)');
        await pick(p, p.locator('main'), 'Survey type', 'Pulse').catch((e) => console.log('stype', e.message.split('\n')[0]));
        await pick(p, p.locator('main'), 'Category', 'Wellbeing').catch((e) => console.log('scat', e.message.split('\n')[0]));
        await p.getByLabel('Description').first().fill('Example used in the customer guide. Not sent to anyone.').catch(() => {});
        for (let i = 0; i < 6; i++) {
            const create = p.locator('main').getByRole('button', { name: /^Create( survey)?$/ });
            if (await create.count() && await create.first().isVisible()) break;
            await p.locator('main').getByRole('button', { name: 'Next' }).click(); await settle(p, 1000);
        }
        await p.locator('main').getByRole('button', { name: /^Create( survey)?$/ }).first().click();
        await p.waitForURL((u) => !/\/create$/.test(u.pathname), { timeout: 60000 }); // saving returns to the list
        console.log('SURVEY CREATED', p.url());
    } else { console.log('survey exists'); }
    await p.close();
    p = await open(s, 'hr', '/admin/employee-feedback');
    if (!(await p.getByText('Guide example').count())) {
        await p.close();
        p = await open(s, 'employee2', '/admin/my-hr?tab=feedback');
        await p.getByRole('button', { name: 'Give feedback' }).first().click();
        await modal(p).waitFor(); await settle(p, 800);
        const f = modal(p);
        await f.getByLabel('Anonymous').check();
        await pick(p, f, 'Category', 'Idea / suggestion');
        await f.getByLabel('Your feedback').fill('Guide example: a short weekly digest of HR announcements would be easier to follow than separate messages.');
        for (let i = 0; i < 4; i++) {
            const submit = f.getByRole('button', { name: 'Submit' });
            if (await submit.count() && await submit.first().isVisible()) break;
            await f.getByRole('button', { name: 'Next' }).click(); await settle(p, 1000);
        }
        await f.getByRole('button', { name: 'Submit' }).first().click();
        await p.waitForTimeout(2500);
        console.log('FEEDBACK SENT:', await p.locator('.fi-no-notification').first().innerText().catch(() => '-'));
    } else { console.log('feedback exists'); }
    await p.close();
});

async function surveyPath() {
    const p = await open(s, 'hr', '/admin/surveys');
    const href = await p.getByRole('row').filter({ hasText: 'Sample pulse survey (guide example)' }).getByRole('link').first().getAttribute('href');
    await p.close();
    return new URL(href, 'http://x').pathname.replace(/\/?$/, '').replace(/(\/surveys\/\d+)(\/.*)?$/, '$1/edit');
}

await step('21', async () => {
    const path = await surveyPath();
    const p = await open(s, 'hr', path);
    const vt = p.locator('.fi-resource-relation-manager').first();
    await vt.scrollIntoViewIfNeeded();
    await p.waitForTimeout(600);
    miss('21', await annotate(p, [
        { loc: vt.getByRole('button', { name: 'New version' }).first(), n: 1 },
        { loc: vt.getByText('Draft', { exact: true }).first(), n: 2 },
        { loc: vt.getByRole('columnheader', { name: /Breakdown/i }).first(), n: 3 },
        { loc: vt.getByRole('columnheader', { name: /Eligible/i }).first(), n: 4 },
        { loc: vt.locator('td .fi-ta-actions .fi-dropdown button').first(), n: 5 },
    ]));
    await shot(p, 'svc-21-survey-versions', { element: vt });
    rec('svc-21-survey-versions', 'hr', path, 'Versions of a draft example survey');
    await p.close();
});

await step('22', async () => {
    const path = await surveyPath();
    const p = await open(s, 'hr', path);
    const vt = p.locator('.fi-resource-relation-manager').first();
    await vt.scrollIntoViewIfNeeded();
    await vt.locator('td .fi-ta-actions .fi-dropdown button').first().click();
    await p.waitForTimeout(800);
    console.log('SURVEY MENU:', (await p.locator('.fi-dropdown-panel:visible').first().innerText().catch(() => '-')).replace(/\n+/g, ' | '));
    await p.getByRole('button', { name: 'Edit settings' }).first().click();
    await modal(p).waitFor({ timeout: 15000 });
    await settle(p, 1200);
    const em = modal(p);
    console.log('SETTINGS:', (await em.innerText()).slice(0, 2000).replace(/\n+/g, ' | '));
    miss('22', await annotate(p, [
        { loc: label(em, 'Anonymity mode'), n: 1 },
        { loc: label(em, 'Response rule'), n: 2 },
        { loc: label(em, 'Results breakdown'), n: 3 },
        { loc: label(em, 'Results visible to'), n: 4 },
        { loc: stepLabel(em, 'Dates and reminders'), n: 5 },
        { loc: stepLabel(em, 'Audience'), n: 6 },
    ]));
    await shot(p, 'svc-22-survey-settings', { clip: await modalClip(p, em) });
    rec('svc-22-survey-settings', 'hr', path, 'Edit settings wizard of a draft survey version, step 1 (not saved)');
    await p.keyboard.press('Escape');
    await p.close();
});

await step('24', async () => {
    const p = await open(s, 'hr', '/admin/employee-feedback');
    const row = p.getByRole('row').filter({ hasText: 'Guide example' }).first();
    miss('24', await annotate(p, [
        { loc: p.getByRole('columnheader', { name: /Mode/i }).first(), n: 1 },
        { loc: row.getByText('— (not identified)').first(), n: 2 },
        { loc: row.getByRole('button', { name: 'Read' }).first(), n: 3 },
        { loc: row.locator('td .fi-ta-actions .fi-dropdown button').first(), n: 4 },
    ]));
    await shot(p, 'svc-24-feedback-inbox');
    rec('svc-24-feedback-inbox', 'hr', '/admin/employee-feedback', 'Feedback inbox with one anonymous example item');
    await p.close();
});

console.log('PROBLEMS', JSON.stringify(problems, null, 1));
await finish(s);
