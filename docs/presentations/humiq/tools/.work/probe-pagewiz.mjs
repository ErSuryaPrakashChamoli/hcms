// node .work/probe-pagewiz.mjs <persona> <path> '<json {form id: value}>' [tag] : walks a page wizard (form.*), printing each step.
import { start, open, idle, dismissWelcome } from '../capture/lib.mjs';
const [persona, path, json = '{}', tag = 'pw'] = process.argv.slice(2);
const data = JSON.parse(json);
const s = await start('probe-pagewiz');
const p = await open(s, persona, path);
await dismissWelcome(p);
await p.setViewportSize({ width: 1440, height: 1250 });
const steps = (await p.locator('main [class*=wizard] [class*=header] li, main [class*=wizard-header-step]').allInnerTexts()).map((x) => String(x ?? '').replace(/\s+/g, ' ').trim());
console.log('steps:', [...new Set(steps)].join(' | '));
for (let k = 0; k < 12; k++) {
  for (const [id, v] of Object.entries(data)) {
    const el = p.locator(`[id="form.${id}"]`).filter({ visible: true });
    if (await el.count()) { if (await el.first().evaluate((e) => e.tagName) === 'SELECT') await el.first().selectOption({ label: v }).catch(async () => el.first().selectOption({ index: 1 })); else await el.first().fill(v); delete data[id]; await idle(p, 400); }
  }
  const fields = await p.locator('main .fi-fo-field').filter({ visible: true }).evaluateAll((els) => els.map((e) => `${e.querySelector('.fi-fo-field-label-content')?.innerText.trim()}→${(e.querySelector('[id^="form."]')?.id || '').replace('form.', '')}`));
  const btns = (await p.locator('main button:visible').allInnerTexts()).map((x) => x.trim().replace(/\s+/g, ' ')).filter((x) => /Next|Back|Create|Hire|Save|Submit/.test(x));
  console.log(`step ${k}: ${fields.join(' | ')}\n   buttons: ${btns.join(' | ')}`);
  await p.screenshot({ path: `/home/administrator/.cache/humiq-recapture/probe/${tag}-step${k}.png` });
  const nx = p.locator('main').getByRole('button', { name: /^\s*Next/ }).filter({ visible: true });
  if (!(await nx.count())) break;
  await nx.last().click(); await idle(p, 1500);
  const errs = await p.locator('.fi-fo-field-wrp-error-message:visible').allInnerTexts(); if (errs.length) console.log('   errors:', errs.join(' / '));
}
process.exit(0);
