import { start, open, dump, idle } from '../capture/lib.mjs';
const s = await start('probe-c');
const page = await open(s, 'hr', '/admin/employees/5');
await dump(page, 'main', 60);
await page.screenshot({ path: '.work/probe/c/emp5.png' });
await s.browser.close();
