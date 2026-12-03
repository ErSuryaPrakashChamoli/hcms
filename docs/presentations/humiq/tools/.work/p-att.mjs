import { start, open, dump, idle, modal, cancelModal } from '../capture/lib.mjs';
const s = await start('probe');
const page = await open(s, 'admin', '/admin/attendance-records');
await dump(page, 'main', 40);
for (const b of ['Manual punch', 'Process day']) {
  await page.getByRole('button', { name: b }).first().click();
  await idle(page, 1200);
  await dump(page, '.fi-modal-window:visible >> nth=-1', 40);
  await cancelModal(page);
}
const e = await open(s, 'employee', '/admin');
await e.getByText('Fix my attendance', { exact: true }).first().click();
await idle(e, 1500);
await dump(e, '.fi-modal-window:visible >> nth=-1', 40);
console.log(await modal(e).locator('select').first().locator('option').allInnerTexts());
await s.browser.close();
