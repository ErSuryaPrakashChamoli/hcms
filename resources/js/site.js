/*
 * HumIQ public website behaviour (resources/views/website): the header's scrolled state, mega menus (hover with
 * intent on a mouse, click and keyboard everywhere, Escape and outside clicks close), the phone menu sheet, the
 * dismissible announcement and gentle reveals. Everything works without it: links stay links and nothing is hidden.
 */
import { BONUS_DEFAULTS, PF_DEFAULTS, RULE_DEFAULTS, bonusFor, lwfFor, pfMonth, pfProjection, ptFor, settleCtc, taxFor, wholeRupee } from './statutory-math.js';

const root = document.documentElement;

const header = document.querySelector('[data-ps-header]');
const scrim = document.querySelector('[data-ps-scrim]');
const finePointer = window.matchMedia('(hover: hover) and (pointer: fine)');

/* Header: solid once the page has scrolled */
const onScroll = () => header?.classList.toggle('is-scrolled', window.scrollY > 8);
onScroll();
window.addEventListener('scroll', onScroll, { passive: true });

/* Mega menus */
const items = [...document.querySelectorAll('[data-ps-menu]')];
let openItem = null;
let hoverTimer = null;
let openedAt = 0;

function panelOf(item) {
    return item.querySelector('[data-ps-panel]');
}

function triggerOf(item) {
    return item.querySelector('[data-ps-trigger]');
}

function close(item, { focus = false } = {}) {
    if (!item) return;
    triggerOf(item)?.setAttribute('aria-expanded', 'false');
    panelOf(item)?.classList.remove('is-open');
    if (openItem === item) openItem = null;
    if (!openItem) {
        header?.classList.remove('is-open');
        scrim?.classList.remove('is-on');
        document.body.classList.remove('is-menu-open');
    }
    if (focus) triggerOf(item)?.focus();
}

// The open panel fits between the header and the bottom of the window and scrolls inside itself when taller; the
// page behind it stays still (body.is-menu-open), for every menu.
function fitPanel() {
    if (!openItem || !header) return;
    const room = window.innerHeight - Math.max(0, header.getBoundingClientRect().bottom) - 24;
    header.style.setProperty('--ps-mega-room', `${Math.max(200, Math.round(room))}px`);
}

function open(item) {
    if (openItem && openItem !== item) close(openItem);
    triggerOf(item)?.setAttribute('aria-expanded', 'true');
    panelOf(item)?.classList.add('is-open');
    if (openItem !== item) openedAt = Date.now();
    openItem = item;
    header?.classList.add('is-open');
    if (!item.classList.contains('has-compact')) scrim?.classList.add('is-on');
    document.body.classList.add('is-menu-open');
    fitPanel();
}

items.forEach((item) => {
    const trigger = triggerOf(item);
    const panel = panelOf(item);
    if (!trigger || !panel) return;

    trigger.addEventListener('click', (event) => {
        event.preventDefault();
        // A click that lands just after hover opened the panel keeps it open rather than toggling it shut.
        if (openItem === item && Date.now() - openedAt > 450) close(item);
        else open(item);
    });

    trigger.addEventListener('keydown', (event) => {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            open(item);
            panel.querySelector('a')?.focus();
        }
    });

    panel.addEventListener('keydown', (event) => {
        const links = [...panel.querySelectorAll('a')];
        const at = links.indexOf(document.activeElement);
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const next = event.key === 'ArrowDown' ? Math.min(links.length - 1, at + 1) : Math.max(0, at - 1);
            links[next]?.focus();
        }
    });

    item.addEventListener('pointerenter', () => {
        if (!finePointer.matches) return;
        clearTimeout(hoverTimer);
        hoverTimer = setTimeout(() => open(item), openItem ? 0 : 90);
    });
    item.addEventListener('pointerleave', () => {
        if (!finePointer.matches) return;
        clearTimeout(hoverTimer);
        hoverTimer = setTimeout(() => close(item), 180);
    });

    item.addEventListener('focusout', (event) => {
        if (!item.contains(event.relatedTarget) && openItem === item) close(item);
    });
});

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && openItem) close(openItem, { focus: true });
});
document.addEventListener('click', (event) => {
    if (openItem && !openItem.contains(event.target)) close(openItem);
});
scrim?.addEventListener('click', () => openItem && close(openItem));
window.addEventListener('resize', fitPanel, { passive: true });
// Below 1081px the panels give way to the phone sheet: a menu left open there would keep the page locked.
window.matchMedia('(max-width: 1080px)').addEventListener('change', (e) => e.matches && openItem && close(openItem));

/* Phone menu sheet */
const sheet = document.querySelector('[data-ps-sheet]');
const sheetOpeners = document.querySelectorAll('[data-ps-sheet-open]');
const sheetClosers = document.querySelectorAll('[data-ps-sheet-close]');

function setSheet(on) {
    if (!sheet) return;
    sheet.classList.toggle('is-open', on);
    sheet.setAttribute('aria-hidden', on ? 'false' : 'true');
    sheet.inert = !on;
    document.body.classList.toggle('is-locked', on);
    sheetOpeners.forEach((b) => b.setAttribute('aria-expanded', on ? 'true' : 'false'));
    if (on) sheet.querySelector('[data-ps-sheet-close]')?.focus();
    else sheetOpeners[0]?.focus();
}
if (sheet) sheet.inert = true;
sheetOpeners.forEach((b) => b.addEventListener('click', () => setSheet(true)));
sheetClosers.forEach((b) => b.addEventListener('click', () => setSheet(false)));
sheet?.addEventListener('keydown', (event) => event.key === 'Escape' && setSheet(false));
window.matchMedia('(min-width: 1081px)').addEventListener('change', (e) => e.matches && sheet?.classList.contains('is-open') && setSheet(false));

/* Announcement: dismissed per message, remembered on this device */
const announce = document.querySelector('[data-ps-announce]');
if (announce) {
    const key = `ps-announce:${announce.dataset.psAnnounce}`;
    try {
        if (localStorage.getItem(key) === '1') announce.hidden = true;
    } catch (e) {
        /* storage blocked: the bar simply stays */
    }
    announce.querySelector('[data-ps-announce-close]')?.addEventListener('click', () => {
        announce.hidden = true;
        try {
            localStorage.setItem(key, '1');
        } catch (e) {
            /* ignore */
        }
    });
}

/* Reveal on scroll */
// Only what is below the fold waits for its reveal; nothing is hidden before this runs (or if it never does).
const reveals = document.querySelectorAll('.ps-reveal');
if ('IntersectionObserver' in window && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    reveals.forEach((el) => el.getBoundingClientRect().top < window.innerHeight && el.classList.add('is-in'));
    root.classList.add('ps-js');
    const io = new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
            if (entry.isIntersecting) {
                entry.target.classList.add('is-in');
                io.unobserve(entry.target);
            }
        });
    }, { rootMargin: '0px 0px -8% 0px', threshold: 0.08 });
    reveals.forEach((el) => io.observe(el));
} else {
    reveals.forEach((el) => el.classList.add('is-in'));
}

/* ------------------------------------------------------------------ Free tools (all worked out in the browser) */
const inr = (n) => '₹' + Math.round(n).toLocaleString('en-IN');
const localIso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const longDate = (iso) => {
    if (!iso) return '';
    const d = new Date(`${iso}T00:00:00`);
    return Number.isNaN(d.getTime()) ? iso : d.toLocaleDateString('en-IN', { day: 'numeric', month: 'long', year: 'numeric' });
};

/* Letter generator: placeholders in the template become fields; the preview fills as people type. */
document.querySelectorAll('[data-ps-letter]').forEach((box) => {
    const template = box.querySelector('[data-ps-template]')?.content.textContent ?? '';
    const output = box.querySelector('[data-ps-output]');
    const inputs = [...box.querySelectorAll('[data-field]')];
    const values = () => Object.fromEntries(inputs.map((i) => [i.dataset.field, i.type === 'date' ? longDate(i.value) : i.value.trim()]));
    const plain = () => {
        const v = values();
        return template.replace(/\{([a-z][a-z0-9_]*)\}/g, (_, key) => v[key] || `[${key.replace(/_/g, ' ')}]`);
    };
    const render = () => {
        const v = values();
        output.replaceChildren();
        template.split(/(\{[a-z][a-z0-9_]*\})/g).forEach((part) => {
            const match = part.match(/^\{([a-z][a-z0-9_]*)\}$/);
            if (!match) {
                output.append(document.createTextNode(part));
                return;
            }
            const span = document.createElement('span');
            const filled = v[match[1]];
            span.className = filled ? 'ps-slot is-filled' : 'ps-slot';
            span.textContent = filled || match[1].replace(/_/g, ' ');
            output.append(span);
        });
    };
    const today = localIso(new Date());
    inputs.forEach((i) => {
        if (i.dataset.field === 'letter_date') i.value = today;
        i.addEventListener('input', render);
    });
    render();
    box.querySelector('[data-ps-copy]')?.addEventListener('click', async (e) => {
        const label = e.currentTarget.querySelector('span');
        try {
            await navigator.clipboard.writeText(plain());
            if (label) label.textContent = 'Copied';
        } catch (err) {
            if (label) label.textContent = 'Select the text to copy';
        }
        setTimeout(() => label && (label.textContent = 'Copy text'), 2000);
    });
    box.querySelector('[data-ps-print]')?.addEventListener('click', () => {
        document.body.classList.add('is-printing-letter');
        box.classList.add('is-printing');
        window.print();
        setTimeout(() => {
            document.body.classList.remove('is-printing-letter');
            box.classList.remove('is-printing');
        }, 500);
    });
    box.querySelector('[data-ps-reset]')?.addEventListener('click', () => {
        inputs.forEach((i) => (i.value = i.dataset.field === 'letter_date' ? today : ''));
        render();
    });
});

/* Picker: a long <select data-ps-picker> becomes a searchable list that opens below the field (above it when there is
 * more room there), never over it. A browser's own list for a long select is drawn over the field when it does not fit
 * below, so a plain click's release lands on an option and picks it. The select stays the value (and the fallback):
 * choosing sets it and fires `change`. Options may carry data-name and data-tags ("PT,LWF") to show as chips. */
let pickerSeq = 0;
document.querySelectorAll('select[data-ps-picker]').forEach((select) => {
    const uid = `${select.id || `ps-picker-${++pickerSeq}`}-picker`;
    const make = (tag, className, text) => {
        const el = document.createElement(tag);
        if (className) el.className = className;
        if (text !== undefined) el.textContent = text;
        return el;
    };
    const chips = (tags, none) => {
        const wrap = make('span', 'ps-picker-tags');
        if (tags.length) tags.forEach((t) => wrap.append(make('span', 'ps-picker-tag', t)));
        else if (none) wrap.append(make('span', 'ps-picker-tag is-none', none));
        return wrap;
    };
    const options = [...select.options].map((o, i) => ({
        value: o.value,
        name: o.dataset.name || o.textContent.trim(),
        tags: o.dataset.tags ? o.dataset.tags.split(',').filter(Boolean) : [],
        hasTags: 'tags' in o.dataset,
        id: `${uid}-o${i}`,
    }));
    const placeholder = options.find((o) => o.value === '')?.name || 'Choose';

    const picker = make('div', 'ps-picker');
    const trigger = make('button', 'ps-picker-trigger');
    trigger.type = 'button';
    trigger.id = uid;
    trigger.setAttribute('aria-haspopup', 'listbox');
    trigger.setAttribute('aria-expanded', 'false');
    trigger.setAttribute('aria-controls', `${uid}-panel`);
    const shown = make('span', 'ps-picker-value');
    trigger.append(shown);
    trigger.insertAdjacentHTML('beforeend', '<svg class="ps-picker-caret" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd"/></svg>');

    const panel = make('div', 'ps-picker-panel');
    panel.id = `${uid}-panel`;
    panel.hidden = true;
    const search = make('input', 'ps-picker-search');
    search.type = 'search';
    search.autocomplete = 'off';
    search.placeholder = select.dataset.search || 'Type to find';
    search.setAttribute('aria-label', select.dataset.search || 'Type to find');
    search.setAttribute('role', 'combobox');
    search.setAttribute('aria-autocomplete', 'list');
    search.setAttribute('aria-expanded', 'true');
    search.setAttribute('aria-controls', `${uid}-list`);
    const list = make('ul', 'ps-picker-list');
    list.id = `${uid}-list`;
    list.setAttribute('role', 'listbox');
    const label = select.id ? document.querySelector(`label[for="${select.id}"]`) : null;
    list.setAttribute('aria-label', label?.textContent.trim() || 'Options');
    const empty = make('p', 'ps-picker-empty');
    empty.hidden = true;
    panel.append(search, list, empty);
    if (select.dataset.legend) panel.append(make('p', 'ps-picker-legend', select.dataset.legend));

    const rows = options.map((o) => {
        const li = make('li', o.value === '' ? 'ps-picker-option is-clear' : 'ps-picker-option');
        li.id = o.id;
        li.dataset.value = o.value;
        li.setAttribute('role', 'option');
        li.append(make('span', 'ps-picker-name', o.value === '' ? select.dataset.clear || o.name : o.name));
        if (o.value !== '' && o.hasTags) li.append(chips(o.tags, 'No PT or LWF'));
        list.append(li);
        return li;
    });

    picker.append(trigger, panel);
    select.after(picker);
    select.hidden = true;
    select.tabIndex = -1;
    if (label) label.htmlFor = uid;

    let active = -1;
    const visible = () => rows.filter((r) => !r.hidden);
    const setActive = (row, { scroll = true } = {}) => {
        rows.forEach((r) => r.classList.toggle('is-active', r === row));
        active = row ? rows.indexOf(row) : -1;
        if (row) search.setAttribute('aria-activedescendant', row.id);
        else search.removeAttribute('aria-activedescendant');
        if (row && scroll) {
            // Scroll the list only (scrollIntoView would also move the page).
            const top = row.offsetTop - list.offsetTop;
            if (top < list.scrollTop) list.scrollTop = top;
            else if (top + row.offsetHeight > list.scrollTop + list.clientHeight) list.scrollTop = top + row.offsetHeight - list.clientHeight;
        }
    };
    const sync = () => {
        const current = options.find((o) => o.value === select.value) || options[0];
        shown.replaceChildren(make('span', 'ps-picker-name', current.value === '' ? placeholder : current.name));
        if (current.value !== '' && current.hasTags) shown.append(chips(current.tags, 'No PT or LWF'));
        trigger.classList.toggle('is-placeholder', current.value === '');
        rows.forEach((r) => r.setAttribute('aria-selected', r.dataset.value === select.value ? 'true' : 'false'));
    };
    const filter = () => {
        const q = search.value.trim().toLowerCase();
        rows.forEach((r, i) => {
            const o = options[i];
            r.hidden = q !== '' && (o.value === '' || !(o.name.toLowerCase().includes(q) || o.value.toLowerCase() === q));
        });
        const first = visible()[0] || null;
        empty.hidden = Boolean(first);
        empty.textContent = first ? '' : `Nothing matches “${search.value.trim()}”.`;
        setActive(q ? first : rows.find((r) => r.dataset.value === select.value) || first);
    };
    // Below the field when it fits (or has more room), otherwise above it; never over it and never under the header.
    const place = () => {
        const rect = trigger.getBoundingClientRect();
        const headerBottom = Math.max(0, header?.getBoundingClientRect().bottom || 0);
        const below = window.innerHeight - rect.bottom - 12;
        const above = rect.top - headerBottom - 12;
        const up = below < 300 && above > below;
        picker.classList.toggle('is-up', up);
        panel.style.maxHeight = `${Math.max(180, Math.min(440, up ? above : below))}px`;
    };
    const open = ({ focusSearch = true, seed = '' } = {}) => {
        if (!panel.hidden) return;
        panel.hidden = false;
        picker.classList.add('is-open');
        trigger.setAttribute('aria-expanded', 'true');
        search.value = seed;
        place();
        filter();
        if (focusSearch) search.focus({ preventScroll: true });
    };
    const close = ({ focus = false } = {}) => {
        if (panel.hidden) return;
        panel.hidden = true;
        picker.classList.remove('is-open', 'is-up');
        trigger.setAttribute('aria-expanded', 'false');
        if (focus) trigger.focus({ preventScroll: true });
    };
    const choose = (row) => {
        if (!row) return;
        const changed = select.value !== row.dataset.value;
        select.value = row.dataset.value;
        sync();
        close({ focus: true });
        if (changed) select.dispatchEvent(new Event('change', { bubbles: true }));
    };
    const step = (by) => {
        const shownRows = visible();
        if (!shownRows.length) return;
        const at = shownRows.indexOf(rows[active]);
        const next = at === -1 ? (by > 0 ? 0 : shownRows.length - 1) : Math.min(shownRows.length - 1, Math.max(0, at + by));
        setActive(shownRows[next]);
    };

    // Touch: keep the on-screen keyboard closed until the search box is tapped.
    let lastPointer = 'mouse';
    trigger.addEventListener('pointerdown', (e) => (lastPointer = e.pointerType || 'mouse'));
    trigger.addEventListener('click', () => (panel.hidden ? open({ focusSearch: lastPointer !== 'touch' }) : close()));
    trigger.addEventListener('keydown', (e) => {
        if (['ArrowDown', 'ArrowUp'].includes(e.key)) {
            e.preventDefault();
            open();
        } else if (e.key.length === 1 && /\S/.test(e.key) && !e.ctrlKey && !e.metaKey && !e.altKey) {
            e.preventDefault();
            open({ seed: e.key });
        } else if (e.key === 'Escape') close();
    });
    search.addEventListener('input', filter);
    search.addEventListener('keydown', (e) => {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            step(e.key === 'ArrowDown' ? 1 : -1);
        } else if (e.key === 'PageDown' || e.key === 'PageUp') {
            e.preventDefault();
            step(e.key === 'PageDown' ? 8 : -8);
        } else if (e.key === 'Enter') {
            e.preventDefault();
            choose(rows[active] && !rows[active].hidden ? rows[active] : visible()[0]);
        } else if (e.key === 'Escape') {
            e.preventDefault();
            close({ focus: true });
        }
    });
    list.addEventListener('pointermove', (e) => {
        const row = e.target.closest('.ps-picker-option');
        if (row && row !== rows[active]) setActive(row, { scroll: false });
    });
    // Keep focus in the search box while a row is pressed, so the panel does not close before the click lands.
    list.addEventListener('mousedown', (e) => e.preventDefault());
    list.addEventListener('click', (e) => choose(e.target.closest('.ps-picker-option')));
    picker.addEventListener('focusout', (e) => !picker.contains(e.relatedTarget) && close());
    document.addEventListener('pointerdown', (e) => !picker.contains(e.target) && close());
    window.addEventListener('resize', () => !panel.hidden && place());
    window.addEventListener('scroll', () => !panel.hidden && place(), { passive: true });
    select.addEventListener('change', sync);
    sync();
});

/* Calculators: gratuity, CTC to in-hand, leave encashment, notice period, income tax, PF, statutory bonus. */
document.querySelectorAll('[data-ps-calc]').forEach((box) => {
    const kind = box.dataset.psCalc;
    const ceiling = Number(box.dataset.ceiling || 0);
    const rules = (() => {
        try {
            return JSON.parse(box.dataset.rules || '{}');
        } catch {
            return {};
        }
    })();
    const field = (name) => box.querySelector(`[data-field="${name}"]`);
    const num = (name) => Math.max(0, Number(field(name)?.value || 0));
    const valueEl = box.querySelector('[data-ps-result-value]');
    const labelEl = box.querySelector('[data-ps-result-label]');
    const rowsEl = box.querySelector('[data-ps-result-rows]');
    // The pinned panel never outgrows the window (site.css .ps-result), so a long breakdown scrolls inside it: fade the
    // bottom edge while rows are still hidden below, and make the list a keyboard stop only when it can scroll.
    const edge = () => {
        const more = rowsEl.scrollHeight - rowsEl.clientHeight;
        rowsEl.classList.toggle('is-more', more - rowsEl.scrollTop > 2);
        if (more > 2) rowsEl.tabIndex = 0;
        else rowsEl.removeAttribute('tabindex');
    };
    rowsEl.addEventListener('scroll', edge, { passive: true });
    window.addEventListener('resize', edge);
    const show = (label, value, rows) => {
        labelEl.textContent = label;
        valueEl.textContent = value;
        rowsEl.replaceChildren();
        // A row is [label, value, strong]; strong 'head' makes it a heading for the rows below it.
        rows.forEach(([k, v, strong]) => {
            const wrap = document.createElement('div');
            if (strong) wrap.className = strong === 'head' ? 'is-head' : 'is-strong';
            const dt = document.createElement('dt');
            dt.textContent = k;
            const dd = document.createElement('dd');
            dd.textContent = v;
            wrap.append(dt, dd);
            rowsEl.append(wrap);
        });
        edge();
    };

    const calculators = {
        gratuity() {
            // Code on Social Security, 2020 Chapter V: 15/26 of the last month's wages a year; five years' service for a
            // permanent employee, one year (pro rata) on a fixed-term contract.
            const salary = num('salary');
            const covered = field('covered')?.value !== '0';
            const fixedTerm = field('term')?.value === 'fixed';
            const fullYears = Math.floor(num('years'));
            const months = Math.min(11, Math.floor(num('months')));
            const years = fixedTerm ? fullYears + months / 12 : covered ? fullYears + (months >= 6 ? 1 : 0) : fullYears;
            const divisor = covered ? 26 : 30;
            let amount = (15 / divisor) * salary * years;
            const capped = ceiling > 0 && amount > ceiling;
            if (capped) amount = ceiling;
            const eligible = fixedTerm ? fullYears >= 1 : fullYears >= 5;
            const shown = Math.round(years * 100) / 100;
            show(eligible ? 'Estimated gratuity' : 'Usually not yet eligible', inr(amount), [
                ['Formula', `15 ÷ ${divisor} × ${inr(salary)} × ${shown} years`],
                ['Years counted', `${shown} (${fullYears} years ${months} months of service${fixedTerm ? ', pro rata' : ''})`],
                ...(capped ? [['Limited to the ceiling', inr(ceiling)]] : []),
                ['Eligibility', eligible
                    ? (fixedTerm ? 'One year on a fixed-term contract met' : 'Five years of continuous service met (check your policy)')
                    : (fixedTerm ? 'Needs one year on the fixed-term contract' : 'Needs five years of continuous service, except on death or disablement')],
            ]);
        },
        ctc() {
            // Statutory figures come from App\Domain\Website\Support\CalculatorRules (data-rules, data-states): the rule
            // versions in force today. The arithmetic is resources/js/statutory-math.js, tested against the payroll engine.
            const r = { ...RULE_DEFAULTS, ...rules };
            r.pf_employer_rate ??= r.pf_rate;
            const pct = (rate) => `${+(rate * 100).toFixed(2)}%`;
            const monthNames = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            const monthly = num('ctc') / 12;
            // Every component in whole rupees, as HumIQ pays them (WholeRupees).
            const basic = wholeRupee((monthly * num('basic_pct')) / 100);
            const hra = wholeRupee((basic * num('hra_pct')) / 100);

            // Wages under the Labour Codes: basic + DA, plus the allowances above half of all pay. PF, ESI and the gratuity
            // provision are on them; all the employer pays by law and (inside CTC) the gratuity come out of CTC, as in the
            // application (statutory-math.js settleCtc).
            const states = (() => {
                try {
                    return JSON.parse(box.dataset.states || '{}');
                } catch {
                    return {};
                }
            })();
            const code = field('state')?.value || '';
            const state = code ? states[code] : null;
            const gratuityInCtc = Boolean(field('gratuity_in_ctc')?.checked);
            const input = { monthly, basic, cap: Boolean(field('pf_cap')?.checked), gratuityInCtc, esiOn: Boolean(field('esi_on')?.checked), disability: Boolean(field('esi_disability')?.checked), lwf: state?.lwf || null };
            const capBox = field('pf_cap');

            // PF is compulsory up to the wage ceiling; only an employee whose PF wages are above it at joining (an
            // "excluded employee") may stay out.
            const asMember = settleCtc({ ...input, member: true }, r);
            const optOutBox = field('pf_opt_out');
            const canOptOut = asMember.wages > r.pf_ceiling;
            if (optOutBox) {
                optOutBox.disabled = !canOptOut;
                if (!canOptOut) optOutBox.checked = false;
            }
            const hint = box.querySelector('[data-ps-hint="pf_opt_out"]');
            if (hint) {
                hint.dataset.text ??= hint.textContent;
                hint.textContent = canOptOut ? hint.dataset.text : `Not available: PF wages of ${inr(asMember.wages)} are within the ${inr(r.pf_ceiling)} ceiling, so PF is compulsory.`;
            }
            const optedOut = canOptOut && Boolean(optOutBox?.checked);
            if (capBox) capBox.disabled = optedOut;
            const { gross, wages, pfWage, pf, pfEmployer, pfCharges, gratuity, covered, esiEmployer, esiEmployee, esiExempt, esiLimit, lwfMonth, lwfYear } = optedOut ? settleCtc({ ...input, member: false }, r) : asMember;
            const special = Math.max(0, gross - basic - hra);

            // Professional tax and LWF: only once the state is chosen (above), as payroll works them out.
            // A typical month is April (no special February or March amounts); the year's total shows the rest.
            const typical = 4;
            const year = [...Array(12).keys()].map((i) => i + 1);
            let pt = 0;
            let ptRow = ['Professional tax', 'Choose the state to include it'];
            let ptYearRow = null;
            let lwfEmployee = 0;
            let lwfRows = [['Labour welfare fund', 'Choose the state to include it']];
            if (state) {
                if (state.pt === false) ptRow = ['Professional tax', `None in ${state.name}`];
                else if (!state.pt) ptRow = ['Professional tax', `${state.name} levies it; no rule version is held yet`];
                else {
                    const months = year.map((m) => ptFor(state.pt, gross, m));
                    const total = months.reduce((a, b) => a + b, 0);
                    pt = months[typical - 1];
                    ptRow = [`Professional tax (${state.name})`, '− ' + inr(pt)];
                    const special = year.filter((m) => months[m - 1] !== pt && months[m - 1] > 0).map((m) => `${inr(months[m - 1])} in ${monthNames[m - 1]}`);
                    if (total > 0 && (pt === 0 || special.length)) ptYearRow = ['Professional tax in the year', `${inr(total)}${special.length ? ` (${special.join(', ')})` : ''}`];
                }
                if (state.lwf === false) lwfRows = [['Labour welfare fund', `None in ${state.name}`]];
                else if (!state.lwf) lwfRows = [['Labour welfare fund', `${state.name} has one; no rule version is held yet`]];
                else {
                    const due = year.map((m) => ({ m, lwf: lwfFor(state.lwf, gross, m) })).filter((x) => x.lwf);
                    const inTypical = due.find((x) => x.m === typical);
                    lwfEmployee = inTypical ? inTypical.lwf.ee : 0;
                    if (!due.length) lwfRows = [['Labour welfare fund', 'Nothing due at this pay']];
                    else if (inTypical) lwfRows = [[`Labour welfare fund (${state.name})`, '− ' + inr(lwfEmployee)]];
                    else {
                        const when = due.map((x) => monthNames[x.m - 1]).join(' and ');
                        lwfRows = [[`Labour welfare fund (${state.name})`, `${inr(due[0].lwf.ee)} in ${when} (employer ${inr(due[0].lwf.er)})`]];
                    }
                }
            }

            const inHand = Math.max(0, gross - pf - esiEmployee - pt - lwfEmployee);
            const rows = [
                ['Basic', inr(basic)],
                ['HRA', inr(hra)],
                ['Special allowance', inr(special)],
                ['Gross pay', inr(gross), true],
                ['Wages under the Labour Codes', inr(wages)],
                optedOut ? ['PF', 'Opted out (not a member)'] : [`Employee PF (${pct(r.pf_rate)} of ${inr(pfWage)})`, '− ' + inr(pf)],
            ];
            if (!covered) rows.push(['ESI', input.esiOn ? `Not covered: wages of ${inr(wages)} are above ${inr(esiLimit)}` : 'Establishment not covered']);
            else if (esiExempt) rows.push([`Employee ESI (nil up to ₹${r.esi_exempt_daily} a day)`, inr(0)]);
            else rows.push([`Employee ESI (${pct(r.esi_employee)} of ${inr(wages)})`, '− ' + inr(esiEmployee)]);
            rows.push(ptRow);
            if (ptYearRow) rows.push(ptYearRow);
            rows.push(...lwfRows);
            if (!optedOut) rows.push([`Employer PF in CTC (${pct(r.pf_employer_rate)})`, inr(pfEmployer)]);
            if (pfCharges) rows.push([`PF administration and EDLI in CTC (${pct(r.pf_admin_rate + r.edli_rate)})`, inr(pfCharges)]);
            if (covered) rows.push([`Employer ESI in CTC (${pct(r.esi_employer)})`, inr(esiEmployer)]);
            if (lwfMonth) rows.push([`Employer LWF in CTC (${inr(lwfYear)} a year)`, inr(lwfMonth)]);
            rows.push(gratuityInCtc ? [`Gratuity in CTC (${pct(r.gratuity)} of wages)`, inr(gratuity)] : [`Gratuity over and above CTC (${pct(r.gratuity)} of wages)`, inr(gratuity)]);
            rows.push(['Monthly CTC', inr(monthly), true]);
            show(state ? 'Estimated regular monthly take-home, before income tax' : 'Estimated regular monthly take-home, before income tax, PT and LWF', inr(inHand), rows);
        },
        leave_encashment() {
            const divisor = Number(field('divisor')?.value || 30);
            const perDay = num('salary') / divisor;
            const days = num('days');
            show('Estimated encashment', inr(perDay * days), [
                ['Per-day pay', `${inr(num('salary'))} ÷ ${divisor} = ${inr(perDay)}`],
                ['Days encashed', String(days)],
            ]);
        },
        notice() {
            const resigned = field('resigned')?.value;
            if (!resigned) return show('Last working day', '—', []);
            const due = Math.max(0, num('notice_days') - num('waived'));
            const last = new Date(`${resigned}T00:00:00`);
            last.setDate(last.getDate() + due);
            const iso = localIso(last);
            const rows = [['Notice to serve', `${due} days after ${longDate(resigned)}`]];
            const leaving = field('leaving')?.value;
            if (leaving) {
                const short = Math.max(0, Math.round((last - new Date(`${leaving}T00:00:00`)) / 86400000));
                rows.push(['Days not served', String(short)]);
                rows.push(['Estimated recovery', inr((num('salary') / 30) * short), true]);
            }
            show('Last working day', longDate(iso), rows);
        },
    };
    // Owner, 2026-11-29: income tax, PF and statutory bonus "as per latest compliance". The figures are the rule versions
    // in force (CalculatorRules::forBlock → data-rules) or those an administrator set on the page; the arithmetic is
    // resources/js/statutory-math.js, held to payroll by CalculatorParityTest.
    const pct = (rate) => `${+(Number(rate) * 100).toFixed(2)}%`;
    const json = (value) => {
        try {
            return JSON.parse(value || '{}');
        } catch {
            return {};
        }
    };
    Object.assign(calculators, {
        income_tax() {
            const ages = { below60: 30, senior: 65, super_senior: 85 };
            const age = ages[field('age')?.value] ?? 30;
            const input = {
                salary: num('salary'), basicDa: num('basic'), other: num('other'), npsEmployer: num('nps_employer'), government: Boolean(field('government')?.checked),
                hra: num('hra'), rent: num('rent'), metro: Boolean(field('metro')?.checked), pt: num('pt'),
                c80: num('c80'), nps1b: num('nps1b'), health: num('health'), healthParents: num('health_parents'),
                parentsSenior: Boolean(field('parents_senior')?.checked), homeLoan: num('home_loan'), otherDeductions: num('other_deductions'), age,
            };
            const regimes = { new: taxFor(input, rules, 'new'), old: taxFor(input, rules, 'old') };
            const names = { new: 'New regime', old: 'Old regime' };
            const sections = { '80C': 'Section 80C', '80CCD1B': 'Own NPS, 80CCD(1B)', '80D': 'Health insurance, 80D', '80CCD2': 'Employer NPS, 80CCD(2)', '80E': 'Other deductions (80E, 80G, 80TTA)' };
            const lower = regimes.new.annual_tax <= regimes.old.annual_tax ? 'new' : 'old';
            const saving = Math.abs(regimes.new.annual_tax - regimes.old.annual_tax);
            const detail = (key) => {
                const t = regimes[key];
                const p = rules[key] || {};
                const rebateLimit = Number(p.rebate_income_limit || 0);
                return [
                    [names[key], '', 'head'],
                    [t.gross > input.salary ? 'Salary with employer NPS' : 'Salary', inr(t.gross)],
                    ...(t.hraExempt ? [['HRA exemption', '− ' + inr(t.hraExempt)]] : []),
                    ['Standard deduction', '− ' + inr(t.standard)],
                    ...(t.pt ? [['Professional tax', '− ' + inr(t.pt)]] : []),
                    ...(t.other ? [['Other income', '+ ' + inr(t.other)]] : []),
                    ...(t.housePropertyLoss ? [['Home-loan interest', '− ' + inr(t.housePropertyLoss)]] : []),
                    ...Object.entries(t.deductions).map(([section, amount]) => [sections[section] || section, '− ' + inr(amount)]),
                    ['Taxable income', inr(t.taxable), true],
                    ['Tax on the slabs', inr(t.tax + t.rebate)],
                    ...(t.rebate ? [[t.taxable > rebateLimit ? 'Marginal relief on the rebate' : `Rebate (income up to ${inr(rebateLimit)})`, '− ' + inr(t.rebate)]] : []),
                    ...(t.surcharge ? [['Surcharge', '+ ' + inr(t.surcharge)]] : []),
                    ...(t.cess ? [[`Health and education cess (${pct(rules.cess_rate)})`, '+ ' + inr(t.cess)]] : []),
                    ['Tax for the year', inr(t.annual_tax), true],
                    ['A month, spread over 12', inr(t.annual_tax / 12)],
                ];
            };
            const year = box.dataset.taxYear ? `Tax year ${box.dataset.taxYear}: ` : '';
            show(saving === 0 ? `${year}the same tax in both regimes` : `${year}lower tax in the ${lower} regime, ${inr(saving)} a year less`, inr(regimes[lower].annual_tax), [
                ['New regime', inr(regimes.new.annual_tax), lower === 'new' && saving > 0],
                ['Old regime', inr(regimes.old.annual_tax), lower === 'old' && saving > 0],
                ...detail(lower),
                ...detail(lower === 'new' ? 'old' : 'new'),
            ]);
        },
        pf() {
            const r = { ...PF_DEFAULTS, ...rules };
            const wages = num('wages');
            const age = num('age');
            const retire = Math.max(age, num('retire_age'));
            const cap = Boolean(field('pf_cap')?.checked);
            const vpfRate = Math.min(100, num('vpf'));
            const rate = num('interest');
            const epsMember = field('eps_member')?.checked !== false;
            const month = pfMonth({ wages, cap, age, epsMember }, r);
            const vpf = Math.round(wages * vpfRate) / 100;
            const p = pfProjection({ wages, age, retireAge: retire, balance: num('balance'), increase: num('increase'), rate, cap, vpfRate, epsMember }, r);
            const years = Math.floor(p.months / 12);
            const months = p.months % 12;
            show(p.months ? `Estimated PF balance at ${retire}` : 'PF balance today', inr(p.balance), [
                ['This month', '', 'head'],
                [cap && wages > r.wage_ceiling ? `PF wages, restricted to the ${inr(r.wage_ceiling)} ceiling` : 'PF wages', inr(month.base)],
                [`Employee PF (${pct(r.employee_rate)})`, inr(month.employee)],
                ...(vpf ? [[`Voluntary PF (${vpfRate}% of wages)`, inr(vpf)]] : []),
                [`Employer PF (${pct(r.employer_rate)})`, inr(month.employer)],
                [!epsMember ? 'Pension (EPS): not a member' : age >= 58 ? 'Pension (EPS): none from age 58' : `Of which pension, EPS (${pct(r.eps_rate)} of wages up to ${inr(r.eps_wage_ceiling)})`, inr(month.eps)],
                ['Of which to the PF account', inr(month.epf)],
                ['Into the PF account each month', inr(month.employee + month.epf + vpf), true],
                [`EDLI insurance (${pct(r.edli_rate)}), the employer's cost`, inr(month.edli)],
                [`Administration charge (${pct(r.admin_rate)}), the employer's cost`, inr(month.admin)],
                ...(p.months ? [
                    [`From now to ${retire}`, '', 'head'],
                    ['Time to retirement', `${years} years${months ? ` ${months} months` : ''}`],
                    ['Balance today', inr(num('balance'))],
                    ['Your contributions', inr(p.employee + p.vpf)],
                    ["The employer's contributions to the account", inr(p.employer)],
                    [`Interest at ${rate}% a year`, inr(p.interest)],
                    [`PF balance at ${retire}`, inr(p.balance), true],
                    ['Pension (EPS) contributions, kept in the pension fund', inr(p.eps)],
                ] : []),
            ]);
        },
        bonus() {
            const r = { ...BONUS_DEFAULTS, ...rules };
            const table = json(box.dataset.wages);
            const code = field('mw_state')?.value || '';
            const skill = field('mw_skill')?.value || 'unskilled';
            const wageBox = field('minimum_wage');
            const hint = box.querySelector('[data-ps-hint="minimum_wage"]');
            const held = code ? table[code] : null;
            // Choosing a state or skill fills in its minimum wage; the visitor may still type their own.
            const key = `${code}|${skill}`;
            if (wageBox && box.dataset.wageKey !== key) {
                box.dataset.wageKey = key;
                wageBox.value = held && held[skill] ? String(held[skill]) : '';
            }
            if (hint) {
                hint.dataset.text ??= hint.textContent;
                hint.textContent = !code ? hint.dataset.text
                    : !held || !held[skill] ? `No ${skill.replace('_', '-')} minimum wage is held for ${held?.name || 'this state'}: type it from the state's latest notification.`
                    : `${held.name}, ${skill.replace('_', '-')}: ${inr(held[skill])} a month${held.from ? ` from ${longDate(held.from)}` : ''}${held.category ? ` (${held.category})` : ''}. `
                        + (held.basis === 'secondary' ? 'From a secondary source: check it against the notification before paying.' : 'Check the latest notification before paying.');
            }
            const wages = num('wages');
            const months = Math.min(12, num('months'));
            const rate = Math.min(Number(r.maximum_rate), Math.max(Number(r.minimum_rate), num('rate') / 100));
            const res = bonusFor({ wages, months, worked: Boolean(field('worked')?.checked), rate, minimumWage: num('minimum_wage') }, r);
            const why = !res.eligible
                ? (wages > r.eligibility_ceiling ? `Wages above ${inr(r.eligibility_ceiling)} a month` : `Fewer than ${r.minimum_days} days' work in the year`)
                : null;
            show(res.eligible ? 'Statutory bonus for the year' : 'Not eligible for statutory bonus', res.eligible ? inr(res.bonus) : '—', [
                ['Eligibility', why || `Wages up to ${inr(r.eligibility_ceiling)} a month and ${r.minimum_days} days' work: met`],
                ['Bonus worked out on', `${inr(res.monthly)} a month (wages, at most ${inr(res.cap)}${res.raisedByMinimumWage ? ', the minimum wage' : ''})`],
                ['Wages for bonus in the year', `${inr(res.monthly)} × ${months} = ${inr(res.bonusWages)}`],
                [`Minimum bonus (${pct(r.minimum_rate)}, at least ${inr(r.minimum_amount)})`, inr(res.minimum)],
                [`Maximum bonus (${pct(r.maximum_rate)})`, inr(res.maximum)],
                ...(res.eligible ? [[`Bonus at ${pct(rate)}`, inr(res.bonus), true]] : []),
                ['Pay by', `Within ${r.payment_within_months} months of the accounting year's close`],
            ]);
        },
    });
    const run = () => (calculators[kind] || calculators.gratuity)();
    box.querySelectorAll('[data-field]').forEach((i) => i.addEventListener('input', run));
    box.querySelectorAll('select[data-field], input[type="checkbox"]').forEach((i) => i.addEventListener('change', run));
    run();
});

/* ------------------------------------------------------------------ Contact form: mobile number verified by an SMS code */
document.querySelectorAll('[data-ps-enquiry][data-phone-mode="verify"]').forEach((form) => {
    const box = form.querySelector('[data-ps-phone]');
    if (!box) return;
    const $ = (sel) => box.querySelector(sel);
    const country = $('[data-ps-country]');
    const number = $('[data-ps-number]');
    const sendBtn = $('[data-ps-send]');
    const otp = $('[data-ps-otp]');
    const code = $('[data-ps-code]');
    const verifyBtn = $('[data-ps-verify]');
    const resendBtn = $('[data-ps-resend]');
    const timer = $('[data-ps-timer]');
    const masked = $('[data-ps-masked]');
    const tokenInput = $('[data-ps-token]');
    const verified = $('[data-ps-verified]');
    const status = $('[data-ps-phone-status]');
    const csrf = form.querySelector('input[name="_token"]')?.value ?? '';
    const initialHelp = status.textContent;
    let pending = '';
    let countdown = null;
    let lastWrong = '';

    const say = (text, tone = '') => {
        status.textContent = text;
        status.dataset.tone = tone;
    };
    const post = async (url, body) => {
        const response = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            body: JSON.stringify(body),
        });
        let data = {};
        try {
            data = await response.json();
        } catch (e) {
            /* no body */
        }
        if (!response.ok) {
            const first = data.errors ? Object.values(data.errors)[0]?.[0] : null;
            throw new Error(data.message && !data.errors ? data.message : first || data.message || 'Something went wrong. Please try again.');
        }
        return data;
    };
    const startTimer = (seconds) => {
        clearInterval(countdown);
        let left = seconds;
        resendBtn.disabled = true;
        timer.textContent = `in ${left}s`;
        countdown = setInterval(() => {
            left -= 1;
            if (left <= 0) {
                clearInterval(countdown);
                resendBtn.disabled = false;
                timer.textContent = '';
            } else {
                timer.textContent = `in ${left}s`;
            }
        }, 1000);
    };
    const reset = () => {
        clearInterval(countdown);
        pending = '';
        tokenInput.value = '';
        otp.hidden = true;
        verified.hidden = true;
        sendBtn.hidden = false;
        sendBtn.disabled = false;
        number.readOnly = false;
        box.classList.remove('is-verified');
        say(initialHelp);
    };
    const send = async () => {
        if (!number.value.trim()) {
            say('Enter your mobile number first.', 'error');
            number.focus();
            return;
        }
        sendBtn.disabled = true;
        resendBtn.disabled = true;
        say('Sending the code…');
        try {
            const data = await post(form.dataset.codeUrl, { country: country.value, phone: number.value });
            pending = data.token;
            lastWrong = '';
            masked.textContent = data.masked;
            otp.hidden = false;
            sendBtn.hidden = true;
            code.value = '';
            code.focus();
            startTimer(data.resend_in || 30);
            say(data.debug_code ? `Test server: no SMS provider is set up, so here is the code: ${data.debug_code}` : `Code sent to ${data.masked}. It is valid for ${Math.round((data.expires_in || 600) / 60)} minutes.`, data.debug_code ? 'info' : 'ok');
        } catch (error) {
            sendBtn.disabled = false;
            resendBtn.disabled = false;
            say(error.message, 'error');
        }
    };
    const verify = async () => {
        if (verifyBtn.disabled) return;
        if (!pending) return send();
        if (!code.value.trim()) {
            say('Enter the code from the text message.', 'error');
            code.focus();
            return;
        }
        if (code.value === lastWrong) {
            say('That code is not right. Check the text message and try again.', 'error');
            return;
        }
        verifyBtn.disabled = true;
        try {
            await post(form.dataset.verifyUrl, { token: pending, code: code.value });
            clearInterval(countdown);
            tokenInput.value = pending;
            otp.hidden = true;
            verified.hidden = false;
            number.readOnly = true;
            box.classList.add('is-verified');
            say('');
        } catch (error) {
            lastWrong = code.value;
            say(error.message, 'error');
            code.select();
        } finally {
            verifyBtn.disabled = false;
        }
    };

    sendBtn.addEventListener('click', send);
    resendBtn.addEventListener('click', send);
    verifyBtn.addEventListener('click', verify);
    code.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            verify();
        }
    });
    code.addEventListener('input', () => {
        code.value = code.value.replace(/\D/g, '');
        if (code.value.length >= Number(code.dataset.length || 6) && pending) verify();
    });
    $('[data-ps-change]').addEventListener('click', () => {
        reset();
        number.focus();
    });
    number.addEventListener('input', () => (tokenInput.value || pending) && reset());
    country.addEventListener('change', () => (tokenInput.value || pending) && reset());
    number.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && !tokenInput.value) {
            e.preventDefault();
            send();
        }
    });
    form.addEventListener('submit', (e) => {
        if (!tokenInput.value) {
            e.preventDefault();
            say(pending ? 'Enter the code we sent to verify your mobile number.' : 'Verify your mobile number: press Send code.', 'error');
            (pending ? code : sendBtn).focus();
        }
    });
});

/* ------------------------------------------------------------------ Contact form: work e-mail only (the server checks too) */
/*
 * No hint under the field (owner, 2026-11-29): a personal address (Gmail, Yahoo, …) raises a notification instead,
 * a bubble under the box, and the box turns red until the visitor types a company address.
 */
document.querySelectorAll('[data-ps-enquiry][data-work-email]').forEach((form) => {
    let rule;
    try {
        rule = JSON.parse(form.dataset.workEmail);
    } catch (e) {
        return;
    }
    const input = form.querySelector('input[name="email"]');
    if (!input) return;
    const personal = (value) => {
        const at = value.lastIndexOf('@');
        if (at < 0) return false;
        const domain = value.slice(at + 1).trim().toLowerCase().replace(/\.$/, '');
        if (!domain) return false;
        if (rule.domains.includes(domain)) return true;
        return rule.families.includes(domain.split('.')[0]) && domain.split('.').length - 1 <= 2;
    };

    // The notification: a bubble under the e-mail box (over the form, so nothing below moves).
    const note = document.createElement('div');
    note.className = 'ps-email-note';
    note.id = 'enq-email-note';
    note.setAttribute('role', 'alert');
    note.hidden = true;
    note.innerHTML = '<span class="ps-email-note-icon" aria-hidden="true"><svg viewBox="0 0 20 20" fill="currentColor"><path d="M3 4a2 2 0 0 0-2 2v1.16l8.55 4.28a1 1 0 0 0 .9 0L19 7.16V6a2 2 0 0 0-2-2H3Z"/><path d="m19 8.84-7.67 3.84a3 3 0 0 1-2.66 0L1 8.84V14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V8.84Z"/></svg></span>'
        + '<p><b>Use your official e-mail ID</b><span></span></p>'
        + '<button type="button" class="ps-email-note-close" aria-label="Dismiss"><svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z"/></svg></button>';
    note.querySelector('p span').textContent = rule.notice || rule.message;
    (input.closest('[data-ps-email-field]') || input.parentElement).appendChild(note);
    const describedBy = (input.getAttribute('aria-describedby') || '').trim();
    let timer;
    const hide = () => {
        clearTimeout(timer);
        note.classList.remove('is-on');
        input.setAttribute('aria-describedby', describedBy);
        timer = setTimeout(() => { note.hidden = true; }, 200);
    };
    const show = () => {
        clearTimeout(timer);
        note.hidden = false;
        input.setAttribute('aria-describedby', `${describedBy} enq-email-note`.trim());
        requestAnimationFrame(() => note.classList.add('is-on'));
        timer = setTimeout(hide, 8000);
    };
    note.querySelector('.ps-email-note-close').addEventListener('click', () => {
        hide();
        input.focus();
    });

    let flagged = false;
    const check = (notify) => {
        const bad = personal(input.value);
        input.setAttribute('aria-invalid', bad ? 'true' : 'false');
        if (bad && notify) show();
        if (!bad && flagged) hide();
        flagged = bad;
        return !bad;
    };
    input.addEventListener('blur', () => check(true));
    input.addEventListener('input', () => flagged && check(false));
    form.addEventListener('submit', (e) => {
        if (!check(true)) {
            e.preventDefault();
            e.stopImmediatePropagation();
            input.focus();
        }
    }, true);
});

/* ------------------------------------------------------------------ Marketing (CMS pass, 2026-11-29) */

/*
 * Where a visitor came from: campaign tags (utm_*), ad click ids and the outside referrer, kept from the first page of
 * the visit (sessionStorage; localStorage too once cookies are accepted, so a lead that converts on a later visit keeps
 * its source). Only sent with the contact form (the hidden attribution field) — never on its own.
 */
const ATTR_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid', 'fbclid', 'msclkid', 'li_fat_id'];
const ATTR_STORE = 'ps-attribution';
const consentKey = 'ps-consent';
const readConsent = () => { try { return localStorage.getItem(consentKey); } catch { return null; } };
const readAttr = () => {
    for (const store of [sessionStorage, localStorage]) {
        try { const v = store.getItem(ATTR_STORE); if (v) return JSON.parse(v); } catch { /* storage off */ }
    }
    return null;
};
const writeAttr = (data, durable) => {
    try { sessionStorage.setItem(ATTR_STORE, JSON.stringify(data)); } catch { /* storage off */ }
    if (durable) { try { localStorage.setItem(ATTR_STORE, JSON.stringify(data)); } catch { /* storage off */ } }
};
(() => {
    const params = new URLSearchParams(window.location.search);
    const tagged = ATTR_KEYS.some((k) => params.get(k));
    let referrer = '';
    try { referrer = document.referrer && new URL(document.referrer).host !== window.location.host ? document.referrer : ''; } catch { referrer = ''; }
    const existing = readAttr();
    if (existing && !tagged) return;
    const data = { landing: window.location.pathname, first_seen: new Date().toISOString().slice(0, 16) };
    ATTR_KEYS.forEach((k) => { const v = params.get(k); if (v) data[k] = v.slice(0, 150); });
    if (referrer) data.referrer = referrer.slice(0, 300);
    writeAttr(data, readConsent() === 'yes');
})();
document.querySelectorAll('[data-ps-enquiry]').forEach((form) => {
    form.addEventListener('submit', () => {
        const field = form.querySelector('[data-ps-attribution]');
        const data = readAttr();
        if (field && data) field.value = JSON.stringify(data).slice(0, 3900);
    });
});

/*
 * Tracking tools (Tracking and consent): only identifiers come from the page (#ps-track); the code below is ours. With
 * the banner in "ask" mode nothing loads until the visitor accepts; "notice" loads straight away and the banner informs;
 * "off" loads with no banner. A sent contact form (data-ps-lead) is reported as a lead.
 */
const trackConfig = (() => { try { return JSON.parse(document.getElementById('ps-track')?.textContent || 'null'); } catch { return null; } })();
const addScript = (src) => { const s = document.createElement('script'); s.async = true; s.src = src; document.head.appendChild(s); };
let trackersLoaded = false;
function loadTrackers() {
    if (trackersLoaded || !trackConfig) return;
    trackersLoaded = true;
    const ids = trackConfig.ids || {};
    window.dataLayer = window.dataLayer || [];
    window.gtag = window.gtag || function gtag() { window.dataLayer.push(arguments); };
    if (ids.gtm_id) {
        window.dataLayer.push({ 'gtm.start': Date.now(), event: 'gtm.js' });
        addScript('https://www.googletagmanager.com/gtm.js?id=' + encodeURIComponent(ids.gtm_id));
    }
    const gtagId = ids.ga4_id || ids.google_ads_id;
    if (gtagId) {
        addScript('https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(gtagId));
        window.gtag('js', new Date());
        if (ids.ga4_id) window.gtag('config', ids.ga4_id);
        if (ids.google_ads_id) window.gtag('config', ids.google_ads_id);
    }
    if (ids.meta_pixel_id && !window.fbq) {
        const fbq = function fbq() { fbq.callMethod ? fbq.callMethod.apply(fbq, arguments) : fbq.queue.push(arguments); };
        fbq.push = fbq; fbq.loaded = true; fbq.version = '2.0'; fbq.queue = [];
        window.fbq = fbq; window._fbq = fbq;
        addScript('https://connect.facebook.net/en_US/fbevents.js');
        window.fbq('init', ids.meta_pixel_id);
        window.fbq('track', 'PageView');
    }
    if (ids.linkedin_partner_id) {
        window._linkedin_data_partner_ids = window._linkedin_data_partner_ids || [];
        window._linkedin_data_partner_ids.push(ids.linkedin_partner_id);
        addScript('https://snap.licdn.com/li.lms-analytics/insight.min.js');
    }
    if (ids.clarity_id && !window.clarity) {
        window.clarity = function clarity() { (window.clarity.q = window.clarity.q || []).push(arguments); };
        addScript('https://www.clarity.ms/tag/' + encodeURIComponent(ids.clarity_id));
    }
    if (document.querySelector('[data-ps-lead]')) {
        window.dataLayer.push({ event: 'generate_lead' });
        if (ids.ga4_id || ids.google_ads_id) window.gtag('event', 'generate_lead');
        if (window.fbq) window.fbq('track', 'Lead');
    }
}
const banner = document.querySelector('[data-ps-consent]');
function setConsent(choice) {
    try { localStorage.setItem(consentKey, choice); } catch { /* storage off */ }
    if (choice === 'yes') {
        const data = readAttr();
        if (data) writeAttr(data, true);
        loadTrackers();
    }
    if (banner) banner.hidden = true;
}
if (trackConfig) {
    const mode = trackConfig.consent || 'ask';
    const choice = readConsent();
    if (mode === 'off' || mode === 'notice' || choice === 'yes') loadTrackers();
    if (banner && mode !== 'off' && !choice) banner.hidden = false;
    banner?.querySelectorAll('[data-ps-consent-choice]').forEach((button) => button.addEventListener('click', () => setConsent(button.dataset.psConsentChoice === 'yes' ? 'yes' : 'no')));
    document.querySelectorAll('[data-ps-consent-open]').forEach((button) => button.addEventListener('click', () => {
        if (!banner) return;
        banner.hidden = false;
        banner.querySelector('button')?.focus();
    }));
}

/* Video sections: the player (youtube-nocookie / Vimeo with do-not-track) loads only when the visitor presses play. */
document.querySelectorAll('[data-ps-video]').forEach((link) => {
    link.addEventListener('click', (event) => {
        const src = link.dataset.psVideo || '';
        if (!/^https:\/\/(www\.youtube-nocookie\.com\/embed\/|player\.vimeo\.com\/video\/)/.test(src)) return;
        event.preventDefault();
        const frame = document.createElement('iframe');
        frame.src = src;
        frame.title = link.dataset.title || 'Video';
        frame.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen';
        frame.allowFullscreen = true;
        frame.referrerPolicy = 'strict-origin-when-cross-origin';
        frame.className = 'ps-video-player';
        link.replaceWith(frame);
    });
});
