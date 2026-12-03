import { start, context, BASE } from '../capture/lib.mjs';
const s = await start('probeA');
for (const [persona, id] of [['employee', 4], ['manager', 4], ['admin', 4], ['employee', 4]]) {
  const ctx = await context(s, persona);
  const p = await ctx.newPage();
  const errs = [];
  p.on('response', r => { if (r.status() >= 500) errs.push(r.status() + ' ' + r.url().replace(BASE, '')); });
  await p.goto(`${BASE}/admin/employees/${id}#records`, { waitUntil: 'domcontentloaded' }); await p.waitForTimeout(3000);
  for (const tab of ['Employment', 'Time', 'Growth', 'Personal', 'Timeline']) {
    const t = p.getByRole('tab', { name: tab, exact: true }).filter({ visible: true }).first();
    if (!await t.isVisible().catch(() => false)) { console.log(persona, tab, 'not offered'); continue; }
    const before = errs.length;
    await t.click(); await p.waitForTimeout(2500);
    console.log(persona, tab, errs.length > before ? 'ERROR ' + errs.slice(before).join(',') : 'ok');
  }
  await p.close();
}
await s.browser.close();
