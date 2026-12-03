import { start, open, dump, idle, modal } from '../capture/lib.mjs';
const s = await start('probeB');
const p = await open(s, 'admin', '/admin/assets');
await p.locator('tbody tr', { hasText: 'LT-0004' }).getByRole('link', { name: 'View' }).click(); await idle(p, 2000);
await dump(p, 'main', 40);
const b = p.getByRole('button', { name: /Assign|Issue|Allocate/ });
if (await b.count()) { await b.first().click(); await idle(p, 1500); await dump(p, '.fi-modal-window:visible >> nth=-1', 30); console.log(await modal(p).locator('[id^="mountedActionSchema0."]').evaluateAll(els => els.map(x => x.tagName + ' ' + x.id))); }
await s.browser.close();
