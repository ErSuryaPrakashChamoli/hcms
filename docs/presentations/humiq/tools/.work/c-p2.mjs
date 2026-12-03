import { start, open, dump, idle, toasts, modal } from '../capture/lib.mjs';
const s = await start('probe-c');
const page = await open(s, 'payroll', '/admin/payroll-runs/1');
await page.getByRole('button', { name: 'Validate' }).first().click();
await idle(page, 1500);
const mv = await page.locator('.fi-modal-window:visible').count();
console.log('modal after validate?', mv);
if (mv) { await dump(page, '.fi-modal-window:visible >> nth=-1', 30); }
console.log('toasts', await toasts(page));
await dump(page, 'main', 30);
await s.browser.close();
