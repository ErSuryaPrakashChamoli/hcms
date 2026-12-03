import { start, open, dump, idle } from '../capture/lib.mjs';
const s = await start('probeB');
const page = await open(s, 'admin', '/admin/employees/4');
await dump(page, 'main', 80);
await page.screenshot({ path: '.work/probeB/360.png' });
for (const b of ['Action', 'More', 'Request']) {
  const btn = page.getByRole('button', { name: b, exact: true }).first();
  if (await btn.isVisible().catch(()=>false)) { await btn.click(); await idle(page, 800);
    const items = await page.locator('.fi-dropdown-panel:visible').allInnerTexts(); console.log(b, 'MENU:', items.join(' || ').replace(/\s+/g,' '));
    await page.keyboard.press('Escape'); await idle(page, 400); }
  else console.log('no button', b);
}
await s.browser.close();
