import { describe, expect, it } from 'vitest';
import {
    CARD_SPAN,
    CARD_START,
    FADE_OUT,
    GATHER_SPAN,
    GATHER_STAGGER,
    GATHER_START,
    TOTAL,
    balancePoints,
    bandSort,
    cardProgress,
    dotAlpha,
    gatherProgress,
    particlePoint,
    samplePoints,
    sceneOpacity,
    stepTau,
    windPulse,
} from '../../resources/js/login-math.js';

// Pembangkit acak tetap supaya tes tidak goyah.
const seeded = (seed = 1) => () => {
    seed = (seed * 16807) % 2147483647;
    return (seed - 1) / 2147483646;
};

describe('garis waktu', () => {
    it('seluruh gerak selesai sebelum garis waktu habis, urutannya bertahap', () => {
        expect(GATHER_START + GATHER_STAGGER + GATHER_SPAN).toBeLessThanOrEqual(CARD_START + CARD_SPAN);
        expect(CARD_START + CARD_SPAN).toBeLessThanOrEqual(TOTAL);
        expect(FADE_OUT).toBeLessThan(CARD_START);
        // Titik langsung mengalir sejak adegan mulai memudar: tidak ada jeda berupa awan yang menyebar.
        expect(GATHER_START).toBeLessThanOrEqual(FADE_OUT);
    });
});

describe('sceneOpacity dan cardProgress', () => {
    it('adegan utuh di awal dan hilang setelah FADE_OUT; form baru muncul di akhir', () => {
        expect(sceneOpacity(0)).toBe(1);
        expect(sceneOpacity(FADE_OUT)).toBe(0);
        expect(sceneOpacity(TOTAL)).toBe(0);
        expect(cardProgress(0)).toBe(0);
        expect(cardProgress(CARD_START)).toBe(0);
        expect(cardProgress(CARD_START + CARD_SPAN)).toBe(1);
        expect(cardProgress(TOTAL)).toBe(1);
    });

    it('naik terus (tidak turun) seiring waktu', () => {
        let prev = 0;
        for (let t = 0; t <= TOTAL; t += 0.05) {
            const c = cardProgress(t);
            expect(c).toBeGreaterThanOrEqual(prev);
            prev = c;
        }
    });
});

describe('dotAlpha', () => {
    it('nol di awal, penuh di tengah, nol lagi setelah form tampil, selalu 0..1', () => {
        expect(dotAlpha(0)).toBe(0);
        expect(dotAlpha(1.2)).toBe(1);
        expect(dotAlpha(TOTAL)).toBe(0);
        for (let t = 0; t <= TOTAL; t += 0.05) {
            expect(dotAlpha(t)).toBeGreaterThanOrEqual(0);
            expect(dotAlpha(t)).toBeLessThanOrEqual(1);
        }
    });
});

describe('gatherProgress', () => {
    it('belum bergerak sebelum waktunya dan selesai tepat di 1, dengan jeda per titik', () => {
        expect(gatherProgress(0, 0)).toBe(0);
        expect(gatherProgress(GATHER_START, 0)).toBe(0);
        expect(gatherProgress(GATHER_START + GATHER_SPAN, 0)).toBe(1);
        expect(gatherProgress(GATHER_START + GATHER_SPAN, 1)).toBeLessThan(1);
        expect(gatherProgress(TOTAL, 1)).toBe(1);
    });

    it('naik terus untuk tiap urutan titik', () => {
        for (const delay of [0, 0.5, 1]) {
            let g = 0;
            for (let t = 0; t <= TOTAL; t += 0.05) {
                expect(gatherProgress(t, delay)).toBeGreaterThanOrEqual(g);
                g = gatherProgress(t, delay);
            }
        }
    });
});

describe('particlePoint', () => {
    const p = { ax: 100, ay: 200, bx: 600, by: 300, curve: 0.8, gd: 0.4 };
    const at = (tau) => particlePoint(p, tau, { x: 0, y: 0 });

    it('tepat di asal sebelum mengalir dan tepat di tujuan setelah menyatu, berapa pun jalurnya', () => {
        expect(at(0)).toEqual({ x: 100, y: 200 });
        const end = at(TOTAL);
        expect(end.x).toBeCloseTo(600, 6);
        expect(end.y).toBeCloseTo(300, 6);
    });

    it('langsung bergerak ke tujuan tanpa singgah di tempat lain (tidak menyebar dulu)', () => {
        const jarak = Math.hypot(p.bx - p.ax, p.by - p.ay);
        for (let t = 0; t <= TOTAL; t += 0.05) {
            const q = at(t);
            expect(Math.hypot(q.x - p.ax, q.y - p.ay)).toBeLessThanOrEqual(jarak * 1.3);
            expect(Math.hypot(q.x - p.bx, q.y - p.by)).toBeLessThanOrEqual(jarak * 1.3);
        }
    });

    it('jalur melengkung ke samping di tengah mengalir tetapi berujung di garis lurus', () => {
        const q = { ...p, gd: 0 };
        const flat = { ...q, curve: 0 };
        const t = GATHER_START + GATHER_SPAN / 2;
        const bent = particlePoint(q, t, { x: 0, y: 0 });
        const straight = particlePoint(flat, t, { x: 0, y: 0 });
        expect(Math.hypot(bent.x - straight.x, bent.y - straight.y)).toBeGreaterThan(10);
        const end = particlePoint(q, GATHER_START + GATHER_SPAN, { x: 0, y: 0 });
        expect(end.x).toBeCloseTo(600, 6);
        expect(end.y).toBeCloseTo(300, 6);
    });

    it('dapat diputar mundur: waktu yang sama selalu memberi titik yang sama', () => {
        const maju = [0.4, 1.1, 1.8].map((t) => ({ ...at(t) }));
        const mundur = [1.8, 1.1, 0.4].map((t) => ({ ...at(t) })).reverse();
        expect(mundur).toEqual(maju);
    });
});

describe('samplePoints', () => {
    // Topeng 8x8: separuh kiri buram penuh, separuh kanan kosong.
    const data = new Uint8ClampedArray(8 * 8 * 4);
    for (let y = 0; y < 8; y += 1) for (let x = 0; x < 4; x += 1) data[(y * 8 + x) * 4 + 3] = 255;

    it('hanya mengambil titik di bagian yang berisi, di dalam sel masing-masing', () => {
        const pts = samplePoints(data, 8, 8, 2, seeded(3));
        expect(pts).toHaveLength(8); // 4 sel x 2 sel di kiri
        for (const q of pts) {
            expect(q.x).toBeGreaterThanOrEqual(0);
            expect(q.x).toBeLessThan(4);
            expect(q.y).toBeGreaterThanOrEqual(0);
            expect(q.y).toBeLessThan(8);
        }
    });

    it('alfa separuh meloloskan sekitar separuh sel', () => {
        const half = new Uint8ClampedArray(100 * 100 * 4);
        for (let i = 3; i < half.length; i += 4) half[i] = 128;
        const n = samplePoints(half, 100, 100, 2, seeded(7)).length;
        expect(n).toBeGreaterThan(1100);
        expect(n).toBeLessThan(1400); // 2500 sel x ~0,5
    });

    it('topeng kosong tidak menghasilkan titik', () => {
        expect(samplePoints(new Uint8ClampedArray(16 * 16 * 4), 16, 16, 2, seeded())).toEqual([]);
    });
});

describe('balancePoints', () => {
    const pts = Array.from({ length: 10 }, (_, i) => ({ x: i * 10, y: i * 5 }));

    it('membuang kelebihan tanpa menggandakan titik', () => {
        const out = balancePoints(pts, 4, seeded(5));
        expect(out).toHaveLength(4);
        expect(new Set(out.map((q) => q.x)).size).toBe(4);
        out.forEach((q) => expect(pts.some((o) => o.x === q.x && o.y === q.y)).toBe(true));
    });

    it('mengisi kekurangan dengan salinan yang bergeser tidak lebih dari jitter', () => {
        const out = balancePoints(pts, 25, seeded(9), 1.2);
        expect(out).toHaveLength(25);
        for (const q of out.slice(10)) {
            expect(pts.some((o) => Math.abs(o.x - q.x) <= 1.2 && Math.abs(o.y - q.y) <= 1.2)).toBe(true);
        }
    });

    it('masukan kosong atau n nol menghasilkan larik kosong', () => {
        expect(balancePoints([], 5, seeded())).toEqual([]);
        expect(balancePoints(pts, 0, seeded())).toEqual([]);
    });
});

describe('bandSort', () => {
    it('mengurutkan per lajur kiri ke kanan, lalu atas ke bawah, tanpa mengubah masukan', () => {
        const pts = [{ x: 95, y: 5 }, { x: 10, y: 50 }, { x: 45, y: 1 }, { x: 12, y: 8 }];
        const out = bandSort(pts, 40);
        expect(out).toEqual([{ x: 12, y: 8 }, { x: 10, y: 50 }, { x: 45, y: 1 }, { x: 95, y: 5 }]);
        expect(pts[0]).toEqual({ x: 95, y: 5 });
    });
});

describe('windPulse', () => {
    it('nol di awal dan akhir, puncak di tengah', () => {
        expect(windPulse(0)).toBeCloseTo(0, 6);
        expect(windPulse(TOTAL)).toBeCloseTo(0, 6);
        expect(windPulse(TOTAL / 2)).toBeCloseTo(1, 6);
    });
});

describe('stepTau', () => {
    it('mendekati target tanpa melewatinya, ke dua arah', () => {
        expect(stepTau(0, TOTAL, 0.5)).toBe(0.5);
        expect(stepTau(TOTAL - 0.1, TOTAL, 0.5)).toBe(TOTAL);
        expect(stepTau(1, 0, 0.4)).toBeCloseTo(0.6, 6);
        expect(stepTau(0.2, 0, 0.5)).toBe(0);
        expect(stepTau(TOTAL, TOTAL, 0.5)).toBe(TOTAL);
    });

    it('laju lebih besar mempercepat langkah', () => {
        expect(stepTau(0, TOTAL, 0.1, 10)).toBe(1);
    });
});
