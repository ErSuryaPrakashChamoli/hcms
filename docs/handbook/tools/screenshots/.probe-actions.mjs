import { start, open, finish } from './lib.mjs';
const s = await start('probe');
const page = await open(s, 'admin', '/admin/statutory-registrations');
await page.waitForTimeout(1500);
console.log(await page.evaluate(() => { const td = document.querySelector('.fi-ta-row > td:last-child'); return td ? td.outerHTML.replace(/\s+/g, ' ').slice(0, 1800) : 'none'; }));
await page.close(); await finish(s);
