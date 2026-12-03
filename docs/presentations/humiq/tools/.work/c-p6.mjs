import { start, open, dump, idle, modal } from '../capture/lib.mjs';
const s = await start('probe-c');
const page = await open(s, 'admin', '/admin/positions');
await page.getByRole('button', { name: 'New position' }).first().click();
await idle(page, 1500);
const n = await page.locator('.fi-modal-window:visible').count();
console.log('modal', n, page.url());
await dump(page, n ? '.fi-modal-window:visible >> nth=-1' : 'main', 60);
for (const sel of await page.locator('.fi-modal-window:visible select').all()) { console.log('SELECT', await sel.getAttribute('id'), (await sel.locator('option').allInnerTexts()).map(t=>t.trim()).slice(0,8).join(' | ')); }
await s.browser.close();
