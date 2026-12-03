import { start, open, idle } from '../capture/lib.mjs';
const s = await start('probeB');
for (const wait of [300, 1500, 6000]) {
  const e = await open(s, 'admin', '/admin/employees/4');
  const st = []; e.on('response', r => { if (r.url().includes('livewire')) st.push(r.status()); });
  await e.getByRole('link', { name: 'Records', exact: true }).first().click(); await idle(e, wait);
  await e.getByRole('tab', { name: 'Employment', exact: true }).click(); await idle(e, 2500);
  console.log('wait', wait, 'statuses', st.join(','));
  await e.close();
}
await s.browser.close();
