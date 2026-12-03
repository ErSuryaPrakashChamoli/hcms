// People chapter (modules/02), part D, read-only: onboarding, letters, exits and alumni (forms opened, not submitted).
// Writes the final names ppl-16 … ppl-25. Usage: node ppl-d.mjs [17,20,…]  (step numbers are the original capture order)
import { start, open, annotate, clearCallouts, shot, record, finish, settle, BASE } from './lib.mjs';
const s = await start('ppl');
const only = process.argv[2] ? process.argv[2].split(',') : null;
const want = (n) => !only || only.includes(n);
async function step(name, fn) { if (!want(name)) return; try { await fn(); console.log('OK', name); } catch (e) { console.log('FAIL', name, e.message.split('\n')[0]); } }
const rec = (name, persona, path, caption) => record(s, { name, persona, path, caption });
const modal = (p) => p.locator('.fi-modal-window:visible').last();

await step('17', async () => {
  const p = await open(s, 'hr', '/admin/onboarding-plans');
  const mm = await annotate(p, [
    { loc: p.locator('button[aria-label=Filter]').first(), n: 1 },
    { loc: p.locator('th', { hasText: 'Progress' }).first(), n: 2 },
    { loc: p.locator('th', { hasText: 'Overdue' }).first(), n: 3 },
    { loc: p.locator('main a', { hasText: 'Open' }).first(), n: 4 },
  ]);
  if (mm.length) console.log('MISSING', mm);
  await shot(p, 'ppl-16-onboarding-plans');
  rec('ppl-16-onboarding-plans', 'hr', '/admin/onboarding-plans', 'Onboarding plans in progress, with progress and overdue tasks');
  await p.close();
});

await step('20', async () => {
  const ctxp = await (await import('./lib.mjs')).context(s, 'hr');
  const p = await ctxp.newPage();
  await p.route(/livewire-[^/]+\/update/, (r) => r.abort());
  await p.goto(BASE + '/admin/letters/1', { waitUntil: 'domcontentloaded' }); await settle(p, 1500);
  const mm = await annotate(p, [
    { loc: p.locator('main').getByRole('button', { name: 'Download' }), n: 1 },
    { loc: p.getByText('Requested by', { exact: true }), n: 2 },
    { loc: p.getByText('Approved by', { exact: true }), n: 3 },
  ]);
  if (mm.length) console.log('MISSING', mm);
  await shot(p, 'ppl-17-letter-view', { clip: { x: 240, y: 60, width: 1200, height: 840 } });
  rec('ppl-17-letter-view', 'hr', '/admin/letters/1', 'An issued letter: requester and approver are different people');
  await p.close();
});

await step('21', async () => {
  const p = await open(s, 'hr', '/admin/letter-templates');
  await p.locator('main').getByRole('button', { name: 'Edit' }).first().click(); await p.waitForTimeout(2000);
  const m = modal(p), b = await m.boundingBox();
  const bottom = await m.evaluate((r) => Math.max(...[...r.querySelectorAll('button')].filter((e) => e.offsetParent).map((e) => e.getBoundingClientRect().bottom)));
  await shot(p, 'ppl-18-letter-template-edit', { clip: { x: b.x, y: Math.max(0, b.y), width: b.width, height: Math.min(b.y + b.height, bottom + 28) - Math.max(0, b.y) } });
  rec('ppl-18-letter-template-edit', 'hr', '/admin/letter-templates', 'Editing a letter template (not saved)');
  await p.close();
});

await step('22', async () => {
  const p = await open(s, 'hr', '/admin/exit-cases');
  // remove the default open-status filter so the completed case shows
  const rm = p.getByRole('button', { name: 'Remove filter' }).first();
  if (await rm.count()) { await rm.click(); await settle(p, 1500); }
  const mm = await annotate(p, [
    { loc: p.locator('main').getByRole('button', { name: 'Initiate exit' }), n: 1 },
    { loc: p.locator('main').getByRole('button', { name: 'Resign' }), n: 2 },
    { loc: p.locator('button[aria-label=Filter]').first(), n: 3 },
    { loc: p.locator('th', { hasText: 'Clearance' }).first(), n: 4 },
    { loc: p.locator('main a', { hasText: 'Open' }).first(), n: 5 },
  ]);
  if (mm.length) console.log('MISSING', mm);
  await shot(p, 'ppl-19-exit-cases');
  rec('ppl-19-exit-cases', 'hr', '/admin/exit-cases', 'Exit cases with the status filter cleared (one completed case)');
  await p.close();
});

await step('23', async () => {
  const p = await open(s, 'hr', '/admin/exit-cases');
  await p.locator('main').getByRole('button', { name: 'Initiate exit' }).click(); await p.waitForTimeout(1800);
  await shot(p, 'ppl-20-exit-initiate', { element: modal(p) });
  rec('ppl-20-exit-initiate', 'hr', '/admin/exit-cases', 'Initiate exit form (not submitted)');
  await p.close();
});

await step('24', async () => {
  const p = await open(s, 'hr', '/admin/exit-cases/1');
  await p.setViewportSize({ width: 1920, height: 2300 }); // wide and tall: all five clearance stages in one picture
  await p.waitForTimeout(1500);
  for (let i = 0; i < 4; i++) { await p.mouse.wheel(0, 800); await p.waitForTimeout(1200); } // the tab content loads when scrolled into view
  await p.evaluate(() => window.scrollTo(0, 0));
  await settle(p, 1500);
  const mb = await p.locator('main').boundingBox(), tb = await p.locator('main .fi-ta', { hasText: /Stage/i }).first().boundingBox();
  await shot(p, 'ppl-21-exit-case-clearance', { clip: { x: mb.x, y: mb.y, width: mb.width, height: tb.y + tb.height + 24 - mb.y } });
  rec('ppl-21-exit-case-clearance', 'hr', '/admin/exit-cases/1', 'A completed exit case (Vikram Singh) with its five clearance stages');
  await p.close();
});

await step('25', async () => {
  const p = await open(s, 'hr', '/admin/exit-cases/1');
  await p.waitForTimeout(1500);
  await p.locator('.fi-tabs-item', { hasText: 'Full & final' }).last().click(); await p.waitForTimeout(2500);
  for (let i = 0; i < 5; i++) { await p.mouse.wheel(0, 800); await p.waitForTimeout(1200); } // the table loads when scrolled into view
  const tbl = p.locator('.fi-ta', { hasText: /Total earnings/i }).first();
  await tbl.waitFor({ state: 'visible', timeout: 30_000 });
  const ty = await tbl.evaluate(e => e.getBoundingClientRect().top + window.scrollY);
  await p.evaluate((y) => window.scrollTo(0, y - 200), ty); await p.waitForTimeout(800);
  const mm = await annotate(p, [
    { loc: tbl.locator('th', { hasText: 'Status' }).first(), n: 1 },
    { loc: tbl.locator('th', { hasText: 'Net amount' }).first(), n: 2 },
    { loc: tbl.getByRole('button', { name: 'Breakdown' }).first(), n: 3 },
    { loc: tbl.getByRole('button', { name: 'Mark paid' }).first(), n: 4 },
  ]);
  if (mm.length) console.log('MISSING', mm);
  const b = await tbl.boundingBox(); await shot(p, 'ppl-22-full-final', { clip: { x: b.x - 24, y: b.y - 24, width: b.width + 40, height: b.height + 40 } });
  rec('ppl-22-full-final', 'hr', '/admin/exit-cases/1', 'Full & final tab of the exit case (approved, not yet paid)');
  await p.close();
});

await step('26', async () => {
  const p = await open(s, 'hr', '/admin/alumni-profiles/1');
  await p.waitForTimeout(1500);
  await shot(p, 'ppl-25-alumni-profile');
  rec('ppl-25-alumni-profile', 'hr', '/admin/alumni-profiles/1', 'Alumni profile with the Requests tab');
  await p.close();
});

await step('27', async () => {
  const p = await open(s, 'employee', '/admin/exit-cases');
  await p.locator('main').getByRole('button', { name: 'Resign' }).click(); await p.waitForTimeout(1800);
  await shot(p, 'ppl-24-resign', { element: modal(p) });
  rec('ppl-24-resign', 'employee', '/admin/exit-cases', 'Employee self-service Resign form (not submitted)');
  await p.close();
});

await step('28', async () => {
  const p = await open(s, 'hr', '/admin/exit-insights');
  await shot(p, 'ppl-23-exit-insights', { element: 'main' });
  rec('ppl-23-exit-insights', 'hr', '/admin/exit-insights', 'Exit insights');
  await p.close();
});
await finish(s);
