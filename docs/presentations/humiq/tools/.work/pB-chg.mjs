import { start, open, dump, idle, modal, cancelModal } from '../capture/lib.mjs';
const s = await start('probeB');
const p = await open(s, 'admin', '/admin/employees/24');
for (const item of ['Transfer / promote', 'Change manager', 'Change lifecycle state']) {
  await p.getByRole('button', { name: 'Action', exact: true }).click(); await idle(p, 700);
  await p.locator('.fi-dropdown-panel').getByText(item, { exact: true }).evaluate(e => e.closest('button,a').click()); await idle(p, 1500);
  for (const sel of await modal(p).locator('select').all()) console.log('OPTIONS', (await sel.locator('option').allInnerTexts()).map(x=>x.trim()).join(' / '));
  await dump(p, '.fi-modal-window:visible >> nth=-1', 40);
  console.log('ids', await modal(p).locator('[id^="mountedActionSchema0"]').evaluateAll(els => els.map(e => e.tagName + ' ' + e.id)));
  await cancelModal(p); await idle(p, 600);
}
await s.browser.close();
