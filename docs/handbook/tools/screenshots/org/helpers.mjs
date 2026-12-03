// Helpers for the org capture steps (modal wizards on the docs showcase). Fields are addressed by their state key.
import { settle } from '../lib.mjs';

export const modal = (page) => page.locator('.fi-modal-window:visible').last();

/** Click a page button (header or table toolbar) and wait for its modal. */
export async function openAction(page, label) {
    await page.locator('main').getByRole('button', { name: label, exact: true }).first().click();
    await page.locator('.fi-modal-window:visible').first().waitFor({ state: 'visible', timeout: 30_000 });
    await settle(page, 900);
}

const field = (page, key, prefix = 'mountedActionSchema0') => page.locator(`[id="${prefix}.${key}"]`).first();

/** Type into a text, number or textarea field. */
export async function fill(page, key, value, prefix) {
    await field(page, key, prefix).fill(String(value));
}

/** Choose an option in a native select or a Filament searchable select, by its visible label. */
export async function pick(page, key, label, prefix) {
    const el = field(page, key, prefix);
    const tag = await el.evaluate((e) => e.tagName);
    if (tag === 'SELECT') { await el.selectOption({ label }); await settle(page, 500); return; }
    await el.click();
    await page.waitForTimeout(500);
    const search = page.locator('.fi-select-input-search-ctn input:visible').last();
    if (await search.count()) { await search.fill(label.slice(0, 24)); await page.waitForTimeout(1200); }
    const options = page.locator('[role=option]:visible', { hasText: label });
    const exact = options.filter({ hasText: new RegExp(`^\\s*${label.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}\\s*$`) });
    await ((await exact.count()) ? exact.first() : options.first()).click();
    await settle(page, 600);
}
export const sel = pick;

/** Set a (date) field of the mounted action through Livewire. */
export async function date(page, key, value) {
    await page.evaluate(([k, v]) => {
        const c = window.Livewire.all().find((c) => Array.isArray(c.$wire.mountedActions) && c.$wire.mountedActions.length > 0);
        return c.$wire.set(`mountedActions.0.data.${k}`, v);
    }, [key, value]);
    await settle(page, 700);
}

/** Set a field of a page form (create/edit pages) through Livewire. */
export async function formData(page, key, value) {
    await page.evaluate(([k, v]) => {
        const c = window.Livewire.all().find((c) => c.$wire.data !== undefined && c.$wire.data !== null);
        return c.$wire.set(`data.${k}`, v);
    }, [key, value]);
    await settle(page, 700);
}

/** Next step of the open wizard (modal or page). */
export async function next(page, root) {
    await (root ?? modal(page)).getByRole('button', { name: 'Next' }).last().click();
    await settle(page, 1200);
}

export async function toast(page) {
    await page.waitForTimeout(1500);
    return (await page.locator('.fi-no-notification').allInnerTexts()).map((t) => t.replace(/\s+/g, ' ').trim());
}
