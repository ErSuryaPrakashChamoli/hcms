import { start, open, text } from '../capture/lib.mjs';
import { writeFileSync } from 'node:fs';
const s = await start('probe');
for (const p of (process.argv[2] ?? 'employee,manager,hr,admin,payroll,executive,superadmin').split(',')) {
  try {
    const page = await open(s, p, '/admin');
    const nav = await page.locator('aside, nav').allInnerTexts().catch(() => []);
    const body = await text(page, 'main');
    writeFileSync(`.work/probe/${p}.txt`, `URL ${page.url()}\n=== NAV ===\n${nav.join('\n---\n')}\n=== MAIN ===\n${body}`);
    await page.screenshot({ path: `.work/probe/${p}-home.png` });
    console.log(p, 'ok', page.url());
  } catch (e) { console.log(p, 'ERR', String(e).slice(0, 300)); }
}
await s.browser.close();
