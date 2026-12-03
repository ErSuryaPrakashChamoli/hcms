// Filters (step 3) and Visualization & order (step 6) of the report builder: do their field lists hold the dataset's fields?
import { start, open, idle, dump } from '../../capture/lib.mjs';
const s = await start('probe-fx');
const adm = await open(s, 'admin', '/admin/reports/create');
await adm.setViewportSize({ width: 1440, height: 1100 });
const next = async () => { await adm.locator('main').getByRole('button', { name: /^\s*Next/ }).filter({ visible: true }).last().click(); await idle(adm, 1500); };
await adm.locator('[id="form.name"]').fill('Probe (not saved)'); await next();
await adm.locator('[id="form.dataset"]').click(); await idle(adm, 800);
await adm.locator('.fi-select-input-option:visible, [role=option]:visible').filter({ hasText: /^\s*Leave requests/ }).first().click(); await idle(adm, 2000);
for (const f of ['Department', 'Leave type', 'Days', 'Status']) await adm.locator('main').getByLabel(f, { exact: true }).check({ force: true }).catch(() => {});
await next();   // 03 Filters
const add = adm.getByRole('button', { name: /Add to filters|Add filter|Add to/ }).filter({ visible: true }).first();
if (process.env.ADDF && await add.count()) { await add.click(); await idle(adm, 1500); }
const sels = await adm.locator('main select').filter({ visible: true }).evaluateAll((els) => els.map((e) => `${e.id}: ${[...e.options].length} options (${[...e.options].slice(1, 6).map((o) => o.text.trim()).join(', ')} …)`));
console.log('FILTERS', sels.join('\n  '));
await next(); await adm.locator('[id="form.definition.group_by"]').selectOption({ label: 'Department' }); await idle(adm, 1200); await next(); await next();   // 04, 05, 06
 const errs = await adm.locator('.fi-fo-field-wrp-error-message:visible').allInnerTexts(); console.log('ERRS', errs.join(' / '));
const sels6 = await adm.locator('main select').filter({ visible: true }).evaluateAll((els) => els.map((e) => `${e.id}: ${[...e.options].length} options (${[...e.options].slice(1, 6).map((o) => o.text.trim()).join(', ')} …)`));
console.log('STEP6', (await adm.getByText(/STEP \d OF 7/).first().innerText().catch(()=>'?')), '\n  ' + sels6.join('\n  '));
await s.browser.close();
