import { start, open, idle } from '../capture/lib.mjs';
import '../capture/d-accounts.mjs';
const s = await start('probe-nwuser'); const p = await open(s, 'nwadmin', '/admin/users/create'); await idle(p, 2000);
console.log(p.url());
console.log('buttons:', [...new Set((await p.locator('main button:visible').allInnerTexts()).map((x) => x.trim()).filter((x) => x && x.length < 40))].join(' | '));
process.exit(0);
