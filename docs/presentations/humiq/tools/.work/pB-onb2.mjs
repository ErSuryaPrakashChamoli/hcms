import { start, open, dump, idle } from '../capture/lib.mjs';
const s = await start('probeB');
const e = await open(s, 'admin', '/admin/employees/24');
const st = []; e.on('response', r => { if (r.url().includes('livewire')) st.push(r.status()); });
await e.getByRole('link', { name: 'Records', exact: true }).first().click(); await idle(e, 2000);
await e.getByRole('tab', { name: 'Employment', exact: true }).click(); await idle(e, 2000);
for (let i = 0; i < 6; i++) { await e.mouse.wheel(0, 600); await idle(e, 1000); }
console.log('tanvi employment statuses', st.join(','), 'error dialog', await e.locator('#livewire-error').count());
console.log((await e.locator('main h2, main h3').allInnerTexts()).map(x=>x.trim()).join(' | '));
for (const persona of ['admin', 'hr', 'manager']) {
  const t = await open(s, persona, '/admin/task-inbox');
  for (const tab of ['Onboarding tasks', 'All open tasks']) {
    const b = t.getByRole('tab', { name: tab }); if (!await b.count()) { console.log(persona, 'no tab', tab); continue; }
    await b.click(); await idle(t, 1500);
    console.log(persona, tab, '=>', (await t.locator('main tbody tr').allInnerTexts()).map(x=>x.replace(/\s+/g,' ')).slice(0,4).join(' || ') || (await t.locator('main h2,main h3').allInnerTexts()).join('|'));
  }
}
await s.browser.close();
