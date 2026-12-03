import { start, open, dump, idle } from '../capture/lib.mjs';
import '../capture/d-accounts.mjs';
const s = await start('probe');
const page = await open(s, 'nwadmin', '/admin/users/create');
await page.setViewportSize({ width: 1440, height: 1800 });
await idle(page, 800);
console.log((await page.locator('main').innerText()).slice(0, 2500));
await page.screenshot({ path: '.work/probe/d-user.png' });
await s.browser.close();
