import { start, open, idle } from '../capture/lib.mjs';
import '../capture/d-accounts.mjs';
const s = await start('probe');
const page = await open(s, 'nwadmin', '/admin/workflows/create');
for (const f of ['trigger_event', 'subject_type', 'status']) console.log(f, (await page.locator(`[id="form.${f}"] option`).allInnerTexts()).map(t=>t.trim()).join(' | ').slice(0, 700));
await s.browser.close();
