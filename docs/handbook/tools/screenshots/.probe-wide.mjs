// Temporary probe (deleted after use): which tables are wider than their box at 1440 px, and what sits under the pinned actions.
import { start, open, finish } from './lib.mjs';
const s = await start('probe');
const pages = [['payroll', '/admin/payroll-runs/1'], ['admin', '/admin/statutory-registrations'], ['admin', '/admin/compensation-changes'], ['admin', '/admin/tenant-features']];
for (const [persona, path] of pages) {
    const page = await open(s, persona, path);
    await page.waitForTimeout(1500);
    const info = await page.evaluate(() => [...document.querySelectorAll('.fi-ta-content-ctn')].map((box) => {
        const table = box.querySelector('.fi-ta-table'); if (!table) return null;
        const pinned = box.querySelector('thead th.fi-ta-actions-header-cell:last-child');
        const pr = pinned?.getBoundingClientRect();
        const heads = [...table.querySelectorAll('thead th')].map((th) => { const r = th.getBoundingClientRect(); return { t: th.innerText.trim().slice(0, 22), l: Math.round(r.left), r: Math.round(r.right), w: Math.round(r.width) }; });
        return { box: box.clientWidth, table: table.offsetWidth, scroll: box.scrollWidth, fit: box.hasAttribute('data-pos-fit'), list: document.documentElement.hasAttribute('data-pos-list'), overflowX: getComputedStyle(box).overflowX,
            pinnedLeft: pr ? Math.round(pr.left) : null, covered: pr ? heads.filter((h) => h.r > pr.left + 2 && h.t !== '' && h.l < pr.left).map((h) => h.t) : [], widest: heads.sort((a, b) => b.w - a.w).slice(0, 4) };
    }).filter(Boolean));
    console.log(path, JSON.stringify(info));
    await page.close();
}
await finish(s);
