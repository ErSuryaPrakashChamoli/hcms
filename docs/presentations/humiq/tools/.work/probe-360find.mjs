// node .work/probe-360find.mjs <persona> <employee id> <regex> : which 360 view shows the text, and its buttons there.
import { start, open, idle } from '../capture/lib.mjs';
const [persona, id, rx] = process.argv.slice(2);
const s = await start('probe-360find');
const p = await open(s, persona, `/admin/employees/${id}`);
for (const v of ['Now', 'Profile', 'Journey', 'Work', 'Time', 'Growth', 'Rewards', 'Documents', 'Activity']) {
  const l = p.getByRole('link', { name: v, exact: true }).filter({ visible: true }).first();
  if (!(await l.count())) { console.log(v, ': not offered'); continue; }
  await l.click(); await idle(p, 1800);
  const t = await p.locator('main').innerText();
  const m = t.match(new RegExp(`.{0,80}(${rx}).{0,120}`, 'i'));
  const btns = [...new Set((await p.locator('main button:visible, main a:visible').allInnerTexts()).map((x) => x.trim().replace(/\s+/g, ' ')).filter((x) => x && x.length < 40))];
  console.log(`${v}: ${m ? 'FOUND: ' + m[0].replace(/\s+/g, ' ') : '-'}${m ? '\n   buttons: ' + btns.slice(0, 40).join(' | ') : ''}`);
}
process.exit(0);
