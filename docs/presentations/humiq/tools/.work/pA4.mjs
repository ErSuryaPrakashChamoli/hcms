import { start, open, idle } from '../capture/lib.mjs';
const s = await start('probeA');
const p = await open(s, 'employee', '/admin');
const info = await p.evaluate(() => [...document.querySelectorAll('button, a')].filter(e => { const r = e.getBoundingClientRect(); return r.top < 70 && r.width > 0; }).map(e => `${e.tagName} cls=${(e.className||'').toString().slice(0,60)} aria=${e.getAttribute('aria-label')} title=${e.getAttribute('title')} text=${e.innerText.trim().slice(0,30)} x=${Math.round(e.getBoundingClientRect().x)}`));
console.log(info.join('\n'));
await s.browser.close();
