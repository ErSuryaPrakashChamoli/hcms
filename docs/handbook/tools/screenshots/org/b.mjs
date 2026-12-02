// org-05 Companies list (Organisation › Structure) and org-06 the New company wizard at its Locale step.
// Read-only: the wizard is filled with example values and left without creating anything.
import { start, open, annotate, clearCallouts, shot, record, finish, settle } from '../lib.mjs';
import { pick } from './helpers.mjs';
const s = await start('org');
const log = (n, m) => { if (m.length) console.log('MISSING', n, m); else console.log('ok', n); };

// org-05 companies list with the area bar
let page = await open(s, 'admin', '/admin/companies');
let m = await annotate(page, [
  { sel: 'main .pos-spacebar-scroll', n: 1 },
  { sel: 'main .pos-spacebar-more', n: 2 },
  { sel: 'main a:has-text("New company"):visible, main button:has-text("New company"):visible', n: 3 },
  { sel: 'main .fi-ta-search-field', n: 4 },
  { sel: 'main .fi-ta-filters-trigger-action-ctn, main button[title="Filter"]', n: 5, badge: 'tr' },
  { sel: 'main .fi-ta-row .fi-ta-actions', n: 6 },
]);
log('org-05', m);
await shot(page, 'org-05-companies-list');
record(s, { name: 'org-05-companies-list', persona: 'admin', path: '/admin/companies', caption: 'Companies list with the Structure area bar' });
await page.close();

// org-06 New company wizard: Identity filled, then the Locale step (Country, State and City required)
page = await open(s, 'admin', '/admin/companies/create');
await page.setViewportSize({ width: 1440, height: 1000 });
await page.fill('[id="form.name"]', 'Example Labs');
await page.fill('[id="form.code"]', 'EX-LABS');
await page.fill('[id="form.legal_name"]', 'Example Labs Private Limited');
await page.selectOption('[id="form.status"]', { label: 'Active' });
await settle(page, 600);
const main = page.locator('main');
for (let i = 0; i < 2; i++) { await main.getByRole('button', { name: 'Next' }).click(); await settle(page, 1200); }
await pick(page, 'state_code', 'Karnataka', 'form');
await page.fill('[id="form.city"]', 'Bengaluru');
await page.locator('[id="form.city"]').blur();
await settle(page, 800);
console.log('LOCALE:', (await main.innerText()).replace(/\n+/g, ' | ').slice(0, 1400));
m = await annotate(page, [
  { loc: main.locator('.fi-sc-wizard-header, .fi-fo-wizard-header').first(), n: 1 },
  { loc: page.locator('[id="form.country_code"]'), n: 2 },
  { loc: page.locator('[id="form.state_code"]'), n: 3 },
  { loc: page.locator('[id="form.city"]'), n: 4 },
  { loc: page.locator('[id="form.timezone"]'), n: 5 },
  { loc: page.locator('[id="form.currency"]'), n: 6 },
]);
log('org-06', m);
await shot(page, 'org-06-new-company-form');
record(s, { name: 'org-06-new-company-form', persona: 'admin', path: '/admin/companies/create', caption: 'New company wizard, Locale step (example values, not saved)' });
await page.close();
await finish(s);
