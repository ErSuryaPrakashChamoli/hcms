import { start, open, dump, idle } from '../capture/lib.mjs';
const s = await start('probeB');
for (const persona of ['hr', 'admin', 'manager']) {
  const c = await open(s, persona, '/admin/exit-cases/3');
  await c.waitForTimeout(1500);
  await c.evaluate(() => { const d = document.getElementById('livewire-error'); if (d) { try { d.close(); } catch {} d.remove(); } });
  const tbl = c.locator('.fi-ta').first();
  const row = tbl.locator('tbody tr').first();
  console.log(persona, c.__status, 'row buttons:', (await row.locator('button, a').allInnerTexts()).map(x => x.trim()).filter(Boolean).join(' | '));
  console.log(persona, 'checkbox items', await row.locator('input[type=checkbox], button[role=checkbox]').count(), 'clickable ○', await row.getByText('○').count());
}
await s.browser.close();
