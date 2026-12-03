// People chapter (modules/02), part B, read-only: Employee 360 actions (opened, filled, cancelled), the Documents view,
// the manager's and the employee's view. Writes the final names ppl-08 … ppl-14. Usage: node ppl-b.mjs [08,09,…]
// The one exception to read-only is the opt-in step 'seed-doc' (node ppl-b.mjs seed-doc), never run without being asked
// for: on a disposable showcase database without it, Neha Kapoor (HR Manager) uploads one fictional document, "Address
// proof (guide example)", to Vikram Singh's record, so that 10 can show the uploader's switched-off Verify and Reject.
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

// Opt-in (see the header): one fictional document uploaded by Neha Kapoor, for image 10.
if (only && only.includes('seed-doc')) await (async () => {
  const p = await open(s, 'hr', '/admin/employees/5');
  await view(p, 'Documents');
  const docs = p.locator('.fi-ta', { hasText: 'Upload' }).first();
  if (await docs.getByText('Address proof (guide example)').count()) { console.log('seed-doc: exists'); await p.close(); return; }
  // A one-page PDF written here (fictional text only), kept in the gitignored work folder.
  const { writeFileSync, mkdirSync } = await import('node:fs');
  const dir = new URL('../.work/', import.meta.url).pathname; mkdirSync(dir, { recursive: true });
  const body = 'BT /F1 18 Tf 72 720 Td (Address proof - guide example, fictional) Tj ET';
  const objs = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
    '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
    `<< /Length ${body.length} >>\nstream\n${body}\nendstream`, '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
  let pdf = '%PDF-1.4\n'; const offs = [];
  objs.forEach((o, i) => { offs.push(pdf.length); pdf += `${i + 1} 0 obj\n${o}\nendobj\n`; });
  const xref = pdf.length;
  pdf += `xref\n0 ${objs.length + 1}\n0000000000 65535 f \n${offs.map((o) => String(o).padStart(10, '0') + ' 00000 n \n').join('')}trailer\n<< /Size ${objs.length + 1} /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF\n`;
  const file = `${dir}ppl-document-example.pdf`; writeFileSync(file, pdf);
  await docs.getByRole('button', { name: 'Upload' }).first().click();
  await modal(p).waitFor({ state: 'visible', timeout: 30_000 }); await settle(p, 1200);
  const m = modal(p);
  const typeField = m.locator('.fi-fo-field').filter({ hasText: 'Document type' }).first();
  const native = typeField.locator('select');
  if (await native.count()) { await native.first().selectOption({ label: 'Address proof' }); }
  else {
    await typeField.locator('.fi-select-input-btn').first().click(); await p.waitForTimeout(600);
    const search = p.locator('.fi-select-input-search-ctn input:visible').last();
    if (await search.count()) { await search.fill('Address proof'); await p.waitForTimeout(1200); }
    await p.locator('[role=option]:visible').filter({ hasText: /^\s*Address proof\s*$/ }).first().click();
  }
  await settle(p, 900);
  await m.locator('.fi-fo-field').filter({ hasText: /^\s*Title/ }).locator('input').first().fill('Address proof (guide example)');
  await m.locator('input[type=file]').first().setInputFiles(file);
  await p.waitForTimeout(4000);
  for (let i = 0; i < 5; i++) {
    const submit = m.getByRole('button', { name: /^(Submit|Upload|Save)$/ });
    if (await submit.count() && await submit.last().isVisible()) break;
    await m.getByRole('button', { name: 'Next' }).click(); await settle(p, 1000);
  }
  console.log('seed-doc form:', (await m.innerText()).replace(/\n+/g, ' | ').slice(0, 800));
  await m.getByRole('button', { name: /^(Submit|Upload|Save)$/ }).last().click();
  await p.waitForTimeout(3000);
  console.log('seed-doc:', await p.locator('.fi-no-notification').first().innerText().catch(() => '-'));
  await p.close();
})();

await step('10', async () => {
  const p = await open(s, 'hr', '/admin/employees/5');
  await view(p, 'Documents');
  const docs = p.locator('.fi-ta', { hasText: 'Upload' }).first();
  const y = await docs.evaluate((e) => e.getBoundingClientRect().top + window.scrollY);
  await p.evaluate((y) => window.scrollTo(0, y - 120), y);
  await settle(p, 800);
  // The letter (issued by HumIQ) can be verified by Neha; the example document she uploaded herself (seed-doc) cannot:
  // its Verify and Reject are switched off, with the reason in a tooltip (hovered here).
  const letter = docs.locator('tbody tr').filter({ hasText: 'Experience certificate' }).first();
  const own = docs.locator('tbody tr').filter({ hasText: 'guide example' }).first();
  if (await own.count()) { await own.getByRole('button', { name: 'Verify' }).first().hover({ force: true }).catch(() => {}); await p.waitForTimeout(900); }
  const m = await annotate(p, [
    { loc: docs.getByRole('button', { name: 'Upload' }).first(), n: 1 },
    { loc: docs.locator('th', { hasText: 'Status' }).first(), n: 2 },
    { loc: letter.getByRole('button', { name: 'Verify' }).first(), n: 3 },
    { loc: letter.getByRole('button', { name: 'Reject' }).first(), n: 4 },
    { loc: letter.getByRole('link', { name: 'Download' }).or(letter.getByRole('button', { name: 'Download' })).first(), n: 5 },
    ...((await own.count()) ? [{ loc: own.getByRole('button', { name: 'Verify' }).first().locator('xpath=ancestor::*[contains(@class,"fi-ta-actions")][1]'), n: 6 }] : []),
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
