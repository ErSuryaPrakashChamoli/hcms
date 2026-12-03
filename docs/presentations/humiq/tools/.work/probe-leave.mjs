// Probe: the employee leave request wizard as it is today (fields, buttons and a picture per step). Nothing submitted.
import { start, open, idle, modal, setData, dismissWelcome } from '../capture/lib.mjs';
const s = await start('probe-leave');
const emp = await open(s, 'employee', '/admin');
await dismissWelcome(emp);
await emp.setViewportSize({ width: 1440, height: 1250 });
console.log('header actions:', await emp.locator('[data-pos-action]').evaluateAll((els) => els.map((e) => e.getAttribute('data-pos-action') + '=' + e.innerText.trim().slice(0, 30))));
await emp.locator('[data-pos-action="request_leave_header"]').click();
await idle(emp, 1500);
const M = modal(emp);
const sel = M.locator('select').first();
console.log('types:', await sel.locator('option').allInnerTexts());
await sel.selectOption({ label: (await sel.locator('option').allInnerTexts()).find((o) => /Casual/.test(o)) });
await idle(emp, 900);
await setData(emp, 'from_date', '2026-12-14'); await setData(emp, 'to_date', '2026-12-15'); await idle(emp, 900);
for (let k = 0; k < 7; k++) {
  const fields = await M.locator('.fi-fo-field-label-content:visible').allInnerTexts();
  const btns = (await M.locator('button:visible').allInnerTexts()).map((x) => x.trim().replace(/\s+/g, ' ')).filter(Boolean);
  console.log(`step ${k}: fields=[${fields.map((x) => x.trim()).join(' | ')}]\n   buttons=[${btns.slice(-6).join(' | ')}]\n   text=${(await M.innerText()).replace(/\s+/g, ' ').slice(0, 300)}`);
  await emp.screenshot({ path: `/home/administrator/.cache/humiq-recapture/probe/leave-step${k}.png` });
  const ta = M.locator('textarea:visible').first(); if (await ta.count()) await ta.fill('Family visit (training example)');
  const nx = M.getByRole('button', { name: /^\s*Next/ }).filter({ visible: true });
  if (!(await nx.count())) break;
  await nx.first().click(); await idle(emp, 1200);
  const errs = await emp.locator('.fi-fo-field-wrp-error-message:visible').allInnerTexts(); if (errs.length) console.log('   errors:', errs);
}
process.exit(0);
