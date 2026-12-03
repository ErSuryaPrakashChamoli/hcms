// re-run only the history step of 60-payroll
import { start, open, shot, finish, idle } from '../capture/lib.mjs';
const s = await start('60-payroll');
const pay = await open(s, 'payroll', '/admin/payroll-runs/1');
await pay.locator('button, [role=tab], a').filter({ hasText: /^\s*History\s*$/ }).first().click();
await idle(pay, 1500);
await pay.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
await idle(pay, 600);
await shot(s, pay, 'hr-admin/60-pay-10-run-history', { deck: [3, 8, 10], workflow: 'Payroll run and controls (payroll admin)', prereq: 'Payroll Admin role (payroll.*); salary assigned to employees', screen: 'Payroll run › History tab', action: 'Open History',
    expected: 'Audited events for the run (calculated, recalculated) with who and when' });
await finish(s);
