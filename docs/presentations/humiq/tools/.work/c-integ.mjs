import { start, open, shot, finish, idle } from '../capture/lib.mjs';
const s = await start('80-insights');
const adm = await open(s, 'admin', '/admin/audit-events');
await adm.locator('tbody tr').filter({ hasText: 'Update' }).filter({ hasText: 'Position' }).getByText('View', { exact: true }).first().click();
await idle(adm, 1500);
for (const b of await adm.locator('main [aria-expanded="false"]').all()) { await b.click().catch(() => {}); await idle(adm, 700); }
await adm.getByText('Integrity', { exact: false }).last().click().catch((e) => console.log('integrity click', String(e).slice(0,100)));
await idle(adm, 1000);
await shot(s, adm, 'security-compliance/80-ins-11b-audit-integrity', { deck: [8, 10], workflow: 'Audit and change history', prereq: 'audit.view', screen: 'Change history › event (Who and where, Integrity expanded)',
    action: 'Expand Who and where and Integrity', expected: 'Actor, session/IP context and the event hash chained to the previous event (tamper evidence)', fullPage: true });
await finish(s);
