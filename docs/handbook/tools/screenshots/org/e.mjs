// CREATES example records on the disposable showcase (run once; codes are unique, so a re-run is refused):
//   node org/e.mjs scenario   -> scenario EX-GROWTH, and org-16 (the New scenario wizard, Details step)
//   node org/e.mjs plan       -> headcount plan EX-FY27 for Demo Technologies, using that scenario
import { start, open, annotate, clearCallouts, shot, record, finish, settle } from '../lib.mjs';
import { modal, pick, fill, date, openAction, next, toast } from './helpers.mjs';
const s = await start('org');
const log = (n, m) => { if (m.length) console.log('MISSING', n, m); else console.log('ok', n); };
const step = process.argv[2];

if (step === 'scenario') {
  const page = await open(s, 'admin', '/admin/workforce-scenarios');
  await page.setViewportSize({ width: 1440, height: 1100 });
  await openAction(page, 'New scenario');
  await fill(page, 'code', 'EX-GROWTH');
  await fill(page, 'name', 'Example growth scenario (handbook)');
  await fill(page, 'description', 'Illustrative scenario for the customer handbook.');
  await fill(page, 'assumptions.attrition_rate_percent', 8);
  await fill(page, 'assumptions.growth_rate_percent', 12);
  await fill(page, 'assumptions.notes', 'Example only: hiring continues at the current pace.');
  await settle(page, 500);
  const md = modal(page);
  const m = await annotate(page, [
    { sel: '[id="mountedActionSchema0.code"]', n: 1 },
    { sel: '[id="mountedActionSchema0.assumptions.attrition_rate_percent"]', n: 2 },
    { sel: '[id="mountedActionSchema0.assumptions.growth_rate_percent"]', n: 3 },
    { loc: md.getByRole('button', { name: 'Next' }), n: 4 },
  ]);
  log('org-16', m);
  await shot(page, 'org-16-new-scenario-form', { element: md });
  record(s, { name: 'org-16-new-scenario-form', persona: 'admin', path: '/admin/workforce-scenarios', caption: 'New scenario wizard, Details step (example values)' });
  await clearCallouts(page);
  await next(page);
  await md.getByRole('button', { name: 'Submit' }).click();
  console.log('TOAST', await toast(page));
  await settle(page, 800);
  console.log((await page.locator('main').innerText()).replace(/\n+/g, ' | ').slice(0, 800));
}

if (step === 'plan') {
  const page = await open(s, 'admin', '/admin/workforce-plans');
  await openAction(page, 'New plan');
  await fill(page, 'code', 'EX-FY27');
  await fill(page, 'name', 'Example FY2027-28 plan (handbook)');
  await pick(page, 'company_id', 'Demo Technologies');
  await next(page);
  await pick(page, 'workforce_scenario_id', 'Example growth scenario (handbook)');
  await pick(page, 'period_type', 'Annual');
  await date(page, 'period_start', '2027-04-01');
  await date(page, 'period_end', '2028-03-31');
  await fill(page, 'notes', 'Illustrative plan for the customer handbook.');
  await next(page);
  console.log('REVIEW', (await modal(page).innerText()).replace(/\n+/g, ' | ').slice(0, 1200));
  await modal(page).getByRole('button', { name: 'Submit' }).click();
  console.log('TOAST', await toast(page));
  await settle(page, 800);
  console.log((await page.locator('main').innerText()).replace(/\n+/g, ' | ').slice(0, 900));
}
await finish(s);
