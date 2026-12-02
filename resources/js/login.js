// Transisi halaman login: saat tombol Login ditekan, adegan awal (judul, tombol, header, footer) meleburkan diri menjadi
// titik-titik kecil, lalu titik-titik itu langsung mengalir dan menyatu membentuk form masuk (tanpa menyebar dulu).
// Hanya dimuat di halaman login (import dinamis dari app.js). Hitungan murni ada di login-math.js.
//
// Cara kerja: bentuk adegan awal dan bentuk form "difoto" ke kanvas tersembunyi (teks per kata, kotak dan garis tepi
// elemen), lalu dari tiap foto diambil titik-titik. Titik adegan dan titik form dipasangkan per lajur kiri ke kanan,
// sehingga setiap titik punya asal (di huruf atau tombol) dan tujuan (di bentuk form). Seluruh gerak adalah fungsi dari
// satu waktu tau, jadi tombol "Kembali" cukup memutarnya mundur.
import {
    TOTAL,
    balancePoints,
    bandSort,
    cardProgress,
    clamp,
    dotAlpha,
    particlePoint,
    samplePoints,
    sceneOpacity,
    stepTau,
    windPulse,
} from './login-math';

const body = document.body;
const scene = document.querySelector('[data-login-scene]');
const stage = document.querySelector('[data-login-stage]');
const card = document.querySelector('[data-login-card]');
const fieldCanvas = document.querySelector('[data-login-field]');
const dustCanvas = document.querySelector('[data-login-dust]');
const cta = document.querySelector('[data-login-open]');
const backButton = document.querySelector('[data-login-back]');
const help = document.getElementById('account-help');

// Warna titik: hangat seperti referensi (amber, jingga, emas, krem). Tema gelap memakai penjumlahan cahaya; terang memakai warna lebih tua.
const DOT_COLORS = {
    dark: ['#ffb347', '#ff9142', '#ffd36b', '#fff0c7'],
    light: ['#e8590c', '#f76707', '#f59f00', '#d9480f'],
};
const DOT_SIZES = [3.6, 4.8, 6.4]; // garis tengah titik (px) termasuk pendarnya; inti terang sekitar sepertiganya
const LEVELS = [1, 0.82, 0.66, 0.5]; // tingkat kecerahan titik; titik berindeks i memakai tingkat i % 4, digambar satu tingkat sekali (hemat ganti status kanvas)

function init() {
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const rate = reduced ? TOTAL / 0.28 : 1; // laju waktu transisi (detik per detik)
    const rng = Math.random;

    // ---------- Warna kanvas dari token tema ----------
    const palette = { text: '#0e1017', primary: '#3358f4', violet: '#7a5cff' };
    let dark = document.documentElement.dataset.theme === 'dark';
    let sprites = [];

    const hexToRgb = (hex) => {
        const h = hex.replace('#', '');
        return [0, 2, 4].map((i) => parseInt(h.slice(i, i + 2), 16));
    };

    // Titik bulat dengan inti terang dan pendar lembut, digambar sekali per warna lalu dipakai ulang (drawImage).
    const buildSprites = () => {
        sprites = DOT_COLORS[dark ? 'dark' : 'light'].map((hex) => {
            const [r, g, b] = hexToRgb(hex);
            const lift = (k) => `rgb(${Math.round(r + (255 - r) * k)}, ${Math.round(g + (255 - g) * k)}, ${Math.round(b + (255 - b) * k)})`;
            const c = document.createElement('canvas');
            c.width = c.height = 32;
            const x = c.getContext('2d');
            const grad = x.createRadialGradient(16, 16, 0, 16, 16, 16);
            grad.addColorStop(0, dark ? lift(0.55) : hex);
            grad.addColorStop(0.3, hex);
            grad.addColorStop(0.5, `rgba(${r}, ${g}, ${b}, ${dark ? 0.32 : 0.22})`);
            grad.addColorStop(1, `rgba(${r}, ${g}, ${b}, 0)`);
            x.fillStyle = grad;
            x.fillRect(0, 0, 32, 32);
            return c;
        });
    };

    const readPalette = () => {
        const cs = getComputedStyle(document.documentElement);
        const pick = (name, fallback) => cs.getPropertyValue(name).trim() || fallback;
        palette.text = pick('--text-primary', palette.text);
        palette.primary = pick('--primary', palette.primary);
        palette.violet = pick('--violet', palette.violet);
        dark = document.documentElement.dataset.theme === 'dark';
        buildSprites();
    };
    readPalette();
    new MutationObserver(readPalette).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });

    // ---------- Kanvas ----------
    const dpr = () => Math.min(window.devicePixelRatio || 1, 1.5);
    const fctx = fieldCanvas.getContext('2d');
    const dctx = dustCanvas.getContext('2d');
    let W = 0;
    let H = 0;
    let dots = [];

    const buildField = () => {
        W = window.innerWidth;
        H = window.innerHeight;
        [fieldCanvas, dustCanvas].forEach((c) => {
            c.width = Math.round(W * dpr());
            c.height = Math.round(H * dpr());
        });
        fctx.setTransform(dpr(), 0, 0, dpr(), 0, 0);
        dctx.setTransform(dpr(), 0, 0, dpr(), 0, 0);
        const gap = W < 700 ? 34 : 30;
        dots = [];
        for (let y = gap / 2; y < H + gap; y += gap) {
            for (let x = gap / 2; x < W + gap; x += gap) {
                dots.push({ hx: x, hy: y, ox: 0, oy: 0, vx: 0, vy: 0 });
            }
        }
    };

    // ---------- Pointer ----------
    const pointer = { x: -9999, y: -9999, active: false };
    window.addEventListener('pointermove', (e) => {
        pointer.x = e.clientX;
        pointer.y = e.clientY;
        pointer.active = true;
    }, { passive: true });
    document.addEventListener('pointerleave', () => { pointer.active = false; pointer.x = pointer.y = -9999; });

    // Gelombang kejut yang mendorong titik-titik latar (satu kali, dari tombol Login).
    const shocks = []; // { x, y, t0, power }
    const shock = (x, y, power = 1) => shocks.push({ x, y, t0: performance.now(), power });

    // ---------- Foto bentuk ke kanvas tersembunyi ----------
    const SKIP_TEXT = 'script, noscript, style, [hidden], .login-help:not(.is-open), .login-submit-loading';

    const roundPath = (ctx, x, y, w, h, r) => {
        const rr = Math.max(0, Math.min(r, w / 2, h / 2));
        ctx.beginPath();
        ctx.moveTo(x + rr, y);
        ctx.arcTo(x + w, y, x + w, y + h, rr);
        ctx.arcTo(x + w, y + h, x, y + h, rr);
        ctx.arcTo(x, y + h, x, y, rr);
        ctx.arcTo(x, y, x + w, y, rr);
        ctx.closePath();
    };

    const radiusOf = (el, r) => {
        const raw = getComputedStyle(el).borderTopLeftRadius;
        const v = parseFloat(raw);
        if (!Number.isFinite(v)) return 0;
        return raw.includes('%') ? (Math.min(r.width, r.height) * v) / 100 : v;
    };

    const paintBox = (ctx, el, alpha, outline) => {
        const r = el.getBoundingClientRect();
        if (r.width < 2 || r.height < 2) return;
        ctx.globalAlpha = alpha;
        ctx.fillStyle = ctx.strokeStyle = '#000';
        ctx.lineWidth = 2.4;
        const inset = outline ? 1.2 : 0;
        roundPath(ctx, r.left + inset, r.top + inset, r.width - inset * 2, r.height - inset * 2, radiusOf(el, r));
        if (outline) ctx.stroke();
        else ctx.fill();
        ctx.globalAlpha = 1;
    };

    // Teks digambar kata demi kata di posisi sebenarnya (Range per kata), supaya titik membentuk huruf yang sama dengan yang terlihat.
    const paintText = (ctx, root) => {
        const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
        const range = document.createRange();
        ctx.fillStyle = '#000';
        ctx.textBaseline = 'alphabetic';
        for (let node = walker.nextNode(); node; node = walker.nextNode()) {
            const el = node.parentElement;
            if (!el || el.closest(SKIP_TEXT) || !node.nodeValue.trim()) continue;
            const cs = getComputedStyle(el);
            if (cs.visibility === 'hidden' || cs.display === 'none') continue;
            ctx.font = `${cs.fontStyle} ${cs.fontWeight} ${cs.fontSize} ${cs.fontFamily}`;
            if ('letterSpacing' in ctx) ctx.letterSpacing = cs.letterSpacing === 'normal' ? '0px' : cs.letterSpacing;
            const upper = cs.textTransform === 'uppercase';
            const size = parseFloat(cs.fontSize) || 16;
            for (const m of node.nodeValue.matchAll(/\S+/g)) {
                range.setStart(node, m.index);
                range.setEnd(node, m.index + m[0].length);
                const r = range.getBoundingClientRect();
                if (r.width < 1 || r.height < 1) continue;
                const word = upper ? m[0].toUpperCase() : m[0];
                const mt = ctx.measureText(word);
                const asc = mt.fontBoundingBoxAscent ?? size * 0.8;
                const desc = mt.fontBoundingBoxDescent ?? size * 0.2;
                ctx.fillText(word, r.left, r.top + asc + Math.max(0, (r.height - asc - desc) / 2));
            }
        }
    };

    const paintScene = (ctx) => {
        scene.querySelectorAll('.login-cta-body').forEach((el) => paintBox(ctx, el, 0.5, false));
        scene.querySelectorAll('.brand-mark').forEach((el) => paintBox(ctx, el, 0.55, false));
        scene.querySelectorAll('button:not(.login-cta), kbd').forEach((el) => paintBox(ctx, el, 0.9, true));
        paintText(ctx, scene);
    };

    const paintCard = (ctx) => {
        paintBox(ctx, card, 0.09, false);
        paintBox(ctx, card, 1, true);
        card.querySelectorAll('.login-input-wrap, .login-back, .theme-toggle').forEach((el) => paintBox(ctx, el, 0.9, true));
        card.querySelectorAll('.login-submit').forEach((el) => paintBox(ctx, el, 0.62, false));
        paintText(ctx, card);
    };

    const snapshot = (paint, step) => {
        const c = document.createElement('canvas');
        c.width = W;
        c.height = H;
        const ctx = c.getContext('2d', { willReadFrequently: true });
        paint(ctx);
        return samplePoints(ctx.getImageData(0, 0, W, H).data, W, H, step, rng);
    };

    // ---------- Titik transisi ----------
    let particles = null; // { n, ax, ay, bx, by, curve, gd, ci, si }
    let stale = true; // true bila ukuran layar berubah sejak titik dibuat
    let stride = 1; // menggambar tiap stride titik; naik bila komputer lambat

    const buildParticles = () => {
        stale = false;
        particles = null;
        const step = W < 700 ? 3 : 2.3; // halus supaya goresan huruf kecil ikut terambil; kelebihan titik dibuang acak di bawah
        const A = snapshot(paintScene, step);
        const B = snapshot(paintCard, step);
        if (A.length < 60 || B.length < 60) return; // belum ada yang terukur (mis. tab tersembunyi)
        const n = Math.min(Math.max(A.length, B.length), W < 700 ? 6000 : 14000);
        const a = bandSort(balancePoints(A, n, rng));
        const b = bandSort(balancePoints(B, n, rng));
        const f = (len) => new Float32Array(len);
        const p = { n, ax: f(n), ay: f(n), bx: f(n), by: f(n), curve: f(n), gd: f(n), ci: new Uint8Array(n), si: new Uint8Array(n) };
        const cr = card.getBoundingClientRect();
        for (let i = 0; i < n; i += 1) {
            p.ax[i] = a[i].x;
            p.ay[i] = a[i].y;
            p.bx[i] = b[i].x;
            p.by[i] = b[i].y;
            p.curve[i] = (rng() - 0.5) * 2;
            // Urutan mengalir: menyapu dari kiri ke kanan, dengan sedikit pengaruh tinggi tujuan dan acak supaya tepi sapuan tidak kaku.
            p.gd[i] = clamp(0.5 * (a[i].x / W) + 0.25 * ((b[i].y - cr.top) / Math.max(1, cr.height)) + 0.25 * rng());
            p.ci[i] = (rng() * 4) | 0;
            const s = rng();
            p.si[i] = s < 0.6 ? 0 : s < 0.88 ? 1 : 2;
        }
        particles = p;
    };

    const ensureParticles = () => {
        if (reduced) return;
        if (stale || !particles) buildParticles();
    };

    // Siapkan titik saat peramban senggang (setelah font siap dan animasi masuk teks selesai) supaya klik Login tidak tersendat.
    const prepare = () => {
        const run = () => { if (!reduced && (stale || !particles)) buildParticles(); };
        const go = () => ('requestIdleCallback' in window ? window.requestIdleCallback(run, { timeout: 1200 }) : setTimeout(run, 80));
        (document.fonts?.ready ?? Promise.resolve()).then(go);
    };

    // ---------- Garis waktu ----------
    let tau = 0; // 0 = adegan awal, TOTAL = form tampil
    let target = 0;

    const applyTimeline = () => {
        const so = sceneOpacity(tau);
        scene.style.setProperty('--so', so.toFixed(3));
        scene.classList.toggle('is-gone', so <= 0.001);
        const c = cardProgress(tau);
        stage.style.setProperty('--fc', c.toFixed(3));
    };

    const finishOpen = () => {
        if (target !== TOTAL) return;
        stage.removeAttribute('inert');
        stage.removeAttribute('aria-hidden');
        stage.classList.add('is-settled');
        body.dataset.loginState = 'form';
        (document.getElementById('username') || card).focus({ preventScroll: true });
    };

    const finishClose = () => {
        stage.classList.remove('is-active', 'is-settled');
        scene.removeAttribute('inert');
        body.dataset.loginState = 'intro';
        cta.focus({ preventScroll: true });
    };

    function open() {
        if (target === TOTAL || (tau > 0 && tau < TOTAL)) return;
        body.classList.add('intro-done');
        ensureParticles();
        target = TOTAL;
        scene.setAttribute('inert', '');
        stage.classList.add('is-active');
        stage.classList.remove('is-settled');
        const r = cta.getBoundingClientRect();
        shock(r.left + r.width / 2, r.top + r.height / 2, 1);
    }

    function close() {
        if (target === 0) return;
        target = 0;
        // Saat form dibuka server (galat login), adegan awal dikirim dengan atribut hidden; tampilkan lagi supaya "Kembali" tidak menyisakan layar kosong.
        scene.hidden = false;
        ensureParticles();
        stage.setAttribute('inert', '');
        stage.setAttribute('aria-hidden', 'true');
        body.dataset.loginState = 'closing';
    }

    // ---------- Putaran utama ----------
    let last = performance.now();
    let wasMoving = false;
    let idleTick = 0;
    let slow = 0;
    const frame = (now) => {
        const dt = Math.min(0.05, (now - last) / 1000);
        last = now;
        const prev = tau;
        tau = stepTau(tau, target, dt, target === 0 ? rate * 1.35 : rate);
        const moving = tau !== prev;
        if (moving || wasMoving) {
            applyTimeline();
            if (!reduced) drawParticles(now);
            // Komputer lambat: gambar separuh titik supaya gerak tetap mulus.
            if (moving && !reduced) {
                slow = dt > 0.034 ? slow + 1 : Math.max(0, slow - 1);
                if (slow > 12) stride = 2;
            }
        }
        if (wasMoving && !moving) {
            if (target === TOTAL) finishOpen();
            else if (target === 0) finishClose();
        }
        wasMoving = moving;

        idleTick = (idleTick + 1) % 3;
        const busy = moving || wasMoving || pointer.active || shocks.length > 0;
        if (!reduced && (busy || idleTick === 0)) drawField(busy ? dt : dt * 3, now);
        requestAnimationFrame(frame);
    };

    const drawField = (dt, now) => {
        fctx.clearRect(0, 0, W, H);
        const dir = target >= tau && tau !== target ? 1 : tau !== target ? -1 : 0;
        const wind = dir * windPulse(tau);
        const t = now / 1000;
        const R = 150;
        for (const d of dots) {
            let fx = -16 * d.ox - 6.5 * d.vx;
            let fy = -16 * d.oy - 6.5 * d.vy;
            if (pointer.active) {
                const dx = d.hx - pointer.x;
                const dy = d.hy - pointer.y;
                const dist = Math.hypot(dx, dy);
                if (dist < R && dist > 0.1) {
                    const k = Math.pow(1 - dist / R, 2) * 1500;
                    fx += (dx / dist) * k;
                    fy += (dy / dist) * k;
                }
            }
            for (const s of shocks) {
                const age = (now - s.t0) / 1000;
                const radius = age * 1500;
                const dx = d.hx - s.x;
                const dy = d.hy - s.y;
                const dist = Math.hypot(dx, dy) || 1;
                const band = Math.abs(dist - radius);
                if (band < 70) {
                    const k = (1 - band / 70) * 4200 * s.power * Math.exp(-age * 1.8);
                    fx += (dx / dist) * k;
                    fy += (dy / dist) * k;
                }
            }
            fx += wind * 900;
            d.vx += fx * dt;
            d.vy += fy * dt;
            d.ox += d.vx * dt;
            d.oy += d.vy * dt;

            const x = d.hx + d.ox;
            const y = d.hy + d.oy;
            let a = 0.13 + 0.05 * Math.sin(d.hx * 0.012 + d.hy * 0.009 + t * 0.9);
            let size = 1.3;
            let color = palette.text;
            if (pointer.active) {
                const near = Math.hypot(d.hx - pointer.x, d.hy - pointer.y);
                if (near < 210) {
                    const k = 1 - near / 210;
                    a += k * 0.65;
                    size += k * 1.6;
                    color = palette.primary;
                }
            }
            const move = Math.min(1, Math.hypot(d.ox, d.oy) / 40);
            if (move > 0.05) {
                a += move * 0.45;
                size += move * 1.2;
                color = palette.violet;
            }
            fctx.globalAlpha = Math.min(0.95, a);
            fctx.fillStyle = color;
            fctx.fillRect(x - size / 2, y - size / 2, size, size);
        }
        fctx.globalAlpha = 1;
        while (shocks.length && (now - shocks[0].t0) > 2600) shocks.shift();
    };

    const pt = { ax: 0, ay: 0, bx: 0, by: 0, curve: 0, gd: 0 };
    const out = { x: 0, y: 0 };
    const drawParticles = (now) => {
        dctx.clearRect(0, 0, W, H);
        const a = dotAlpha(tau);
        const p = particles;
        if (!p || a <= 0.002) return;
        const t = now / 1000;
        dctx.globalCompositeOperation = dark ? 'lighter' : 'source-over';
        const grow = stride > 1 ? 1.25 : 1;
        for (let lv = 0; lv < LEVELS.length; lv += 1) {
            // Tiap tingkat berkelip dengan fase sendiri, jadi awan titik tampak hidup tanpa menghitung kerlipan per titik.
            dctx.globalAlpha = a * LEVELS[lv] * (0.86 + 0.14 * Math.sin(t * 2.3 + lv * 1.7));
            for (let i = lv; i < p.n; i += LEVELS.length * stride) {
                pt.ax = p.ax[i]; pt.ay = p.ay[i]; pt.bx = p.bx[i]; pt.by = p.by[i]; pt.curve = p.curve[i]; pt.gd = p.gd[i];
                particlePoint(pt, tau, out);
                const size = DOT_SIZES[p.si[i]] * grow;
                dctx.drawImage(sprites[p.ci[i]], out.x - size / 2, out.y - size / 2, size, size);
            }
        }
        dctx.globalAlpha = 1;
        dctx.globalCompositeOperation = 'source-over';
    };

    // ---------- Aksi ----------
    cta.addEventListener('click', open);
    backButton?.addEventListener('click', close);
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && target === 0 && tau === 0 && document.activeElement === document.body) {
            e.preventDefault();
            open();
        } else if (e.key === 'Escape' && target === TOTAL && tau === TOTAL && !document.querySelector('.pos-modal:not([hidden])')) {
            close();
        }
    });

    const showHelp = () => {
        help?.classList.add('is-open');
        help?.focus({ preventScroll: true });
    };
    document.querySelectorAll('[data-login-help]').forEach((el) => {
        el.addEventListener('click', (e) => {
            e.preventDefault();
            if (target === TOTAL && tau === TOTAL) {
                showHelp();
            } else {
                open();
                setTimeout(showHelp, (TOTAL / rate) * 1000 + 100);
            }
        });
    });

    let resizeTimer = 0;
    window.addEventListener('resize', () => {
        buildField();
        stale = true;
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(() => { if (tau === 0 || tau === TOTAL) prepare(); }, 350);
    });

    // Kembali lewat riwayat browser (halaman dipulihkan dari bfcache): tombol Masuk yang tadi memproses harus aktif lagi.
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        const submit = document.querySelector('.login-submit');
        if (!submit) return;
        submit.disabled = false;
        submit.classList.remove('is-loading');
        submit.removeAttribute('aria-busy');
    });

    // ---------- Mulai ----------
    buildField();
    // Panggung form disembunyikan dari fokus dan pembaca layar hanya bila JS jalan (tanpa JS, form tetap bisa dipakai).
    if (body.dataset.loginState !== 'form') {
        stage.setAttribute('inert', '');
        stage.setAttribute('aria-hidden', 'true');
    }
    if (body.dataset.loginState === 'form') {
        // Form langsung tampil (galat login atau isian lama): tanpa animasi.
        tau = TOTAL;
        target = TOTAL;
        body.classList.add('intro-done'); // jangan memutar ulang animasi masuk teks saat kembali ke adegan awal
        applyTimeline(); // adegan awal sudah "melebur": variabel --so dan kelas is-gone terpasang sebelum ditampilkan lagi
        stage.classList.add('is-settled');
        document.getElementById('username')?.focus({ preventScroll: true });
    } else {
        // Animasi masuk teks selesai sekitar 1,6 detik; titik disiapkan sesudahnya.
        setTimeout(() => { body.classList.add('intro-done'); prepare(); }, 1600);
    }
    requestAnimationFrame(frame);
}

if (scene && stage && card && fieldCanvas && dustCanvas && cta) init();
