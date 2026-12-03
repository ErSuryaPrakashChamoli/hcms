import { start, open, shot, finish, idle } from '../capture/lib.mjs';
const s = await start('85-admin-security');
const adm = await open(s, 'admin', '/admin/users');
await adm.locator('main input[type=search]').first().fill('neha.kapoor'); await idle(adm, 1500);
await adm.locator('tbody tr').filter({ hasText: 'neha.kapoor' }).getByText('Edit', { exact: true }).first().click();
await idle(adm, 2000);
await shot(s, adm, 'security-compliance/85-acc-06b-user-company-scope', { deck: [8, 4], workflow: 'Users, roles and access scope', prereq: 'user.manage',
    screen: 'Admin › Setup › Users › Edit (Neha Kapoor)', action: 'Open an HR Manager account that is limited to one company',
    expected: 'Roles Employee + HR Manager; Access scope › Companies = Demo Technologies: she reaches only that company’s people and units (dimensions combine with AND)',
    callouts: [{ loc: adm.getByText('Access scope', { exact: false }), n: 1, label: 'Access scope' }, { loc: adm.getByText('Demo Technologies', { exact: false }), n: 2, label: 'Company scope' }], fullPage: true });
await finish(s);
