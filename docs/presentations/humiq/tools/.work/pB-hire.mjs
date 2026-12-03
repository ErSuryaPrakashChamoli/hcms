import { start, open, dump, idle, toasts } from '../capture/lib.mjs';
const s = await start('probeB');
const p = await open(s, 'admin', '/admin/employees/create');
console.log('wire keys', await p.evaluate(() => { const c = window.Livewire.all().find(c => c.$wire.data !== undefined); return c ? Object.keys(c.$wire.data).join(',') : 'none'; }));
await p.locator('[id="form.first_name"]').fill('Priya');
await p.locator('[id="form.last_name"]').fill('Nair');
await p.locator('[id="form.personal_email"]').fill('priya.nair@example.test');
await p.getByRole('button', { name: 'Next' }).click(); await idle(p, 1500);

await p.screenshot({ path: '.work/probeB/hire-dup.png' });
await p.locator('[id="form.first_name"]').fill('Tanvi');
await p.locator('[id="form.last_name"]').fill('Joshi');
await p.locator('[id="form.personal_email"]').fill('tanvi.joshi@example.test');
await p.getByRole('button', { name: 'Next' }).click(); await idle(p, 1500);
await dump(p, 'main', 40);
await p.getByRole('button', { name: 'Next' }).click(); await idle(p, 1500);
await dump(p, 'main', 40);
await p.getByRole('button', { name: 'Next' }).click(); await idle(p, 1500);
await dump(p, 'main', 40);

await s.browser.close();
