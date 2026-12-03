import { start, open, dump, idle } from '../capture/lib.mjs';
const s = await start('probeB');
const e = await open(s, 'admin', '/admin/employees/24');
await e.getByRole('link', { name: 'Records', exact: true }).first().click(); await idle(e, 2000);
await e.getByRole('tab', { name: 'Employment', exact: true }).click(); await idle(e, 2000);
const sec = e.locator('section, .fi-section, div').filter({ hasText: /^Standard onboarding/ }).first();
const head = e.getByText(/Standard onboarding · \d+% complete/).first();
for (let i = 0; i < 10 && !(await head.isVisible().catch(()=>false)); i++) { await e.mouse.wheel(0, 500); await idle(e, 900); }
await head.evaluate(x => { x.scrollIntoView({block:'start'}); window.scrollBy(0,-120); }); await idle(e, 1000);
await e.screenshot({ path: '.work/probeB/onb-sec.png' });
const tbl = e.locator('.fi-ta').filter({ has: e.getByText(/Standard onboarding ·/) }).first();
console.log((await tbl.locator('tbody tr').allInnerTexts()).map(x => x.replace(/\s+/g, ' ')).join('\n'));
const t = await open(s, 'hr', '/admin/task-inbox');
for (const tab of ['Onboarding tasks', 'All open tasks']) { const b = t.getByRole('button', { name: tab }); if (await b.count()) { await b.first().click(); await idle(t, 1500); console.log('hr', tab, (await t.locator('main tbody tr').allInnerTexts()).map(x=>x.replace(/\s+/g,' ')).slice(0,5).join(' || ')); } }
await s.browser.close();
