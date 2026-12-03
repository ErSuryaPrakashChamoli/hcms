import { start, open, idle } from '../capture/lib.mjs';
const [persona, path] = process.argv.slice(2);
const s = await start('probe-more'); const p = await open(s, persona, path); await idle(p, 1500);
console.log('header buttons:', (await p.locator('.fi-header-actions button:visible, .fi-header button:visible').allInnerTexts()).map((x) => x.trim()).filter(Boolean).join(' | '));
await p.getByRole('button', { name: 'More', exact: true }).first().click().catch(() => {}); await idle(p, 800);
console.log('More:', (await p.locator('.fi-dropdown-panel:visible').allInnerTexts()).join(' | ').replace(/\s+/g, ' '));
const t = await p.locator('main').innerText(); const i = t.indexOf('APPROVAL AND RUN'); console.log(t.slice(i, i + 500).replace(/\s+/g, ' '));
process.exit(0);
