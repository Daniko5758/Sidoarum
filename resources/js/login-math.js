// Hitungan murni untuk transisi halaman login (resources/js/login.js). Tanpa DOM supaya bisa diuji.
//
// Garis waktu tau (detik), satu arah ke depan saat membuka form dan satu arah ke belakang saat "Kembali":
//   0.00 - 0.20  adegan awal (teks, tombol) memudar, titik-titik di bentuk yang sama muncul menggantikannya
//   0.15 - 1.45  titik-titik langsung mengalir dari bentuk adegan ke bentuk form (menyapu kiri ke kanan), tanpa menyebar dulu
//   1.30 - 1.75  form asli memudar masuk, titik-titik memudar

export const TOTAL = 1.8; // detik: panjang seluruh transisi
export const FADE_OUT = 0.2; // adegan awal memudar
export const DOT_IN = 0.12; // titik muncul
export const GATHER_START = 0.15;
export const GATHER_SPAN = 0.95;
export const GATHER_STAGGER = 0.35;
export const CARD_START = 1.3;
export const CARD_SPAN = 0.45;

export const clamp = (v, a = 0, b = 1) => Math.min(b, Math.max(a, v));

export const easeInOutCubic = (x) => (x < 0.5 ? 4 * x * x * x : 1 - Math.pow(-2 * x + 2, 3) / 2);
export const easeOutCubic = (x) => 1 - Math.pow(1 - x, 3);

// Keburaman adegan awal: 1 utuh, 0 hilang.
export const sceneOpacity = (tau) => 1 - clamp(tau / FADE_OUT);

// Kemunculan form asli: 0 belum tampak, 1 penuh.
export const cardProgress = (tau) => easeInOutCubic(clamp((tau - CARD_START) / CARD_SPAN));

// Kecerahan seluruh titik: muncul cepat di awal, memudar saat form asli muncul.
export const dotAlpha = (tau) => Math.min(clamp(tau / DOT_IN), 1 - clamp((tau - CARD_START) / CARD_SPAN));

// Kemajuan mengalirnya sebuah titik dari bentuk adegan ke bentuk form (0 di asal, 1 di tujuan). delay 0..1 = urutan titik.
export const gatherProgress = (tau, delay = 0) => easeInOutCubic(clamp((tau - GATHER_START - delay * GATHER_STAGGER) / GATHER_SPAN));

// Dorongan angin ke kanan pada titik-titik latar selama transisi (0 di awal dan akhir, puncak di tengah).
export const windPulse = (tau) => Math.sin(Math.PI * clamp(tau / TOTAL));

// Gerakkan tau mendekati target dengan laju (detik per detik). Mengembalikan tau baru.
export const stepTau = (tau, target, dt, rate = 1) => {
    if (tau === target) return tau;
    const step = dt * rate;
    return tau < target ? Math.min(target, tau + step) : Math.max(target, tau - step);
};

/**
 * Posisi satu titik pada waktu tau, ditulis ke out = { x, y } (dipakai ulang tiap titik supaya tanpa alokasi).
 * p = { ax, ay (asal), bx, by (tujuan), curve (-1..1: lengkung jalur), gd (urutan 0..1) }.
 * Jalur: langsung dari asal ke tujuan, melengkung ke samping di tengah jalan lalu lurus ke tujuan.
 * Tepat di asal saat g = 0 dan tepat di tujuan saat g = 1.
 */
export const particlePoint = (p, tau, out) => {
    const g = gatherProgress(tau, p.gd);
    const dx = p.bx - p.ax;
    const dy = p.by - p.ay;
    const bend = Math.sin(Math.PI * g) * p.curve * 0.25;
    out.x = p.ax + dx * g - dy * bend;
    out.y = p.ay + dy * g + dx * bend;
    return out;
};

/**
 * Ambil titik dari topeng gambar (RGBA, mis. hasil getImageData): tiap sel step x step diambil bila alfa di tengahnya
 * lolos undian sebanding alfa itu. rng() mengembalikan 0..1. Titik diberi geseran acak kecil di dalam selnya.
 */
export const samplePoints = (data, width, height, step, rng) => {
    const pts = [];
    for (let y = 0; y < height; y += step) {
        for (let x = 0; x < width; x += step) {
            const cx = Math.min(width - 1, Math.floor(x + step / 2));
            const cy = Math.min(height - 1, Math.floor(y + step / 2));
            const a = data[(cy * width + cx) * 4 + 3] / 255;
            if (a > 0 && rng() < a) pts.push({ x: x + rng() * step, y: y + rng() * step });
        }
    }
    return pts;
};

/** Samakan jumlah titik menjadi n: kelebihan dibuang acak, kekurangan diisi salinan bergeser (jitter px). */
export const balancePoints = (pts, n, rng, jitter = 1.2) => {
    if (n <= 0 || pts.length === 0) return [];
    if (pts.length >= n) {
        const pool = pts.slice();
        for (let i = 0; i < n; i += 1) {
            const j = i + Math.floor(rng() * (pool.length - i));
            [pool[i], pool[j]] = [pool[j], pool[i]];
        }
        return pool.slice(0, n);
    }
    const out = pts.slice();
    while (out.length < n) {
        const s = pts[Math.floor(rng() * pts.length)];
        out.push({ x: s.x + (rng() - 0.5) * 2 * jitter, y: s.y + (rng() - 0.5) * 2 * jitter });
    }
    return out;
};

/** Urutkan titik per lajur (lebar band px) dari kiri ke kanan, di dalam lajur dari atas ke bawah. Pasangan berindeks sama jadi bertetangga. */
export const bandSort = (pts, band = 40) => pts.slice().sort((a, b) => {
    const ca = Math.floor(a.x / band);
    const cb = Math.floor(b.x / band);
    return ca !== cb ? ca - cb : a.y - b.y;
});
