import { start, open, dump, idle } from '../capture/lib.mjs';
import '../capture/d-accounts.mjs';
const s = await start('probe');
const page = await open(s, 'nwadmin', '/admin/policies/5/edit');
await page.setViewportSize({ width: 1440, height: 1600 }); await idle(page, 2500);
await dump(page, 'main', 60);
await page.screenshot({ path: '.work/probe/d-pol.png' });
await s.browser.close();
