import { start, open, dump, idle } from '../capture/lib.mjs';
const s = await start('probeB');
const c = await open(s, 'hr', '/admin/exit-cases/3');
await c.waitForTimeout(1500);
await c.evaluate(() => { const d = document.getElementById('livewire-error'); if (d) { try { d.close(); } catch {} d.remove(); } });
await c.getByRole('tab', { name: 'Full & final' }).click(); await idle(c, 2500);
await dump(c, 'main', 60);
console.log('header buttons', (await c.locator('.fi-header button, .fi-page-header button').allInnerTexts()).join(' | '));
await s.browser.close();
