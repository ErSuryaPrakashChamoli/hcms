// node .work/p.mjs <persona> <path> [path...]  — dump controls of each page and save a probe screenshot
import { start, open, dump } from '../capture/lib.mjs';
import '../capture/d-accounts.mjs';
const [persona, ...paths] = process.argv.slice(2);
const s = await start('probe');
for (const p of paths) {
  try {
    const page = await open(s, persona, p);
    console.log(`STATUS ${page.__status}`);
    await dump(page, 'main', Number(process.env.MAX ?? 60));
    const f = `.work/probe/${persona}-${p.replace(/[^a-z0-9]+/gi, '_').slice(0, 60)}.png`;
    await page.screenshot({ path: f, fullPage: !!process.env.FULL });
    console.log('SHOT', f);
    await page.close();
  } catch (e) { console.log('ERR', p, String(e).slice(0, 200)); }
}
await s.browser.close();
