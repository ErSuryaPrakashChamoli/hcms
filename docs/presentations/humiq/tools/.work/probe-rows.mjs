import { start, open, idle } from '../capture/lib.mjs';
const [persona, path] = process.argv.slice(2);
const s = await start('probe-rows'); const p = await open(s, persona, path); await idle(p, 1500);
for (const r of (await p.locator('tbody tr').all()).slice(0, 6)) {
  const t = (await r.innerText()).replace(/\s+/g, ' ').slice(0, 80);
  const links = await r.locator('a').evaluateAll((as) => as.map((a) => a.getAttribute('href')));
  const onclick = await r.evaluate((e) => [e.getAttribute('wire:click'), e.getAttribute('x-on:click'), e.className.slice(0, 60)].join(' / '));
  console.log('|', t, '| links:', links.slice(0, 3).join(' '), '|', onclick);
}
process.exit(0);
