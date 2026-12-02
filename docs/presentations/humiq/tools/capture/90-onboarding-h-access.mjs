// Deck 4 stage 7: roles, a second user with a role and an access scope, and that user's activation.
// EXECUTED on the disposable training database (Northwind Retail). Re-runnable.
import { start, open, context, go, shot, finish, idle, settle, toasts, closeToasts, dump, BASE } from './lib.mjs';
import { accountPassword, activated, markActivated } from './d-accounts.mjs';
import { latestLink, messages } from './d-mail.mjs';
import { chooseSearchable } from './d-ui.mjs';

const s = await start('90-onboarding-h-access');
const D = { deck: [4, 8], workflow: 'Roles, users and access scope', prereq: 'Signed in as the tenant administrator (user.manage, role.view)' };
const pg = await open(s, 'nwadmin', '/admin/roles');
const hide = (e) => { e.url = e.url.replace(/invitation\/[A-Za-z0-9]+/, 'invitation/[token]'); return e; };

await shot(s, pg, 'client-onboarding/90-onb-54-roles', { ...D, screen: 'Admin › Setup › Roles', action: 'Open Roles', expected: '14 system roles provisioned with the tenant (Account Owner … Tenant Super Admin), each with its permission count and users; New role',
    callouts: [{ loc: pg.locator('tr', { hasText: 'HR Executive' }), n: 1, label: 'System role' }, { loc: pg.getByRole('link', { name: 'New role' }), n: 2, label: 'New role' }] });
await pg.locator('tr', { hasText: 'HR Executive' }).getByRole('link', { name: 'Edit' }).click();
await idle(pg, 2000);
await shot(s, pg, 'client-onboarding/90-onb-55-role-permissions', { ...D, screen: 'Roles › HR Executive (edit)', action: 'Open a role to see its permissions', expected: 'Permission keys grouped by module; only a Tenant Super Admin edits role permissions',
    callouts: [] });

await go(pg, '/admin/users');
if (!await pg.locator('main').getByText('rohit.menon@northwind.example').count()) {
    await go(pg, '/admin/users/create');
    await pg.setViewportSize({ width: 1440, height: 1250 });
    await pg.locator('[id="form.name"]').fill('Rohit Menon');
    await pg.locator('[id="form.email"]').fill('rohit.menon@northwind.example');
    // Account → Roles → Access scope → Review.
    const next = async () => { await pg.locator('main').getByRole('button', { name: /^\s*Next/ }).filter({ visible: true }).last().click(); await idle(pg, 1500); };
    await next();
    await chooseSearchable(pg, pg.locator('main'), 0, 'HR Executive', 'HR Exec');
    await pg.keyboard.press('Escape');
    await idle(pg, 500);
    await next();
    // Access scope: limit the user to the Northwind Retail company.
    const companies = pg.locator('main label', { hasText: /^\s*Companies\s*$/ }).locator('xpath=ancestor::div[.//button][1]');
    await companies.locator('button').first().click();
    await idle(pg, 500);
    await pg.keyboard.type('Northwind', { delay: 30 });
    await idle(pg, 1200);
    await pg.locator('[role=option]:visible, .fi-select-input-option:visible').filter({ hasText: 'Northwind Retail' }).first().click();
    await pg.keyboard.press('Escape');
    await idle(pg, 800);
    await shot(s, pg, 'client-onboarding/90-onb-56-new-user', { ...D, screen: 'Admin › Setup › Users › New user › 03 Access scope', action: 'Name and e-mail on step 1, the role HR Executive on step 2, and here the access scope limited to the Northwind Retail company',
        expected: 'The user is invited by e-mail; the scope restricts which employees and units they can reach (dimensions combine with AND)',
        callouts: [{ loc: pg.locator('main button', { hasText: 'Northwind Retail' }), n: 1, label: 'Access scope: company' }, { loc: pg.locator('main').getByRole('button', { name: /^\s*Next/ }).last(), n: 2, label: 'Next' }, { loc: pg.getByRole('button', { name: 'Create user', exact: true }), n: 3, label: 'Create user' }] });
    await next();   // 04 Review
    await pg.getByRole('button', { name: 'Create user' }).first().click();
    await idle(pg, 3000);
    console.log('    user', pg.url(), (await toasts(pg)).join(' / '));
    await pg.setViewportSize({ width: 1440, height: 900 });
    await shot(s, pg, 'client-onboarding/90-onb-57-user-created', { ...D, screen: 'Users › Edit user (after Create user)', action: 'Create user', expected: 'Status Invited; account actions such as Send invitation again',
        callouts: [{ sel: '.fi-no-notification', n: 1, label: 'Confirmation' }] });
    await closeToasts(pg);
}
await go(pg, '/admin/users');
await shot(s, pg, 'client-onboarding/90-onb-58-users', { ...D, screen: 'Admin › Setup › Users', action: 'Back to the Users list', expected: 'Farah Khan (Tenant Super Admin, Active) and Rohit Menon (HR Executive, Invited)',
    callouts: [{ loc: pg.locator('tr', { hasText: 'Rohit Menon' }), n: 1, label: 'Invited user' }] });

// Rohit activates the account and signs in: an HR Executive sees far fewer menus.
if (!activated('nw-rohit')) {
    // Users invited from Admin › Users get a temporary password by e-mail and choose their own at the first sign-in.
    const mail = messages().filter((x) => x.to === 'rohit.menon@northwind.example').pop();
    const temp = mail?.text.match(/Temporary password:\s*(\S+)/)?.[1];
    if (temp) {
        const g = await (await context(s, 'guest', { fresh: true })).newPage();
        await g.goto(`${BASE}/admin/login`);
        await settle(g);
        await g.fill('input[type=email]', 'rohit.menon@northwind.example');
        await g.fill('input[type=password]', temp);
        await g.click('button[type=submit]');
        await idle(g, 3500);
        const pw = accountPassword('nw-rohit');
        const fields = g.locator('input[type=password]').filter({ visible: true });
        const n = await fields.count();
        const values = n >= 3 ? [temp, pw, pw] : [pw, pw];
        for (let k = 0; k < Math.min(n, values.length); k++) await fields.nth(k).fill(values[k]);
        await g.locator('main button[type=submit], form button[type=submit]').filter({ visible: true }).first().click().catch(() => {});
        await idle(g, 3500);
        if (!/login|password|invitation/.test(new URL(g.url()).pathname)) markActivated('nw-rohit');
        console.log('    rohit first sign-in ->', new URL(g.url()).pathname, `(password fields: ${n})`);
    }
}
if (activated('nw-rohit')) {
    const r = await open(s, 'nwhr', '/admin');
    await shot(s, r, 'client-onboarding/90-onb-59-hr-executive-home', { ...D, workflow: 'User readiness: first sign-in with a limited role', screen: 'Home (HR Executive, Northwind Retail)',
        action: 'The invited HR Executive activates the account and signs in', expected: 'A narrower menu than the administrator (no Admin role editing); Home shows people operations',
        callouts: [{ loc: r.locator('aside nav').first(), n: 1, label: 'Menu for this role' }] });
    await go(r, '/admin/roles');
    await shot(s, r, 'client-onboarding/90-onb-60-hr-executive-roles-denied', { ...D, deck: [4, 8, 7], workflow: 'User readiness: first sign-in with a limited role', screen: 'Roles (as HR Executive)',
        action: 'The HR Executive opens the Roles screen directly', expected: 'Refused: the role does not include role.view', callouts: [] });
}
await finish(s);
