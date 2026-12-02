/*
 * In-page lists for native dropdowns (2026-12-02). A native <select> opens the browser's own popup window. On Linux
 * desktops (Chrome or Firefox under Wayland) that window can close as soon as the pointer moves onto it, so no option
 * can be picked with the mouse (owner report: the master upload name review; "fix it for all the drop down").
 *
 * On mouse and touchpad devices every single-choice <select> in the panel opens this list instead, drawn in the page.
 * The <select> stays the field: its value, its events, wire:model / x-model, validation and form submit are untouched.
 * The list only sets the chosen option and fires input and change, as a pick in the native popup would. Focus stays on
 * the <select> throughout (so focus traps in modals and wire:model.blur behave as before); typing filters long lists.
 * Phones and tablets keep their native pickers; a <select data-pos-native> opts out.
 */
const fine = window.matchMedia('(pointer: fine)');
const FILTER_FROM = 9; // options before the list shows its filter line
let seq = 0;
let state = null;

const eligible = (el) => el instanceof HTMLSelectElement && !el.multiple && !(el.size > 1) && !el.disabled && !el.hasAttribute('data-pos-native') && fine.matches;

const labelOf = (select) => select.getAttribute('aria-label') || select.labels?.[0]?.textContent?.trim() || 'Options';

const visibleItems = () => state.items.filter((item) => !item.el.hidden);

const setActive = (item, scroll = true) => {
    state.items.forEach((i) => i.el.classList.toggle('is-active', i === item));
    state.active = item ?? null;
    if (item) {
        state.select.setAttribute('aria-activedescendant', item.el.id);
        if (scroll) item.el.scrollIntoView({ block: 'nearest' });
    } else {
        state.select.removeAttribute('aria-activedescendant');
    }
};

const filter = () => {
    const query = state.query.toLowerCase();
    let shown = 0;
    state.items.forEach((item) => {
        item.el.hidden = query !== '' && !item.text.toLowerCase().includes(query);
        if (!item.el.hidden) shown++;
    });
    state.groups.forEach((group) => { group.el.hidden = group.items.every((i) => i.el.hidden); });
    state.empty.hidden = shown > 0;
    if (state.filterLine) {
        state.filterText.textContent = state.query === '' ? 'Type to filter' : state.query;
        state.filterLine.classList.toggle('is-typed', state.query !== '');
        state.filterCount.textContent = `${shown} of ${state.items.length}`;
    }
    const first = visibleItems().find((i) => !i.option.disabled);
    if (!state.active || state.active.el.hidden) setActive(first);
    place();
};

const render = () => {
    const { select, list } = state;
    list.replaceChildren();
    state.items = [];
    state.groups = [];
    const add = (option, parent) => {
        const el = document.createElement('li');
        el.id = `pos-sel-${state.id}-${option.index}`;
        el.className = 'pos-sel-opt';
        el.setAttribute('role', 'option');
        el.setAttribute('aria-selected', option.selected ? 'true' : 'false');
        if (option.disabled) el.setAttribute('aria-disabled', 'true');
        if (option.value === '') el.classList.add('is-placeholder');
        el.textContent = option.label || option.textContent || ' ';
        parent.appendChild(el);
        const item = { el, option, text: el.textContent };
        state.items.push(item);

        return item;
    };
    [...select.children].forEach((child) => {
        if (child instanceof HTMLOptGroupElement) {
            const head = document.createElement('li');
            head.className = 'pos-sel-group';
            head.setAttribute('role', 'presentation');
            head.textContent = child.label;
            list.appendChild(head);
            state.groups.push({ el: head, items: [...child.children].filter((o) => o instanceof HTMLOptionElement).map((o) => add(o, list)) });
        } else if (child instanceof HTMLOptionElement && !child.hidden) {
            add(child, list);
        }
    });
    const empty = document.createElement('li');
    empty.className = 'pos-sel-empty';
    empty.setAttribute('role', 'presentation');
    empty.textContent = 'No option matches';
    empty.hidden = true;
    list.appendChild(empty);
    state.empty = empty;
    state.active = null;
    filter();
    setActive(state.items.find((i) => i.option.selected && !i.el.hidden) ?? visibleItems().find((i) => !i.option.disabled));
};

function place() {
    if (!state) return;
    const { select, pop } = state;
    if (!select.isConnected || select.disabled) return close();
    const r = select.getBoundingClientRect();
    if (r.width === 0 || r.bottom < 0 || r.top > window.innerHeight) return close();
    const gap = 4;
    const margin = 8;
    const below = window.innerHeight - r.bottom - margin - gap;
    const above = r.top - margin - gap;
    pop.style.setProperty('--pos-sel-max', '20rem');
    const natural = state.list.scrollHeight + (state.filterLine?.offsetHeight ?? 0) + 8;
    const up = below < Math.min(natural, 200) && above > below;
    const room = Math.max(120, up ? above : below);
    pop.style.setProperty('--pos-sel-max', `${Math.max(96, Math.min(320, room - (state.filterLine?.offsetHeight ?? 0) - 8))}px`);
    pop.style.minWidth = `${Math.round(r.width)}px`;
    const width = pop.offsetWidth;
    pop.style.left = `${Math.round(Math.max(margin, Math.min(r.left, window.innerWidth - width - margin)))}px`;
    pop.style.top = `${Math.round(up ? r.top - gap - pop.offsetHeight : r.bottom + gap)}px`;
    pop.dataset.side = up ? 'top' : 'bottom';
}

function close(refocus = false) {
    if (!state) return;
    const { select, pop, observer } = state;
    observer.disconnect();
    pop.remove();
    select.removeAttribute('aria-activedescendant');
    select.setAttribute('aria-expanded', 'false');
    select.removeAttribute('aria-controls');
    state = null;
    if (refocus && select.isConnected) select.focus({ preventScroll: true });
}

const pick = (item) => {
    if (!state || !item || item.option.disabled) return;
    const select = state.select;
    const changed = select.selectedIndex !== item.option.index;
    select.selectedIndex = item.option.index;
    close(true);
    if (changed) {
        select.dispatchEvent(new Event('input', { bubbles: true }));
        select.dispatchEvent(new Event('change', { bubbles: true }));
    }
};

const open = (select) => {
    close();
    const id = ++seq;
    const pop = document.createElement('div');
    pop.className = 'pos-sel-pop';
    const list = document.createElement('ul');
    list.className = 'pos-sel-list';
    list.id = `pos-sel-${id}`;
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-label', labelOf(select));
    let filterLine = null;
    let filterText = null;
    let filterCount = null;
    if (select.options.length >= FILTER_FROM) {
        filterLine = document.createElement('div');
        filterLine.className = 'pos-sel-filter';
        filterLine.setAttribute('aria-hidden', 'true');
        filterText = document.createElement('span');
        filterCount = document.createElement('span');
        filterCount.className = 'pos-sel-count';
        filterLine.append(filterText, filterCount);
        pop.appendChild(filterLine);
    }
    pop.appendChild(list);
    // Clicks in the list never reach the page: a filters dropdown or a modal around the <select> stays open.
    ['pointerdown', 'mousedown', 'mouseup', 'click', 'touchstart'].forEach((type) => pop.addEventListener(type, (e) => {
        e.stopPropagation();
        if (type === 'pointerdown' || type === 'mousedown') e.preventDefault(); // focus stays on the <select>
        if (type === 'click') pick(state?.items.find((i) => i.el === e.target.closest('.pos-sel-opt')));
    }));
    pop.addEventListener('mousemove', (e) => {
        const item = state?.items.find((i) => i.el === e.target.closest('.pos-sel-opt'));
        if (item && item !== state.active && !item.option.disabled) setActive(item, false);
    });
    document.body.appendChild(pop);
    // Options can change while the list is open (Livewire): draw them again; a <select> taken away closes it.
    const observer = new MutationObserver(() => {
        if (!state) return;
        if (!select.isConnected || select.disabled) return close();
        render();
    });
    observer.observe(select, { childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ['disabled', 'label', 'hidden'] });
    state = { id, select, pop, list, filterLine, filterText, filterCount, observer, items: [], groups: [], active: null, query: '', empty: null };
    select.setAttribute('aria-expanded', 'true');
    select.setAttribute('aria-controls', list.id);
    render();
};

const move = (step) => {
    const items = visibleItems().filter((i) => !i.option.disabled);
    if (items.length === 0) return;
    const at = items.indexOf(state.active);
    if (step === 'first') return setActive(items[0]);
    if (step === 'last') return setActive(items[items.length - 1]);
    setActive(items[Math.max(0, Math.min(items.length - 1, (at < 0 ? -1 : at) + step))]);
};

// Pressing on a <select> opens the list instead of the browser's popup.
document.addEventListener('mousedown', (e) => {
    if (state && !state.pop.contains(e.target) && e.target !== state.select) close();
    if (e.button !== 0 || !eligible(e.target)) return;
    e.preventDefault();
    const select = e.target;
    if (state?.select === select) return close(true);
    select.focus({ preventScroll: true });
    open(select);
}, true);

document.addEventListener('keydown', (e) => {
    const select = e.target;
    if (!(select instanceof HTMLSelectElement)) return;
    if (!state || state.select !== select) {
        // The keys that open the native popup open the list.
        const opens = e.key === 'Enter' || e.key === ' ' || e.key === 'F4' || (e.altKey && (e.key === 'ArrowDown' || e.key === 'ArrowUp'));
        if (opens && eligible(select) && !e.ctrlKey && !e.metaKey) {
            e.preventDefault();
            open(select);
        }

        return;
    }
    const handled = () => { e.preventDefault(); e.stopPropagation(); };
    switch (e.key) {
        case 'ArrowDown': handled(); return e.altKey ? null : move(1);
        case 'ArrowUp': handled(); return e.altKey ? close(true) : move(-1);
        case 'PageDown': handled(); return move(8);
        case 'PageUp': handled(); return move(-8);
        case 'Home': handled(); return move('first');
        case 'End': handled(); return move('last');
        case 'Enter': handled(); return pick(state.active);
        case 'Escape': handled(); return close(true);
        case 'Tab': return close();
        case 'Backspace':
            handled();
            state.query = state.query.slice(0, -1);
            return filter();
        default:
            if (e.key === ' ' && state.query === '') { handled(); return pick(state.active); }
            if (e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey) {
                handled();
                state.query += e.key;
                filter();
            }
    }
}, true);

document.addEventListener('focusout', (e) => {
    if (state && e.target === state.select) setTimeout(() => { if (state && document.activeElement !== state.select) close(); });
}, true);

let frame = null;
const follow = (e) => {
    if (!state || (e?.target instanceof Node && state.pop.contains(e.target))) return;
    if (!frame) frame = requestAnimationFrame(() => { frame = null; place(); });
};
window.addEventListener('scroll', follow, { passive: true, capture: true });
window.addEventListener('resize', follow);
document.addEventListener('livewire:navigating', () => close());
fine.addEventListener?.('change', () => close());

window.HumIQ = Object.assign(window.HumIQ || {}, { selectList: { open, close, isOpen: () => state !== null } });
