import { start, open, dump, idle } from '../capture/lib.mjs';
const s = await start('probeB');
const p = await open(s, 'admin', '/admin/onboarding-plans');
console.log(await p.locator('tbody tr').allInnerTexts().then(a => a.map(x => x.replace(/\s+/g,' ')).slice(0, 12).join('\n')));
const row = p.locator('tbody tr', { hasText: 'Tanvi' });
console.log('tanvi rows', await row.count());
if (await row.count()) { await row.getByRole('link', { name: 'Open' }).first().click(); await idle(p, 2000); console.log('URL', p.url()); await dump(p, 'main', 60); await p.screenshot({ path: '.work/probeB/onb-plan.png', fullPage: true }); }
const t = await open(s, 'admin', '/admin/task-inbox');
await t.getByRole('tab', { name: 'Onboarding tasks' }).click().catch(async () => await t.getByRole('button', { name: 'Onboarding tasks' }).click()); await idle(t, 1500);
await dump(t, 'main', 40);
await t.screenshot({ path: '.work/probeB/onb-tasks.png' });
await s.browser.close();
