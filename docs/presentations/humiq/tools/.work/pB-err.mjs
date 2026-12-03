import { start, open, idle } from '../capture/lib.mjs';
const s = await start('probeB');
for (const tab of ['Employment', 'Timeline', 'Time', 'Growth']) {
  const p = await open(s, 'admin', '/admin/employees/4');
  await p.getByRole('link', { name: 'Records', exact: true }).first().click();
  await idle(p, 1500);
  await p.getByRole('tab', { name: tab, exact: true }).click();
  await idle(p, 2500);
  const ov = await p.evaluate(() => { const e = document.getElementById('livewire-error'); return e ? (e.tagName + ' ' + (e.innerText||'').slice(0,80)) : null; });
  const frames = p.frames().map(f => f.url()).filter(u => !u.startsWith('http://127'));
  console.log(tab, 'overlay:', ov, 'frames:', frames.length);
  await p.close();
}
await s.browser.close();
