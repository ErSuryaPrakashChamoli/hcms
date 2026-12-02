// org-09 the All in Setup menu (People Setup group) and org-10 the New designation wizard at its Links step.
// Read-only: the wizard is filled with example values and left without creating anything.
import { start, open, annotate, clearCallouts, shot, record, finish, settle } from '../lib.mjs';
import { pick } from './helpers.mjs';
const s = await start('org');
const log = (n, m) => { if (m.length) console.log('MISSING', n, m); else console.log('ok', n); };

// org-09 All in Setup, People Setup group
let page = await open(s, 'admin', '/admin/designations');
await page.locator('main .pos-spacebar-more').click();
await settle(page, 800);
const menu = page.locator('#pos-area-all');
console.log('MENU:', (await menu.innerText()).replace(/\n+/g, ' | '));
const group = menu.getByText('People Setup', { exact: false }).first();
await group.scrollIntoViewIfNeeded();
const groupBox = group.locator('xpath=..');
let m = await annotate(page, [{ loc: groupBox, n: 1 }]);
log('org-09', m);
await shot(page, 'org-09-all-in-setup-people-setup');
record(s, { name: 'org-09-all-in-setup-people-setup', persona: 'admin', path: '/admin/designations', caption: 'All in Setup menu with the People Setup group' });
await page.close();

// org-10 New designation wizard: Details filled, then the Links step
page = await open(s, 'admin', '/admin/designations/create');
await page.setViewportSize({ width: 1440, height: 1000 });
await page.fill('[id="form.name"]', 'Data Engineer (example)');
await page.fill('[id="form.code"]', 'DE-EX');
await settle(page, 600);
const main = page.locator('main');
await main.getByRole('button', { name: 'Next' }).click();
await settle(page, 1200);
await pick(page, 'level_id', 'L3', 'form').catch((e) => console.log('level', e.message.split('\n')[0]));
await pick(page, 'grade_id', 'G3', 'form').catch((e) => console.log('grade', e.message.split('\n')[0]));
await pick(page, 'job_family_id', 'Engineering', 'form').catch((e) => console.log('family', e.message.split('\n')[0]));
await page.keyboard.press('Escape').catch(() => {});
await settle(page, 600);
console.log('DESIG FORM:', (await main.innerText()).replace(/\n+/g, ' | ').slice(0, 1600));
m = await annotate(page, [
  { loc: main.locator('.fi-sc-wizard-header, .fi-fo-wizard-header').first(), n: 1 },
  { loc: page.locator('[id="form.level_id"]'), n: 2 },
  { loc: page.locator('[id="form.grade_id"]'), n: 3 },
  { loc: page.locator('[id="form.job_family_id"]'), n: 4 },
  { loc: main.locator('.fi-fo-field', { hasText: 'Usual department' }).first(), n: 5 },
  { loc: main.locator('.fi-fo-field', { hasText: 'Employment types' }).first(), n: 6 },
]);
log('org-10', m);
await shot(page, 'org-10-new-designation-form');
record(s, { name: 'org-10-new-designation-form', persona: 'admin', path: '/admin/designations/create', caption: 'New designation wizard, Links step (example values, not saved)' });
await page.close();
await finish(s);
