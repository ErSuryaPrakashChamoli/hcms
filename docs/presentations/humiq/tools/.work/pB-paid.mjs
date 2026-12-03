import { start, open, dump, idle, modal } from '../capture/lib.mjs';
const s = await start('probeB');
const c = await open(s, 'hr', '/admin/exit-cases/3');
await c.waitForTimeout(1500);
await c.evaluate(() => { const d = document.getElementById('livewire-error'); if (d) { try { d.close(); } catch {} d.remove(); } });
await c.getByRole('tab', { name: 'Full & final' }).click(); await idle(c, 2500);
console.log((await c.locator('main button').allInnerTexts()).map(x=>x.trim()).filter(Boolean).join(' | '));
const b = c.getByRole('button', { name: 'Mark paid', exact: true });
if (await b.count()) { await b.click(); await idle(c, 1500); await dump(c, '.fi-modal-window:visible >> nth=-1', 20); console.log(await modal(c).locator('[id^="mountedActionSchema0."]').evaluateAll(els => els.map(x => x.tagName + ' ' + x.id))); }
await c.screenshot({ path: '.work/probeB/paid.png' });
await s.browser.close();
