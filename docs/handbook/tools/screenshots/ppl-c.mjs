// People chapter (modules/02), part C: employee imports (ppl-15-import-staged).
// Bulk employee import is switched on per organisation by Markedge (platform flag employee.import_export).
//  - Switched on: CREATES employee import #1 on the disposable showcase from ppl-import-example.csv (Upload CSV,
//    Create, Inspect file; nothing is written to employees), then captures the staged import.
//  - Switched off (as in the seeded Demo Group): the Employee imports screen is not available, so the figure shows the
//    Admin › Data import page, where administrators start every bulk upload. Nothing is written.
import { start, open, annotate, shot, record, finish, settle, BASE } from './lib.mjs';
const s = await start('ppl');
const modal = (p) => p.locator('.fi-modal-window:visible').last();
const CSV = new URL('./ppl-import-example.csv', import.meta.url).pathname;

const p = await open(s, 'admin', '/admin/employee-imports');
const available = !(await p.getByText('This page is not available to you').count());
if (available) {
  let id = await p.locator('main .fi-ta-row a').first().getAttribute('href').catch(() => null);
  if (!id) {
    await p.locator('main').getByRole('button', { name: 'Upload CSV' }).click(); await p.waitForTimeout(1500);
    await modal(p).locator('input[type=file]').setInputFiles(CSV);
    await p.waitForTimeout(4000);
    await modal(p).getByRole('button', { name: /^Create$/ }).click();
    await p.waitForURL(/employee-imports\/\d+/, { timeout: 60000 }); await settle(p, 1500);
    await p.locator('main').getByRole('button', { name: 'Inspect file' }).click(); await settle(p, 2500);
    id = p.url();
  }
  const q = await open(s, 'admin', id.replace(BASE, ''));
  const mm = await annotate(q, [
    { loc: q.locator('main').getByRole('button', { name: 'Inspect file' }), n: 1 },
    { loc: q.locator('main').getByRole('button', { name: 'Map columns' }), n: 2 },
    { loc: q.locator('.fi-section', { hasText: 'To review' }).first(), n: 3 },
    { loc: q.locator('.fi-section', { hasText: 'Mapping' }).first(), n: 4 },
  ]);
  if (mm.length) console.log('MISSING', mm);
  await shot(q, 'ppl-15-import-staged', { element: 'main' });
  record(s, { name: 'ppl-15-import-staged', persona: 'admin', path: q.url().replace(BASE, ''), caption: 'A fictional import after Inspect file: rows staged, nothing written to employees' });
} else {
  console.log('Employee import is switched off for this organisation: capturing Admin › Data import instead.');
  const q = await open(s, 'admin', '/admin/data-import');
  const main = q.locator('main');
  const mm = await annotate(q, [
    { loc: main.locator('nav.pos-tabs').first(), n: 1 },
    { loc: main.getByText('Select process', { exact: true }).first().locator('xpath=ancestor::*[2]'), n: 2 },
    { loc: main.locator('input[type=text]:visible, input[type=search]:visible').first(), n: 3 },
    { loc: main.getByText('Employee Master', { exact: true }).first().locator('xpath=ancestor::*[3]'), n: 4 },
  ]);
  if (mm.length) console.log('MISSING', mm);
  await shot(q, 'ppl-15-import-staged');
  record(s, { name: 'ppl-15-import-staged', persona: 'admin', path: '/admin/data-import', caption: 'Admin › Data import (employee import is switched off for the demonstration organisation)' });
}
await finish(s);
