// Workforce screens, read-only (run after e.mjs and f.mjs created EX-FY27 and EX-DATA-01):
// org-11 Workforce overview (executive), org-12 Positions, org-13 New position wizard (filled, cancelled),
// org-14 the position record, org-15 its Lifecycle menu, org-17 the plan's Actions menu, org-18 its Forecast.
import { start, open, annotate, clearCallouts, shot, record, finish, settle } from '../lib.mjs';
import { modal, openAction, fill, pick } from './helpers.mjs';
const s = await start('org');
const log = (n, m) => { if (m.length) console.log('MISSING', n, m); else console.log('ok', n); };
async function modalClip(page, name) {
  const b = await modal(page).boundingBox();
  const y = Math.max(0, b.y), h = Math.min(page.viewportSize().height, b.y + b.height) - y;
  await shot(page, name, { clip: { x: b.x, y, width: b.width, height: h } });
}

// org-11 Workforce overview as an executive
let page = await open(s, 'executive', '/admin/workforce-dashboard');
console.log('EXEC DASH', (await page.locator('main').innerText()).replace(/\n+/g, ' | ').slice(0, 900));
await shot(page, 'org-11-workforce-dashboard');
record(s, { name: 'org-11-workforce-dashboard', persona: 'executive', path: '/admin/workforce-dashboard', caption: 'Workforce overview (executive)' });
await page.close();

// org-12 Positions list
page = await open(s, 'admin', '/admin/positions');
let m = await annotate(page, [
  { sel: 'main button:has-text("New position"):visible', n: 1 },
  { sel: 'main th:has-text("Seats")', n: 2 },
  { sel: 'main th:has-text("Occupied")', n: 3 },
  { sel: 'main th:has-text("Status")', n: 4 },
  { sel: 'main .fi-ta-row a:has-text("View"), main .fi-ta-row button:has-text("View")', n: 5 },
]);
log('org-12', m);
await shot(page, 'org-12-positions-list');
record(s, { name: 'org-12-positions-list', persona: 'admin', path: '/admin/positions', caption: 'Positions list with one example draft position' });
await clearCallouts(page);

// org-13 New position wizard, Details step (example values, cancelled)
await openAction(page, 'New position');
await fill(page, 'code', 'EX-DATA-02');
await pick(page, 'designation_id', 'Software Engineer').catch((e) => console.log('designation', e.message.split('\n')[0]));
await settle(page, 600);
const md = modal(page);
m = await annotate(page, [
  { loc: md.locator('.fi-sc-wizard-header, .fi-fo-wizard-header').first(), n: 1 },
  { sel: '[id="mountedActionSchema0.code"]', n: 2 },
  { sel: '[id="mountedActionSchema0.effective_from"]', n: 3 },
  { sel: '[id="mountedActionSchema0.designation_id"]', n: 4 },
  { loc: md.getByRole('button', { name: 'Next' }), n: 5 },
]);
log('org-13', m);
await modalClip(page, 'org-13-new-position-form');
record(s, { name: 'org-13-new-position-form', persona: 'admin', path: '/admin/positions', caption: 'New position wizard, Details step (example values, cancelled)' });
await clearCallouts(page);
await md.getByRole('button', { name: 'Cancel' }).click();
await page.close();

// org-14 the position record, org-15 its Lifecycle menu
page = await open(s, 'admin', '/admin/positions');
await page.locator('main .fi-ta-row', { hasText: 'EX-DATA-01' }).first().getByText('View').click();
await page.waitForURL(/\/admin\/positions\/\d+/);
await settle(page, 1200);
console.log('POSITION', page.url(), (await page.locator('main').innerText()).replace(/\n+/g, ' | ').slice(0, 1200));
m = await annotate(page, [
  { sel: 'main button:has-text("Lifecycle")', n: 1 },
  { sel: 'main button:has-text("Edit draft"), main a:has-text("Edit draft")', n: 2 },
  { loc: page.getByText('Occupancy today', { exact: true }).first(), n: 3 },
  { loc: page.getByText('Establishment', { exact: true }).first(), n: 4 },
]);
log('org-14', m);
await shot(page, 'org-14-position-detail');
record(s, { name: 'org-14-position-detail', persona: 'admin', path: '/admin/positions/{id}', caption: 'An example draft position' });
await clearCallouts(page);
await page.locator('main button:has-text("Lifecycle")').first().click();
await settle(page, 600);
const dd = page.locator('.fi-dropdown-panel:visible').last();
console.log('LIFECYCLE MENU', (await dd.innerText()).replace(/\n+/g, ' | '));
const db = await dd.boundingBox();
const lb = await page.locator('main button:has-text("Lifecycle")').first().boundingBox();
m = await annotate(page, [{ loc: dd, n: 1 }]);
const x = Math.max(0, Math.min(db.x, lb.x) - 380);
await shot(page, 'org-15-position-lifecycle-menu', { clip: { x, y: Math.max(0, lb.y - 40), width: Math.min(1440 - x, Math.max(db.x + db.width, lb.x + lb.width) + 30 - x), height: db.y + db.height + 40 - Math.max(0, lb.y - 40) } });
record(s, { name: 'org-15-position-lifecycle-menu', persona: 'admin', path: '/admin/positions/{id}', caption: 'Lifecycle menu of a draft position' });
await page.keyboard.press('Escape');
await page.close();

// org-17 the plan's Actions menu (wider window, so every column of the plan list shows)
page = await open(s, 'admin', '/admin/workforce-plans');
await page.setViewportSize({ width: 1600, height: 900 });
await settle(page, 800);
const row = page.locator('main .fi-ta-row').first();
await row.locator('button[aria-label=Actions]').click();
await settle(page, 600);
const panel = page.locator('.fi-dropdown-panel:visible').last();
console.log('PLAN MENU', (await panel.innerText()).replace(/\n+/g, ' | '));
m = await annotate(page, [
  { loc: panel, n: 1 },
  { loc: row.getByRole('button', { name: 'Forecast' }), n: 2 },
  { loc: row.getByRole('button', { name: 'Lines' }), n: 3 },
]);
log('org-17', m);
await shot(page, 'org-17-plan-actions-menu');
record(s, { name: 'org-17-plan-actions-menu', persona: 'admin', path: '/admin/workforce-plans', caption: 'Headcount plans with the Actions menu of a draft plan' });
await page.close();

// org-18 the plan's Forecast
page = await open(s, 'admin', '/admin/workforce-plans');
await page.locator('main .fi-ta-row button:has-text("Forecast")').first().click();
await page.locator('.fi-modal-window:visible').first().waitFor({ state: 'visible' });
await settle(page, 900);
console.log('FORECAST', (await modal(page).innerText()).replace(/\n+/g, ' | ').slice(0, 1500));
await modal(page).evaluate((e) => e.scrollIntoView({ block: 'start' }));
m = await annotate(page, [{ loc: modal(page).getByText('Attrition', { exact: true }), n: 1 }, { loc: modal(page).getByText('2027-07', { exact: true }), n: 2 }]);
log('org-18', m);
await modalClip(page, 'org-18-plan-forecast');
record(s, { name: 'org-18-plan-forecast', persona: 'admin', path: '/admin/workforce-plans', caption: 'Forecast of the example plan' });
await page.keyboard.press('Escape');
await page.close();
await finish(s);
