import { start, context, BASE } from '../capture/lib.mjs';
const s = await start('probeA');
for (const [persona, id, tab] of [['employee', 4, 'Employment'], ['employee', 4, 'Timeline'], ['manager', 4, 'Employment'], ['admin', 4, 'Employment'], ['admin', 3, 'Employment'], ['employee', 4, 'Personal']]) {
  const ctx = await context(s, persona);
  const p = await ctx.newPage();
  const errs = [];
  p.on('response', r => { if (r.status() >= 500) errs.push(r.status()); });
  await p.goto(`${BASE}/admin/employees/${id}#records`, { waitUntil: 'domcontentloaded' }); await p.waitForTimeout(3000);
  await p.getByRole('tab', { name: tab, exact: true }).filter({ visible: true }).first().click(); await p.waitForTimeout(2500);
  const a = errs.length;
  await p.mouse.wheel(0, 600); await p.waitForTimeout(3000);
  await p.mouse.wheel(0, 1200); await p.waitForTimeout(3000);
  console.log(persona, id, tab, 'after click:', a, 'after scroll:', errs.length - a);
  await p.close();
}
await s.browser.close();
