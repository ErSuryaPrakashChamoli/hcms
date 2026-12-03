// org-01 … org-04: Org map (reporting lines, departments) and the Organisation Designer. Read-only: the Add unit
// dialog is filled with example values and cancelled.
import { start, open, annotate, clearCallouts, shot, record, finish, settle } from '../lib.mjs';
import { modal } from './helpers.mjs';
const s = await start('org');
const log = (n, m) => { if (m.length) console.log('MISSING', n, m); else console.log('ok', n); };

// org-01 Org map, reporting lines, as the CEO
let page = await open(s, 'executive', '/admin/organisation-map');
let m = await annotate(page, [
  { sel: 'main .pos-segmented', n: 1 },
  { sel: 'main .pos-search', n: 2 },
  { sel: 'main button.pos-chip', n: 3 },
  { sel: 'main button:has-text("Expand all")', n: 4 },
  { sel: 'main [aria-label="Zoom"]', n: 5 },
]);
log('org-01', m);
await shot(page, 'org-01-org-map-reporting-lines');
record(s, { name: 'org-01-org-map-reporting-lines', persona: 'executive', path: '/admin/organisation-map', caption: 'Org map, reporting lines view' });
await page.close();

// org-02 Org map, departments view (administrator: open positions shown)
page = await open(s, 'admin', '/admin/organisation-map?mode=departments');
await settle(page, 1000);
await shot(page, 'org-02-org-map-departments');
record(s, { name: 'org-02-org-map-departments', persona: 'admin', path: '/admin/organisation-map?mode=departments', caption: 'Org map, departments view' });
await page.close();

// org-03 Organisation Designer, tree view
page = await open(s, 'admin', '/admin/organisation-designer');
const eng = page.locator('main .pos-node', { has: page.locator('.pos-name', { hasText: /^Engineering$/ }) }).first();
await eng.hover();
await page.waitForTimeout(400);
m = await annotate(page, [
  { sel: 'main button:has-text("Add root unit")', n: 1 },
  { sel: 'main input[type=search]', n: 2 },
  { sel: 'main button:has-text("Tree")', n: 3 },
  { loc: eng.locator('.pos-actions'), n: 4 },
]);
log('org-03', m);
await shot(page, 'org-03-organisation-designer-tree');
record(s, { name: 'org-03-organisation-designer-tree', persona: 'admin', path: '/admin/organisation-designer', caption: 'Organisation Designer tree view' });
await clearCallouts(page);

// org-04 Add unit beneath Engineering (a two-step wizard): Details filled with example values, then cancelled
await eng.hover();
await eng.locator('.pos-actions button').first().click();
await page.waitForSelector('.fi-modal-window', { state: 'visible', timeout: 15000 });
await settle(page, 800);
const md = modal(page);
console.log('MODAL TEXT:', (await md.innerText()).replace(/\n+/g, ' | '));
const typeSel = md.locator('select').first();
if (await typeSel.count()) await typeSel.selectOption({ label: 'Team' });
await settle(page, 600);
await md.locator('input[type=text]').first().fill('Data Platform (example)');
await md.locator('input[type=text]').first().blur();
await settle(page, 900);
m = await annotate(page, [
  { loc: md.locator('select').first(), n: 1 },
  { loc: md.locator('.fi-fo-radio').first().or(md.getByRole('radiogroup').first()), n: 2 },
  { loc: md.locator('input[type=text]').nth(0), n: 3 },
  { loc: md.locator('input[type=text]').nth(1), n: 4 },
  { loc: md.getByRole('button', { name: 'Next' }), n: 5 },
]);
log('org-04', m);
await shot(page, 'org-04-designer-add-unit', { element: md });
record(s, { name: 'org-04-designer-add-unit', persona: 'admin', path: '/admin/organisation-designer', caption: 'Add unit dialog (filled, then cancelled)' });
await clearCallouts(page);
await md.getByRole('button', { name: 'Cancel' }).click();
await page.close();
await finish(s);
