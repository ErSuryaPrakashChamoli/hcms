import { start, open, idle } from '../capture/lib.mjs';
const s = await start('probeB');
const e = await open(s, 'admin', '/admin/employees/4');
await e.getByRole('link', { name: 'Records', exact: true }).first().click(); await idle(e, 2000);
await e.getByRole('tab', { name: 'Employment', exact: true }).click(); await idle(e, 2500);
for (let i = 0; i < 6; i++) { await e.mouse.wheel(0, 700); await idle(e, 1000); }
console.log(await e.evaluate(() => [...document.querySelectorAll('body > *, html > *')].map(x => x.tagName + '#' + x.id + '.' + String(x.className).slice(0, 30)).join(' | ')));
console.log('dialogs', await e.locator('dialog').count(), 'iframes', await e.locator('iframe').count());
await s.browser.close();
