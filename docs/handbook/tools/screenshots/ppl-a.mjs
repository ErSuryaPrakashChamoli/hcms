// People chapter (modules/02), part A, read-only: directory, register, hire wizard (filled, not saved), Employee 360.
// Writes the handbook's final names: ppl-01 … ppl-07. Usage: node ppl-a.mjs [01,02,…]
import { start, open, annotate, clearCallouts, shot, record, finish, settle } from './lib.mjs';
const s = await start('ppl');
const only = process.argv[2] ? process.argv[2].split(',') : null;
const want = (n) => !only || only.includes(n);
async function step(name, fn) { if (!want(name)) return; try { await fn(); console.log('OK', name); } catch (e) { console.log('FAIL', name, e.message.split('\n')[0]); } }
const rec = (name, persona, path, caption) => record(s, { name, persona, path, caption });
const view = async (p, label) => { await p.locator('.pos-360-nav').getByText(label, { exact: true }).first().click(); await settle(p, 2500); };

await step('01', async () => {
  const p = await open(s, 'hr', '/admin/people');
  const m = await annotate(p, [
    { loc: p.locator('.pos-search').first(), n: 1 },
    { loc: p.locator('select[aria-label=Department]'), n: 2 },
    { loc: p.locator('select[aria-label="Group by"]'), n: 3 },
    { loc: p.locator('.pos-segmented'), n: 4 },
    { loc: p.getByRole('link', { name: 'Employee register' }), n: 5 },
    { loc: p.locator('table.pos-table thead th', { hasText: 'Status' }), n: 6 },
  ]);
  if (m.length) console.log('MISSING', m);
  await shot(p, 'ppl-01-directory-list');
  rec('ppl-01-directory-list', 'hr', '/admin/people', 'People directory, table view, as HR');
  await p.close();
});

await step('02', async () => {
  const p = await open(s, 'manager', '/admin/people');
  await p.locator('.pos-person-card').nth(2).click();
  await p.waitForTimeout(1800);
  const m = await annotate(p, [
    { loc: p.getByRole('link', { name: 'Open profile' }), n: 1 },
    { loc: p.locator('[role=dialog] a', { hasText: 'Message' }).first(), n: 2 },
    { loc: p.getByRole('link', { name: 'Org map' }).last(), n: 3 },
    { loc: p.getByRole('button', { name: 'Pin' }), n: 4 },
  ]);
  if (m.length) console.log('MISSING', m);
  await shot(p, 'ppl-02-directory-peek');
  rec('ppl-02-directory-peek', 'manager', '/admin/people', 'Directory cards with a person preview open, as a manager');
  await p.close();
});

await step('03', async () => {
  const p = await open(s, 'hr', '/admin/employees');
  await p.setViewportSize({ width: 1920, height: 900 }); // wide enough for every column, Status and Joining date included
  await settle(p, 1000);
  const m = await annotate(p, [
    { loc: p.locator('.pos-spacebar'), n: 1 },
    { loc: p.locator('main').getByRole('button', { name: 'Hire employee' }).or(p.locator('main').getByRole('link', { name: 'Hire employee' })).locator('visible=true').first(), n: 2 },
    { loc: p.locator('.fi-ta-search-field input, input[type=search]').first(), n: 3 },
    { loc: p.locator('main .fi-ta-filters-trigger-action-ctn, main button[title=Filter], main button[aria-label=Filter]').first(), n: 4, badge: 'tr' },
    { loc: p.locator('th', { hasText: 'Status' }).first(), n: 5 },
    { loc: p.locator('main .fi-ta-row .fi-ta-actions').first(), n: 6 },
  ]);
  if (m.length) console.log('MISSING', m);
  console.log('TOOLBAR', (await p.locator('main .fi-ta-header-toolbar').first().innerText().catch(() => '')).replace(/\n+/g, ' | '));
  await shot(p, 'ppl-03-employees-register');
  rec('ppl-03-employees-register', 'hr', '/admin/employees', 'Employees register with Hire employee, search and filters');
  await p.close();
});

await step('04', async () => {
  const p = await open(s, 'hr', '/admin/employees/create');
  await p.getByLabel('First name').fill('Docs');
  await p.getByLabel('Last name').fill('Example');
  await p.getByLabel('Personal email').fill('docs.example@example.test');
  await p.locator('main h1').first().click().catch(() => {});
  await p.evaluate(() => window.scrollTo(0, 0));
  await p.waitForTimeout(800);
  const main = p.locator('main');
  const m = await annotate(p, [
    { loc: main.locator('.fi-sc-wizard-header, .fi-fo-wizard-header').first(), n: 1 },
    { loc: main.locator('.fi-fo-field', { hasText: 'Existing person (re-use instead of creating a new one)' }).first(), n: 2 },
    { loc: p.getByLabel('First name'), n: 3 },
  ]);
  if (m.length) console.log('MISSING', m);
  await shot(p, 'ppl-04-hire-wizard');
  rec('ppl-04-hire-wizard', 'hr', '/admin/employees/create', 'Hire employee wizard, step 1 (Person), with fictional values; not saved');
  await p.close();
});

await step('05', async () => {
  const p = await open(s, 'hr', '/admin/employees/3');
  const m = await annotate(p, [
    { loc: p.locator('.pos-360-identity'), n: 1 },
    { loc: p.locator('.pos-360-actions').getByRole('button', { name: 'Summarise' }), n: 2 },
    { loc: p.locator('.pos-360-actions .fi-ac').first(), n: 3 },
    { loc: p.locator('.pos-360-nav'), n: 4 },
    { loc: p.locator('.pos-360-next'), n: 5 },
    { loc: p.locator('.pos-360-viewer'), n: 6 },
  ]);
  if (m.length) console.log('MISSING', m);
  await shot(p, 'ppl-05-employee-360-hr');
  rec('ppl-05-employee-360-hr', 'hr', '/admin/employees/3', 'Employee 360 (Rahul Sharma) as HR: header, actions, views, Now');
  await p.close();
});

await step('06', async () => {
  const p = await open(s, 'hr', '/admin/employees/3');
  await view(p, 'Journey');
  await p.evaluate(() => window.scrollTo(0, 0));
  await settle(p, 600);
  await shot(p, 'ppl-06-360-journey');
  rec('ppl-06-360-journey', 'hr', '/admin/employees/3#journey', 'Journey view: lifecycle stages and what happened in the current stage');
  await p.close();
});

// The old Records view (record tabs and Timeline) is gone; every detail now lives in the Profile view, by area.
await step('07', async () => {
  const p = await open(s, 'hr', '/admin/employees/3');
  await p.setViewportSize({ width: 1440, height: 1000 });
  await view(p, 'Profile');
  await p.evaluate(() => window.scrollTo(0, 0));
  await settle(p, 800);
  const main = p.locator('main');
  const m = await annotate(p, [
    { loc: main.getByText('key details are not recorded yet', { exact: false }).first().locator('xpath=ancestor::*[2]'), n: 1 },
    { loc: main.locator('.pos-browse-head', { hasText: 'Contact & addresses' }).first(), n: 2 },
    { loc: main.getByRole('button', { name: 'Edit personal details' }).or(main.getByRole('link', { name: 'Edit personal details' })).first(), n: 3 },
    { loc: main.getByText('Not recorded', { exact: true }).first(), n: 4 },
  ]);
  if (m.length) console.log('MISSING', m);
  await shot(p, 'ppl-07-360-records-timeline');
  rec('ppl-07-360-records-timeline', 'hr', '/admin/employees/3#profile', 'Profile view: every detail of the person by area, with an Edit button per area');
  await p.close();
});
await finish(s);
