import { start, open, idle } from '../capture/lib.mjs';
const s = await start('probe-policy'); const p = await open(s, 'nwadmin', '/admin/policies'); await idle(p, 1500);
const row = p.locator('tr', { hasText: 'Northwind leave policy' });
console.log('row actions:', (await row.locator('a, button').allInnerTexts()).map((x) => x.trim()).filter(Boolean).join(' | '));
await row.getByRole('link', { name: /Versions/ }).first().click().catch(async () => row.getByRole('link').first().click()); await idle(p, 2000);
console.log('url', p.url());
console.log('buttons:', [...new Set((await p.locator('main button:visible, main a:visible').allInnerTexts()).map((x) => x.trim()).filter((x) => x && x.length < 40))].slice(0, 30).join(' | '));
process.exit(0);
