/*
 * Input khusus (Docs/DESIGN.md 18.1–18.3): combo box pengganti <select>, stepper −/+ pengganti panah angka,
 * dan sakelar pengganti kotak centang. Peningkatan bertahap: elemen asli tetap ada di DOM
 * (nilai, form, validasi, event change tetap bekerja), hanya tampilannya yang diganti.
 */
import { blocksKey, nextStepValue, settleText, tidyIntegerText } from './input-math';

const reduceMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
const esc = (value) => String(value ?? '').replace(/[&<>'"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#039;', '"': '&quot;' })[c]);
const CHEVRON = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';
const CHECK = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7"/></svg>';
const SEARCH = '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>';
let uid = 0;
const nextId = (prefix) => `${prefix}-${(uid += 1)}`;

/* ================= Combo box ================= */
const SEARCH_MIN_ITEMS = 8;
const LEAVE_MS = 150;

let panel = null;
let current = null; // { select, trigger, items, visible, active, query, search }
let typeBuffer = '';
let typeTimer = null;

const ensurePanel = () => {
    if (panel) return panel;
    panel = document.createElement('div');
    panel.className = 'ui-select-panel';
    panel.hidden = true;
    document.body.append(panel);
    panel.addEventListener('pointerdown', (event) => {
        // Klik di dalam panel tidak boleh memindahkan fokus dari kolom cari.
        if (!event.target.closest('.ui-select-search input')) event.preventDefault();
    });
    panel.addEventListener('click', (event) => {
        const row = event.target.closest('[data-index]');
        if (row && current) choose(Number(row.dataset.index));
    });
    panel.addEventListener('pointermove', (event) => {
        const row = event.target.closest('[data-index]');
        if (row && current && Number(row.dataset.index) !== current.active) setActive(Number(row.dataset.index), false);
    });
    return panel;
};

const readItems = (select) => {
    const items = [];
    const walk = (node, group) => {
        [...node.children].forEach((child) => {
            if (child.tagName === 'OPTGROUP') { walk(child, child.label); return; }
            if (child.tagName !== 'OPTION') return;
            if (child.value === '' && select.required) return; // placeholder, bukan pilihan
            items.push({
                option: child,
                value: child.value,
                label: child.textContent.trim(),
                meta: child.dataset.meta || '',
                badge: child.dataset.badge || '',
                group: group || '',
                disabled: child.disabled,
            });
        });
    };
    walk(select, '');
    return items;
};

const badgeHtml = (badge) => (badge ? `<span class="badge ${esc(badge.toLowerCase())}">${esc(badge)}</span>` : '');

const updateTrigger = (state) => {
    const { select, trigger } = state;
    const option = select.selectedOptions[0];
    const placeholder = !option || (option.value === '' && select.required);
    const label = option ? option.textContent.trim() : '';
    trigger.querySelector('.ui-select-value').innerHTML = placeholder
        ? `<span class="is-placeholder">${esc(label || 'Pilih')}</span>`
        : `<span class="ui-select-text">${esc(label)}</span>${badgeHtml(option?.dataset.badge)}`;
    trigger.disabled = select.disabled;
};

const matches = (item, query) => {
    if (!query) return true;
    const haystack = `${item.label} ${item.meta} ${item.group} ${item.badge}`.toLowerCase();
    return query.toLowerCase().split(/\s+/).every((part) => haystack.includes(part));
};

const renderList = () => {
    const state = current;
    state.visible = state.items.map((item, index) => ({ item, index })).filter(({ item }) => matches(item, state.query));
    const list = panel.querySelector('.ui-select-list');
    if (!state.visible.length) {
        list.innerHTML = '<div class="ui-select-empty">Tidak ada hasil yang cocok.</div>';
        state.active = -1;
        return;
    }
    let lastGroup = null;
    list.innerHTML = state.visible.map(({ item, index }) => {
        const head = item.group && item.group !== lastGroup ? `<div class="ui-select-group" role="presentation">${esc(item.group)}</div>` : '';
        lastGroup = item.group;
        const selected = item.option.selected;
        const meta = [badgeHtml(item.badge), item.meta ? `<span>${esc(item.meta)}</span>` : ''].join('');
        return `${head}<div class="ui-select-option" role="option" id="${state.id}-o${index}" data-index="${index}" aria-selected="${selected}"${item.disabled ? ' aria-disabled="true"' : ''}>
            <span class="ui-select-option-main"><span class="ui-select-name">${esc(item.label)}</span>${meta ? `<span class="ui-select-meta">${meta}</span>` : ''}</span>
            <span class="ui-select-check">${CHECK}</span></div>`;
    }).join('');
    const selectedRow = state.visible.find(({ item }) => item.option === state.select.selectedOptions[0]);
    setActive(selectedRow ? selectedRow.index : state.visible.find(({ item }) => !item.disabled)?.index ?? -1, true);
};

const setActive = (index, scroll) => {
    const state = current;
    if (!state) return;
    state.active = index;
    panel.querySelectorAll('.ui-select-option.is-active').forEach((row) => row.classList.remove('is-active'));
    const row = panel.querySelector(`[data-index="${index}"]`);
    row?.classList.add('is-active');
    const focusTarget = state.search || panel.querySelector('.ui-select-list');
    if (row) focusTarget.setAttribute('aria-activedescendant', row.id);
    else focusTarget.removeAttribute('aria-activedescendant');
    if (row && scroll) row.scrollIntoView({ block: 'nearest' });
};

const moveActive = (direction) => {
    const state = current;
    const enabled = state.visible.filter(({ item }) => !item.disabled);
    if (!enabled.length) return;
    const position = enabled.findIndex(({ index }) => index === state.active);
    const next = direction === 'first' ? 0 : direction === 'last' ? enabled.length - 1 : Math.max(0, Math.min(enabled.length - 1, position + direction));
    setActive(enabled[position === -1 && typeof direction === 'number' ? (direction > 0 ? 0 : enabled.length - 1) : next].index, true);
};

const place = () => {
    if (!current) return;
    const rect = current.trigger.getBoundingClientRect();
    const width = Math.max(rect.width, 260);
    const left = Math.max(8, Math.min(rect.left, window.innerWidth - width - 8));
    const below = window.innerHeight - rect.bottom - 14;
    const above = rect.top - 14;
    const openAbove = below < 240 && above > below;
    const maxHeight = Math.max(160, Math.min(380, openAbove ? above : below));
    panel.style.width = `${width}px`;
    panel.style.left = `${left}px`;
    panel.style.maxHeight = `${maxHeight}px`;
    panel.classList.toggle('is-above', openAbove);
    if (openAbove) { panel.style.top = 'auto'; panel.style.bottom = `${window.innerHeight - rect.top + 6}px`; }
    else { panel.style.bottom = 'auto'; panel.style.top = `${rect.bottom + 6}px`; }
    panel.style.setProperty('--origin-x', `${Math.max(0, rect.left - left + 24)}px`);
};

const openCombo = (state) => {
    if (state.trigger.disabled) return;
    if (current) closeCombo(false, true);
    ensurePanel();
    current = state;
    state.items = readItems(state.select);
    state.query = '';
    state.id = nextId('ui-select');
    const withSearch = state.items.length >= SEARCH_MIN_ITEMS && state.select.dataset.noSearch === undefined;
    panel.innerHTML = `${withSearch ? `<div class="ui-select-search">${SEARCH}<input type="text" role="combobox" aria-expanded="true" aria-controls="${state.id}-list" aria-autocomplete="list" autocomplete="off" placeholder="Cari…" aria-label="Cari pilihan"></div>` : ''}<div class="ui-select-list" id="${state.id}-list" role="listbox" tabindex="-1"></div>`;
    state.search = panel.querySelector('.ui-select-search input');
    panel.querySelector('.ui-select-list').setAttribute('aria-label', state.trigger.getAttribute('aria-label') || 'Pilihan');
    state.search?.addEventListener('input', () => { state.query = state.search.value; renderList(); });
    panel.classList.remove('is-leaving');
    panel.hidden = false;
    state.trigger.setAttribute('aria-expanded', 'true');
    state.trigger.closest('.ui-select').classList.add('is-open');
    renderList();
    place();
    (state.search || panel.querySelector('.ui-select-list')).focus({ preventScroll: true });
};

const closeCombo = (refocus = true, immediate = false) => {
    const state = current;
    if (!state) return;
    current = null;
    state.trigger.setAttribute('aria-expanded', 'false');
    state.trigger.closest('.ui-select').classList.remove('is-open');
    const done = () => { panel.hidden = true; panel.classList.remove('is-leaving'); };
    if (immediate || reduceMotion()) done();
    else { panel.classList.add('is-leaving'); setTimeout(() => { if (!current) done(); }, LEAVE_MS); }
    if (refocus) state.trigger.focus({ preventScroll: true });
};

const choose = (index) => {
    const state = current;
    const item = state?.items[index];
    if (!item || item.disabled) return;
    const changed = state.select.value !== item.value || state.select.selectedOptions[0] !== item.option;
    item.option.selected = true;
    closeCombo(true);
    updateTrigger(state);
    if (changed) {
        state.select.dispatchEvent(new Event('input', { bubbles: true }));
        state.select.dispatchEvent(new Event('change', { bubbles: true }));
    }
};

// Papan ketik untuk panel yang terbuka (fase capture supaya Esc tidak ikut menutup modal di bawahnya).
window.addEventListener('keydown', (event) => {
    if (!current || panel.hidden) return;
    const stop = () => { event.preventDefault(); event.stopImmediatePropagation(); };
    switch (event.key) {
        case 'Escape': stop(); closeCombo(true); return;
        case 'ArrowDown': stop(); moveActive(1); return;
        case 'ArrowUp': stop(); moveActive(-1); return;
        case 'Home': if (!current.search) { stop(); moveActive('first'); } return;
        case 'End': if (!current.search) { stop(); moveActive('last'); } return;
        case 'Enter': stop(); if (current.active > -1) choose(current.active); return;
        // Fokus kembali ke tombol combo dulu, supaya Tab melanjutkan dari kolom ini (bukan dari panel di ujung halaman).
        case 'Tab': closeCombo(true); return;
        default:
    }
    if (!current.search && event.key.length === 1 && !event.ctrlKey && !event.metaKey && !event.altKey) {
        stop();
        clearTimeout(typeTimer);
        typeBuffer += event.key.toLowerCase();
        typeTimer = setTimeout(() => { typeBuffer = ''; }, 650);
        const hit = current.visible.find(({ item }) => !item.disabled && item.label.toLowerCase().startsWith(typeBuffer));
        if (hit) setActive(hit.index, true);
    }
}, true);

document.addEventListener('pointerdown', (event) => {
    if (!current) return;
    if (panel.contains(event.target) || current.trigger.contains(event.target)) return;
    closeCombo(false);
});
// Hanya perubahan lebar yang menutup panel. Perubahan tinggi (bilah alamat HP menyusut, papan ketik muncul) cukup menggeser panel.
let lastWidth = window.innerWidth;
window.addEventListener('resize', () => {
    if (window.innerWidth !== lastWidth) { lastWidth = window.innerWidth; closeCombo(false, true); return; }
    place();
});
window.addEventListener('scroll', (event) => {
    if (!current || panel.contains(event.target)) return;
    place();
}, true);

const enhanceSelect = (select) => {
    if (select.dataset.uiSelect || select.multiple || select.dataset.native !== undefined) return;
    select.dataset.uiSelect = '1';
    const wrapper = document.createElement('span');
    wrapper.className = 'ui-select';
    select.before(wrapper);
    const trigger = document.createElement('button');
    trigger.type = 'button';
    trigger.className = 'ui-select-trigger';
    trigger.setAttribute('aria-haspopup', 'listbox');
    trigger.setAttribute('aria-expanded', 'false');
    const label = select.labels?.[0];
    const labelText = label ? [...label.childNodes].filter((n) => n.nodeType === 3).map((n) => n.textContent.trim()).join(' ').trim() : '';
    trigger.setAttribute('aria-label', select.getAttribute('aria-label') || labelText || 'Pilihan');
    trigger.innerHTML = `<span class="ui-select-value"></span>${CHEVRON}`;
    wrapper.append(select, trigger);
    select.classList.add('ui-select-native');
    select.tabIndex = -1;
    select.setAttribute('aria-hidden', 'true');

    const state = { select, trigger, items: [], visible: [], active: -1, query: '', id: '', search: null };
    updateTrigger(state);
    trigger.addEventListener('click', () => (current?.trigger === trigger ? closeCombo(true) : openCombo(state)));
    trigger.addEventListener('keydown', (event) => {
        if (['ArrowDown', 'ArrowUp'].includes(event.key) && !current) { event.preventDefault(); openCombo(state); }
    });
    select.addEventListener('change', () => updateTrigger(state));
    // Fokus (mis. dari label atau pesan validasi) diteruskan ke tombol yang terlihat.
    select.addEventListener('focus', () => trigger.focus({ preventScroll: false }));
    new MutationObserver(() => updateTrigger(state)).observe(select, { attributes: true, attributeFilter: ['disabled', 'required'] });
    new MutationObserver(() => updateTrigger(state)).observe(select, { childList: true, subtree: true, characterData: true });
    select.form?.addEventListener('reset', () => setTimeout(() => updateTrigger(state), 0));
};

/* ================= Stepper ================= */
const MINUS = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 12h12"/></svg>';
const PLUS = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 6v12M6 12h12"/></svg>';

const enhanceStepper = (input) => {
    if (input.dataset.stepper !== undefined || input.hasAttribute('data-no-stepper') || input.type !== 'number') return;
    input.dataset.stepper = '1';
    const compact = input.matches('.quantity-input, [data-cart-quantity], .refund-asset-quantity input');
    const wrap = document.createElement('span');
    wrap.className = `ui-stepper${compact ? ' is-compact' : ''}`;
    input.before(wrap);
    const label = input.getAttribute('aria-label') || input.labels?.[0]?.textContent.trim().split('\n')[0] || 'jumlah';
    const makeButton = (dir, icon, text) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'ui-stepper-btn';
        button.dataset.step = String(dir);
        button.setAttribute('aria-label', `${text} ${label.toLowerCase()}`);
        button.title = text;
        button.tabIndex = -1;
        button.innerHTML = icon;
        return button;
    };
    const minus = makeButton(-1, MINUS, 'Kurangi');
    const plus = makeButton(1, PLUS, 'Tambah');
    input.classList.add('ui-stepper-input');
    wrap.append(minus, input, plus);

    const bounds = () => ({
        min: input.min !== '' ? Number(input.min) : -Infinity,
        max: input.max !== '' ? Number(input.max) : Infinity,
        step: Number(input.step) > 0 ? Number(input.step) : 1,
    });
    const sync = () => {
        const { min, max } = bounds();
        const value = parseFloat(input.value);
        minus.disabled = input.disabled || input.readOnly || (!Number.isNaN(value) && value <= min);
        plus.disabled = input.disabled || input.readOnly || (!Number.isNaN(value) && value >= max);
    };
    const bump = (dir) => {
        if (input.disabled || input.readOnly) return;
        const { min, max, step } = bounds();
        const next = nextStepValue({ value: parseFloat(input.value), dir, min, max, step });
        if (String(next) === input.value) return;
        input.value = String(next);
        wrap.classList.remove('is-bumped');
        void wrap.offsetWidth;
        wrap.classList.add('is-bumped');
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
        sync();
    };
    [minus, plus].forEach((button) => {
        button.addEventListener('click', () => { sync(); if (!button.disabled) bump(Number(button.dataset.step)); });
    });
    // Validasi nilai: bilangan bulat dirapikan saat mengetik (tanpa nol di depan, tanpa desimal) dan tidak boleh melebihi max.
    // Saat selesai (change): di bawah min jadi min, di atas max jadi max; kolom jumlah yang dikosongkan kembali ke nilai sahih terakhir.
    const sanitize = () => {
        if (input.validity.badInput) return;
        const tidy = tidyIntegerText(input.value, bounds());
        if (tidy !== null) input.value = tidy;
    };
    const settle = () => {
        const target = settleText(input.value, { ...bounds(), compact, valid: input.dataset.valid });
        if (target !== null) {
            input.value = target;
            input.dispatchEvent(new Event('input', { bubbles: true }));
        }
    };
    // Fase capture pada pembungkus supaya nilai sudah dirapikan/dipotong ke max sebelum listener halaman pada input berjalan.
    wrap.addEventListener('input', () => { sanitize(); sync(); }, true);
    wrap.addEventListener('change', () => { settle(); sync(); }, true);
    input.addEventListener('keydown', (event) => {
        if (blocksKey(event, bounds())) event.preventDefault();
        if (event.key === 'ArrowUp') { event.preventDefault(); bump(1); }
        if (event.key === 'ArrowDown') { event.preventDefault(); bump(-1); }
    });
    // Nilai yang diubah lewat skrip tidak memicu event; segarkan saat pengguna mendekat.
    wrap.addEventListener('pointerenter', sync);
    wrap.addEventListener('focusin', sync);
    new MutationObserver(sync).observe(input, { attributes: true, attributeFilter: ['disabled', 'min', 'max', 'readonly', 'value'] });
    sync();
};

/* ================= Sakelar ================= */
const enhanceSwitch = (input) => {
    if (input.dataset.uiSwitch) return;
    input.dataset.uiSwitch = '1';
    input.setAttribute('role', 'switch');
};

/* ================= Pemasangan ================= */
const enhanceAll = (root = document) => {
    root.querySelectorAll('select:not([data-ui-select])').forEach(enhanceSelect);
    root.querySelectorAll('input[type="number"]:not([data-stepper])').forEach(enhanceStepper);
    root.querySelectorAll('.check-row input[type="checkbox"]:not([data-ui-switch])').forEach(enhanceSwitch);
};

let scheduled = false;
const schedule = () => {
    if (scheduled) return;
    scheduled = true;
    setTimeout(() => { scheduled = false; enhanceAll(); }, 0);
};

const start = () => {
    enhanceAll();
    // Input yang dibuat skrip halaman (mis. keranjang POS, aset refund) ikut ditingkatkan.
    new MutationObserver((records) => {
        if (records.some((record) => [...record.addedNodes].some((node) => node.nodeType === 1 && !node.closest?.('.ui-select-panel')))) schedule();
    }).observe(document.body, { childList: true, subtree: true });
};

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, { once: true });
else start();
