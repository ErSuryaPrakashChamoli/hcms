// Pay chapter screenshots (payroll, compliance, compensation). Read-only: forms and wizards are opened, filled with
// fictional values and cancelled; no seeded record is calculated, validated, approved, finalised or changed.
// Usage: node pay.mjs [shot-number ...]   (no arguments = every shot kept in the chapter)
import { start, open, annotate, clearCallouts, shot, record, finish, settle } from './lib.mjs';
import { setData } from './time-helpers.mjs';
const only = process.argv.slice(2);
const want = (n) => only.length === 0 || only.includes(n);
const s = await start('pay');
const log = (...a) => console.log(...a);
const problems = [];
const check = (name, missing) => { if (missing.length) { problems.push(`${name}: ${missing.join(', ')}`); log('MISSING in', name, missing); } };
const fail = (name, e) => { problems.push(`${name}: ${e.message.split('\n')[0]}`); log('FAIL', name, e.message.split('\n')[0]); };
const modal = (page) => page.locator('.fi-modal-window:visible').last();
const modalText = async (page) => (await modal(page).innerText().catch(() => '')).replace(/\n+/g, ' | ').slice(0, 1500);
const closeModal = async (page) => {
  const cancel = modal(page).getByRole('button', { name: 'Cancel', exact: true }).last();
  if (await cancel.isVisible().catch(() => false)) await cancel.click(); else await page.keyboard.press('Escape');
  await page.waitForTimeout(600);
};
const scrollToTop = async (page, locator, offset = 110) => {
  const y = await locator.evaluate((e) => e.getBoundingClientRect().top + window.scrollY);
  await page.evaluate(([y, o]) => window.scrollTo(0, y - o), [y, offset]);
  await settle(page, 500);
};

// 01 Payroll overview (the payroll control room).
if (want('01')) try {
  const page = await open(s, 'payroll', '/admin/payroll-control-room');
  const main = page.locator('main');
  // 1 is the banner at the top: payroll cannot be finalised while the statutory rules in force are unverified.
  const m = await annotate(page, [
    { loc: main.getByText('Payroll cannot be finalised yet', { exact: false }).first().locator('xpath=ancestor::*[contains(@class,"pos-step-banner")][1]'), n: 1 },
    { loc: main.getByRole('button', { name: 'Run payroll' }).or(main.getByRole('link', { name: 'Run payroll' })).first(), n: 2 },
    { loc: main.getByRole('button', { name: 'Pay cycle' }).or(main.getByRole('link', { name: 'Pay cycle' })).first(), n: 3 },
    { loc: main.locator('.fi-header, header').getByRole('link', { name: 'Compliance control room' }).or(main.getByRole('button', { name: 'Compliance control room' })).first(), n: 4 },
    { loc: main.locator('.pos-step-stats').first(), n: 5 },
    { loc: main.locator('.fi-section').filter({ hasText: 'Payroll for' }).first(), n: 6 },
    { loc: main.locator('.fi-section').filter({ hasText: 'Before you run payroll' }).first().locator('.fi-section-header').first(), n: 7 },
  ]);
  check('01', m);
  await shot(page, 'pay-01-payroll-control-room');
  record(s, { name: 'pay-01-payroll-control-room', persona: 'payroll', path: '/admin/payroll-control-room', caption: 'Payroll overview (payroll control room)' });
  await page.close();
} catch (e) { fail('01', e); }

// 03 A calculated run: header actions and the run cockpit.
if (want('03')) try {
  const page = await open(s, 'payroll', '/admin/payroll-runs/1');
  const main = page.locator('main');
  await main.getByText('Run cockpit', { exact: false }).first().waitFor({ timeout: 60_000 });
  await settle(page, 1000);
  const cockpit = main.locator('.fi-section').filter({ hasText: 'Where this payroll month stands' }).first();
  const m = await annotate(page, [
    { loc: main.getByRole('button', { name: 'Recalculate', exact: true }).first(), n: 1 },
    { loc: main.getByRole('button', { name: 'Recalculate in background' }).first(), n: 2 },
    { loc: main.getByRole('button', { name: 'Validate' }).first(), n: 3 },
    { loc: main.getByRole('button', { name: 'More' }).first(), n: 4 },
    { loc: cockpit.locator('.fi-section-header').first(), n: 5 },
    { loc: cockpit.getByText('Verify', { exact: true }).first(), n: 6 },
  ]);
  check('03', m);
  await shot(page, 'pay-03-payroll-run');
  record(s, { name: 'pay-03-payroll-run', persona: 'payroll', path: '/admin/payroll-runs/1', caption: 'A calculated payroll run with its run cockpit' });
  await page.close();
} catch (e) { fail('03', e); }

// 04 + 05 The employees table of the run at the usual width: the table scrolls sideways and its pinned row actions show
// as icons (their names in tooltips); and one Breakdown.
if (want('04')) try {
  const page = await open(s, 'payroll', '/admin/payroll-runs/1', { width: 1440, height: 1000 });
  for (let i = 0; i < 5; i++) { await page.mouse.wheel(0, 1200); await page.waitForTimeout(1200); }
  const table = page.locator('.fi-ta').filter({ hasText: 'Paid days' }).first();
  await table.waitFor({ timeout: 60_000 });
  await scrollToTop(page, table, 120);
  const items = () => [
    { loc: table.locator('.fi-badge', { hasText: 'exception' }).first(), n: 1 },
    { loc: table.locator('td').filter({ hasText: 'Attendance not processed' }).first(), n: 2 },
    { loc: table.getByRole('button', { name: 'Breakdown' }).first(), n: 3 },
    { loc: table.getByRole('button', { name: 'Mark as checked' }).first(), n: 4 },
  ];
  check('04', await annotate(page, items()));
  await shot(page, 'pay-04-run-employees');
  record(s, { name: 'pay-04-run-employees', persona: 'payroll', path: '/admin/payroll-runs/1', caption: 'Employees table of a run with blocking issues' });
  await clearCallouts(page);
  await table.getByRole('button', { name: 'Breakdown' }).nth(3).click();
  await page.waitForSelector('.fi-modal-window', { state: 'visible' });
  await settle(page, 1000);
  log('05 modal:', await modalText(page));
  await page.setViewportSize({ width: 1440, height: 900 });
  await settle(page, 800);
  await shot(page, 'pay-05-entry-breakdown');
  record(s, { name: 'pay-05-entry-breakdown', persona: 'payroll', path: '/admin/payroll-runs/1', caption: 'Breakdown of one employee result' });
  await closeModal(page);
  await page.close();
} catch (e) { fail('04', e); }

// 06 Payroll Auditor.
if (want('06')) try {
  const page = await open(s, 'payroll', '/admin/payroll-auditor');
  const m = await annotate(page, [
    { loc: page.getByRole('button', { name: 'Choose run' }).first(), n: 1 },
    { loc: page.locator('.pos-audit-run, .pos-audit-summary').first(), n: 2 },
    { loc: page.locator('.pos-audit-counts').first(), n: 3, badge: 'tr' },
    { loc: page.locator('.pos-audit-sev').first(), n: 4, badge: 'tr' },
  ]);
  check('06', m);
  await shot(page, 'pay-06-payroll-auditor');
  record(s, { name: 'pay-06-payroll-auditor', persona: 'payroll', path: '/admin/payroll-auditor', caption: 'Payroll Auditor findings' });
  await page.close();
} catch (e) { fail('06', e); }

// 07 New salary component wizard, step 1, with a formula (not saved).
if (want('07')) try {
  const page = await open(s, 'payroll', '/admin/salary-components/create');
  await page.getByLabel('Name').first().fill('Night shift allowance (example)');
  await page.getByLabel('Code').first().fill('NIGHT_EX');
  const type = page.locator('select').filter({ has: page.locator('option', { hasText: 'Employer contribution' }) }).first();
  await type.selectOption({ label: 'Earning' });
  const cls = page.locator('select').filter({ has: page.locator('option', { hasText: 'House rent allowance' }) }).first();
  await cls.selectOption({ label: 'Allowance' });
  const calc = page.locator('select').filter({ has: page.locator('option', { hasText: 'Formula' }) }).first();
  await calc.selectOption({ label: 'Formula' });
  await settle(page, 800);
  await page.getByLabel('Formula').first().fill('basic * 0.05');
  await settle(page, 400);
  await page.evaluate(() => window.scrollTo(0, 0));
  await settle(page, 300);
  const m = await annotate(page, [
    { loc: page.getByLabel('Code').first(), n: 1 },
    { loc: calc, n: 2 },
    { loc: page.getByLabel('Formula').first(), n: 3 },
    { loc: page.locator('main').getByText('Properties', { exact: true }).first(), n: 4 },
    { loc: page.locator('main').getByText('Formula guide', { exact: false }).first(), n: 5, badge: 'tr' },
  ]);
  check('07', m);
  await shot(page, 'pay-07-salary-component-form');
  record(s, { name: 'pay-07-salary-component-form', persona: 'payroll', path: '/admin/salary-components/create', caption: 'New salary component wizard with a formula (not saved)' });
  await page.close();
} catch (e) { fail('07', e); }

// 08 Salary structure: the Versions table.
if (want('08')) try {
  const page = await open(s, 'admin', '/admin/salary-structures/1/edit');
  const versions = page.locator('.fi-ta').filter({ hasText: 'Components' }).last();
  await scrollToTop(page, page.locator('main [role=tablist]').last(), 140);
  const m = await annotate(page, [
    { loc: versions.getByRole('link', { name: 'Change components' }).or(versions.getByRole('button', { name: 'Change components' })).first(), n: 1 },
    { loc: versions.locator('.fi-badge', { hasText: 'Active' }).first(), n: 2 },
    { loc: versions.getByRole('button', { name: 'Components', exact: true }).or(versions.getByRole('link', { name: 'Components', exact: true })).first(), n: 3 },
    { loc: versions.getByRole('button', { name: 'Preview' }).or(versions.getByRole('link', { name: 'Preview' })).first(), n: 4 },
  ]);
  check('08', m);
  await shot(page, 'pay-08-salary-structure-versions');
  record(s, { name: 'pay-08-salary-structure-versions', persona: 'admin', path: '/admin/salary-structures/1/edit', caption: 'Versions of the Standard salary structure' });
  await page.close();
} catch (e) { fail('08', e); }

// 09 New payroll adjustment wizard, step 2 (Adjustment), filled with fictional values and cancelled.
if (want('09')) try {
  const page = await open(s, 'payroll', '/admin/payroll-adjustments');
  await page.locator('main').getByRole('button', { name: 'New payroll adjustment' }).first().click();
  await page.waitForSelector('.fi-modal-window', { state: 'visible' });
  await settle(page, 1000);
  const md = modal(page);
  await setData(page, 'employee_id', 4);
  const period = md.locator('select').filter({ has: page.locator('option', { hasText: 'Nov 2026' }) }).first();
  await period.selectOption({ label: 'Demo Technologies · Nov 2026' });
  await settle(page, 600);
  await md.getByRole('button', { name: 'Next' }).click();
  await settle(page, 1200);
  const type = md.locator('select').filter({ has: page.locator('option', { hasText: 'Additional earning' }) }).first();
  await type.selectOption({ label: 'Additional earning' });
  await settle(page, 800);
  await md.getByLabel('Name').first().fill('Referral bonus (example)');
  await md.getByLabel('Amount').first().fill('5000');
  await md.getByLabel('Note').first().fill('Fictional example for the handbook');
  await settle(page, 500);
  log('09 modal:', await modalText(page));
  const m = await annotate(page, [
    { loc: md.locator('.fi-sc-wizard-header, ol').first(), n: 1 },
    { loc: type, n: 2 },
    { loc: md.getByLabel('Amount').first(), n: 3 },
  ]);
  check('09', m);
  const mb = await md.boundingBox();
  const nb = await md.getByRole('button', { name: 'Next' }).boundingBox();
  await shot(page, 'pay-09-adjustment-form', { clip: { x: mb.x, y: mb.y, width: mb.width, height: Math.min(mb.height, nb.y + nb.height + 28 - mb.y) } });
  record(s, { name: 'pay-09-adjustment-form', persona: 'payroll', path: '/admin/payroll-adjustments', caption: 'New payroll adjustment wizard, Adjustment step (cancelled)' });
  await clearCallouts(page);
  await closeModal(page);
  await page.close();
} catch (e) { fail('09', e); }

// 10 Declare investments (employee), first step with the old regime chosen; nothing is saved.
if (want('10')) try {
  const page = await open(s, 'employee', '/admin/declare-investments');
  await page.setViewportSize({ width: 1440, height: 1150 });
  await settle(page, 800);
  const main = page.locator('main');
  await main.getByText('Old regime', { exact: true }).first().click();
  await settle(page, 800);
  const m = await annotate(page, [
    { loc: main.getByLabel('Financial year').first(), n: 1 },
    { loc: main.locator('.fi-sc-wizard-header, ol').first(), n: 2 },
    { loc: main.getByText('Which tax regime do you choose?', { exact: false }).first(), n: 3 },
    { loc: main.getByRole('button', { name: 'Save and finish later' }).first(), n: 4, badge: 'tr' },
    { loc: main.getByRole('button', { name: 'Next' }).first(), n: 5 },
  ]);
  check('10', m);
  await shot(page, 'pay-10-tax-declaration-form');
  record(s, { name: 'pay-10-tax-declaration-form', persona: 'employee', path: '/admin/declare-investments', caption: 'Declare investments, Start step, old regime chosen (not saved)' });
  await page.close();
} catch (e) { fail('10', e); }

// 11 My day: latest payslip and the tax declaration reminder.
if (want('11')) try {
  const page = await open(s, 'employee', '/admin/my-day');
  const m = await annotate(page, [
    { loc: page.getByText('Latest payslip', { exact: false }).first().locator('xpath=ancestor::*[contains(@class,"pos-") or contains(@class,"fi-section")][1]'), n: 1 },
    { loc: page.getByText('Tax declaration', { exact: true }).first().locator('xpath=ancestor::*[self::li or self::a or self::div][1]'), n: 2 },
  ]);
  check('11', m);
  await shot(page, 'pay-11-my-day-pay', { fullPage: true });
  record(s, { name: 'pay-11-my-day-pay', persona: 'employee', path: '/admin/my-day', caption: 'My Day: latest payslip and tax declaration reminder' });
  await page.close();
} catch (e) { fail('11', e); }

// 12 + 13 Compliance control room.
if (want('12')) try {
  const page = await open(s, 'admin', '/admin/compliance-control-room');
  const main = page.locator('main');
  const m = await annotate(page, [
    { loc: main.locator('.pos-step-group').nth(0), n: 1 },
    { loc: main.locator('.pos-step-group').nth(1), n: 2 },
    { loc: main.locator('.fi-section').filter({ hasText: 'Rules this tenant needs' }).first().locator('.fi-section-header').first(), n: 3 },
  ]);
  check('12', m);
  await shot(page, 'pay-12-compliance-control-room');
  record(s, { name: 'pay-12-compliance-control-room', persona: 'admin', path: '/admin/compliance-control-room', caption: 'Compliance control room' });
  await clearCallouts(page);
  const sec = main.locator('.fi-section').filter({ hasText: 'Rules this tenant needs' }).first();
  await scrollToTop(page, sec, 175);
  const m2 = await annotate(page, [
    { loc: sec, n: 1 },
    { loc: main.locator('.fi-section').filter({ hasText: 'Missing registrations' }).last(), n: 2 },
  ]);
  check('12b', m2);
  await shot(page, 'pay-13-rules-tenant-needs');
  record(s, { name: 'pay-13-rules-tenant-needs', persona: 'admin', path: '/admin/compliance-control-room', caption: 'Rules this tenant needs and establishment status' });
  await page.close();
} catch (e) { fail('12', e); }

// 14 + 15 Compliance rules by law, and one rule version opened.
if (want('14')) try {
  const page = await open(s, 'payroll', '/admin/compliance-rules', { width: 1920, height: 1000 });
  const main = page.locator('main');
  const row = main.locator('tr').filter({ hasText: 'Version 2 · EPFO' }).first();
  const m = await annotate(page, [
    { loc: main.getByText('Central laws', { exact: false }).first().locator('xpath=..'), n: 1 },
    { loc: main.locator('th').filter({ hasText: /^\s*Today\s*$/i }).first(), n: 2 },
    { loc: main.locator('th').filter({ hasText: /^\s*Verification\s*$/i }).first(), n: 3 },
    { loc: row.getByRole('button', { name: 'Open' }).or(row.getByRole('link', { name: 'Open' })).first(), n: 4 },
  ]);
  check('14', m);
  await shot(page, 'pay-14-compliance-rules');
  record(s, { name: 'pay-14-compliance-rules', persona: 'payroll', path: '/admin/compliance-rules', caption: 'Compliance rules by law, with each version and its verification' });
  await clearCallouts(page);
  await page.setViewportSize({ width: 1440, height: 900 });
  await settle(page, 800);
  await row.getByRole('button', { name: 'Open' }).or(row.getByRole('link', { name: 'Open' })).first().click();
  await page.waitForSelector('.fi-modal-window', { state: 'visible' });
  await settle(page, 1200);
  for (let i = 0; i < 3; i++) { // the sheet opens scrolled to its middle; show it from the top
    await page.evaluate(() => document.querySelectorAll('.fi-modal, .fi-modal *').forEach((e) => { if (e.scrollTop) e.scrollTop = 0; }));
    await page.waitForTimeout(700);
  }
  log('15 modal:', (await modalText(page)).slice(0, 800));
  await shot(page, 'pay-15-rule-evidence');
  record(s, { name: 'pay-15-rule-evidence', persona: 'payroll', path: '/admin/compliance-rules', caption: 'One rule version opened: figures, source and verification' });
  await closeModal(page);
  await page.close();
} catch (e) { fail('14', e); }

// 16 Statutory registrations.
if (want('16')) try {
  const page = await open(s, 'admin', '/admin/statutory-registrations', { width: 1440, height: 1000 });
  // At 1440 px the table scrolls sideways: scroll it to its last columns (Verification) and point at the Verify icon, so
  // its tooltip shows the action's name.
  await page.locator('main .fi-ta-content-ctn').first().evaluate((e) => { e.scrollLeft = e.scrollWidth; });
  await settle(page, 600);
  await page.getByRole('button', { name: 'Verify' }).first().hover();
  await page.waitForTimeout(900);
  const m = await annotate(page, [
    { loc: page.getByRole('button', { name: 'New registration' }).first(), n: 1 },
    { loc: page.locator('td .fi-badge', { hasText: 'unverified' }).first(), n: 2 },
    { loc: page.getByRole('button', { name: 'Verify' }).first(), n: 3 },
  ]);
  check('16', m);
  const tb = await page.locator('main .fi-ta').first().boundingBox();
  await shot(page, 'pay-16-statutory-registrations', { clip: { x: Math.max(0, tb.x - 24), y: 0, width: tb.width + 48, height: tb.y + tb.height + 24 } });
  record(s, { name: 'pay-16-statutory-registrations', persona: 'admin', path: '/admin/statutory-registrations', caption: 'Statutory registrations' });
  await page.close();
} catch (e) { fail('16', e); }

// 17 Generate ECR wizard (cancelled).
if (want('17')) try {
  const page = await open(s, 'admin', '/admin/compliance/epf-returns');
  await page.getByRole('button', { name: 'Generate ECR' }).first().click();
  await page.waitForSelector('.fi-modal-window', { state: 'visible' });
  await settle(page, 800);
  const md = modal(page);
  const sel = (text) => md.locator('select').filter({ has: page.locator('option', { hasText: text }) }).first();
  await sel('Demo Technologies').selectOption({ label: 'Demo Technologies — principal establishment' });
  await sel('2026').selectOption({ label: '2026' });
  await sel('November').selectOption({ label: 'November' });
  await sel('Regular').selectOption({ label: 'Regular' });
  await settle(page, 600);
  log('17 modal:', await modalText(page));
  await shot(page, 'pay-17-generate-ecr', { element: md });
  record(s, { name: 'pay-17-generate-ecr', persona: 'admin', path: '/admin/compliance/epf-returns', caption: 'Generate ECR wizard (cancelled)' });
  await closeModal(page);
  await page.close();
} catch (e) { fail('17', e); }

// 18 + 19 Employee 360 > Rewards (current salary) and the Revise salary wizard (cancelled).
if (want('18')) try {
  const page = await open(s, 'hr', '/admin/employees/4');
  const rewards = page.locator('.pos-360-nav a[href="#rewards"]').first();
  await rewards.click();
  await settle(page, 3000);
  const main = page.locator('main');
  await main.getByRole('button', { name: 'Revise salary' }).first().waitFor({ timeout: 60_000 });
  await scrollToTop(page, main.getByText('Current salary', { exact: false }).first(), 150);
  const m = await annotate(page, [
    { loc: rewards, n: 1 },
    { loc: main.getByRole('button', { name: 'Revise salary' }).first(), n: 2 },
    { loc: main.getByRole('button', { name: 'Edit salary in force' }).first(), n: 3 },
    { loc: main.getByRole('button', { name: 'Print breakup' }).or(main.getByRole('link', { name: 'Print breakup' })).first(), n: 4 },
    { loc: main.getByText('Salary history', { exact: true }).first(), n: 5 },
  ]);
  check('18', m);
  await shot(page, 'pay-18-employee-compensation-tab');
  record(s, { name: 'pay-18-employee-compensation-tab', persona: 'hr', path: '/admin/employees/4 (Rewards)', caption: 'Rewards on an employee record: the salary in force' });
  await clearCallouts(page);
  await page.setViewportSize({ width: 1440, height: 1500 });
  await main.getByRole('button', { name: 'Revise salary' }).first().click();
  await page.waitForSelector('.fi-modal-window', { state: 'visible' });
  await settle(page, 1500);
  const md = modal(page);
  await md.getByRole('button', { name: 'Next' }).click();
  await settle(page, 1500);
  await md.locator('select').filter({ has: page.locator('option', { hasText: 'Annual increment' }) }).first().selectOption({ label: 'Annual increment' });
  await settle(page, 600);
  await md.getByLabel('Hike on CTC (%)').first().fill('10');
  await md.getByLabel('Reason (shown with the change)').first().fill('Annual increment for 2027 (fictional example)');
  await md.getByLabel('Reason (shown with the change)').first().blur();
  await settle(page, 1500);
  log('19 modal:', await modalText(page));
  await shot(page, 'pay-19-propose-compensation-change', { element: md });
  record(s, { name: 'pay-19-propose-compensation-change', persona: 'hr', path: '/admin/employees/4 (Rewards › Revise salary)', caption: 'Revise salary wizard, Salary details step (cancelled)' });
  await closeModal(page);
  await page.close();
} catch (e) { fail('18', e); }

// 20 Compensation changes list.
if (want('20')) try {
  const page = await open(s, 'admin', '/admin/compensation-changes', { width: 1440, height: 1000 });
  const m = await annotate(page, [
    { loc: page.locator('th', { hasText: 'Status' }).first(), n: 1 },
    { loc: page.locator('th', { hasText: 'Proposed CTC' }).first(), n: 2 },
    { loc: page.locator('th', { hasText: 'Proposed by' }).first(), n: 3 },
    { loc: page.locator('main').getByRole('button', { name: 'Views' }).first(), n: 4 },
  ]);
  check('20', m);
  await shot(page, 'pay-20-compensation-changes');
  record(s, { name: 'pay-20-compensation-changes', persona: 'admin', path: '/admin/compensation-changes', caption: 'Compensation changes list' });
  await page.close();
} catch (e) { fail('20', e); }

// 21 My compensation (employee).
if (want('21')) try {
  const page = await open(s, 'employee', '/admin/my-compensation');
  const m = await annotate(page, [
    { loc: page.locator('.fi-section').filter({ hasText: 'In force today' }).first(), n: 1 },
    { loc: page.locator('.fi-section').filter({ hasText: 'History and scheduled changes' }).first(), n: 2 },
  ]);
  check('21', m);
  await shot(page, 'pay-21-my-compensation');
  record(s, { name: 'pay-21-my-compensation', persona: 'employee', path: '/admin/my-compensation', caption: 'My compensation (employee view)' });
  await page.close();
} catch (e) { fail('21', e); }

log('PROBLEMS', JSON.stringify(problems, null, 1));
await finish(s);
