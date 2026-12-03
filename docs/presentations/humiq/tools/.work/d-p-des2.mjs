import { start, open, dump, idle, modal } from '../capture/lib.mjs';
import '../capture/d-accounts.mjs';
const s = await start('probe');
const page = await open(s, 'nwadmin', '/admin/organisation-designer');
await page.getByRole('button', { name: 'Add child' }).first().click(); await idle(page, 1200);
const m = modal(page);
console.log('TYPES', (await m.locator('[id="mountedActionSchema0.type"] option').allInnerTexts()).map(t=>t.trim()));
await dump(page, '.fi-modal-window:visible >> nth=-1', 40);
await s.browser.close();
