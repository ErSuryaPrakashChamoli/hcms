// org-07 Legal entities list and org-08 the New establishment dialog (opened, filled, cancelled), as the Tenant Super
// Admin (admin@demo.local), the only showcase user with these screens. That user does not use the fixture password:
// pass a file holding its password on the disposable database with --password-file=<path> (never printed, never
// shown). Without it, a session signed in during the last six hours (.work/auth/org-superadmin.json) is reused.
import { start, open, annotate, clearCallouts, shot, record, finish, settle, BASE, PERSONAS, VIEWPORT } from '../lib.mjs';
import { readFileSync } from 'node:fs';
import { modal, pick } from './helpers.mjs';
const log = (n, m) => { if (m.length) console.log('MISSING', n, m); else console.log('ok', n); };
const s = await start('org');

const pwArg = process.argv.find((a) => a.startsWith('--password-file='));
if (pwArg) {
  const ctx = await s.browser.newContext({ viewport: VIEWPORT });
  const p = await ctx.newPage();
  await p.goto(`${BASE}/admin/login`);
  await p.fill('input[type=email]', PERSONAS.superadmin);
  await p.fill('input[type=password]', readFileSync(pwArg.split('=')[1], 'utf8').trim());
  await Promise.all([p.waitForURL(/\/admin(\/)?$/, { timeout: 120_000 }), p.click('button[type=submit]')]);
  await ctx.storageState({ path: new URL('../../.work/auth/org-superadmin.json', import.meta.url).pathname });
  await ctx.close();
}

// org-07 Legal entities
let page = await open(s, 'superadmin', '/admin/legal-entities');
let m = await annotate(page, [
  { sel: 'main a:has-text("New legal entity"):visible, main button:has-text("New legal entity"):visible', n: 1 },
  { sel: 'main th:has-text("Establishments")', n: 2 },
  { sel: 'main th:has-text("Primary")', n: 3 },
  { sel: 'main button:has-text("Submit for verification")', n: 4 },
]);
log('org-07', m);
await shot(page, 'org-07-legal-entities-list');
record(s, { name: 'org-07-legal-entities-list', persona: 'superadmin', path: '/admin/legal-entities', caption: 'Legal entities list' });
await page.close();

// org-08 New establishment, a five-step wizard: Establishment filled with example values, then the Address step
// (State decides the state rules). Cancelled, nothing is created.
page = await open(s, 'superadmin', '/admin/establishments');
await page.setViewportSize({ width: 1440, height: 1100 });
await page.locator('main').getByRole('button', { name: 'New establishment' }).first().click();
await page.locator('.fi-modal-window:visible').first().waitFor({ state: 'visible', timeout: 30_000 });
await settle(page, 1200);
const md = modal(page);
await pick(page, 'legal_entity_id', 'Demo Technologies Pvt Ltd');
await md.locator('[id="mountedActionSchema0.code"]').fill('EX-MUM');
await md.locator('[id="mountedActionSchema0.name"]').fill('Mumbai branch (example)');
await pick(page, 'establishment_type', 'Branch');
for (let i = 0; i < 2; i++) { await md.getByRole('button', { name: 'Next' }).click(); await settle(page, 1200); }
console.log('ADDRESS FIELDS', await md.evaluate((r) => [...r.querySelectorAll('input, select, textarea, button')].filter((e) => e.offsetParent && e.id).map((e) => e.id + ':' + (e.type || e.tagName)).join(', ')));
await pick(page, 'state', 'Maharashtra').catch((e) => console.log('state', e.message.split('\n')[0]));
await md.locator('textarea:visible').first().fill('Example business park, Andheri East').catch(() => {});
await settle(page, 600);
m = await annotate(page, [
  { loc: md.locator('.fi-sc-wizard-header, .fi-fo-wizard-header').first(), n: 1 },
  { loc: md.locator('.fi-fo-field', { hasText: 'Country' }).first(), n: 2 },
  { loc: md.locator('.fi-fo-field', { hasText: 'Selects the state rules' }).first(), n: 3 },
  { loc: md.getByRole('button', { name: 'Next' }), n: 4 },
]);
log('org-08', m);
const mb = await md.boundingBox(), nb = await md.getByRole('button', { name: 'Next' }).boundingBox();
await shot(page, 'org-08-new-establishment-form', { clip: { x: mb.x, y: Math.max(0, mb.y), width: mb.width, height: nb.y + nb.height + 28 - Math.max(0, mb.y) } });
record(s, { name: 'org-08-new-establishment-form', persona: 'superadmin', path: '/admin/establishments', caption: 'New establishment wizard, Address step (example values, cancelled)' });
await clearCallouts(page);
await md.getByRole('button', { name: 'Cancel' }).click().catch(() => page.keyboard.press('Escape'));
await page.close();
await finish(s);
