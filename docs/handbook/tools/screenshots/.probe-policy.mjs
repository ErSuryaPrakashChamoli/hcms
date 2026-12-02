import { start, open, finish } from './lib.mjs';
const s = await start('probe');
const page = await open(s, 'admin', '/admin/policies/1/edit');
await page.waitForTimeout(2000);
const dir = process.argv[2];
await page.screenshot({ path: `${dir}/policy-top.png` });
console.log(await page.evaluate(() => {
    const h = document.querySelector('.fi-page-header-main-ctn > .fi-header'); const r = h?.getBoundingClientRect();
    const first = [...document.querySelectorAll('.fi-section-header-heading, .fi-sc-section-label, h2, h3')].find((e) => /Policy/.test(e.textContent)); const f = first?.getBoundingClientRect();
    return JSON.stringify({ stuck: document.documentElement.hasAttribute('data-pos-header-stuck'), list: document.documentElement.hasAttribute('data-pos-list'), scrollY, header: r && [Math.round(r.top), Math.round(r.bottom)], heading: f && [first.tagName, first.className, Math.round(f.top), Math.round(f.bottom)] });
}));
await page.evaluate(() => window.scrollTo(0, 300)); await page.waitForTimeout(800);
await page.screenshot({ path: `${dir}/policy-scrolled.png` });
await page.close(); await finish(s);
