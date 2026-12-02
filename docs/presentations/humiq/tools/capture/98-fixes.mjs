// Captures for the application fixes of 2 Dec 2026, on the showcase database (run after 90-onboarding-*, 96-internal, 97-extra):
//   - report builder: Group by and the aggregations now list the dataset's fields (F44 fixed);
//   - Employee 360 › Documents: the uploader sees Verify / Reject switched off with the reason (no more server error);
//   - feature flags: the new Workforce Intelligence description;
//   - the filled-form and "saved" pictures of Decks 4 and 6 whose recorded callout boxes were stale, re-shot with markers.
// Forms are opened, filled and cancelled; the "saved" pictures open records the earlier scripts created. The only record this
// script may save is the document upload of the uploader step, and only when no pending upload of that person is left.
// Run all steps or name some: ONLY=report,doc node capture/98-fixes.mjs
// The step-1 form pictures (designation, shift, calendar, workflow, tenant) show a live "Available" code check, so on a database
// that already holds those records they are taken from a server running on a COPY of the snapshot made before them (2 Dec 2026:
// decks-after-90c; see ~/.cache/humiq-recapture/fixes-1202/serve-snap.sh):
//   SNAPSHOT=decks-after-90c ONLY=designation,shift,calendar,workflow,tenant node capture/98-fixes.mjs
// All other steps run on the current showcase database. A run after this one supersedes 90-onboarding-z-forms for these pictures.
import { start, open, go, shot, finish, idle, modal, setData, setForm, toasts, closeToasts, cancelModal, walkWizard, submitWizard } from './lib.mjs';
import './d-accounts.mjs';
import { fillForm } from './d-ui.mjs';

const s = await start('98-fixes');
const ONLY = process.env.ONLY ? process.env.ONLY.split(',') : null;
const step = async (name, fn) => { if (ONLY && !ONLY.includes(name)) return; try { await fn(); } catch (e) { console.log(`  ✗ ${name}: ${String(e).split('\n')[0].slice(0, 300)}`); } };
const RECAP = 'Re-captured on 2 Dec 2026 after the application fixes of that day.';
const FORM = 'Form re-opened and filled with the values used when the record was created, then cancelled (the record exists in the training database).';
// SNAPSHOT=<name>: the server runs on a copy of an earlier showcase snapshot (taken before the record existed), so a form's live
// code check shows what the administrator saw when creating it. Used for the step-1 pictures of designation, shift, holiday
// calendar, workflow and tenant (the current database already holds those codes).
const SNAP = process.env.SNAPSHOT ? ` Captured on a copy of the showcase database as it stood before the record was created (snapshot ${process.env.SNAPSHOT}, 1 Dec 2026), running the current application; nothing was saved.` : '';
const taken = (chk) => { if (/already used/i.test(chk)) console.log('    ! the code is taken on this database: run this step with SNAPSHOT (see above)'); };
const mainNext = (page) => page.locator('main').getByRole('button', { name: /^\s*Next/ }).filter({ visible: true }).last();
const pageNext = async (page) => { await mainNext(page).click(); await idle(page, 1500); };
/** The availability note a unique-code field shows (Available / Taken …), for the console and the manifest note. */
const codeCheck = async (page) => [...await page.locator('main').getByText(/^\s*Available\s*$/).filter({ visible: true }).allInnerTexts().catch(() => []),
    ...await page.locator('main').getByText(/already used|already taken|is taken/i).filter({ visible: true }).allInnerTexts().catch(() => [])].map((t) => t.trim()).join(' / ');

// 1. Report builder: Group by lists the dataset's fields (F44 fixed). Opened, filled, cancelled; nothing is saved.
await step('report', async () => {
    const R = { deck: [12, 7], workflow: 'Report builder', prereq: 'report.view / report.manage and permission on the report’s dataset' };
    const adm = await open(s, 'admin', '/admin/reports/create');
    await adm.setViewportSize({ width: 1440, height: 1100 });
    await adm.locator('[id="form.name"]').fill('Leave by department (training example)');
    await pageNext(adm);
    await adm.locator('[id="form.dataset"]').click(); await idle(adm, 800);
    const dsOpts = adm.locator('.fi-select-input-option:visible, [role=option]:visible');
    await dsOpts.filter({ hasText: /^\s*Leave requests/ }).first().click();
    await idle(adm, 2000);
    for (const f of ['Department', 'Leave type', 'Days', 'Status']) await adm.locator('main').getByLabel(f, { exact: true }).check({ force: true }).catch(() => console.log('    no field', f));
    await idle(adm, 800);
    await pageNext(adm);   // 03 Filters
    await pageNext(adm);   // 04 Grouping & aggregation
    const gb = adm.locator('[id="form.definition.group_by"]');
    const groupOpts = (await gb.locator('option').allInnerTexts()).map((t) => t.trim()).filter((t) => t && !/Select an option|No grouping/.test(t));
    await gb.selectOption({ label: 'Department' }); await idle(adm, 1500);
    const fn = adm.locator('select[id^="form.definition.aggregations."][id$=".fn"]').first();
    await fn.selectOption({ label: 'Sum' }); await idle(adm, 1500);
    const field = adm.locator('select[id^="form.definition.aggregations."][id$=".field"]').first();
    await field.selectOption({ label: 'Days' }); await idle(adm, 800);
    await adm.locator('input[id^="form.definition.aggregations."][id$=".label"]').first().fill('Leave days');
    await idle(adm, 800);
    const row = adm.locator('main li, main .fi-fo-repeater-item').filter({ has: fn }).last();
    console.log('    group-by options:', groupOpts.length, groupOpts.slice(0, 8).join(', '), '…');
    await adm.evaluate(() => { document.activeElement?.blur?.(); window.scrollTo(0, 0); }); await idle(adm, 400);
    await shot(s, adm, 'analytics/80-ins-08-report-builder-grouping', { ...R, screen: 'Insights › Analytics › Reports › New report › 04 Grouping & aggregation',
        action: 'Choose the Leave requests dataset and four fields, then on Grouping & aggregation group by Department and add Sum of Days',
        expected: `Group by lists the dataset's fields (${groupOpts.length} for Leave requests: ${groupOpts.slice(0, 4).join(', ')} …); each aggregation per group takes a function (Count, Sum, Average, Minimum, Maximum), a field and a label`,
        note: `F44 fixed: Group by, the filter Field, the chart axis and value and Sort by list the dataset's fields. Opened and filled, not saved. ${RECAP}`,
        callouts: [{ loc: gb, n: 1, label: 'Group by: Department' }, { loc: row, n: 2, label: 'Aggregation: Sum of Days' }, { loc: adm.getByRole('button', { name: /Add to aggregations/ }), n: 3, label: 'Add another aggregation' }] });
    await adm.close();
});

// 2. The uploader of a document sees Verify and Reject switched off, with the reason (was: a server error after the click).
const TANVI = Number(process.env.TANVI_ID ?? 23);   // the fictional hire of 50-hr-core (employee 23 on the 1 Dec 2026 seed)
async function openDocuments(page) {
    await page.getByRole('link', { name: 'Documents', exact: true }).filter({ visible: true }).first().click(); await idle(page, 2500);
    await page.evaluate(() => { document.activeElement?.blur?.(); window.scrollTo(0, 0); }); await idle(page, 400);
    return page.locator('.fi-ta').filter({ has: page.getByText(/UPLOADED/i) }).first();
}
await step('doc', async () => {
    const D = { deck: [3, 8, 7], workflow: 'Separation of duties: document verification', prereq: 'document.upload (Tenant HR Admin, HR Manager, HR Executive); document.verify (Tenant HR Admin, HR Manager); the uploader cannot verify' };
    const p = await open(s, 'admin', `/admin/employees/${TANVI}`);
    await p.setViewportSize({ width: 1440, height: 1100 });
    let tbl = await openDocuments(p);
    const pending = () => tbl.locator('tbody tr', { hasText: 'Degree certificate' }).filter({ hasText: /Pending/i });
    let uploaded = false;
    if (!(await pending().count())) {
        // The degree certificate of 50-hr-core was verified by the second HR person, so upload one the same way (same values).
        await p.getByRole('button', { name: 'Upload' }).first().click(); await idle(p, 1500);
        const m = modal(p);
        await m.locator('[id="mountedActionSchema0.document_type_id"]').click(); await idle(p, 600);
        const opts = await p.locator('.fi-select-input-option:visible, [role=option]:visible').allInnerTexts();
        const want = opts.find((o) => /degree|education|certificate/i.test(o)) ?? opts[0];
        await p.locator('.fi-select-input-option:visible, [role=option]:visible').filter({ hasText: want.trim() }).first().click(); await idle(p, 800);
        await m.locator('[id="mountedActionSchema0.title"]').fill('Degree certificate (training example)');
        await m.locator('input[type=file]').setInputFiles(new URL('../fixtures/training-example-certificate.pdf', import.meta.url).pathname);
        await m.locator('.filepond--item[data-filepond-item-state*="complete"], .filepond--item[data-filepond-item-state="idle"]').first().waitFor({ state: 'attached', timeout: 60_000 }).catch(() => console.log('    (upload state not seen)'));
        await idle(p, 1500);
        await walkWizard(p, { values: { audit_reason: 'Collected at joining (training example)' } });
        await submitWizard(p); await idle(p, 1500);
        console.log('    upload toast', (await toasts(p)).slice(0, 1));
        await closeToasts(p);
        tbl = await openDocuments(p);
        uploaded = true;
    }
    const row = pending().first();
    const version = Number(((await row.innerText()).match(/\bv(\d+)\b/) ?? [])[1] ?? 1);
    const verify = row.getByRole('button', { name: 'Verify' });
    const reject = row.getByRole('button', { name: 'Reject' });
    console.log('    verify disabled:', await verify.isDisabled().catch(() => '?'), 'reject disabled:', await reject.isDisabled().catch(() => '?'));
    // The uploaded list near the top of the window, so the row, its switched-off actions and the reason are large on the slide.
    await p.evaluate((y) => window.scrollBy(0, y - 240), (await tbl.boundingBox()).y); await idle(p, 600);
    await verify.hover({ force: true }); await p.waitForTimeout(1200);
    let tip = p.locator('.tippy-box:visible, [role=tooltip]:visible').filter({ hasText: /You uploaded this document/ });
    if (!(await tip.count())) { await verify.locator('xpath=..').hover({ force: true }).catch(() => {}); await p.waitForTimeout(1200); }
    tip = p.locator('.tippy-box:visible, [role=tooltip]:visible').filter({ hasText: /You uploaded this document/ });
    const tipText = (await tip.allInnerTexts().catch(() => [])).join(' / ').trim();
    console.log('    tooltip:', tipText || '(none shown)');
    const tb = await tbl.boundingBox();
    const clip = { x: Math.max(0, tb.x - 24), y: tb.y - 16, width: 1440 - Math.max(0, tb.x - 24), height: Math.min(tb.height + 32, 1100 - (tb.y - 16)) };
    await shot(s, p, 'security-compliance/50-doc-03-uploader-cannot-verify', { ...D, screen: 'Employee 360 › Documents (Tanvi Joshi)', clip,
        action: 'The person who uploaded the document points at Verify', expected: `Verify and Reject are switched off for the uploader, with the reason${tipText ? ` "${tipText}"` : ''}; another HR person verifies it (Documents::review enforces the same rule)`,
        note: `Fixed on 2 Dec 2026: the click no longer reaches a server error; the actions are switched off for the uploader.${uploaded || version > 1 ? ' The degree certificate was uploaded again the same way for this picture; the application keeps it as version 2, pending (version 1, verified by the second HR person in 50-hr-core, is archived).' : ''} ${RECAP}`,
        callouts: [{ loc: verify, n: 1, label: 'Verify (switched off)' }, { loc: reject, n: 2, label: 'Reject (switched off)' }, ...(tipText ? [{ loc: tip.first(), n: 3, label: 'The reason' }] : [])] });
    await p.close();
});

// 3. Feature flags with the new Workforce Intelligence description.
await step('flags', async () => {
    const pg = await open(s, 'nwadmin', '/admin/tenant-features');
    await shot(s, pg, 'client-onboarding/90-onb-87-feature-flags', { deck: [4], workflow: 'Security and tenant settings', prereq: 'Signed in as the tenant administrator', screen: 'Admin › Setup › Feature flags', action: 'Review feature flags',
        expected: 'AI assistants on, external language model (ai.llm) off, configuration approval, sensitive-access audit; Workforce Intelligence = aggregate trends, cost, skills and capacity, never a prediction or risk score about a person',
        note: RECAP,
        callouts: [{ loc: pg.locator('tr', { hasText: 'ai.llm' }), n: 1, label: 'External LLM off' }, { loc: pg.locator('tr', { hasText: 'configuration.approval' }), n: 2, label: 'Change approval' },
            { loc: pg.locator('tr', { hasText: 'ai.workforce_intelligence' }), n: 3, label: 'Workforce Intelligence: aggregate facts only' }] });
    await pg.close();
});

// 4. Deck 4 / Deck 6 forms and saved records, re-shot so the recorded boxes match the pictures (step 1 of each wizard).
const D = { deck: [4], prereq: 'Signed in as the tenant administrator (Tenant Super Admin of Northwind Retail)' };
const T = { ...D, prereq: 'Signed in as the tenant administrator (attendance.manage)' };
let pg = null;
const nw = async (path, h = 1100) => { if (!pg) pg = await open(s, 'nwadmin', path); else await go(pg, path); await pg.setViewportSize({ width: 1440, height: h }); await idle(pg, 600); return pg; };
const top = async (page) => { await page.evaluate(() => { document.activeElement?.blur?.(); window.scrollTo(0, 0); }); await idle(page, 400); };

await step('designation', async () => {
    const p = await nw('/admin/designations/create', 1100);
    await fillForm(p, { name: 'Store Manager', code: 'STORE_MGR', description: 'Store Manager (training example)' });
    await idle(p, 1200);
    const chk = await codeCheck(p); console.log('    code check:', chk || '(none)'); taken(chk);
    await top(p);
    await shot(s, p, 'client-onboarding/90-onb-34-new-designation', { ...D, workflow: 'Job architecture set-up', screen: 'Admin › Setup › Designations › New designation › 01 Details',
        action: 'Step 1 of 6 (Details): name, code (checked as you type), description, status', expected: 'Then Links (the level), Role profile, Effective dates, Applies to and Review; designations are effective-dated and carry the job attributes used on hire',
        note: `${FORM} Code check shown: ${chk || 'none'}. ${RECAP}${SNAP}`,
        callouts: [{ loc: p.locator('[id="form.name"]'), n: 1, label: 'Name' }, { loc: p.locator('[id="form.code"]'), n: 2, label: 'Code' }, { loc: p.locator('[id="form.status"]'), n: 3, label: 'Status' }, { loc: mainNext(p), n: 4, label: 'Next' }] });
});

await step('shift', async () => {
    const p = await nw('/admin/shifts/create', 1100);
    await fillForm(p, { name: 'General shift', code: 'GEN', start_time: '09:30', end_time: '18:30' });
    await idle(p, 1200);
    const chk = await codeCheck(p); console.log('    code check:', chk || '(none)'); taken(chk);
    await top(p);
    await shot(s, p, 'client-onboarding/90-onb-61-new-shift', { ...T, workflow: 'Attendance configuration: shifts and schedules', screen: 'Time & leave › Shifts › New shift › 01 Shift',
        action: 'Step 1 of 9 (Shift): name, code, type, start and end time, time zone, status', expected: 'Then Hours and thresholds, Absence criteria, Advanced, Breaks, Overtime, Effective dates, Applies to and Review; attendance status, late marks and overtime are computed from these values',
        note: `${FORM} Code check shown: ${chk || 'none'}. Late-mark actions in the attendance policy are not applied (F40). ${RECAP}${SNAP}`,
        callouts: [{ loc: p.locator('[id="form.name"]'), n: 1, label: 'Name' }, { loc: p.locator('[id="form.code"]'), n: 2, label: 'Code' }, { loc: p.locator('[id="form.type"]'), n: 3, label: 'Type' },
            { loc: p.locator('[id="form.start_time"]'), n: 4, label: 'Start time' }, { loc: p.locator('[id="form.end_time"]'), n: 5, label: 'End time' }, { loc: mainNext(p), n: 6, label: 'Next' }] });
});

await step('schedule', async () => {
    const p = await nw('/admin/work-schedules/create', 1100);
    await fillForm(p, { name: 'Bengaluru five-day week', code: 'BLR5' });
    await idle(p, 1200);
    // Step 1 is not photographed: when BLR5 already exists (the schedule was created by 90-onboarding-i-time), a spare code
    // lets Next through to the weekly pattern, which is the same for any code. Nothing is saved.
    let spare = '';
    if (/already used/i.test(await codeCheck(p))) { spare = 'BLR5-X'; await fillForm(p, { code: spare }); await idle(p, 1200); }
    console.log('    code check:', (await codeCheck(p)) || '(none)', spare ? `(spare code ${spare})` : '');
    for (let k = 0; k < 3 && !(await p.locator('select[id$=".mon"]').filter({ visible: true }).count()); k++) {
        await setForm(p, 'effective_from', '2026-04-01').catch(() => {});
        await pageNext(p);
        const errs = await p.locator('.fi-fo-field-wrp-error-message:visible').allInnerTexts().catch(() => []);
        if (errs.length) throw new Error(`Next refused: ${errs.join(' / ')}`);
    }
    for (const day of ['mon', 'tue', 'wed', 'thu', 'fri']) {
        const sel = p.locator(`select[id$=".${day}"]`).first();
        const label = (await sel.locator('option').allInnerTexts()).map((o) => o.trim()).find((o) => /General/.test(o));
        if (label) await sel.selectOption({ label });
    }
    for (const day of ['sat', 'sun']) {
        const sel = p.locator(`select[id$=".${day}"]`).first();
        const off = (await sel.locator('option').allInnerTexts()).map((o) => o.trim()).find((o) => /off|rest|weekly/i.test(o));
        if (off) await sel.selectOption({ label: off });
    }
    await idle(p, 800);
    await top(p);
    await shot(s, p, 'client-onboarding/90-onb-62-new-work-schedule', { ...T, workflow: 'Attendance configuration: shifts and schedules', screen: 'Time & leave › Work schedules › New work schedule › 02 Weekly pattern',
        action: 'Step 2 of 5 (Weekly pattern): the general shift Monday to Friday, weekly off at the weekend', expected: 'Schedules can rotate over several weeks (Add to weeks); the Applies to step decides who follows the schedule',
        note: `${FORM}${spare ? ` Step 1 took the spare code ${spare} because BLR5 now exists; the weekly pattern does not depend on the code.` : ''} ${RECAP}`,
        callouts: [{ loc: p.locator('select[id$=".mon"]'), n: 1, label: 'Monday: General shift' }, { loc: p.locator('select[id$=".sat"]'), n: 2, label: 'Saturday: weekly off' }, { loc: p.getByRole('button', { name: 'Add to weeks' }), n: 3, label: 'Add a week (rotation)' }] });
});

await step('schedule-saved', async () => {
    const p = await nw('/admin/work-schedules', 900);
    const row = p.locator('tbody tr', { hasText: 'Bengaluru five-day week' }).first();
    await shot(s, p, 'client-onboarding/90-onb-63-work-schedule-saved', { ...T, workflow: 'Attendance configuration: shifts and schedules', screen: 'Time & leave › Work schedules (after creating)',
        action: 'Open Work schedules after creating the schedule', expected: 'Bengaluru five-day week (BLR5): weekly, 5 days a week, people assigned, rules, status and Applies to; Edit and Companies per row',
        note: RECAP,
        callouts: [{ loc: row.locator('td').first(), n: 1, label: 'The saved schedule' }, { loc: row.getByText(/All entities|entit/i).first(), n: 2, label: 'Applies to' }, { loc: row.locator('td').last().locator('a[href$="/edit"]').first(), n: 3, label: 'Edit' }] });
});

await step('calendar', async () => {
    const p = await nw('/admin/holiday-calendars/create', 1100);
    await fillForm(p, { name: 'Karnataka holidays 2026', code: 'KA-2026', year: '2026' });
    await idle(p, 1200);
    const chk = await codeCheck(p); console.log('    code check:', chk || '(none)'); taken(chk);
    await top(p);
    await shot(s, p, 'client-onboarding/90-onb-64-new-holiday-calendar', { ...T, workflow: 'Attendance configuration: holiday calendar', screen: 'Time & leave › Holiday calendars › New holiday calendar › 01 Calendar',
        action: 'Step 1 of 4 (Calendar): name, code, year, status, a note for employees', expected: 'Then Restricted holidays, Applies to and Review; holidays are added on the saved calendar',
        note: `${FORM} Code check shown: ${chk || 'none'}. ${RECAP}${SNAP}`,
        callouts: [{ loc: p.locator('[id="form.name"]'), n: 1, label: 'Name' }, { loc: p.locator('[id="form.code"]'), n: 2, label: 'Code' }, { loc: p.locator('[id="form.year"]'), n: 3, label: 'Year' }, { loc: mainNext(p), n: 4, label: 'Next' }] });
});

await step('holiday', async () => {
    const p = await nw('/admin/holiday-calendars', 1100);
    await p.locator('tr', { hasText: 'Karnataka holidays 2026' }).getByRole('link').first().click();
    await idle(p, 2000);
    const btn = p.getByRole('button', { name: /New holiday/ }).first();
    await btn.scrollIntoViewIfNeeded();
    await btn.click(); await idle(p, 1200);
    await setData(p, 'date', '2026-12-25').catch(async () => { await modal(p).locator('input[type=date]').first().fill('2026-12-25'); });
    await modal(p).locator('input[id$=".name"]').first().fill('Christmas');
    await idle(p, 800);
    const m = modal(p);
    const field = (re) => m.locator('.fi-fo-field').filter({ has: p.locator('label', { hasText: re }) }).last();
    await shot(s, p, 'client-onboarding/90-onb-65-new-holiday', { ...T, workflow: 'Attendance configuration: holiday calendar', screen: 'Holiday calendar › Holidays › New holiday',
        action: 'Date, name, type and half day', expected: 'The date counts as a holiday for everyone the calendar applies to',
        note: `Known limitation F39: the holiday type and the Half day switch are not used by the attendance engine; every date counts as a full holiday. Opened and filled, then cancelled (Christmas is already on the calendar). ${RECAP}`,
        clip: await (async () => { const b = await m.boundingBox(); const nb = await m.getByRole('button', { name: /^\s*Next/ }).first().boundingBox(); return { x: b.x, y: b.y, width: b.width, height: Math.min(b.height, nb.y + nb.height + 28 - b.y) }; })(),
        callouts: [{ loc: field(/^\s*Date/), n: 1, label: 'Date' }, { loc: m.locator('input[id$=".name"]').first(), n: 2, label: 'Name' }, { loc: field(/^\s*Type/), n: 3, label: 'Type' }, { loc: field(/Half day/), n: 4, label: 'Half day' }] });
    await cancelModal(p);
});

await step('workflow', async () => {
    const p = await nw('/admin/workflows/create', 1100);
    await fillForm(p, { name: 'Probation review', description: 'Ask the manager to confirm or extend probation (training example)' });
    await p.locator('[id="form.trigger_event"]').selectOption({ label: 'Probation ending soon' });
    await p.locator('[id="form.subject_type"]').selectOption({ label: 'Employee' }).catch(() => {});
    await p.locator('[id="form.status"]').selectOption({ label: 'Active' }).catch(() => {});
    await idle(p, 1200);
    const chk = await codeCheck(p); console.log('    key check:', chk || '(none)'); taken(chk);
    await top(p);
    await shot(s, p, 'client-onboarding/90-onb-82-new-workflow', { ...D, workflow: 'Workflow and approval configuration', screen: 'Workflows › Process flows › New workflow › 01 Workflow',
        action: 'Step 1 of 4 (Workflow): name, key, trigger event, runs on, status, priority', expected: 'Then Start only when, Applies to and Review; the workflow starts automatically on its trigger (here: probation ending soon); steps are added in the builder after saving',
        note: `${FORM} Key check shown: ${chk || 'none'}. ${RECAP}${SNAP}`,
        callouts: [{ loc: p.locator('[id="form.name"]'), n: 1, label: 'Name' }, { loc: p.locator('[id="form.key"]'), n: 2, label: 'Key' }, { loc: p.locator('[id="form.trigger_event"]'), n: 3, label: 'Trigger event' }, { loc: p.locator('[id="form.subject_type"]'), n: 4, label: 'Runs on' }] });
});

await step('workflow-saved', async () => {
    const p = await nw('/admin/workflows', 900);
    const row = p.locator('tbody tr', { hasText: 'Probation review' }).first();
    await shot(s, p, 'client-onboarding/90-onb-83-workflow-saved', { ...D, workflow: 'Workflow and approval configuration', screen: 'Workflows › Process flows (after creating)',
        action: 'Open Process flows after creating the workflow', expected: 'Probation review listed: trigger employee.probation_ending, runs on Employee, never published, a draft, 0 runs; Edit opens its versions and the step builder',
        note: RECAP,
        callouts: [{ loc: row.locator('td').first(), n: 1, label: 'The saved workflow' }, { loc: row.getByText('Never', { exact: true }), n: 2, label: 'Never published' }, { loc: row.locator('td').last().locator('a[href$="/edit"]').first(), n: 3, label: 'Edit: versions and builder' }] });
});

// Deck 6: the operator's New tenant form for Markedge's internal tenant (step 1), and the created tenant's record.
let op = null;
await step('tenant', async () => {
    op = await open(s, 'operator', '/admin/tenants/create');
    await op.setViewportSize({ width: 1440, height: 1100 });
    await op.locator('[id="form.name"]').fill('Markedge Technologies (internal workforce)');
    await op.locator('[id="form.name"]').press('Tab');
    await idle(op, 2000);
    const chk = await codeCheck(op); console.log('    suggested slug:', await op.locator('[id="form.slug"]').inputValue(), '·', chk || '(no check)'); taken(chk);
    await top(op);
    await shot(s, op, 'internal-operations/96-int-01-provision-internal-tenant', { deck: [6, 4], workflow: 'Provision Markedge’s internal tenant (operator)', screen: 'Tenants › New tenant › 01 Tenant',
        action: 'The operator provisions the internal tenant exactly like a customer tenant: step 1 of 4 (Tenant): tier, data region, name, slug, status',
        expected: 'Then Locale defaults, First administrator (Markedge HR) and Review with the reason. A separate tenant: Markedge employee data never sits in the operator console', prereq: 'Platform operator with MFA',
        note: `${FORM} Slug check shown: ${chk || 'none'}. ${RECAP}${SNAP}`,
        callouts: [{ loc: op.locator('[id="form.tier"]'), n: 1, label: 'Tier' }, { loc: op.locator('[id="form.region"]'), n: 2, label: 'Data region' }, { loc: op.locator('[id="form.name"]'), n: 3, label: 'Internal tenant name' },
            { loc: op.locator('[id="form.slug"]'), n: 4, label: 'Slug (checked as you type)' }, { loc: mainNext(op), n: 5, label: 'Next' }] });
});

await step('tenant-created', async () => {
    // The created tenant in the operator's list, with the same row actions as every customer tenant (the "Created" notice of
    // the 1 Dec 2026 run is not repeated: the tenant is not created again). The table is clipped so the row reads on a slide.
    if (!op) op = await open(s, 'operator', '/admin/tenants');
    await go(op, '/admin/tenants');
    await op.setViewportSize({ width: 1440, height: 900 });
    const row = op.locator('tbody tr', { hasText: 'Markedge Technologies' }).first();
    const tbl = op.locator('.fi-ta').first();
    const tb = await tbl.boundingBox();
    const cells = await row.locator('td').allInnerTexts();
    console.log('    row:', cells.map((c) => c.trim()).filter(Boolean).join(' | '));
    const actions = row.locator('td').last();
    await shot(s, op, 'internal-operations/96-int-02-tenant-created', { deck: [6, 4, 5], workflow: 'Provision Markedge’s internal tenant (operator)', screen: 'Admin › Platform › Tenants (after Create tenant)',
        action: 'Back on Tenants after Create tenant', expected: 'Markedge Technologies (internal workforce) is listed like any customer tenant, Active, with the same row actions (Enter, Suspend, Import & export, Edit); provisioning added the system roles, default features and settings and invited its first administrator',
        prereq: 'Platform operator with MFA', note: `The "Created" notice and the invitation were observed when the tenant was created (96-internal, 1 Dec 2026); Markedge HR’s administrator has since activated the account, so Send invitation is no longer offered. ${RECAP}`,
        clip: { x: tb.x - 12, y: tb.y - 12, width: tb.width + 24, height: Math.min(tb.height + 24, 900 - (tb.y - 12)) },
        callouts: [{ loc: row.locator('td').first(), n: 1, label: 'The internal tenant' }, { loc: row.getByText('Active', { exact: true }).first(), n: 2, label: 'Active' }, { loc: actions, n: 3, label: 'The same actions as any customer' }] });
});

await finish(s);
