// Retakes 90-onb-72-policy-published from a fresh page (the first capture landed on a 404 after publishing).
import { start, open, shot, finish, idle } from '../capture/lib.mjs';
import '../capture/d-accounts.mjs';
const s = await start('90-onboarding-j-leave-policy');
const pg = await open(s, 'nwadmin', '/admin/policies');
const row = pg.locator('tr', { hasText: 'Northwind leave policy' });
console.log('row:', (await row.innerText()).replace(/\s+/g, ' ').slice(0, 160));
await row.getByRole('link', { name: /Versions/ }).first().click(); await idle(pg, 2000);
await pg.setViewportSize({ width: 1440, height: 1200 }); await idle(pg, 800);
console.log('versions:', (await pg.locator('main tbody').first().innerText()).replace(/\s+/g, ' ').slice(0, 200), '|', pg.url());
await shot(s, pg, 'client-onboarding/90-onb-72-policy-published', { deck: [4], workflow: 'Leave configuration: leave policy entitlements and publishing', screen: 'Policy › Versions & settings (after publishing)',
    action: 'Publish the draft, then open the policy', expected: 'v1 is the version in force; Assignment rules decide who the policy applies to',
    callouts: [{ loc: pg.locator('main tbody tr').first(), n: 1, label: 'Published version' }, { loc: pg.getByRole('button', { name: 'Assignment rules' }), n: 2, label: 'Assignment rules' }] });
await finish(s);
