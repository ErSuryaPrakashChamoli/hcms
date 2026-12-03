import { start, open } from '../capture/lib.mjs';
const s = await start('probe-c');
const p = await open(s, 'admin', '/admin/configuration-finder');
console.log(await p.locator('input').evaluateAll(els => els.map(e => [e.type, e.id, e.placeholder, e.getAttribute('wire:model.live.debounce.300ms')||e.getAttribute('wire:model.live')||'', !!(e.offsetWidth||e.offsetHeight)].join('|'))));
await s.browser.close();
