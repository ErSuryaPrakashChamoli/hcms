import { start, context, idle, settle, BASE } from '../capture/lib.mjs';
const s = await start('probeB');
const ctx = await context(s, 'admin');
for (const seq of [['Action','Esc','Records','Employment'], ['More','Esc','Records','Employment'], ['Action','Esc','More','Esc','Journey','Records','Employment']]) {
  const p = await ctx.newPage();
  const log = [];
  p.on('response', r => { if (r.url().includes('livewire')) log.push(r.status()); });
  await p.goto(`${BASE}/admin/employees/4`); await settle(p);
  for (const step of seq) {
    if (['Records','Journey'].includes(step)) await p.getByRole('link', { name: step, exact: true }).first().click();
    else if (['Action','More'].includes(step)) await p.getByRole('button', { name: step, exact: true }).click();
    else if (step === 'Esc') await p.keyboard.press('Escape');
    else await p.getByRole('tab', { name: step, exact: true }).click();
    await idle(p, 1500);
    log.push(step);
  }
  console.log(seq.join('>'), '=>', log.join(','));
  await p.close();
}
await s.browser.close();
