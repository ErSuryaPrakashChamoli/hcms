// Deck 4 stage 1: the platform operator provisions a new customer tenant (fictional "Northwind Retail Pvt Ltd").
// EXECUTED on the disposable training database. Re-runnable: if the tenant exists, creation is skipped.
import { start, open, go, shot, finish, idle, settle, toasts, closeToasts, dump } from './lib.mjs';

const s = await start('90-onboarding-a-provision');
const D = { deck: [4, 5], workflow: 'Tenant provisioning (operator)', prereq: 'Platform operator account with MFA' };

const op = await open(s, 'operator', '/admin');
await shot(s, op, 'client-onboarding/90-onb-01-platform-home', { ...D, screen: 'Platform home (operator)',
    action: 'The operator signs in (password + authenticator code) and lands on the Platform home',
    expected: 'Tenants and Platform health; operators work outside any tenant until they choose one',
    callouts: [{ loc: op.getByText('Manage tenants'), n: 1, label: 'Manage tenants' }, { loc: op.getByText('Open readiness'), n: 2, label: 'Open readiness' }] });

await go(op, '/admin/tenants');
await shot(s, op, 'client-onboarding/90-onb-02-tenants-list', { ...D, screen: 'Admin › Platform › Tenants',
    action: 'Open Admin › Platform › Tenants', expected: 'Every tenant with slug, status, country, users; New tenant; row actions Enter, Suspend, Edit',
    callouts: [{ loc: op.getByRole('link', { name: 'New tenant' }), n: 1, label: 'New tenant' }, { loc: op.getByRole('button', { name: 'Enter' }), n: 2, label: 'Enter (work in tenant)' }, { loc: op.getByRole('button', { name: 'Suspend' }), n: 3, label: 'Suspend' }] });

const exists = await op.locator('tr', { hasText: 'Northwind' }).count();
await go(op, '/admin/tenants/create');
await op.setViewportSize({ width: 1440, height: 1400 });
// A 4-step wizard: the tenant (tier, data region, name, slug, status) → locale defaults → the first administrator → Review.
const next = async () => { await op.locator('main').getByRole('button', { name: /^\s*Next/ }).filter({ visible: true }).last().click(); await idle(op, 1500); };
if (!exists) {
    await op.locator('[id="form.name"]').fill('Northwind Retail Pvt Ltd');
    await idle(op, 1500);
    await op.evaluate(() => window.scrollTo(0, 0));
    await shot(s, op, 'client-onboarding/90-onb-03-new-tenant-form', { ...D, screen: 'Tenants › New tenant › 1 Tenant',
        action: 'Tier, data region, name (the slug is suggested from it) and status; locale defaults and the first administrator follow',
        expected: 'Four steps; nothing is created until Create tenant on the Review step',
        callouts: [{ loc: op.locator('[id="form.tier"]'), n: 1, label: 'Tier' }, { loc: op.locator('[id="form.region"]'), n: 2, label: 'Data region' },
            { loc: op.locator('[id="form.name"]'), n: 3, label: 'Name' }, { loc: op.locator('[id="form.slug"]'), n: 4, label: 'Slug' }] });
    await next();   // 2 Locale defaults
    await next();   // 3 First administrator
    await op.locator('[id="form.admin_name"]').fill('Farah Khan');
    await op.locator('[id="form.admin_email"]').fill('farah.khan@northwind.example');
    await idle(op, 800);
    await shot(s, op, 'client-onboarding/90-onb-03b-first-administrator', { ...D, screen: 'Tenants › New tenant › 3 First administrator',
        action: 'Name and work e-mail of the customer’s first administrator', expected: 'Provisioned as Tenant Super Admin and invited by e-mail; the operator never sets a password',
        callouts: [{ loc: op.locator('[id="form.admin_name"]'), n: 1, label: 'Name' }, { loc: op.locator('[id="form.admin_email"]'), n: 2, label: 'Work e-mail' }] });
    await next();   // 4 Review
    await op.locator('[id="form.audit_reason"]').fill('New customer contract NW-2026-01: implementation kick-off (training example)');
    await idle(op, 800);
    await shot(s, op, 'client-onboarding/90-onb-03c-new-tenant-review', { ...D, screen: 'Tenants › New tenant › 4 Review',
        action: 'Check every detail and give a reason for change', expected: 'Create tenant provisions the organisation and invites its first administrator',
        callouts: [{ loc: op.locator('[id="form.audit_reason"]'), n: 1, label: 'Reason for change' }, { loc: op.getByRole('button', { name: 'Create tenant', exact: true }), n: 2, label: 'Create tenant' }] });
    await op.getByRole('button', { name: 'Create tenant', exact: true }).click();
    await idle(op, 4000);
    console.log('    after create:', op.url(), (await toasts(op)).join(' / '));
} else console.log('    Northwind exists: creation skipped');
await op.setViewportSize({ width: 1440, height: 900 });

await go(op, '/admin/tenants');
await shot(s, op, 'client-onboarding/90-onb-05-tenants-with-northwind', { ...D, screen: 'Admin › Platform › Tenants',
    action: 'Back to the Tenants list', expected: 'Northwind Retail is listed as Active with 1 user (the invited administrator) and a Send invitation action',
    callouts: [{ loc: op.locator('tr', { hasText: 'Northwind' }), n: 1, label: 'New tenant' }, { loc: op.locator('tr', { hasText: 'Northwind' }).getByRole('button', { name: 'Send invitation' }), n: 2, label: 'Send invitation' }] });

await op.locator('tr', { hasText: 'Northwind' }).getByRole('link', { name: 'Edit' }).click();
await idle(op, 1500);
await op.setViewportSize({ width: 1440, height: 1200 });
await shot(s, op, 'client-onboarding/90-onb-06-tenant-edit', { ...D, screen: 'Tenants › Edit tenant',
    action: 'Open the tenant record', expected: 'Operator-only settings: tier, data region, status, trial metadata, locale defaults',
    callouts: [{ loc: op.locator('[id="form.status"]'), n: 1, label: 'Status (read-only here)' }, { loc: op.getByText('Use Suspend or Reactivate'), n: 2, label: 'Lifecycle via Suspend / Reactivate' }, { loc: op.locator('[id="form.tier"]'), n: 3, label: 'Tier' }] });

await finish(s);
