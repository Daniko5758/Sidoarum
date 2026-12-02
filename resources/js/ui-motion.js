/**
 * Gerak angka (Docs/DESIGN.md 36): angka KPI dan total menghitung naik.
 * - window.animateNumber(el, to, { from, duration, format })
 * - Otomatis saat halaman dimuat untuk `.kpi-card strong`, `.kpi-value`, dan `[data-countup]`.
 * Memakai setInterval (bukan requestAnimationFrame) supaya tetap berjalan di tab yang tersembunyi,
 * dan selalu menutup dengan nilai akhir yang tepat.
 */
const reduceMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
const easeOutExpo = (t) => (t >= 1 ? 1 : 1 - 2 ** (-10 * t));
const idFormat = (value) => new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(Math.round(value));

/** Pecah teks seperti "Rp 380.000" atau "3 Produk" menjadi awalan, angka, dan akhiran. */
export const parseNumberText = (text) => {
    const match = String(text ?? '').trim().match(/^([^\d-]*)(-?\d{1,3}(?:\.\d{3})*|-?\d+)(\D*)$/);
    if (!match) return null;
    return { prefix: match[1], value: Number(match[2].replace(/\./g, '')), suffix: match[3] };
};

const timers = new WeakMap();

window.animateNumber = (el, to, { from = 0, duration = 900, prefix, suffix, format = idFormat } = {}) => {
    if (!el) return;
    const parsed = parseNumberText(el.textContent);
    const pre = prefix ?? parsed?.prefix ?? '';
    const suf = suffix ?? parsed?.suffix ?? '';
    const finalText = `${pre}${format(to)}${suf}`;
    // Hentikan animasi sebelumnya beserta penutupnya; kalau tidak, penutup lama menimpa angka terbaru dengan angka usang.
    const previous = timers.get(el);
    if (previous) { clearInterval(previous.timer); clearTimeout(previous.closer); timers.delete(el); }
    if (reduceMotion() || from === to) { el.textContent = finalText; el.removeAttribute('aria-label'); return; }

    const start = performance.now();
    el.setAttribute('aria-label', finalText.trim());
    const finish = () => { clearInterval(timer); el.textContent = finalText; el.removeAttribute('aria-label'); };
    const timer = setInterval(() => {
        const t = Math.min(1, (performance.now() - start) / duration);
        el.textContent = `${pre}${format(from + (to - from) * easeOutExpo(t))}${suf}`;
        if (t >= 1) finish();
    }, 24);
    const closer = setTimeout(finish, duration + 80);
    timers.set(el, { timer, closer });
};

const countUpOnLoad = () => {
    document.querySelectorAll('.kpi-card strong, .kpi-value, [data-countup]').forEach((el) => {
        if (el.dataset.countupDone) return;
        const parsed = parseNumberText(el.textContent);
        if (!parsed || parsed.value === 0) return;
        el.dataset.countupDone = 'true';
        window.animateNumber(el, parsed.value, { from: 0, prefix: parsed.prefix, suffix: parsed.suffix });
    });
};

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', countUpOnLoad, { once: true });
else countUpOnLoad();

/* ---------- Umpan balik navigasi (Docs/DESIGN.md 36.1) ---------- */
const root = document.documentElement;
let navTimer = null;
const navStart = () => {
    root.classList.add('is-navigating');
    clearTimeout(navTimer);
    navTimer = setTimeout(navStop, 10000);
};
const navStop = () => { root.classList.remove('is-navigating'); clearTimeout(navTimer); };

const ensureProgressBar = () => {
    if (document.getElementById('nav-progress')) return;
    const bar = document.createElement('div');
    bar.id = 'nav-progress';
    bar.setAttribute('aria-hidden', 'true');
    document.body.appendChild(bar);
};
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', ensureProgressBar, { once: true });
else ensureProgressBar();

document.addEventListener('click', (event) => {
    if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const link = event.target.closest?.('a[href]');
    if (!link || link.target === '_blank' || link.hasAttribute('download') || link.hasAttribute('data-no-nav')) return;
    const url = new URL(link.href, location.href);
    if (url.origin !== location.origin || (url.pathname === location.pathname && url.search === location.search)) return;
    setTimeout(() => { if (!event.defaultPrevented) navStart(); }, 0);
});

document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || form.target === '_blank') return;
    setTimeout(() => { if (!event.defaultPrevented) navStart(); }, 0);
});

window.addEventListener('beforeunload', navStart);
window.addEventListener('pageshow', navStop);

/* ---------- Tampil/sembunyi elemen [hidden] dengan animasi (Docs/DESIGN.md 36.1) ---------- */
const NO_TOGGLE_ANIM = '.pos-modal, .ui-layer, .ui-select-panel, .account-dropdown, .sidebar-backdrop, [data-native], [data-no-anim], [class^="vr-"], [class*=" vr-"], template, script, option, optgroup, input, label[data-jenis-field]';
const markToggle = (el) => {
    if (el.nodeType !== 1 || el.classList.contains('anim-toggle') || el.matches(NO_TOGGLE_ANIM)) return;
    el.classList.add('anim-toggle');
};
new MutationObserver((mutations) => {
    for (const mutation of mutations) markToggle(mutation.target);
}).observe(document.documentElement, { subtree: true, attributes: true, attributeFilter: ['hidden'] });
const markExistingHidden = () => document.querySelectorAll('[hidden]').forEach(markToggle);
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', markExistingHidden, { once: true });
else markExistingHidden();

/* ---------- Modal terbuka: bilah atas ikut kabur dan redup (Docs/DESIGN.md 21) ---------- */
/* Modal berada di dalam .main-content (lapisan sendiri), jadi bilah atas tergambar di atasnya dan tidak ikut terkena latar kabur. */
const syncModalState = () => root.classList.toggle('has-modal', !!document.querySelector('.pos-modal:not([hidden])'));
new MutationObserver(syncModalState).observe(document.documentElement, { subtree: true, attributes: true, attributeFilter: ['hidden'], childList: true });
syncModalState();
