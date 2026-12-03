import { start, open, idle, modal } from '../capture/lib.mjs';
const s = await start('probe-c');
const page = await open(s, 'admin', '/admin/positions');
await page.setViewportSize({ width: 1440, height: 1400 });
await page.getByRole('button', { name: 'New position' }).first().click();
await idle(page, 1500);
for (const id of ['code','effective_from','title','headcount','fte','reason']) {
  const l = modal(page).locator(`[id="mountedActionSchema0.${id}"]`);
  console.log(id, await l.count(), await l.isVisible().catch(()=>'x'), await l.isEditable().catch(()=>'x'), await l.inputValue().catch(()=>'x'));
}
const b = modal(page).locator('button', { hasText: 'Select an option' });
console.log('select btns', await b.count());
const lab = await modal(page).locator('label').allInnerTexts();
console.log(lab.map(x=>x.trim()).join(' | '));
await page.screenshot({ path: '.work/probe/c/newpos.png' });
await s.browser.close();
