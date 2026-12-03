import { start, open, idle } from '../capture/lib.mjs';
const s = await start('probe-c');
const p = await open(s, 'admin', '/admin/reports/create');
const ds = p.locator('[id="form.dataset"]');
console.log('DATASETS', (await ds.locator('option').allInnerTexts()).map(t=>t.trim()).join(' | '));
await ds.selectOption({ index: 1 });
await idle(p, 2000);
for (const id of ['form.definition.group_by','form.definition.visualization.x','form.definition.visualization.y','form.definition.sort.field','form.definition.sort.dir','form.definition.visualization.type']) {
  console.log(id, '=>', (await p.locator(`[id="${id}"] option`).allInnerTexts()).map(t=>t.trim()).join(' | '));
}
const fields = await p.getByText('Fields', { exact: false }).count();
console.log('fields labels', fields);
const p2 = await open(s, 'admin', '/admin/reports/1/edit');
for (const id of ['form.definition.group_by','form.definition.sort.field']) {
  console.log('EDIT', id, '=>', (await p2.locator(`[id="${id}"] option`).allInnerTexts()).map(t=>t.trim()).join(' | '), 'value=', await p2.locator(`[id="${id}"]`).inputValue().catch(()=>'?'));
}
await s.browser.close();
