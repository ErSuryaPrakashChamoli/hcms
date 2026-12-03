import { start, open, idle } from '../capture/lib.mjs';
const s = await start('probe-exitmore');
const p = await open(s, 'hr', '/admin/exit-cases/3');
await idle(p, 2000);
console.log('header:', [...new Set((await p.locator('main button:visible').allInnerTexts()).map((x) => x.trim()).filter((x) => x && x.length < 40))].slice(0, 14).join(' | '));
await p.getByRole('button', { name: 'More', exact: true }).first().click(); await idle(p, 900);
console.log('More:', (await p.locator('.fi-dropdown-panel:visible').allInnerTexts()).join(' | ').replace(/\s+/g, ' '));
const t = await p.locator('main').innerText(); const i = t.indexOf('Clearance'); console.log(t.slice(i, i + 300).replace(/\s+/g, ' '));
process.exit(0);
