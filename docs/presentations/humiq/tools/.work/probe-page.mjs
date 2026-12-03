// node .work/probe-page.mjs <persona> <path> [tag] [click text...] : picture + headings, tabs, links and buttons in <main>.
import { start, open, idle, dismissWelcome } from '../capture/lib.mjs';
const [persona, path, tag = 'page', ...clicks] = process.argv.slice(2);
const s = await start('probe-page');
const p = await open(s, persona, path);
await dismissWelcome(p);
for (const c of clicks) { await p.getByText(c, { exact: true }).filter({ visible: true }).first().click().catch(() => console.log('no', c)); await idle(p, 1500); }
const main = p.locator('main').first();
const pick = async (sel) => [...new Set((await main.locator(sel).filter({ visible: true }).allInnerTexts()).map((x) => x.trim().replace(/\s+/g, ' ')).filter((x) => x && x.length < 60))];
console.log('url', p.url().replace(/^https?:\/\/[^/]+/, ''), '| status', p.__status);
console.log('headings:', (await pick('h1, h2, h3')).join(' | '));
console.log('tabs:', (await pick('[role=tab], .fi-tabs-item')).join(' | '));
console.log('buttons:', (await pick('button')).slice(0, 40).join(' | '));
console.log('links:', (await pick('a')).slice(0, 50).join(' | '));
await p.screenshot({ path: `/home/administrator/.cache/humiq-recapture/probe/${tag}.png`, fullPage: true });
process.exit(0);
