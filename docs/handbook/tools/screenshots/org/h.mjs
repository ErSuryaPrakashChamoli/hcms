// Assets, read-only: org-19 Asset register, org-20 an assigned laptop (LT-0002) with the More menu open,
// org-21 the Assign dialog of the in-stock LT-0004 (cancelled), org-22 the employee's custody history (Acknowledge receipt).
import { start, open, annotate, clearCallouts, shot, record, finish, settle } from '../lib.mjs';
import { modal } from './helpers.mjs';
const s = await start('org');
const log = (n, m) => { if (m.length) console.log('MISSING', n, m); else console.log('ok', n); };
const assetId = async (page, tag) => (await page.locator('main .fi-ta-row', { hasText: tag }).first().getByRole('link', { name: 'View' }).getAttribute('href')).split('/').pop();

// org-19 Asset register
let page = await open(s, 'admin', '/admin/assets');
let m = await annotate(page, [
  { sel: 'main a:has-text("Receive asset"):visible, main button:has-text("Receive asset"):visible', n: 1 },
  { loc: page.locator('main .pos-lens-chip').first().locator('xpath=..'), n: 2 },
  { sel: 'main .fi-ta-search-field', n: 3 },
  { sel: 'main .fi-ta-filters-trigger-action-ctn, main button[title="Filter"]', n: 4, badge: 'tr' },
  { sel: 'main th:has-text("Custodian")', n: 5 },
  { sel: 'main .fi-ta-row .fi-ta-actions', n: 6 },
]);
log('org-19', m);
await shot(page, 'org-19-asset-register');
record(s, { name: 'org-19-asset-register', persona: 'admin', path: '/admin/assets', caption: 'Asset register' });
const lt2 = await assetId(page, 'LT-0002').catch(() => '2');
const lt4 = await assetId(page, 'LT-0004').catch(() => '4');
await page.close();

// org-20 an assigned laptop with the More menu open
page = await open(s, 'admin', `/admin/assets/${lt2}`);
console.log('HEADER', (await page.locator('main header').first().innerText().catch(() => 'none')).replace(/\n+/g, ' | '));
await page.locator('main header button:has-text("More")').first().click();
await settle(page, 600);
const dd = page.locator('.fi-dropdown-panel:visible').last();
console.log('MORE', (await dd.innerText()).replace(/\n+/g, ' | '));
m = await annotate(page, [
  { sel: 'main header button:has-text("Transfer")', n: 1 },
  { sel: 'main header button:has-text("Take back")', n: 2 },
  { loc: dd, n: 3 },
  { loc: page.getByText('Custodian', { exact: true }).first(), n: 4 },
]);
log('org-20', m);
await shot(page, 'org-20-asset-detail');
record(s, { name: 'org-20-asset-detail', persona: 'admin', path: `/admin/assets/${lt2}`, caption: 'An assigned laptop and its actions' });
await page.keyboard.press('Escape');
await page.close();

// org-21 Assign dialog for the in-stock laptop (cancelled)
page = await open(s, 'admin', `/admin/assets/${lt4}`);
await page.setViewportSize({ width: 1440, height: 1100 });
console.log('LT4 HEADER', (await page.locator('main header').first().innerText().catch(() => 'none')).replace(/\n+/g, ' | '));
await page.locator('main header button:has-text("Assign")').first().click();
await page.locator('.fi-modal-window:visible').first().waitFor({ state: 'visible' });
await settle(page, 900);
console.log('ASSIGN MODAL', (await modal(page).innerText()).replace(/\n+/g, ' | '));
const mb = await modal(page).boundingBox();
const foot = await modal(page).getByRole('button', { name: /^(Next|Submit|Assign)$/ }).last().boundingBox();
await shot(page, 'org-21-assign-asset', foot ? { clip: { x: mb.x, y: Math.max(0, mb.y), width: mb.width, height: foot.y + foot.height + 28 - Math.max(0, mb.y) } } : { element: modal(page) });
record(s, { name: 'org-21-assign-asset', persona: 'admin', path: `/admin/assets/${lt4}`, caption: 'Assign dialog for an in-stock laptop (cancelled)' });
await modal(page).getByRole('button', { name: 'Cancel' }).click();
await page.close();

// org-22 the employee's view of their laptop: custody history with Acknowledge receipt
page = await open(s, 'employee', `/admin/assets/${lt2}`);
await page.setViewportSize({ width: 1440, height: 1180 }); // the whole record and its custody history, unscrolled
await settle(page, 1200);
m = await annotate(page, [
  { sel: 'main button:has-text("Acknowledge receipt")', n: 1 },
  { sel: 'main td:has-text("Pending")', n: 2 },
]);
log('org-22', m);
await shot(page, 'org-22-my-assets-acknowledge');
record(s, { name: 'org-22-my-assets-acknowledge', persona: 'employee', path: `/admin/assets/${lt2}`, caption: "The employee's custody history with Acknowledge receipt" });
await page.close();
await finish(s);
