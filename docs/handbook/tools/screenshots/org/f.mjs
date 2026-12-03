// CREATES example records on the disposable showcase (run once, after e.mjs):
//   node org/f.mjs line       -> a New position line (2 seats from July 2027) on plan EX-FY27
//   node org/f.mjs position   -> position EX-DATA-01 "Data Engineer (example)", 2 seats in Engineering (stays a draft)
import { start, open, finish, settle } from '../lib.mjs';
import { modal, pick, fill, date, next, toast } from './helpers.mjs';
const s = await start('org');
const step = process.argv[2];
const fields = async (page) => (await modal(page).evaluate((r) => [...r.querySelectorAll('input, select, textarea, button[id]')].filter((e) => e.offsetParent && e.id && !e.id.includes('wizard-step')).map((e) => e.id.replace('mountedActionSchema0.', '') + ':' + (e.type || e.tagName)).join(', ')));
const tryStep = async (label, fn) => { try { await fn(); } catch (e) { console.log('skip', label, e.message.split('\n')[0]); } };

if (step === 'line') {
  const page = await open(s, 'admin', '/admin/workforce-plans');
  const row = page.locator('main .fi-ta-row').first();
  await row.locator('button[aria-label=Actions]').click();
  await settle(page, 600);
  const panel = page.locator('.fi-dropdown-panel:visible').last();
  await panel.getByText('Add line', { exact: true }).click();
  await page.locator('.fi-modal-window:visible').first().waitFor({ state: 'visible' });
  await settle(page, 900);
  await pick(page, 'movement_type', 'New position');
  await tryStep('unit', () => pick(page, 'organisation_node_id', 'Engineering'));
  await tryStep('location', () => pick(page, 'location_id', 'Bangalore'));
  await tryStep('designation', () => pick(page, 'designation_id', 'Software Engineer'));
  await tryStep('family', () => pick(page, 'job_family_id', 'Engineering'));
  await next(page);
  console.log('LINE STEP 2 FIELDS', await fields(page));
  await tryStep('headcount', () => fill(page, 'headcount', 2));
  await tryStep('fte', () => fill(page, 'fte', 2));
  await tryStep('effective', () => date(page, 'effective_date', '2027-07-01'));
  await tryStep('notes', () => fill(page, 'notes', 'Two engineers for the data platform (example).'));
  await next(page);
  console.log('LINE REVIEW', (await modal(page).innerText()).replace(/\n+/g, ' | ').slice(0, 1400));
  await modal(page).getByRole('button', { name: 'Submit' }).click();
  console.log('TOAST', await toast(page));
  await settle(page, 800);
  console.log((await page.locator('main').innerText()).replace(/\n+/g, ' | ').slice(0, 700));
}

if (step === 'position') {
  const page = await open(s, 'admin', '/admin/positions');
  await page.locator('main').getByRole('button', { name: 'New position', exact: true }).first().click();
  await page.locator('.fi-modal-window:visible').first().waitFor({ state: 'visible' });
  await settle(page, 900);
  await fill(page, 'code', 'EX-DATA-01');
  await fill(page, 'title', 'Data Engineer (example)');
  await tryStep('designation', () => pick(page, 'designation_id', 'Software Engineer'));
  await tryStep('family', () => pick(page, 'job_family_id', 'Engineering'));
  await next(page);
  await tryStep('company', () => pick(page, 'company_id', 'Demo Technologies'));
  await tryStep('unit', () => pick(page, 'organisation_node_id', 'Engineering'));
  await tryStep('location', () => pick(page, 'location_id', 'Bangalore'));
  await tryStep('employment', () => pick(page, 'employment_type_id', 'Full-time'));
  await next(page);
  await tryStep('worker', () => pick(page, 'worker_type', 'Employee'));
  await tryStep('grade', () => pick(page, 'grade_id', 'G3'));
  await tryStep('occupancy', () => pick(page, 'occupancy_mode', 'Multiple occupants'));
  await next(page);
  console.log('POSITION STEP 4 FIELDS', await fields(page));
  await tryStep('seats', () => fill(page, 'headcount', 2));
  await tryStep('hours', () => fill(page, 'standard_hours', 40));
  await tryStep('reason', () => fill(page, 'reason', 'Example position for the customer handbook.'));
  await next(page);
  console.log('POSITION REVIEW', (await modal(page).innerText()).replace(/\n+/g, ' | ').slice(0, 1800));
  await modal(page).getByRole('button', { name: 'Submit' }).click();
  console.log('TOAST', await toast(page));
  await settle(page, 800);
  console.log((await page.locator('main').innerText()).replace(/\n+/g, ' | ').slice(0, 700));
}
await finish(s);
