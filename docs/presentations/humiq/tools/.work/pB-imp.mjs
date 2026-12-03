import { start, open, dump, idle, modal } from '../capture/lib.mjs';
const s = await start('probeB');
const p = await open(s, 'admin', '/admin/employee-imports');
await dump(p, 'main', 40);
const b = p.getByRole('button', { name: /Upload|New|Import/ }).or(p.getByRole('link', { name: /Upload|New|Import/ }));
console.log('candidates', await b.allInnerTexts());
await b.first().click(); await idle(p, 1500);
console.log('URL', p.url());
if (await p.locator('.fi-modal-window:visible').count()) { await dump(p, '.fi-modal-window:visible >> nth=-1', 30); console.log(await modal(p).locator('[id^="mountedActionSchema0."]').evaluateAll(els => els.map(x => x.tagName + ' ' + x.id))); }
else await dump(p, 'main', 30);
const n = await open(s, 'hr', '/admin/employee-imports');
console.log('neha status', n.__status, (await n.locator('main').innerText()).slice(0, 200).replace(/\s+/g, ' '));
await s.browser.close();
