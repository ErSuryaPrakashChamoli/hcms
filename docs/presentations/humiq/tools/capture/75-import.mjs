// Employee import (Deck 3, 4, 7, 11): Upload CSV → Inspect file → Map columns → the F25 failure → Discard.
// EXECUTED on the disposable training database with a fictional 3-row CSV (tools/fixtures/).
import { start, open, go, shot, finish, idle, settle, modal, toasts, submitWizard, walkWizard } from './lib.mjs';

const s = await start('75-import');
async function closeToasts(page) {
    for (const b of await page.locator('.fi-no-notification:visible .fi-no-notification-close-btn, .fi-no-notification:visible button.fi-icon-btn').all()) await b.click({ timeout: 2000 }).catch(() => {});
    await page.waitForTimeout(400);
}
const D = { deck: [3, 4, 11], workflow: 'Employee import (bulk load)', prereq: 'employee.import (Tenant HR Admin, Account Owner, Tenant Super Admin)' };
const CSV = new URL('../fixtures/training-example-employee-import.csv', import.meta.url).pathname;

const p = await open(s, 'admin', '/admin/employee-imports');
await shot(s, p, 'hr-admin/75-imp-01-imports', { ...D, screen: 'People › Lifecycle › All in Lifecycle › Employee imports',
    action: 'Open Employee imports', expected: 'Import batches with their status; Upload CSV',
    callouts: [{ loc: p.getByRole('button', { name: 'Upload CSV' }), n: 1, label: 'Upload CSV' }] });
let existing = await p.locator('tbody tr').count();
if (!process.env.REUSE_IMPORT) {
    await p.getByRole('button', { name: 'Upload CSV' }).click(); await idle(p, 1500);
    await modal(p).locator('input[type=file]').setInputFiles(CSV); await idle(p, 3000);
    // "What is this file for?": new people (the other choice updates existing employees).
    await modal(p).locator('input[type=radio]').first().check({ force: true }); await idle(p, 600);
    console.log('    modes', (await modal(p).locator('label').allInnerTexts()).map((x) => x.trim().replace(/\s+/g, ' ')).filter(Boolean).join(' | '));
    await shot(s, p, 'hr-admin/75-imp-02-upload', { ...D, screen: 'Employee imports › Upload CSV', action: 'Choose a CSV with one row per person',
        expected: 'The file is uploaded; the batch is created for inspection', element: '.fi-modal-window:visible >> nth=-1',
        callouts: [{ loc: modal(p).locator('.filepond--root'), n: 1, label: 'CSV file' }] });
    await closeToasts(p);
    await modal(p).getByRole('button', { name: /Upload and continue|Submit|Upload|Create/ }).last().click(); await idle(p, 3000);
    console.log('    upload toast', (await toasts(p)).slice(0, 1), p.url());
}
if (!/employee-imports\/\d+/.test(p.url())) {
    await go(p, '/admin/employee-imports');
    await p.locator('tbody tr').first().getByRole('link').last().click().catch(() => {});
    await idle(p, 2000);
}
console.log('    import page', p.url(), (await p.locator('main button').allInnerTexts()).map((x) => x.trim()).filter(Boolean).join(' | '));
await shot(s, p, 'hr-admin/75-imp-03-uploaded', { ...D, screen: 'Employee import (batch)', action: 'Open the uploaded batch', expected: 'Status Uploaded; next step Inspect file',
    callouts: [{ loc: p.getByRole('button', { name: 'Inspect file' }), n: 1, label: 'Inspect file' }] });
const inspect = p.getByRole('button', { name: 'Inspect file' });
if (await inspect.count()) {
    await closeToasts(p);
    await inspect.click(); await idle(p, 1500);
    if (await p.locator('.fi-modal-window:visible').count()) await modal(p).getByRole('button', { name: /Submit|Confirm|Inspect/ }).last().click();
    await idle(p, 2500);
    console.log('    inspect toast', (await toasts(p)).slice(0, 1));
    await shot(s, p, 'hr-admin/75-imp-04-inspected', { ...D, screen: 'Employee import (after Inspect file)', action: 'Inspect file',
        expected: 'Columns and row count detected; status Inspected; next step Map columns',
        callouts: [{ sel: '.fi-no-notification', n: 1, label: 'Inspected' }, { loc: p.getByRole('button', { name: 'Map columns' }), n: 2, label: 'Map columns' }] });
}
await closeToasts(p);
await p.getByRole('button', { name: 'Map columns' }).click(); await idle(p, 2000);
const m = modal(p);
const fields = { first_name: 'First name', last_name: 'Last name', personal_email: 'Personal email', work_email: 'Work email', joining_date: 'Joining date', department: 'Department', designation: 'Designation', company: 'Company' };
for (const [i, header] of ['first_name', 'last_name', 'personal_email', 'work_email', 'joining_date', 'department', 'designation', 'company'].entries()) {
    const btn = m.locator(`[id="mountedActionSchema0.mapping.${i}"]`);
    if (!await btn.count()) continue;
    await btn.click(); await p.waitForTimeout(500);
    await p.keyboard.type(fields[header].slice(0, 10), { delay: 30 }); await p.waitForTimeout(1000);
    const opt = p.locator('.fi-select-input-option:visible, [role=option]:visible').filter({ hasText: fields[header] }).first();
    if (await opt.count()) await opt.click(); else await p.keyboard.press('Escape');
    await p.waitForTimeout(600);
}
await idle(p, 800);
await shot(s, p, 'hr-admin/75-imp-05-map-columns', { ...D, screen: 'Employee import › Map columns', action: 'Choose the HumIQ field for each CSV column; decide what happens when the person already exists',
    expected: 'Columns mapped (fields marked * are required)', element: '.fi-modal-window:visible >> nth=-1',
    callouts: [{ loc: m.locator('[id="mountedActionSchema0.mapping.0"]'), n: 1, label: 'Column → field' }, { loc: m.locator('[id="mountedActionSchema0.on_duplicate"]'), n: 2, label: 'When the person exists' }, { loc: m.getByRole('button', { name: /Submit|Save/ }), n: 3, label: 'Submit' }] });
await closeToasts(p);
await walkWizard(p, {});
await submitWizard(p, /^\s*(Submit|Save)\b/); await idle(p, 2500);
const t = await toasts(p);
console.log('    map toast', t.slice(0, 1));
console.log('    batch buttons after mapping', (await p.locator('main button').allInnerTexts()).map((x) => x.trim()).filter(Boolean).join(' | '));
if (process.env.STOP_AFTER_MAP) { await finish(s); process.exit(0); }
// The mapping is saved (F25 is fixed). Validate, approve (a second person) and run the import.
await p.reload(); await settle(p);
await shot(s, p, 'hr-admin/75-imp-06-mapped', { ...D, deck: [3, 4, 11], screen: 'Employee import (columns mapped)', action: 'Map columns › Submit',
    expected: 'Mapping saved; the next step is Validate rows', callouts: [{ loc: p.getByRole('button', { name: 'Validate rows' }), n: 1, label: 'Validate rows' }] });
const doAction = async (page, name, finalRx) => {
    await closeToasts(page);
    await page.getByRole('button', { name, exact: true }).first().click(); await idle(page, 1500);
    if (await page.locator('.fi-modal-window:visible').count()) { await walkWizard(page, { text: 'Training example: three new joiners' }); await submitWizard(page, finalRx); }
    await idle(page, 2500);
    const tt = await toasts(page);
    console.log(`    ${name} →`, tt.slice(0, 1).map((x) => x.replace(/\s+/g, ' ')));
    await page.reload(); await settle(page);
    console.log(`    buttons after ${name}:`, (await page.locator('main button').allInnerTexts()).map((x) => x.trim()).filter(Boolean).join(' | '));
    return tt[0] ?? '';
};
const vt = await doAction(p, 'Validate rows', /^\s*(Submit|Confirm|Validate)\b/);
await shot(s, p, 'hr-admin/75-imp-07-validated', { ...D, screen: 'Employee import (after Validate rows)', action: 'Validate rows',
    expected: `Each row checked and counted as create, update or error. ${vt ? 'Message: ' + vt.replace(/\s+/g, ' ') : ''}`, callouts: [{ loc: p.getByText('APPROVAL AND RUN', { exact: false }), n: 1, label: 'Approval and run' }] });
if (process.env.STOP_AFTER_VALIDATE) { await finish(s); process.exit(0); }
const at = await doAction(p, 'Approve import', /^\s*(Submit|Confirm|Approve)\b/);
const runBtn = p.getByRole('button', { name: /^\s*Run( import)?\s*$/ }).filter({ visible: true });
await shot(s, p, 'hr-admin/75-imp-08-approved', { ...D, screen: 'Employee import (approved)', action: 'Approve import',
    expected: `Approved under the organisation's approval rule; the run can start. ${at ? 'Message: ' + at.replace(/\s+/g, ' ') : ''}`, callouts: [{ loc: runBtn, n: 1, label: 'Run' }] });
if (await runBtn.count()) {
    const rt = await doAction(p, (await runBtn.first().innerText()).trim(), /^\s*(Submit|Confirm|Run)\b/);
    await idle(p, 3000); await p.reload(); await settle(p);
    await shot(s, p, 'hr-admin/75-imp-09-run', { ...D, deck: [3, 4, 11], screen: 'Employee import (after the run)', action: 'Run the import',
        expected: `The approved rows are created as employees and the run is recorded with the results. ${rt ? 'Message: ' + rt.replace(/\s+/g, ' ') : ''}`,
        callouts: [{ loc: p.getByText('APPROVAL AND RUN', { exact: false }), n: 1, label: 'Run recorded' }] });
    await go(p, '/admin/employees');
    await p.getByPlaceholder(/Search/).first().fill('Banerjee').catch(() => {}); await idle(p, 2000);
    await shot(s, p, 'hr-admin/75-imp-10-imported-employees', { ...D, screen: 'People › Lifecycle › Employees (after the import)', action: 'Find an imported person',
        expected: 'The imported people are employees with their codes, company, department and designation', callouts: [{ loc: p.locator('tbody tr').first(), n: 1, label: 'Imported employee' }] });
} else console.log('    no Run button after approval');
await p.close();
const n = await open(s, 'hr', '/admin/employee-imports');
await shot(s, n, 'security-compliance/75-imp-08-hr-manager-not-available', { ...D, deck: [3, 7, 8], workflow: 'Restricted access: imports', screen: 'Employee imports (as HR Manager)',
    action: 'An HR Manager opens Employee imports', expected: '403 "This page is not available to you": nothing shown, nothing changed (employee.import is not in the HR Manager role)',
    callouts: [{ loc: n.getByText('This page is not available to you'), n: 1, label: 'Not available' }] });
await finish(s);
