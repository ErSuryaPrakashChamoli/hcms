import { start, open, shot, finish } from '../capture/lib.mjs';
const s = await start('85-admin-security');
const adm = await open(s, 'admin', '/admin/roles/4/edit');
await shot(s, adm, 'security-compliance/85-acc-08-role-edit-denied-hr-admin', { deck: [8, 4, 7], workflow: 'Users, roles and access scope', prereq: 'role.manage (Tenant Super Admin only by default, F5)',
    screen: 'Roles › HR Manager › Edit (as Tenant HR Admin)', action: 'Tenant HR Admin opens /admin/roles/4/edit (the HR Manager role)',
    expected: 'HTTP 403 "This page is not available to you": the Tenant HR Admin holds role.view only and cannot change role permissions (finding F5); the Tenant Super Admin can',
    callouts: [{ loc: adm.getByText('This page is not available to you'), n: 1, label: 'Access refused' }] });
await finish(s);
