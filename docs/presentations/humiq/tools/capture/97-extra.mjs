// Captures the October one-off scripts made and the decks still use (recapture of 1 Dec 2026, HumIQ name):
// a duplicate tenant refused, a user's company-limited access scope, and one audit event with its integrity details.
// Read only: the duplicate tenant is never created; nothing else is saved. Run after 90-onboarding-* and 85-admin-security.
import { start, open, go, shot, finish, idle, settle, toasts } from './lib.mjs';
import './d-accounts.mjs';

const s = await start('97-extra');
const next = async (page) => { await page.locator('main').getByRole('button', { name: /^\s*Next/ }).filter({ visible: true }).last().click(); await idle(page, 1500); };

// 1. The operator starts New tenant again for Northwind Retail: the same slug and administrator e-mail are refused.
{
    const D = { deck: [4, 5, 7], workflow: 'Tenant provisioning (operator): duplicate checks', prereq: 'Northwind Retail already provisioned' };
    const op = await open(s, 'operator', '/admin/tenants/create');
    await op.setViewportSize({ width: 1440, height: 1250 });
    await op.locator('[id="form.name"]').fill('Northwind Retail Pvt Ltd');
    await idle(op, 1500);
    await op.locator('[id="form.slug"]').fill('northwind-retail');
    await idle(op, 1500);
    await next(op).catch(() => {});
    const onStep1 = await op.locator('[id="form.slug"]').filter({ visible: true }).count();
    if (!onStep1) { await next(op).catch(() => {}); await op.locator('[id="form.admin_name"]').fill('Farah Khan').catch(() => {}); await op.locator('[id="form.admin_email"]').fill('farah.khan@northwind.example').catch(() => {}); await idle(op, 1500); await next(op).catch(() => {}); }
    const errs = (await op.locator('.fi-fo-field-wrp-error-message:visible').allInnerTexts()).map((x) => x.trim());
    console.log('    duplicate checks:', errs.join(' / ') || '(none shown)');
    await op.evaluate(() => window.scrollTo(0, 0));
    await shot(s, op, 'client-onboarding/90-onb-04-duplicate-tenant-refused', { ...D, screen: 'Tenants › New tenant (validation)',
        action: 'Start New tenant again with the same slug (and the same first administrator)', expected: `The wizard does not move on: ${errs.join(' ') || 'duplicates are refused'}. Nothing is created`,
        callouts: [{ sel: '.fi-fo-field-wrp-error-message', n: 1, label: 'Refused' }] });
}

// 2. A user limited to one company: Rohit Menon (HR Executive) reaches only Northwind Retail's people and units.
{
    const D = { deck: [8, 9, 4], workflow: 'Access scope', prereq: 'User with an access scope (90-onboarding-h-access)' };
    const a = await open(s, 'nwadmin', '/admin/users');
    await a.locator('tbody tr', { hasText: 'rohit.menon@northwind.example' }).first().getByRole('link').first().click().catch(async () => a.locator('tbody tr', { hasText: 'Rohit Menon' }).first().click());
    await idle(a, 2000);
    await a.setViewportSize({ width: 1440, height: 1250 });
    for (let k = 0; k < 4 && !(await a.getByText(/^\s*Companies\s*$/).filter({ visible: true }).count()); k++) await next(a).catch(() => {});
    await shot(s, a, 'security-compliance/85-acc-06b-user-company-scope', { ...D, screen: 'Users › Edit user › Access scope', action: 'Open the user and its Access scope step',
        expected: 'Companies = Northwind Retail: the user reaches only that company’s people and units; dimensions combine with AND',
        callouts: [{ loc: a.getByText(/^\s*Companies\s*$/).first(), n: 1, label: 'Companies' }, { loc: a.locator('main button', { hasText: 'Northwind Retail' }).first(), n: 2, label: 'Northwind Retail' }] });
}

// 3. One audit event with its integrity details (who, where, before → after, chained hash).
{
    const D = { deck: [9, 10, 12, 8], workflow: 'Audit trail', prereq: 'audit.view' };
    const p = await open(s, 'superadmin', '/admin/audit-events');
    const row = p.locator('tbody tr').filter({ hasText: /Position|Transfer|Update/ }).first();
    const view = row.getByText('View', { exact: true });
    if (await view.count()) await view.first().click(); else await row.getByRole('link').last().click();
    await idle(p, 2000);
    const inModal = await p.locator('.fi-modal-window:visible').count();
    await shot(s, p, 'security-compliance/80-ins-11b-audit-integrity', { ...D, screen: 'Change history › event (integrity)', action: 'Open one event',
        expected: 'Who, when, where, the reason and the field-level before → after; each event is chained to the previous one (hash) and cannot be edited',
        ...(inModal ? { element: '.fi-modal-window:visible >> nth=-1' } : {}), callouts: [] });
}

await finish(s);
