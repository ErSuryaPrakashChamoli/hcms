import { start, open, dump, idle, modal, cancelModal } from '../capture/lib.mjs';
const s = await start('probeB');
const p = await open(s, 'employee2', '/admin/exit-cases');
await dump(p, 'main', 30);
const r = p.getByRole('button', { name: 'Resign' });
console.log('resign buttons', await r.count());
if (await r.count()) { await r.first().click(); await idle(p, 1500); await dump(p, '.fi-modal-window:visible >> nth=-1', 30);
  console.log(await modal(p).locator('[id^="mountedActionSchema0."]').evaluateAll(els => els.map(x => x.tagName + ' ' + x.id)));
  for (const sel of await modal(p).locator('select').all()) console.log('OPTIONS', (await sel.locator('option').allInnerTexts()).map(x=>x.trim()).join(' / '));
  await cancelModal(p); }
const h = await open(s, 'hr', '/admin/exit-cases');
await dump(h, 'main', 30);
await s.browser.close();
