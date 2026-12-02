// People chapter (modules/02), part B, read-only: Employee 360 actions (opened, filled, cancelled), the Documents view,
// the manager's and the employee's view. Writes the final names ppl-08 … ppl-14. Usage: node ppl-b.mjs [08,09,…]
import { start, open, annotate, clearCallouts, shot, record, finish, settle } from './lib.mjs';
import { pick, date } from './org/helpers.mjs';
const s = await start('ppl');
const only = process.argv[2] ? process.argv[2].split(',') : null;
const want = (n) => !only || only.includes(n);
async function step(name, fn) { if (!want(name)) return; try { await fn(); console.log('OK', name); } catch (e) { console.log('FAIL', name, e.message.split('\n')[0]); } }
const rec = (name, persona, path, caption) => record(s, { name, persona, path, caption });
async function openAction(p, group, item) {
  await p.locator('.pos-360-actions').getByRole('button', { name: group, exact: true }).click();
  await p.waitForTimeout(600);
  await p.locator('.fi-dropdown-panel:visible').getByRole('button', { name: item }).or(p.locator('.fi-dropdown-panel:visible').getByRole('menuitem', { name: item })).first().click({ force: true });
  await p.locator('.fi-modal-window:visible').first().waitFor({ state: 'visible', timeout: 30_000 });
  await settle(p, 1500);
}
const modal = (p) => p.locator('.fi-modal-window:visible').last();
const view = async (p, label) => { await p.locator('.pos-360-nav').getByText(label, { exact: true }).first().click(); await settle(p, 2500); };
/** Screenshot the modal down to its footer (modals can be taller than their content). */
async function modalShot(p, name) {
  const m = modal(p);
  const b = await m.boundingBox();
  const bottom = await m.evaluate((r) => Math.max(...[...r.querySelectorAll('button')].filter((e) => e.offsetParent).map((e) => e.getBoundingClientRect().bottom)));
  const y = Math.max(0, b.y);
  await shot(p, name, { clip: { x: b.x, y, width: b.width, height: Math.min(b.y + b.height, bottom + 28) - y } });
}

await step('08', async () => {
  const p = await open(s, 'hr', '/admin/employees/3');
  await p.setViewportSize({ width: 1440, height: 2200 }); // the whole Review step fits, footer included
  await openAction(p, 'Action', 'Transfer / promote');
  const m1 = modal(p);
  await pick(p, 'change_type', 'Transfer');
  await m1.getByRole('button', { name: 'Next' }).click(); await settle(p, 1200);
  await pick(p, 'department_id', 'Design');
  await m1.getByRole('button', { name: 'Next' }).click(); await settle(p, 1500);
  await m1.locator('textarea:visible').first().fill('Moves to the Design team (illustrative example)').catch(() => {});
  await settle(p, 800);
  console.log('REVIEW', (await m1.innerText()).replace(/\n+/g, ' | ').slice(0, 1800));
  const mm = await annotate(p, [
    { loc: m1.locator('.fi-sc-wizard-header, .fi-fo-wizard-header').first(), n: 1 },
    { loc: m1.getByText('Before → After', { exact: true }).last().locator('xpath=../..'), n: 2 },
    { loc: m1.locator('textarea:visible').first(), n: 3 },
    { loc: m1.getByRole('button', { name: 'Confirm change' }), n: 4 },
  ]);
  if (mm.length) console.log('MISSING', mm);
  await modalShot(p, 'ppl-08-transfer-review');
  rec('ppl-08-transfer-review', 'hr', '/admin/employees/3', 'Transfer or promote, Review step (not confirmed)');
  await p.close();
});

await step('09', async () => {
  const p = await open(s, 'hr', '/admin/employees/3');
  await p.setViewportSize({ width: 1440, height: 1100 });
  await openAction(p, 'Action', 'Change lifecycle state');
  const m = modal(p);
  console.log('LIFECYCLE', (await m.innerText()).replace(/\n+/g, ' | ').slice(0, 1500));
  await pick(p, 'to_state', 'Confirmed');
  await m.locator('textarea:visible').first().fill('Probation completed (illustrative example)');
  await settle(p, 600);
  const mm = await annotate(p, [
    { loc: m.locator('[id="mountedActionSchema0.to_state"]'), n: 1 },
    { loc: m.locator('[id="mountedActionSchema0.effective_date"]'), n: 2 },
    { loc: m.locator('textarea:visible').first(), n: 3 },
    { loc: m.getByRole('button', { name: 'Submit' }), n: 4 },
  ]);
  if (mm.length) console.log('MISSING', mm);
  await modalShot(p, 'ppl-09-lifecycle-change');
  rec('ppl-09-lifecycle-change', 'hr', '/admin/employees/3', 'Change lifecycle state, filled with an example (not submitted)');
  await p.close();
});

await step('10', async () => {
  const p = await open(s, 'hr', '/admin/employees/5');
  await view(p, 'Documents');
  const docs = p.locator('.fi-ta', { hasText: 'Upload' }).first();
  const y = await docs.evaluate((e) => e.getBoundingClientRect().top + window.scrollY);
  await p.evaluate((y) => window.scrollTo(0, y - 120), y);
  await settle(p, 800);
  const m = await annotate(p, [
    { loc: docs.getByRole('button', { name: 'Upload' }).first(), n: 1 },
    { loc: docs.locator('th', { hasText: 'Status' }).first(), n: 2 },
    { loc: docs.getByRole('button', { name: 'Verify' }).first(), n: 3 },
    { loc: docs.getByRole('button', { name: 'Reject' }).first(), n: 4 },
    { loc: docs.getByRole('link', { name: 'Download' }).or(docs.getByRole('button', { name: 'Download' })).first(), n: 5 },
  ]);
  if (m.length) console.log('MISSING', m);
  await shot(p, 'ppl-10-360-documents');
  rec('ppl-10-360-documents', 'hr', '/admin/employees/5#documents', 'Documents view of an Employee 360: Upload, Verify and Reject');
  await p.close();
});

await step('11', async () => {
  const p = await open(s, 'manager', '/admin/employees/3');
  console.log('MANAGER ACTIONS', (await p.locator('.pos-360-actions').innerText()).replace(/\n+/g, ' | '), '| NAV', (await p.locator('.pos-360-nav').innerText()).replace(/\n+/g, ' | '));
  console.log('MANAGER PANEL', (await p.locator('.pos-360-viewer').innerText()).replace(/\n+/g, ' | '));
  const m = await annotate(p, [
    { loc: p.locator('.pos-360-actions'), n: 1 },
    { loc: p.locator('.pos-360-viewer'), n: 2 },
    { loc: p.locator('.pos-360-next'), n: 3 },
  ]);
  if (m.length) console.log('MISSING', m);
  await shot(p, 'ppl-11-360-manager');
  rec('ppl-11-360-manager', 'manager', '/admin/employees/3', 'Employee 360 seen by the line manager');
  await p.close();
});

await step('12', async () => {
  const p = await open(s, 'employee', '/admin/my-hr');
  const yr = p.getByRole('link', { name: 'Your record' }).or(p.getByRole('button', { name: 'Your record' })).first();
  const m = await annotate(p, [{ loc: yr, n: 1 }]);
  if (m.length) console.log('MISSING', m);
  const b = await yr.boundingBox().catch(() => null);
  console.log('YOUR RECORD BOX', JSON.stringify(b));
  await shot(p, 'ppl-12-my-hr-your-record', { clip: { x: 240, y: 60, width: 1200, height: Math.max(330, b ? Math.min(840, b.y + b.height + 40 - 60) : 330) } });
  rec('ppl-12-my-hr-your-record', 'employee', '/admin/my-hr', 'My HR with the Your record button');
  await p.close();
});

await step('13', async () => {
  const q = await open(s, 'employee', '/admin/employees/4');
  console.log('OWN ACTIONS', (await q.locator('.pos-360-actions').innerText().catch(() => 'none')).replace(/\n+/g, ' | '), '| NAV', (await q.locator('.pos-360-nav').innerText()).replace(/\n+/g, ' | '));
  console.log('OWN PANEL', (await q.locator('.pos-360-viewer').innerText()).replace(/\n+/g, ' | '));
  const m2 = await annotate(q, [
    { loc: q.locator('.pos-360-identity'), n: 1 },
    { loc: q.locator('.pos-360-viewer'), n: 2 },
    { loc: q.locator('.pos-360-nav'), n: 3 },
  ]);
  if (m2.length) console.log('MISSING', m2);
  await shot(q, 'ppl-13-own-record');
  rec('ppl-13-own-record', 'employee', '/admin/employees/4', 'An employee viewing their own record (read-only, Your record panel)');
  await q.close();
});

await step('14', async () => {
  const p = await open(s, 'hr', '/admin/employees/3');
  await p.setViewportSize({ width: 1440, height: 1100 });
  await openAction(p, 'Action', 'Initiate background check');
  console.log('BGV', (await modal(p).innerText()).replace(/\n+/g, ' | ').slice(0, 1500));
  await modalShot(p, 'ppl-14-bgv-initiate');
  rec('ppl-14-bgv-initiate', 'hr', '/admin/employees/3', 'Initiate background check form (not submitted)');
  await p.close();
});
await finish(s);
