import { start, open, dump, idle, setForm } from '../capture/lib.mjs';
import '../capture/d-accounts.mjs';
const s = await start('probe');
const page = await open(s, 'nwadmin', '/admin/employees/create');
await page.locator('[id="form.first_name"]').fill('Probe'); await page.locator('[id="form.last_name"]').fill('Person');
await page.locator('[id="form.personal_email"]').fill('probe.person@example.test');
await page.getByRole('button', { name: 'Next' }).click(); await idle(page, 1500);
await dump(page, 'main', 50);
for (let i = 0; i < 3; i++) {
  await page.getByRole('button', { name: 'Next' }).click().catch(()=>{}); await idle(page, 1500);
  await dump(page, 'main', 50);
}
await page.screenshot({ path: '.work/probe/d-hire.png', fullPage: false });
await s.browser.close();
