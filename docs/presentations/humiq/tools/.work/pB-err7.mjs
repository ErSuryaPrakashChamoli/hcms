import { start, open, idle } from '../capture/lib.mjs';
const s = await start('probeB');
const e = await open(s, 'admin', '/admin/employees/4');
const st = []; e.on('response', async r => { if (r.url().includes('livewire')) { let b=''; if (r.status()>=500) { try { b = (await r.text()).match(/RelationManagers\\\\[A-Za-z\\]+|class="[^"]*">[^<]*RelationManager[^<]*/g)?.slice(0,3).join(';'); } catch {} } st.push(r.status() + (b?('['+b+']'):'')); } });
await e.getByRole('link', { name: 'Records', exact: true }).first().click(); await idle(e, 2000);
const t = e.getByRole('tab', { name: 'Employment', exact: true });
await t.click(); await idle(e, 2500);
console.log('before scroll', st.join(','));
for (let i = 0; i < 6; i++) { await e.mouse.wheel(0, 700); await idle(e, 1200); }
console.log('after scroll', st.join(','));
const heads = await e.locator('main h2, main h3').allInnerTexts(); console.log(heads.join(' | '));
await s.browser.close();
