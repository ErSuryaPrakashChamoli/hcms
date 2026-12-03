import { start, open, dump, modal, idle } from '../capture/lib.mjs';
const s = await start('probe');
const page = await open(s, 'employee', '/admin');
await page.locator('[data-pos-action="request_leave_header"]').click();
await idle(page, 1500);
await dump(page, '.fi-modal-window:visible >> nth=-1', 60);
const opts = await modal(page).locator('select').first().locator('option').allInnerTexts();
console.log('OPTIONS', opts);
await s.browser.close();
