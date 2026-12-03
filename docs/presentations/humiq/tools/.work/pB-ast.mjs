import { start, open, dump, idle, modal } from '../capture/lib.mjs';
const s = await start('probeB');
const p = await open(s, 'admin', '/admin/assets');
await dump(p, 'main', 50);
const row = p.locator('tbody tr', { hasText: 'LT-0004' }).first();
console.log('row', (await row.innerText()).replace(/\s+/g, ' '));
console.log('row buttons', await row.locator('button, a').allInnerTexts());
await s.browser.close();
