import { start, context, idle, settle, BASE } from '../capture/lib.mjs';
const s = await start('probeB');
const ctx = await context(s, 'admin');
for (const seq of [['Records'], ['Journey','Records'], ['Records','Employment'], ['Journey','Records','Employment']]) {
  const p = await ctx.newPage();
  const log = [];
  p.on('response', r => { if (r.url().includes('livewire')) log.push(r.status()); });
  await p.goto(`${BASE}/admin/employees/4`); await settle(p);
  for (const step of seq) {
    if (['Records','Journey'].includes(step)) await p.getByRole('link', { name: step, exact: true }).first().click();
    else await p.getByRole('tab', { name: step, exact: true }).click();
    await idle(p, 2500);
    log.push(step);
  }
  const ov = await p.locator('#livewire-error, iframe').count();
  console.log(seq.join('>'), '=>', log.join(','), 'overlay/iframe count', ov);
  await p.close();
}
await s.browser.close();
