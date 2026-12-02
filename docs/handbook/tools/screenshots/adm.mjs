import { start, open, annotate, clearCallouts, shot, record, finish, settle, BASE, VIEWPORT } from './lib.mjs';
import { readFileSync, existsSync, statSync } from 'node:fs';
// Usage: node adm.mjs --password-file=<path> [NN ...]   (no shot numbers = all)
const pwArg = process.argv.find((a) => a.startsWith('--password-file='));
const only = process.argv.slice(2).filter((a) => !a.startsWith('--password-file='));
const want = (n) => only.length === 0 || only.includes(n);
const s = await start('adm');
// The Tenant Super Admin (admin@demo.local) signs in with the seed password, not the showcase fixture password that
// lib.mjs uses. Pass a file holding that password on the disposable database with --password-file=<path> (read here,
// never printed or shown). The session is left where lib.mjs looks for it.
const SUPERADMIN_STATE = new URL('../.work/auth/adm-superadmin.json', import.meta.url).pathname;
if (!(existsSync(SUPERADMIN_STATE) && Date.now() - statSync(SUPERADMIN_STATE).mtimeMs < 5 * 3600_000)) {
  if (!pwArg) { console.log('Pass --password-file=<path> for the Tenant Super Admin (admin@demo.local).'); process.exit(1); }
  const pw = readFileSync(pwArg.slice('--password-file='.length), 'utf8').trim();
  const ctx = await s.browser.newContext({ viewport: VIEWPORT });
  const p = await ctx.newPage();
  await p.goto(`${BASE}/admin/login`);
  await p.fill('input[type=email]', 'admin@demo.local');
  await p.fill('input[type=password]', pw);
  await Promise.all([p.waitForURL(/\/admin(\/)?$/, { timeout: 120_000 }), p.click('button[type=submit]')]);
  await ctx.storageState({ path: SUPERADMIN_STATE });
  await ctx.close();
}
const log = (...a) => console.log(...a);
async function flat(page) { await page.addStyleTag({ content: '.fi-topbar, .fi-topbar-ctn{position:static!important}' }).catch(() => {}); }
async function chk(page, items, name) { const m = await annotate(page, items); if (m.length) log('MISSING', name, m); return m; }

if (want('01')) try {
  // The Admin section of the sidebar is already open on this page (clicking it would close it).
  const page = await open(s, 'admin', '/admin/admin-centre');
  await settle(page, 1000);
  await chk(page, [
    { loc: page.locator('.fi-sidebar').getByText('All modules', { exact: true }).first(), n: 1 },
    { loc: page.getByPlaceholder(/Find a setting/).first(), n: 2 },
    { loc: page.locator('.pos-adm-try-label').first().locator('..'), n: 3 },
    { loc: page.locator('.pos-adm-glance-head').first().locator('..'), n: 4, badge: 'tr' },
    { loc: page.locator('main').getByText('Organisation and positions', { exact: true }).first(), n: 5 },
    { loc: page.locator('main').getByText('Companies, departments, locations, positions and assets.', { exact: true }).first(), n: 6 },
  ], '01');
  await shot(page, 'adm-01-admin-centre');
  record(s, { name: 'adm-01-admin-centre', persona: 'admin', path: '/admin/admin-centre', caption: 'Admin Centre (Admin › All modules)' });
  await page.close();
} catch (e) { log('FAIL', e.message.split('\n')[0]); }
if (want('02')) try {
  const page = await open(s, 'admin', '/admin/configuration-finder?term=working%20hours');
  await settle(page, 1200);
  await chk(page, [
    { loc: page.locator('main input[type=search]:visible').first(), n: 1 },
    { loc: page.locator('.pos-spacebar, nav').getByText('What do you want to configure?', { exact: true }).first(), n: 2 },
    { loc: page.locator('main').getByText('All matches', { exact: true }).first(), n: 3 },
    { loc: page.locator('main a', { hasText: 'Shifts' }).first(), n: 4 },
  ], '02');
  log('02 text:', (await page.locator('main').innerText()).slice(0, 800));
  await shot(page, 'adm-02-configuration-finder', { clip: { x: 256, y: 50, width: 1184, height: 420 } });
  record(s, { name: 'adm-02-configuration-finder', persona: 'admin', path: '/admin/configuration-finder?term=working%20hours', caption: 'What do you want to configure? with the words working hours' });
  await page.close();
} catch (e) { log('FAIL', e.message.split('\n')[0]); }
if (want('03')) try {
  const page = await open(s, 'admin', '/admin/configuration-changes');
  await chk(page, [
    { loc: page.getByRole('tab', { name: /Pending approval/ }).first(), n: 1 },
    { loc: page.getByRole('tab', { name: /History/ }).first(), n: 2 },
    { loc: page.locator('th').filter({ hasText: /Risk level/i }).first(), n: 3 },
    { loc: page.locator('th').filter({ hasText: /status/i }).first(), n: 4 },
  ], '03');
  await shot(page, 'adm-03-change-centre');
  record(s, { name: 'adm-03-change-centre', persona: 'admin', path: '/admin/configuration-changes', caption: 'Change Centre' });
  await page.close();
} catch (e) { log('FAIL', e.message.split('\n')[0]); }
if (want('04')) try {
  const page = await open(s, 'admin', '/admin/configuration-packs');
  await chk(page, [
    { loc: page.getByRole('button', { name: 'Apply a pack' }).first(), n: 1 },
    { loc: page.getByRole('button', { name: 'Export blueprint' }).first(), n: 2 },
    { loc: page.getByRole('button', { name: 'Import blueprint' }).first(), n: 3 },
    { loc: page.getByText('IT Company', { exact: true }).first(), n: 4 },
  ], '04');
  await shot(page, 'adm-04-packs-blueprints');
  record(s, { name: 'adm-04-packs-blueprints', persona: 'admin', path: '/admin/configuration-packs', caption: 'Packs & Blueprints' });
  await page.close();
} catch (e) { log('FAIL', e.message.split('\n')[0]); }
if (want('05')) try {
  const page = await open(s, 'admin', '/admin/users');
  await chk(page, [
    { loc: page.getByRole('link', { name: 'New user' }).first(), n: 1 },
    { loc: page.getByPlaceholder('Search').first(), n: 2 },
    { loc: page.locator('.fi-ta-filters-trigger-action-ctn, button[title="Filter"], [aria-label="Filter"]').first(), n: 3 },
    { loc: page.locator('th').filter({ hasText: /Roles/i }).first(), n: 4 },
    { loc: page.locator('th').filter({ hasText: /Status/i }).first(), n: 5 },
    { loc: page.getByRole('link', { name: 'Edit' }).first(), n: 6 },
  ], '05');
  await shot(page, 'adm-05-users-list');
  record(s, { name: 'adm-05-users-list', persona: 'admin', path: '/admin/users', caption: 'Users list' });
  await page.close();
} catch (e) { log('FAIL', e.message.split('\n')[0]); }
if (want('06')) try {
  // The New user wizard, filled with fictional values and taken at its Review step (never created).
  const page = await open(s, 'admin', '/admin/users/create');
  await page.setViewportSize({ width: 1440, height: 1500 });
  await settle(page, 800);
  await page.getByLabel('Name').first().fill('Sana Kulkarni (example)');
  await page.getByLabel('Email address').first().fill('sana.kulkarni@example.test');
  await settle(page, 1200);
  await page.getByRole('button', { name: 'Next' }).click(); await settle(page, 1200);
  const pick = async (forId, option) => {
    const field = page.locator('.fi-fo-field').filter({ has: page.locator(`label[for="${forId}"]`) }).first();
    await field.locator('.fi-select-input-btn').first().click();
    await page.waitForTimeout(700);
    await page.getByRole('option', { name: option }).first().click();
    await page.keyboard.press('Escape');
    await settle(page, 700);
  };
  await pick('form.roles', 'HR Executive');
  await page.getByRole('button', { name: 'Next' }).click(); await settle(page, 1200);
  await pick('form.access_scope.company', 'Demo Technologies');
  await page.getByRole('button', { name: 'Next' }).click(); await settle(page, 1500);
  await page.evaluate(() => window.scrollTo(0, 0)); await settle(page, 500);
  await chk(page, [
    { loc: page.locator('.fi-sc-wizard-header').first(), n: 1 },
    { loc: page.locator('main').getByText('sana.kulkarni@example.test', { exact: true }).last(), n: 2 },
    { loc: page.locator('main').getByText('HR Executive', { exact: true }).last(), n: 3 },
    { loc: page.locator('main').getByText('Demo Technologies', { exact: true }).last(), n: 4 },
    { loc: page.getByRole('button', { name: /^Create user$/ }).last(), n: 5 },
  ], '06');
  const box = await page.locator('main').boundingBox();
  await shot(page, 'adm-06-new-user-form', { clip: { x: box.x, y: 60, width: box.width, height: 1440 } });
  record(s, { name: 'adm-06-new-user-form', persona: 'admin', path: '/admin/users/create', caption: 'New user wizard, Review step, with fictional values (not created)' });
  await page.close();
} catch (e) { log('FAIL', e.message.split('\n')[0]); }
if (want('07')) try {
  const page = await open(s, 'superadmin', '/admin/users');
  await page.getByPlaceholder('Search users').fill('HR Requester');
  await settle(page, 1500);
  const href = await page.locator('tr', { hasText: 'HR Requester' }).getByRole('link', { name: 'Edit' }).first().getAttribute('href');
  log('07 href', href);
  await page.goto(href); await settle(page, 1000);
  await page.getByRole('button', { name: 'Account' }).first().click();
  await settle(page, 800);
  log('07 text', (await page.locator('main').innerText()).slice(0, 1500));
  await chk(page, [
    { loc: page.getByRole('button', { name: 'Account' }).first(), n: 1 },
    { loc: page.getByText('Send password reset link').first(), n: 2 },
    { loc: page.getByText('Sign out everywhere').first(), n: 3 },
    { loc: page.locator('.fi-fo-field').filter({ has: page.locator('label[for="form.status"]') }).first(), n: 4 },
  ], '07');
  await shot(page, 'adm-07-edit-user-account-actions');
  record(s, { name: 'adm-07-edit-user-account-actions', persona: 'superadmin', path: href, caption: 'Editing a user, Account menu open (nothing clicked)' });
  await page.keyboard.press('Escape');
  // scroll down to show status/roles + reason
  await page.close();
} catch (e) { log('FAIL', e.message.split('\n')[0]); }
if (want('08')) try {
  // The role wizard at its Permissions step (nothing is saved).
  const page = await open(s, 'superadmin', '/admin/roles');
  await page.setViewportSize({ width: 1440, height: 1250 });
  await page.getByPlaceholder(/Search/).first().fill('HR Executive');
  await settle(page, 1500);
  const href = await page.locator('tr', { hasText: 'HR Executive' }).getByRole('link', { name: 'Edit' }).first().getAttribute('href');
  log('08 href', href);
  await page.goto(href); await settle(page, 1200);
  await page.locator('.fi-sc-wizard-header-step').filter({ hasText: 'Permissions' }).first().click();
  await settle(page, 2000);
  const search = page.getByPlaceholder(/Find a permission/).first();
  await search.fill('employee'); await settle(page, 1500);
  await chk(page, [
    { loc: page.locator('.fi-sc-wizard-header').first(), n: 1 },
    { loc: page.getByText('This role can work in:', { exact: false }).first().locator('..'), n: 2 },
    { loc: search, n: 3 },
    { loc: page.getByText('Tick all', { exact: true }).first(), n: 4 },
    { loc: page.getByText(/\d+ of \d+ allowed/).first(), n: 5 },
  ], '08');
  await shot(page, 'adm-08-role-permissions');
  record(s, { name: 'adm-08-role-permissions', persona: 'superadmin', path: href, caption: 'Editing the HR Executive role: the Permissions step (not saved)' });
  await page.close();
} catch (e) { log('FAIL', e.message.split('\n')[0]); }
if (want('09')) try {
  const page = await open(s, 'admin', '/admin/tenant-settings');
  await chk(page, [
    { loc: page.getByRole('button', { name: 'New setting' }).first(), n: 1 },
    { loc: page.getByPlaceholder(/Search/).first(), n: 2 },
    { loc: page.locator('th').filter({ hasText: /key/i }).first(), n: 3 },
    { loc: page.locator('th').filter({ hasText: /value/i }).first(), n: 4 },
    { loc: page.getByRole('button', { name: 'Edit' }).first(), n: 5 },
  ], '09');
  await shot(page, 'adm-09-settings-list');
  record(s, { name: 'adm-09-settings-list', persona: 'admin', path: '/admin/tenant-settings', caption: 'Settings list' });
  await page.close();
} catch (e) { log('FAIL', e.message.split('\n')[0]); }
if (want('10')) try {
  const page = await open(s, 'admin', '/admin/tenant-settings');
  await page.getByPlaceholder(/Search/).first().fill('probation');
  await settle(page, 1500);
  await page.locator('tr', { hasText: 'employee.probation.default_months' }).getByRole('button', { name: 'Edit' }).first().click();
  await settle(page, 1200);
  const modal = page.locator('.fi-modal-window').first();
  await modal.locator('textarea').first().fill('Example only: probation for new hires changes to 3 months from April.');
  await page.locator('h2, .fi-modal-heading').first().click().catch(() => {});
  await chk(page, [
    { loc: modal.locator('input').nth(0), n: 1 },
    { loc: modal.locator('input').nth(1), n: 2 },
    { loc: modal.locator('textarea').first(), n: 3 },
    { loc: modal.getByRole('button', { name: /Save/ }).first(), n: 4 },
  ], '10');
  log('10 modal', (await modal.innerText()).slice(0, 600));
  await shot(page, 'adm-10-setting-edit', { element: '.fi-modal-window' });
  record(s, { name: 'adm-10-setting-edit', persona: 'admin', path: '/admin/tenant-settings', caption: 'Edit setting dialog with a fictional reason (cancelled, not saved)' });
  await modal.getByRole('button', { name: 'Cancel' }).first().click().catch(() => page.keyboard.press('Escape'));
  await page.close();
} catch (e) { log('FAIL', e.message.split('\n')[0]); }
if (want('11')) try {
  // At 1440 px the Description wraps; the page is made as tall as the list so every flag shows.
  const page = await open(s, 'superadmin', '/admin/tenant-features', { width: 1440, height: 1000 });
  const h = await page.evaluate(() => document.documentElement.scrollHeight);
  await page.setViewportSize({ width: 1440, height: Math.min(Math.max(h, 1000), 2600) });
  await settle(page, 800);
  const ai = page.locator('tbody tr').filter({ hasText: 'ai.workforce_intelligence' }).first();
  log('11 ai row', (await ai.innerText().catch(() => '-')).replace(/\s+/g, ' '));
  await chk(page, [
    { loc: page.locator('th').filter({ hasText: /feature/i }).first(), n: 1 },
    { loc: page.locator('th').filter({ hasText: /enabled/i }).first(), n: 2 },
    { loc: page.getByRole('button', { name: 'Edit' }).first(), n: 3 },
    { loc: ai.locator('td').nth(1), n: 4 },
  ], '11');
  await shot(page, 'adm-11-feature-flags');
  record(s, { name: 'adm-11-feature-flags', persona: 'superadmin', path: '/admin/tenant-features', caption: 'Feature flags (Tenant Super Admin view)' });
  await page.close();
} catch (e) { log('FAIL', e.message.split('\n')[0]); }
if (want('12')) try {
  // The security policy is a wizard; its first step (Access) is shown, nothing is saved.
  const page = await open(s, 'admin', '/admin/security-policy-page');
  await flat(page);
  await chk(page, [
    { loc: page.getByLabel('IP allowlist').first(), n: 1 },
    { loc: page.getByText('Require authenticator-app MFA for every tenant login').first(), n: 2 },
    { loc: page.getByLabel('Sign out after idle minutes').first(), n: 3 },
    { loc: page.locator('.fi-sc-wizard-header').first(), n: 4 },
    { loc: page.getByRole('button', { name: 'Next' }).first(), n: 5 },
  ], '12');
  await shot(page, 'adm-12-security-policy', { element: 'main' });
  record(s, { name: 'adm-12-security-policy', persona: 'admin', path: '/admin/security-policy-page', caption: 'Security & retention policy, step 1 Access (not saved)' });
  await page.close();
} catch (e) { log('FAIL', e.message.split('\n')[0]); }

async function tabArea(page, tabName, waitText) {
  const tab = page.getByRole('tab', { name: tabName }).first();
  await tab.scrollIntoViewIfNeeded();
  await tab.click().catch(() => {});
  await settle(page, 2000);
  if (waitText) await page.locator('main').getByText(waitText).first().waitFor({ timeout: 20000 }).catch(e => log('wait', waitText, e.message));
  await tab.evaluate(el => el.scrollIntoView({ block: 'start' }));
  await page.evaluate(() => window.scrollBy(0, -110));
  await settle(page, 800);
  return tab;
}
if (want('13')) try {
  const page = await open(s, 'admin', '/admin/workflows/1/edit');
  await chk(page, [
    { loc: page.getByRole('button', { name: 'New draft' }).first(), n: 1 },
    { loc: page.getByRole('button', { name: 'Start a run' }).first(), n: 2 },
    { loc: page.getByRole('button', { name: 'Webhook signing secret' }).first(), n: 3 },
    { loc: page.getByRole('button', { name: 'More' }).first(), n: 4 },
    { loc: page.locator('.fi-fo-field').filter({ has: page.locator('label[for="form.trigger_event"]') }).first(), n: 5 },
    { loc: page.locator('.fi-fo-field').filter({ has: page.locator('label[for="form.subject_type"]') }).first(), n: 6 },
  ], '13');
  await shot(page, 'adm-13-workflow-edit');
  record(s, { name: 'adm-13-workflow-edit', persona: 'admin', path: '/admin/workflows/1/edit', caption: 'Editing the Probation confirmation workflow (not saved)' });
  // versions tab
  const tab = await tabArea(page, 'Versions & builder', 'Manager recommendation');
  const tb = await tab.boundingBox();
  await chk(page, [
    { loc: tab, n: 1 },
    { loc: page.locator('th').filter({ hasText: /flow/i }).first(), n: 2 },
    { loc: page.getByRole('button', { name: 'Check' }).first(), n: 3 },
  ], '13b');
  log('13b text', (await page.locator('main').innerText()).slice(-1500));
  const tb2 = await tab.boundingBox();
  await shot(page, 'adm-14-workflow-versions');
  record(s, { name: 'adm-14-workflow-versions', persona: 'admin', path: '/admin/workflows/1/edit', caption: 'Versions & builder tab of the Probation confirmation workflow' });
  await page.close();
} catch (e) { log('FAIL', e.message.split('\n')[0]); }
if (want('16')) try {
  // The Standard leave policy, found by name (its number differs per database).
  const list = await open(s, 'admin', '/admin/policies');
  await list.getByPlaceholder(/Search/).first().fill('Standard leave');
  await settle(list, 1500);
  const href = await list.locator('tr', { hasText: 'Standard leave' }).getByRole('link', { name: 'Edit' }).first().getAttribute('href');
  log('16 href', href);
  await list.close();
  // The list's Edit opens the policy wizard (?policy=N); the versions live on the record's own edit page.
  const policyId = (href.match(/policy=(\d+)/) ?? href.match(/policies\/(\d+)/))[1];
  const page = await open(s, 'admin', `/admin/policies/${policyId}/edit`);
  const tab = await tabArea(page, 'Versions & settings', 'Published');
  await chk(page, [
    { loc: tab, n: 1 },
    { loc: page.getByRole('tab', { name: 'Assignment rules' }).first(), n: 2 },
    { loc: page.locator('th').filter({ hasText: /effective from/i }).first(), n: 3 },
    { loc: page.getByRole('button', { name: 'Settings' }).first(), n: 4 },
  ], '16');
  log('16 text', (await page.locator('main').innerText()).slice(-1200));
  const tb = await tab.boundingBox();
  await shot(page, 'adm-17-policy-versions');
  record(s, { name: 'adm-17-policy-versions', persona: 'admin', path: '/admin/policies/1/edit', caption: 'Standard leave policy: versions' });
  await clearCallouts(page);
  await page.getByRole('button', { name: 'Settings' }).first().click();
  await settle(page, 1500);
  const modal = page.locator('.fi-modal-window').first();
  log('16b modal', (await modal.innerText()).slice(0, 1500));
  /* settings view dropped: raw JSON, not customer friendly */
  record(s, { name: 'adm-17-policy-settings', persona: 'admin', path: '/admin/policies/1/edit', caption: 'Settings of the published version (read-only view)' });
  await page.keyboard.press('Escape');
  await settle(page, 500);
  const rules = await tabArea(page, 'Assignment rules');
  log('16c rules', (await page.locator('main').innerText()).slice(-800));
  await page.close();
} catch (e) { log('FAIL', e.message.split('\n')[0]); }
if (want('19')) try {
  const page = await open(s, 'superadmin', '/admin/data-export');
  await chk(page, [
    { loc: page.getByRole('button', { name: 'Request a full export' }).first(), n: 1 },
    { loc: page.locator('main').getByText('Exports', { exact: true }).first(), n: 2 },
  ], '19');
  await shot(page, 'adm-18-data-export');
  record(s, { name: 'adm-18-data-export', persona: 'superadmin', path: '/admin/data-export', caption: 'Export your organisation\'s data' });
  await clearCallouts(page);
  await page.getByRole('button', { name: 'Request a full export' }).first().click();
  await settle(page, 1200);
  const modal = page.locator('.fi-modal-window').first();
  await modal.locator('textarea').first().fill('Example only: annual archive copy for our records.');
  await chk(page, [
    { loc: modal.locator('textarea').first(), n: 1 },
    { loc: modal.getByRole('button', { name: /Submit|Request|Confirm/ }).first(), n: 2 },
  ], '19b');
  log('19 modal', await modal.innerText());
  await shot(page, 'adm-19-data-export-request', { element: '.fi-modal-window' });
  record(s, { name: 'adm-19-data-export-request', persona: 'superadmin', path: '/admin/data-export', caption: 'Request a full export dialog with a fictional reason (cancelled)' });
  await modal.getByRole('button', { name: 'Cancel' }).first().click().catch(() => page.keyboard.press('Escape'));
  await page.close();
} catch (e) { log('FAIL', e.message.split('\n')[0]); }
if (want('21')) try {
  const page = await open(s, 'admin', '/admin/getting-started');
  await chk(page, [
    { loc: page.getByText('Where things stand', { exact: false }).first(), n: 1 },
    { loc: page.getByText(/Set-up steps/i).first(), n: 2 },
    { loc: page.getByText('Needs the', { exact: false }).first(), n: 3 },
  ], '21');
  await flat(page);
  await shot(page, 'adm-20-getting-started', { element: 'main' });
  record(s, { name: 'adm-20-getting-started', persona: 'admin', path: '/admin/getting-started', caption: 'Getting started (opened by its address; listed only for self-service tenants)' });
  await page.close();
} catch (e) { log('FAIL', e.message.split('\n')[0]); }
if (want('22')) try {
  // Issue key opens a wizard; step 2 (Scopes) is shown with two fictional scopes ticked, then cancelled. No key is issued.
  const page = await open(s, 'admin', '/admin/api-keys');
  await page.setViewportSize({ width: 1440, height: 1000 });
  await page.getByRole('button', { name: 'Issue key' }).first().click();
  await settle(page, 1200);
  const modal = page.locator('.fi-modal-window:visible').last();
  await modal.getByLabel('Name').first().fill('Recruitment system (example)');
  await modal.getByRole('button', { name: 'Next' }).click();
  await settle(page, 1200);
  await modal.getByLabel('Create pre-employees from recruitment').check().catch(e => log('scope1', e.message));
  await modal.getByLabel('Read pre-employee status').check().catch(e => log('scope2', e.message));
  await settle(page, 600);
  await modal.evaluate((m) => {
    for (let e = m; e; e = e.parentElement) { if (e.scrollTop > 0) e.scrollTop = 0; }
    m.querySelectorAll('*').forEach((e) => { if (e.scrollTop > 0) e.scrollTop = 0; });
  });
  await settle(page, 500);
  await chk(page, [
    { loc: modal.locator('.fi-sc-wizard-header').first(), n: 1 },
    { loc: modal.getByText('Select all', { exact: true }).first(), n: 2 },
    { loc: modal.getByText('Create pre-employees from recruitment', { exact: true }).first(), n: 3 },
    { loc: modal.getByText('Read sensitive employee fields', { exact: false }).first(), n: 4 },
    { loc: modal.getByRole('button', { name: 'Next' }).first(), n: 5 },
  ], '22');
  log('22 modal', (await modal.innerText()).slice(0, 400));
  await shot(page, 'adm-21-issue-api-key', { element: modal });
  record(s, { name: 'adm-21-issue-api-key', persona: 'admin', path: '/admin/api-keys', caption: 'Issue key wizard, step 2 Scopes, with fictional values (cancelled, no key issued)' });
  await modal.getByRole('button', { name: 'Cancel' }).first().click().catch(() => page.keyboard.press('Escape'));
  await page.close();
} catch (e) { log('FAIL', e.message.split('\n')[0]); }

if (want('15')) try {
  // A throw-away draft workflow is created (or reused from an interrupted run) and deleted again at the end.
  const NAME = 'Example – equipment request (documentation)';
  const page = await open(s, 'admin', '/admin/workflows');
  await page.setViewportSize({ width: 1440, height: 1100 });
  let created = null;
  const findDraft = async () => {
    await page.goto(`${BASE}/admin/workflows`); await settle(page, 1200);
    await page.getByPlaceholder(/Search/).first().fill('equipment request'); await settle(page, 1500);
    const row = page.locator('tr', { hasText: NAME });
    return (await row.count()) ? await row.getByRole('link', { name: 'Edit' }).first().getAttribute('href') : null;
  };
  try {
    created = await findDraft();
    if (!created) {
      await page.goto(`${BASE}/admin/workflows/create`); await settle(page, 1200);
      await page.getByLabel('Name').first().fill(NAME);
      await page.getByLabel('Name').first().blur();
      await settle(page, 800);
      await page.getByLabel('Runs on').first().selectOption({ label: 'Employee' }).catch(e => log('runs on', e.message));
      await settle(page, 500);
      // The create form is a wizard: walk to its Review step, then create. Saving returns to the list.
      for (let i = 0; i < 5 && !(await page.getByRole('button', { name: /^Create workflow$/ }).first().isVisible().catch(() => false)); i++) {
        await page.getByRole('button', { name: 'Next' }).first().click();
        await settle(page, 1200);
      }
      await page.getByRole('button', { name: /^Create workflow$/ }).first().click();
      await settle(page, 3000);
      created = await findDraft();
    }
    log('15 created', created);
    await page.goto(created);
    await settle(page, 1200);
    await tabArea(page, 'Versions & builder', 'Draft');
    await page.getByRole('button', { name: 'Open builder' }).first().click();
    await settle(page, 2000);
    const modal = page.locator('.fi-modal-window').first();
    log('15 modal start', (await modal.innerText()).slice(0, 800));
    await modal.getByRole('button', { name: /Add to nodes/i }).first().click();
    await settle(page, 1200);
    const items = modal.locator('.fi-fo-repeater-item');
    const n = await items.count();
    log('15 items', n);
    const node = items.nth(2);
    await node.getByLabel('Name').first().fill('Manager approval');
    await node.getByLabel('Name').first().blur();
    await settle(page, 800);
    await node.getByLabel('Type').first().selectOption({ label: 'Approval' }).catch(e => log('type', e.message));
    await settle(page, 1500);
    await node.getByLabel('Approver type').first().selectOption({ label: 'Line manager of the subject employee' }).catch(e => log('approver', e.message));
    await settle(page, 1000);
    await node.getByLabel('Task title').first().fill('Approve equipment for {{ employee.name }}').catch(e => log('title', e.message));
    await node.evaluate((e) => e.scrollIntoView({ block: 'start' }));
    await settle(page, 600);
    log('15 node text', (await node.innerText()).slice(0, 1200));
    await chk(page, [
      { loc: node.getByLabel('Type').first(), n: 1 },
      { loc: node.getByLabel('Mode').first(), n: 2 },
      { loc: node.getByLabel('Approver type').first(), n: 3 },
      { loc: node.getByLabel('SLA (hours)').first(), n: 4 },
      { loc: node.getByText('Escalation steps').first(), n: 5 },
    ], '15');
    await shot(page, 'adm-15-workflow-builder', { element: '.fi-modal-window' });
    record(s, { name: 'adm-15-workflow-builder', persona: 'admin', path: '(fictional draft workflow, deleted afterwards)', caption: 'Workflow builder: adding an Approval node (not saved)' });
    await clearCallouts(page);
    // edges part
    const edges = modal.getByText('Edges (who goes where)').first();
    await edges.evaluate((e) => e.scrollIntoView({ block: 'start' }));
    await settle(page, 500);
    await shot(page, 'adm-16-workflow-edges', { element: '.fi-modal-window' });
    await modal.getByRole('button', { name: 'Cancel' }).last().click().catch(() => page.keyboard.press('Escape'));
    await settle(page, 800);
  } catch (e) { log('15 error', e.message); }
  finally {
    if (created) {
      await page.goto(created); await settle(page, 1200);
      await page.getByRole('button', { name: 'More' }).first().click();
      await settle(page, 500);
      await page.getByRole('menuitem', { name: 'Delete' }).first().click().catch(async () => { await page.getByText('Delete', { exact: true }).first().click(); });
      await settle(page, 800);
      await page.locator('.fi-modal-window').getByRole('button', { name: 'Delete' }).first().click();
      await settle(page, 1500);
      log('15 after delete', page.url());
    }
  }
  await page.close();
} catch (e) { log('FAIL', e.message.split('\n')[0]); }

if (want('23')) try {
  // New SSO connection wizard, step 1 (Connection) with the Microsoft Entra ID preset and fictional values. Never saved;
  // the client secret is left empty.
  const page = await open(s, 'admin', '/admin/sso-connections/create');
  await page.setViewportSize({ width: 1440, height: 1150 });
  await page.getByLabel('Name').first().fill('Demo Group Entra ID (example)');
  await page.getByLabel('Slug').first().fill('demo-entra-example');
  await page.getByLabel('Provider').first().selectOption({ label: 'Microsoft Entra ID' }).catch(e => log('provider', e.message));
  await settle(page, 1500);
  await page.getByLabel('Client id').first().fill('00000000-0000-0000-0000-000000000000').catch(e => log('client id', e.message));
  await settle(page, 800);
  log('23 text', (await page.locator('main').innerText()).slice(0, 1500));
  await chk(page, [
    { loc: page.getByLabel('Provider').first(), n: 1 },
    { loc: page.getByLabel('Slug').first(), n: 2 },
    { loc: page.getByLabel('Authorization endpoint').first(), n: 3 },
    { loc: page.locator('.fi-sc-wizard-header').first(), n: 4 },
  ], '23');
  const box = await page.locator('main').boundingBox();
  await shot(page, 'adm-22-sso-connection-form', { clip: { x: box.x, y: 60, width: box.width, height: 1080 } });
  record(s, { name: 'adm-22-sso-connection-form', persona: 'admin', path: '/admin/sso-connections/create', caption: 'New SSO connection, step 1 Connection, with the Microsoft Entra ID preset and fictional values (not saved)' });
  await page.close();
} catch (e) { log('FAIL', e.message.split('\n')[0]); }
await finish(s);
