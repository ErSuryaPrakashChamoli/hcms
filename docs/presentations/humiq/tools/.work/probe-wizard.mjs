// node .work/probe-wizard.mjs <persona> <path> <click text|-> [json data to set on open] : walks the open dialog's wizard
// and prints each step's fields (label → id), buttons and text; pictures in ~/.cache/humiq-recapture/probe/<tag>-step<k>.png.
import { start, open, idle, modal, setData, dismissWelcome } from '../capture/lib.mjs';
const [persona, path, click, json, tag = 'wiz', view] = process.argv.slice(2);
const s = await start('probe-wizard');
const p = await open(s, persona, path);
await dismissWelcome(p);
await p.setViewportSize({ width: 1440, height: 1250 });
if (view) { await p.getByRole('link', { name: view, exact: true }).filter({ visible: true }).first().click(); await idle(p, 1800); }
if (click && click !== '-') { await p.getByText(click, { exact: true }).filter({ visible: true }).first().click().catch(async () => p.getByRole('button', { name: click }).first().click()); await idle(p, 1500); }
const M = modal(p);
const data = json ? JSON.parse(json) : {};
const fillStep = async () => {
  for (const [k, v] of Object.entries(data)) {
    const sel = k.startsWith('#') ? M.locator(`[id="mountedActionSchema0.${k.slice(1)}"]`).filter({ visible: true }) : null;
    if (sel) { if (await sel.count()) { const tag = await sel.first().evaluate((e) => e.tagName); if (tag === 'SELECT') await sel.first().selectOption({ label: v }); else await sel.first().fill(v); await idle(p, 500); delete data[k]; } }
    else { await setData(p, k, v); delete data[k]; }
  }
};
for (let k = 0; k < 8; k++) {
  const fields = await M.locator('.fi-fo-field').filter({ visible: true }).evaluateAll((els) => els.map((e) => {
    const l = e.querySelector('.fi-fo-field-label-content')?.innerText.trim();
    const i = e.querySelector('[id^="mountedActionSchema"], select, input:not([type=hidden]), textarea');
    return `${l}→${i?.id || i?.tagName}${i?.tagName === 'SELECT' ? '[' + [...i.options].map((o) => o.text.trim()).slice(0, 6).join(';') + ']' : ''}`;
  }));
  const btns = (await M.locator('button:visible').allInnerTexts()).map((x) => x.trim().replace(/\s+/g, ' ')).filter((x) => x && !/^0\d /.test(x) && !/Completed|Not completed/.test(x));
  console.log(`step ${k}: ${fields.join(' | ')}\n   buttons: ${btns.join(' | ')}`);
  await fillStep();
  await p.screenshot({ path: `/home/administrator/.cache/humiq-recapture/probe/${tag}-step${k}.png` });
  const nx = M.getByRole('button', { name: /^\s*Next/ }).filter({ visible: true });
  if (!(await nx.count())) break;
  await nx.first().click(); await idle(p, 1200);
  const errs = await p.locator('.fi-fo-field-wrp-error-message:visible').allInnerTexts(); if (errs.length) { console.log('   errors:', errs.join(' / ')); }
}
process.exit(0);
