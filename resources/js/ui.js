/*
 * Komponen UI bersama (Docs/DESIGN.md 18, 21, 22, 23, 36). Dimuat semua halaman lewat app.js.
 * - window.notify({ type, title, message, items })      modal notifikasi pengganti banner/toast
 * - window.openConfirmModal({ tone, title, message, details, confirmLabel, icon, keepOpen, groups, summary, wide, align })
 *   Hasil: true/false; bila `groups` punya `aksi` + `nilai` dan tombol aksinya ditekan, hasilnya `nilai` (string).
 * - window.validateForm(form)                             validasi tanpa gelembung browser
 * - animasi keluar otomatis untuk semua .pos-modal (atribut hidden diamati)
 * Logika bisnis tetap di server; berkas ini hanya tampilan.
 */
import { stepMismatchText } from './input-math';

const reduceMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
const escapeHtml = (value) => String(value ?? '').replace(/[&<>'"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#039;', '"': '&quot;' })[c]);
let uid = 0;
const nextId = (prefix) => `${prefix}-${(uid += 1)}`;

/* ---------- Ikon ---------- */
const ICON_PATHS = {
    trash: 'M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7l1-3h4l1 3',
    alert: 'M12 8.5v4.5M12 16.5v.01M10.3 3.9 2.6 17.2A2 2 0 0 0 4.3 20h15.4a2 2 0 0 0 1.7-2.8L13.7 3.9a2 2 0 0 0-3.4 0Z',
    power: 'M12 3v8M6.3 6.6a8 8 0 1 0 11.4 0',
    check: 'm5 12.5 4.5 4.5L19 7',
    cash: 'M3 7h18v10H3zM6.5 12h.01M17.5 12h.01M12 14.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5Z',
    restock: 'M12 4v11M7.5 10.5 12 15l4.5-4.5M4 17v2a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-2',
    close: 'm6 6 12 12M18 6 6 18',
};
const icon = (name) => `<svg viewBox="0 0 24 24" aria-hidden="true"><path d="${ICON_PATHS[name] || ICON_PATHS.alert}"/></svg>`;

const STATUS_MARKS = {
    success: '<path class="status-icon-mark" pathLength="1" d="M16 26.5l6.5 6.5L36.5 19"/>',
    error: '<path class="status-icon-mark" pathLength="1" d="M26 15v13"/><path class="status-icon-dot" d="M26 36.5v.5"/>',
    warning: '<path class="status-icon-mark" pathLength="1" d="M26 15v13"/><path class="status-icon-dot" d="M26 36.5v.5"/>',
    info: '<path class="status-icon-dot" d="M26 16v.5"/><path class="status-icon-mark" pathLength="1" d="M26 23v13"/>',
};
/** Ikon status beranimasi (Docs/DESIGN.md 22.1). Markup sama dengan partials/status-icon.blade.php. */
export const statusIcon = (type = 'success') => `<span class="status-icon is-${type}" aria-hidden="true"><span class="status-icon-ring"></span><svg viewBox="0 0 52 52">${STATUS_MARKS[type] || STATUS_MARKS.info}</svg></span>`;

/* ---------- Animasi keluar untuk semua .pos-modal ---------- */
// Halaman cukup memasang `modal.hidden = true`; pengamat ini menahan elemen tetap tampil,
// memutar animasi keluar (.is-leaving), lalu benar-benar menyembunyikannya.
const leaving = new Map();
const reverting = new WeakSet();
const settling = new WeakSet();
const LEAVE_MS = 210;

new MutationObserver((records) => {
    records.forEach((record) => {
        const el = record.target;
        if (!(el instanceof HTMLElement) || !el.classList.contains('pos-modal')) return;
        if (el.hidden && settling.has(el)) { settling.delete(el); return; }
        if (!el.hidden && reverting.has(el)) { reverting.delete(el); return; }

        if (el.hidden && record.oldValue === null) {
            if (reduceMotion()) return;
            reverting.add(el);
            el.hidden = false;
            if (leaving.has(el)) return;
            el.classList.add('is-leaving');
            leaving.set(el, setTimeout(() => {
                leaving.delete(el);
                el.classList.remove('is-leaving');
                settling.add(el);
                el.hidden = true;
            }, LEAVE_MS));
        } else if (!el.hidden && leaving.has(el)) {
            // Dibuka lagi saat animasi keluar berjalan.
            clearTimeout(leaving.get(el));
            leaving.delete(el);
            el.classList.remove('is-leaving');
        }
    });
}).observe(document.documentElement, { subtree: true, attributes: true, attributeFilter: ['hidden'], attributeOldValue: true });

/* ---------- Tabel di HP: label kolom pada tiap sel ---------- */
// Di lebar HP (CSS max-width 680px) baris tabel tampil sebagai kartu; tiap sel memakai teks <th> kolomnya sebagai label (data-label).
// Baris dengan colspan (mis. "Belum ada data") tidak diberi label. Tabel model VR dan struk tidak diubah.
const labelTabel = () => document.querySelectorAll('.table-wrap > table:not([class*="model"])').forEach((table) => {
    const judul = [...table.querySelectorAll('thead th')].map((th) => th.textContent.trim());
    if (!judul.length) return;
    table.dataset.stack = '';
    table.querySelectorAll('tbody tr').forEach((baris) => {
        if (baris.children.length !== judul.length) return;
        [...baris.children].forEach((sel, i) => { if (judul[i]) sel.dataset.label = judul[i]; });
    });
});
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', labelTabel, { once: true });
else labelTabel();

/* ---------- Semua .pos-modal berada langsung di <body> ---------- */
// Modal di dalam konten halaman hanya memburamkan area konten (sidebar dan bilah atas tetap tajam).
// Dipindah ke <body> agar blur menutup seluruh layar, sama seperti modal notifikasi (Docs/DESIGN.md 22).
// Modal di dalam <form> dibiarkan agar kolom dan tombolnya tetap bagian dari form itu.
const hoistModals = () => document.querySelectorAll('.main-content .pos-modal').forEach((el) => {
    if (!el.closest('form')) document.body.append(el);
});
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', hoistModals, { once: true });
else hoistModals();

/* ---------- Kerangka modal milik ui.js ---------- */
const openStack = [];
const focusables = 'button:not([disabled]), [href], input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

const createLayer = (className) => {
    const layer = document.createElement('div');
    layer.className = `pos-modal ui-layer ${className}`;
    layer.hidden = true;
    layer.innerHTML = '<div class="pos-modal-backdrop" data-ui-dismiss></div><section class="pos-modal-dialog" aria-modal="true"></section>';
    document.body.append(layer);
    return layer;
};

const showLayer = (layer, focusTarget) => {
    layer.hidden = false;
    openStack.push(layer);
    requestAnimationFrame(() => focusTarget?.focus({ preventScroll: true }));
};

const hideLayer = (layer) => {
    const index = openStack.indexOf(layer);
    if (index > -1) openStack.splice(index, 1);
    layer.hidden = true;
};

// Esc dan Tab untuk modal ui.js teratas. Fase capture supaya listener halaman di bawahnya tidak ikut menutup.
window.addEventListener('keydown', (event) => {
    const top = openStack[openStack.length - 1];
    if (!top) return;
    if (event.key === 'Escape') {
        event.preventDefault();
        event.stopImmediatePropagation();
        top.dispatchEvent(new CustomEvent('ui:dismiss'));
        return;
    }
    if (event.key === 'Tab') {
        const items = [...top.querySelectorAll(focusables)].filter((item) => item.offsetParent !== null);
        if (!items.length) return;
        const first = items[0];
        const last = items[items.length - 1];
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
        else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
        else if (!top.contains(document.activeElement)) { event.preventDefault(); first.focus(); }
    }
}, true);

/* ---------- Modal notifikasi (Docs/DESIGN.md 22) ---------- */
const NOTIFY_DEFAULT_TITLE = { success: 'Berhasil', error: 'Gagal', warning: 'Perhatian', info: 'Informasi' };
const notifyQueue = [];
let notifyLayer = null;
let notifyBusy = false;

const renderNotify = ({ type = 'info', title, message = '', items = [], autoClose, resolve }) => {
    notifyLayer ??= createLayer('ui-notify');
    const dialog = notifyLayer.querySelector('.pos-modal-dialog');
    const titleId = nextId('ui-notify-title');
    const messageId = nextId('ui-notify-message');
    const closesItself = autoClose ?? type === 'success';
    dialog.className = `pos-modal-dialog ui-notify-dialog is-${type}`;
    dialog.setAttribute('role', type === 'error' || type === 'warning' ? 'alertdialog' : 'dialog');
    dialog.setAttribute('aria-labelledby', titleId);
    dialog.setAttribute('aria-describedby', messageId);
    dialog.innerHTML = `
        ${statusIcon(type)}
        <h2 id="${titleId}">${escapeHtml(title || NOTIFY_DEFAULT_TITLE[type] || 'Informasi')}</h2>
        <p class="ui-notify-message" id="${messageId}">${escapeHtml(message)}</p>
        ${items.length ? `<ul class="ui-notify-items">${items.map((item) => `<li>${escapeHtml(item)}</li>`).join('')}</ul>` : ''}
        ${closesItself ? '<span class="ui-notify-timer" aria-hidden="true"><span></span></span>' : ''}
        <div class="pos-modal-actions ui-notify-actions"><button class="dark-button" type="button" data-ui-ok>Oke</button></div>`;

    const lastFocus = document.activeElement;
    let closed = false;
    const close = () => {
        if (closed) return;
        closed = true;
        hideLayer(notifyLayer);
        notifyLayer.removeEventListener('ui:dismiss', close);
        notifyLayer.removeEventListener('click', onClick);
        if (lastFocus instanceof HTMLElement && document.contains(lastFocus)) lastFocus.focus({ preventScroll: true });
        resolve?.();
        setTimeout(() => { notifyBusy = false; drainNotify(); }, LEAVE_MS + 20);
    };
    const onClick = (event) => {
        if (event.target.closest('[data-ui-ok], [data-ui-dismiss]')) close();
    };
    notifyLayer.addEventListener('click', onClick);
    notifyLayer.addEventListener('ui:dismiss', close);
    dialog.querySelector('.ui-notify-timer span')?.addEventListener('animationend', close, { once: true });
    showLayer(notifyLayer, dialog.querySelector('[data-ui-ok]'));
};

const drainNotify = () => {
    if (notifyBusy || !notifyQueue.length) return;
    notifyBusy = true;
    renderNotify(notifyQueue.shift());
};

window.notify = (options = {}) => new Promise((resolve) => {
    notifyQueue.push({ ...options, resolve });
    drainNotify();
});

/* ---------- Modal konfirmasi (Docs/DESIGN.md 23) ---------- */
let confirmLayer = null;

window.openConfirmModal = ({
    tone = 'danger',
    title = 'Hapus data?',
    message = 'Data yang dipilih akan dihapus.',
    details = [],
    confirmLabel = 'Hapus',
    cancelLabel = 'Batal',
    icon: iconName,
    keepOpen = false,
    groups = [],
    summary = '',
    wide = false,
    align = 'center',
} = {}) => new Promise((resolve) => {
    confirmLayer ??= createLayer('ui-confirm');
    const dialog = confirmLayer.querySelector('.pos-modal-dialog');
    const titleId = nextId('ui-confirm-title');
    const messageId = nextId('ui-confirm-message');
    const chosenIcon = iconName || (tone === 'danger' ? (/^hapus/i.test(title) ? 'trash' : 'alert') : 'check');
    dialog.className = `pos-modal-dialog ui-confirm-dialog is-${tone}${wide ? ' is-wide' : ''}${align === 'left' ? ' is-left' : ''}`;
    dialog.setAttribute('role', 'alertdialog');
    dialog.setAttribute('aria-labelledby', titleId);
    dialog.setAttribute('aria-describedby', messageId);
    dialog.innerHTML = `
        <button class="pos-modal-close" type="button" aria-label="Tutup" title="Tutup" data-ui-dismiss>${icon('close')}</button>
        <span class="ui-confirm-icon" aria-hidden="true">${icon(chosenIcon)}</span>
        <h2 id="${titleId}">${escapeHtml(title)}</h2>
        <p class="ui-confirm-message" id="${messageId}">${escapeHtml(message)}</p>
        ${details.length ? `<dl class="ui-confirm-details">${details.map(([label, value]) => `<div><dt>${escapeHtml(label)}</dt><dd>${escapeHtml(value)}</dd></div>`).join('')}</dl>` : ''}
        ${groups.length ? `<div class="ui-confirm-groups">${groups.map((g) => `<section class="ui-confirm-group"><header><div class="ui-confirm-group-title"><strong>${escapeHtml(g.title)}</strong><span>${escapeHtml(g.meta || '')}</span></div>${g.aksi ? `<button class="secondary-button compact-button" type="button" data-ui-pilih="${escapeHtml(g.nilai)}" aria-label="${escapeHtml(`${g.aksi} ${g.title}`)}" title="${escapeHtml(`${g.aksi} ${g.title}`)}">${escapeHtml(g.aksi)}</button>` : ''}</header><ul>${(g.lines || []).map(([label, value]) => `<li><span>${escapeHtml(label)}</span><b>${escapeHtml(value)}</b></li>`).join('')}</ul></section>`).join('')}</div>` : ''}
        ${summary ? `<p class="ui-confirm-summary">${escapeHtml(summary)}</p>` : ''}
        <div class="pos-modal-actions">
            <button class="secondary-button" type="button" data-ui-cancel>${escapeHtml(cancelLabel)}</button>
            <button class="${tone === 'danger' ? 'danger-button' : 'primary-button with-arrow'}" type="button" data-ui-confirm><span class="ui-button-label">${escapeHtml(confirmLabel)}</span><span class="ui-spinner" aria-hidden="true"></span></button>
        </div>`;

    const lastFocus = document.activeElement;
    let settled = false;
    const finish = (confirmed) => {
        if (settled) return;
        settled = true;
        confirmLayer.removeEventListener('click', onClick);
        confirmLayer.removeEventListener('ui:dismiss', onDismiss);
        if (confirmed && keepOpen) {
            const button = dialog.querySelector('[data-ui-confirm]');
            button.classList.add('is-loading');
            button.disabled = true;
            dialog.querySelector('[data-ui-cancel]').disabled = true;
            button.setAttribute('aria-busy', 'true');
            confirmLayer.dataset.locked = 'true';
        } else {
            hideLayer(confirmLayer);
            if (lastFocus instanceof HTMLElement && document.contains(lastFocus)) lastFocus.focus({ preventScroll: true });
        }
        resolve(confirmed);
    };
    const onDismiss = () => finish(false);
    const onClick = (event) => {
        const pilih = event.target.closest('[data-ui-pilih]');
        if (pilih) finish(pilih.dataset.uiPilih);
        else if (event.target.closest('[data-ui-confirm]')) finish(true);
        else if (event.target.closest('[data-ui-cancel], [data-ui-dismiss]')) finish(false);
    };
    delete confirmLayer.dataset.locked;
    confirmLayer.addEventListener('click', onClick);
    confirmLayer.addEventListener('ui:dismiss', onDismiss);
    showLayer(confirmLayer, dialog.querySelector(tone === 'danger' ? '[data-ui-cancel]' : '[data-ui-confirm]'));
});

/** Tutup modal konfirmasi yang dibuka dengan keepOpen (setelah proses di belakangnya selesai). */
window.closeConfirmModal = () => {
    if (!confirmLayer || confirmLayer.hidden) return;
    delete confirmLayer.dataset.locked;
    hideLayer(confirmLayer);
};

// Kembali lewat riwayat browser (halaman dipulihkan dari bfcache): modal konfirmasi yang terkunci setelah form dikirim
// tidak boleh tersisa, dan form tidak boleh menganggap dirinya sudah dikonfirmasi.
window.addEventListener('pageshow', (event) => {
    if (!event.persisted) return;
    window.closeConfirmModal();
    document.querySelectorAll('form[data-confirmed]').forEach((form) => { delete form.dataset.confirmed; });
});

// Form dengan atribut data-confirm (atau data-confirm-delete lama) meminta konfirmasi dulu.
document.addEventListener('submit', (event) => {
    const form = event.target.closest('form[data-confirm], form[data-confirm-delete]');
    if (!form || form.dataset.confirmed === 'true') return;
    event.preventDefault();
    const d = form.dataset;
    let details = [];
    try { details = d.confirmDetails ? JSON.parse(d.confirmDetails) : []; } catch { details = []; }
    window.openConfirmModal({
        details,
        tone: d.confirmTone || 'danger',
        title: d.confirmTitle || 'Hapus data?',
        message: d.confirmMessage || 'Data yang dipilih akan dihapus.',
        confirmLabel: d.confirmLabel || 'Hapus',
        icon: d.confirmIcon,
        keepOpen: true,
    }).then((confirmed) => {
        if (!confirmed) return;
        form.dataset.confirmed = 'true';
        HTMLFormElement.prototype.submit.call(form);
    });
});

/* ---------- Validasi form (Docs/DESIGN.md 18) ---------- */
const NO_INLINE = '.add-to-cart-form, .cart-quantity, .refund-asset-quantity';

const fieldLabel = (el) => {
    const label = el.labels?.[0];
    if (label) {
        const copy = label.cloneNode(true);
        copy.querySelectorAll('input, select, textarea, .ui-select, .ui-stepper, .field-hint, .field-note, .field-error, svg, button, .payment-suggestions, .payment-error, .payment-suggestions-label').forEach((node) => node.remove());
        const text = copy.textContent.replace(/\s+/g, ' ').trim();
        if (text) return text;
    }
    return el.getAttribute('aria-label') || el.placeholder || 'Isian ini';
};

const messageFor = (el) => {
    const v = el.validity;
    const label = fieldLabel(el);
    if (v.valueMissing) {
        if (el.type === 'checkbox') return `Centang dulu: ${label}`;
        if (el.tagName === 'SELECT') {
            const name = label.toLowerCase().startsWith('pilih ') ? label.slice(6) : label;
            return `Pilih ${name.charAt(0).toLowerCase()}${name.slice(1)}`;
        }
        return `${label} wajib diisi`;
    }
    if (v.badInput) return `${label} harus berupa angka`;
    if (v.rangeUnderflow) return `${label} minimal ${el.min}`;
    if (v.rangeOverflow) return `${label} maksimal ${el.max}`;
    if (v.tooShort) return `${label} minimal ${el.minLength} karakter`;
    if (v.tooLong) return `${label} maksimal ${el.maxLength} karakter`;
    if (v.stepMismatch) return stepMismatchText(label, el.step);
    if (v.typeMismatch || v.patternMismatch) return `Format ${label} belum sesuai`;
    return el.validationMessage || `${label} belum sesuai`;
};

const errorAnchor = (el) => {
    const wrap = el.closest('.input-wrap');
    if (wrap) return { node: wrap, where: 'afterend' };
    if (el.type === 'checkbox' && el.closest('label')) return { node: el.closest('label'), where: 'afterend' };
    const host = el.closest('.ui-select, .ui-stepper, .input-with-action') || el;
    if (host.parentElement?.tagName === 'LABEL') return { node: host.parentElement, where: 'beforeend' };
    return { node: host, where: 'afterend' };
};

// Elemen yang terlihat untuk kolom ini (select asli disembunyikan, diganti tombol combo box).
const visualOf = (el) => el.closest('.input-wrap') || el.closest('.ui-stepper') || el.closest('.ui-select')?.querySelector('.ui-select-trigger') || el;

const clearFieldError = (el) => {
    if (el.getAttribute('aria-invalid') !== 'true') return;
    el.removeAttribute('aria-invalid');
    el.closest('.input-wrap')?.classList.remove('is-invalid');
    const id = el.dataset.uiErrorId;
    if (id) {
        document.getElementById(id)?.remove();
        const describedBy = (el.getAttribute('aria-describedby') || '').split(' ').filter((token) => token && token !== id);
        if (describedBy.length) el.setAttribute('aria-describedby', describedBy.join(' '));
        else el.removeAttribute('aria-describedby');
        delete el.dataset.uiErrorId;
    }
};

const setFieldError = (el, message) => {
    clearFieldError(el);
    el.setAttribute('aria-invalid', 'true');
    const wrap = el.closest('.input-wrap');
    wrap?.classList.add('is-invalid');
    const shake = visualOf(el);
    shake.classList.remove('ui-shake');
    void shake.offsetWidth;
    shake.classList.add('ui-shake');
    if (el.closest(NO_INLINE)) return;
    const id = nextId('field-error');
    const { node, where } = errorAnchor(el);
    node.insertAdjacentHTML(where, `<span class="field-error" id="${id}">${escapeHtml(message)}</span>`);
    el.dataset.uiErrorId = id;
    el.setAttribute('aria-describedby', [el.getAttribute('aria-describedby'), id].filter(Boolean).join(' '));
};

const summarize = (messages, firstField) => {
    const unique = [...new Set(messages)];
    return window.notify({
        type: 'error',
        title: unique.length === 1 ? 'Periksa kembali' : `${unique.length} isian perlu diperbaiki`,
        message: unique.length === 1 ? unique[0] : 'Perbaiki isian yang ditandai merah:',
        items: unique.length === 1 ? [] : unique,
    }).then(() => firstField?.focus({ preventScroll: false }));
};

/** Periksa form tanpa gelembung browser. Mengembalikan true bila valid. */
window.validateForm = (form) => {
    const invalid = [...form.elements].filter((el) => el.willValidate && !el.validity.valid);
    [...form.elements].forEach((el) => { if (el.validity?.valid) clearFieldError(el); });
    if (!invalid.length) return true;
    const messages = invalid.map((el) => {
        const message = messageFor(el);
        setFieldError(el, message);
        return message;
    });
    summarize(messages, invalid[0]);
    return false;
};

// Gelembung validasi bawaan browser diganti: event "invalid" dibatalkan, lalu satu ringkasan ditampilkan.
// Browser mengirim "invalid" satu per satu untuk tiap kolom dan antar pemanggilan itu microtask sudah berjalan,
// jadi penundaan harus selebar satu tugas (setTimeout), bukan microtask, supaya ringkasan tidak tampil berulang.
let pendingInvalidForm = null;
document.addEventListener('invalid', (event) => {
    event.preventDefault();
    const form = event.target.form;
    if (!form || pendingInvalidForm === form) return;
    pendingInvalidForm = form;
    setTimeout(() => {
        pendingInvalidForm = null;
        window.validateForm(form);
    }, 0);
}, true);

['input', 'change'].forEach((type) => document.addEventListener(type, (event) => {
    if (event.target instanceof HTMLElement && event.target.getAttribute('aria-invalid') === 'true' && event.target.validity?.valid !== false) {
        clearFieldError(event.target);
    }
}));

/* ---------- Pesan flash dari server ---------- */
const serverFieldName = (key) => {
    const [head, ...rest] = key.split('.');
    return head + rest.map((part) => `[${part}]`).join('');
};

const showServerFlash = async () => {
    const source = document.getElementById('ui-flash');
    if (!source) return;
    let data = {};
    try { data = JSON.parse(source.textContent || '{}'); } catch { return; }

    const errorEntries = Object.entries(data.errors || {});
    if (errorEntries.length) {
        let firstField = null;
        const messages = [];
        errorEntries.forEach(([key, list]) => {
            const message = Array.isArray(list) ? list[0] : String(list);
            messages.push(message);
            const fields = [...document.querySelectorAll(`[name="${CSS.escape(serverFieldName(key))}"]`)].filter((el) => el.type !== 'hidden');
            const visible = fields.find((el) => el.offsetParent !== null) || fields[0];
            if (visible) {
                setFieldError(visible, message);
                firstField ??= visible;
            }
        });
        await summarize(messages, firstField);
    }
    if (data.deleted) await window.notify({ type: 'success', title: 'Data berhasil dihapus', message: data.deleted });
    if (data.status) await window.notify({ type: 'success', title: 'Berhasil', message: data.status });
    if (data.error) await window.notify({ type: 'error', title: 'Tidak dapat diproses', message: data.error });
};

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', showServerFlash, { once: true });
else showServerFlash();

/* ---------- Tema terang/gelap ---------- */
// Tombol [data-theme-toggle] bergantian terang <-> gelap dan menyimpan pilihan (partials/theme-init mengatur tema awal).
document.addEventListener('click', (event) => {
    if (!event.target.closest('[data-theme-toggle]')) return;
    const berikut = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
    document.documentElement.dataset.theme = berikut;
    try { localStorage.setItem('sidoarum-theme', berikut); } catch { /* penyimpanan diblokir: tema hanya berlaku di halaman ini */ }
});

/* ---------- Sorotan mengikuti kursor di kartu ---------- */
// Mengatur --mx/--my pada kartu yang disorot (dipakai luxe.css). Satu pembaruan per frame, hanya saat kursor bergerak di atas kartu.
let spotlightFrame = 0;
document.addEventListener('pointermove', (event) => {
    const card = event.target instanceof Element ? event.target.closest('.kpi-card, .product-card, .drs-option') : null;
    if (!card || spotlightFrame) return;
    spotlightFrame = requestAnimationFrame(() => {
        spotlightFrame = 0;
        const box = card.getBoundingClientRect();
        card.style.setProperty('--mx', `${event.clientX - box.left}px`);
        card.style.setProperty('--my', `${event.clientY - box.top}px`);
    });
}, { passive: true });
