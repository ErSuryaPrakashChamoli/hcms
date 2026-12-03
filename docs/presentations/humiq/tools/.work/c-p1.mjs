import { start, open, dump, idle, text } from '../capture/lib.mjs';
const s = await start('probe-c');
const page = await open(s, 'payroll', '/admin/payroll-runs/1');
await dump(page, 'main', 60);
console.log((await text(page, 'main')).slice(0, 2500));
await page.screenshot({ path: '.work/probe/c/run1.png', fullPage: true });
await s.browser.close();
