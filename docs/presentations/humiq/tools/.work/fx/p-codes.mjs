// Which example codes are still free on the current data (forms filled, never saved).
import { start, open, go, idle } from '../../capture/lib.mjs';
import '../../capture/d-accounts.mjs';
import { fillForm } from '../../capture/d-ui.mjs';
const s = await start('probe-fx');
const chk = async (p) => [...await p.locator('main').getByText(/^\s*Available\s*$/).filter({ visible: true }).allInnerTexts(), ...await p.locator('main').getByText(/already used|already taken|is taken/i).filter({ visible: true }).allInnerTexts()].join(' / ');
const p = await open(s, 'nwadmin', '/admin/shifts/create');
for (const [path, vals] of [['/admin/shifts/create', { name: 'General shift', code: 'GEN' }], ['/admin/work-schedules/create', { name: 'Bengaluru five-day week', code: 'BLR5' }], ['/admin/holiday-calendars/create', { name: 'Karnataka holidays 2026', code: 'KA-2026', year: '2026' }], ['/admin/workflows/create', { name: 'Probation review' }], ['/admin/designations/create', { name: 'Area Manager', code: 'AREA_MGR' }]]) {
    await go(p, path); await fillForm(p, vals); await idle(p, 1500);
    const key = await p.locator('[id="form.key"]').inputValue().catch(() => '');
    console.log(path, JSON.stringify(vals), key ? 'key=' + key : '', '=>', await chk(p) || '(no check)');
}
await p.close();
const op = await open(s, 'operator', '/admin/tenants/create');
await op.locator('[id="form.name"]').fill('Markedge Technologies (internal workforce)'); await idle(op, 1500);
console.log('tenant slug', await op.locator('[id="form.slug"]').inputValue(), '=>', await chk(op));
await op.locator('[id="form.slug"]').fill('markedge-internal'); await idle(op, 1500);
console.log('tenant slug markedge-internal =>', await chk(op));
await s.browser.close();
