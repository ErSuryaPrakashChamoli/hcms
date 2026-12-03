// Re-shoot of the New position dialog (the position POS-TRN-001 was created by 65-growth-workforce.mjs).
import { start, open, shot, finish, idle, modal, cancelModal } from '../capture/lib.mjs';
const s = await start('65-growth-workforce');
const adm = await open(s, 'admin', '/admin/positions');
const byId = (id) => modal(adm).locator(`[id="mountedActionSchema0.${id}"]`);
await adm.setViewportSize({ width: 1440, height: 1300 });
await adm.getByRole('button', { name: 'New position' }).first().click();
await idle(adm, 1500);
await byId('code').fill('POS-TRN-001');
await byId('title').fill('Senior Platform Engineer (training example)');
await byId('company_id').selectOption({ label: 'Demo Technologies' });
await idle(adm, 800);
await byId('employment_type_id').selectOption({ label: 'Full-time' });
await byId('worker_type').selectOption({ label: 'Employee' });
await byId('grade_id').selectOption({ label: 'G4' });
await idle(adm, 600);
await adm.evaluate(() => { document.querySelectorAll('.fi-modal-window *').forEach((e) => { if (e.scrollTop > 0) e.scrollTop = 0; }); window.scrollTo(0, 0); });
await idle(adm, 500);
await shot(s, adm, 'hr-admin/65-wf-02-new-position-form', { deck: [3, 4], workflow: 'Workforce planning and positions', prereq: 'Tenant HR Admin (position.*, workforce.*)', screen: 'New position (dialog, top half)',
    action: 'Code, effective from, title, designation, company, organisation unit, employment type, worker type, grade (lower half: occupancy, seats, FTE, reason)',
    expected: 'A position is created as a Draft; it must be proposed and approved before it can be filled',
    note: 'Same values as the position actually created (POS-TRN-001). FTE left blank: the FTE field (minimum 0.01, step 0.05) refuses whole numbers such as 1 (finding F8).',
    callouts: [{ loc: byId('code'), n: 1, label: 'Code' }, { loc: byId('title'), n: 2, label: 'Title' }, { loc: byId('company_id'), n: 3, label: 'Company' }, { loc: byId('grade_id'), n: 4, label: 'Grade' }] });
await cancelModal(adm);
await finish(s);
