import { describe, expect, it } from 'vitest';
import { Reference, argmax, decide, l2norm, softmax } from '../../resources/js/scanner/vr-decision.js';

const classes = ['BRG001', 'BRG002', 'BUKAN_PRODUK'];
const meta = { temperature: 1, confidence_threshold: 0.85, margin_min: 0.2, knn_k: 3, knn_sim_min: 0.7, empty_class: 'BUKAN_PRODUK' };

/** Referensi 2 dimensi: BRG001 searah sumbu x, BRG002 sumbu y, BUKAN_PRODUK diagonal negatif. */
const ref = Reference.dariJson({
    vectors: [[1, 0], [0.99, 0.1], [0, 1], [0.1, 0.99], [-0.7, -0.7]],
    labels: ['BRG001', 'BRG001', 'BRG002', 'BRG002', 'BUKAN_PRODUK'],
}, classes);

const logitUntuk = (indeks, kuat = 8) => classes.map((_, i) => (i === indeks ? kuat : 0));

describe('softmax / l2norm / argmax', () => {
    it('softmax berjumlah 1 dan temperature melunakkan sebaran', () => {
        const tajam = softmax([2, 1, 0], 1);
        const lunak = softmax([2, 1, 0], 4);
        expect(tajam.reduce((a, b) => a + b, 0)).toBeCloseTo(1, 6);
        expect(lunak[0]).toBeLessThan(tajam[0]);
    });

    it('softmax tidak meluap pada logit besar', () => {
        const p = softmax([1000, 999, 0], 1);
        expect(Number.isFinite(p[0])).toBe(true);
        expect(p[0]).toBeGreaterThan(0.7);
    });

    it('l2norm menghasilkan panjang 1 dan aman untuk vektor nol', () => {
        const v = l2norm([3, 4]);
        expect(Math.hypot(v[0], v[1])).toBeCloseTo(1, 6);
        expect(Array.from(l2norm([0, 0]))).toEqual([0, 0]);
    });

    it('argmax memilih indeks terbesar', () => {
        expect(argmax([0.1, 0.7, 0.2])).toBe(1);
    });
});

describe('Reference.query', () => {
    it('mengembalikan kelas mayoritas berbobot dan kemiripan tetangga terdekat', () => {
        const hasil = ref.query(l2norm([1, 0.05]), 3);
        expect(hasil.cls).toBe(0); // BRG001
        expect(hasil.sim).toBeGreaterThan(0.99);
    });

    it('referensi kosong tidak menghasilkan kelas', () => {
        const kosong = new Reference(new Float32Array(0), [], 2);
        expect(kosong.query(l2norm([1, 0]))).toEqual({ cls: -1, sim: 0 });
    });
});

describe('decide (aturan 9.6)', () => {
    it('lolos bila semua syarat terpenuhi', () => {
        const hasil = decide(logitUntuk(0), [1, 0.02], meta, classes, ref);
        expect(hasil.id).toBe('BRG001');
        expect(hasil.pass).toBe(true);
        expect(hasil.empty).toBe(false);
        expect(hasil.knnCls).toBe('BRG001');
    });

    it('tidak lolos bila skor di bawah ambang', () => {
        const hasil = decide([1, 0.9, 0], [1, 0.02], meta, classes, ref);
        expect(hasil.pass).toBe(false);
    });

    it('tidak lolos bila margin juara 1 dan 2 terlalu kecil', () => {
        const hasil = decide([5, 4.7, -5], [1, 0.02], { ...meta, confidence_threshold: 0.5 }, classes, ref);
        expect(hasil.margin).toBeLessThan(0.2);
        expect(hasil.pass).toBe(false);
    });

    it('tidak lolos bila kelas kNN berbeda dari classifier', () => {
        const hasil = decide(logitUntuk(0), [0.02, 1], meta, classes, ref); // embedding searah BRG002
        expect(hasil.knnCls).toBe('BRG002');
        expect(hasil.pass).toBe(false);
    });

    it('tidak lolos bila kemiripan kNN di bawah knn_sim_min', () => {
        const hasil = decide(logitUntuk(0), [1, 0.02], { ...meta, knn_sim_min: 1.01 }, classes, ref);
        expect(hasil.pass).toBe(false);
    });

    it('juara BUKAN_PRODUK tidak pernah lolos dan menjadi frame kosong bila skor >= 0,6', () => {
        const hasil = decide(logitUntuk(2), [-0.7, -0.7], meta, classes, ref);
        expect(hasil.pass).toBe(false);
        expect(hasil.empty).toBe(true);
    });

    it('kandidat berurut skor tanpa BUKAN_PRODUK, dan embedding mentah ikut dikembalikan', () => {
        const emb = [0.5, 2];
        const hasil = decide([2, 1, 3], emb, meta, classes, ref); // BUKAN_PRODUK juara 1
        expect(hasil.kandidat.map((k) => k.id)).toEqual(['BRG001', 'BRG002']);
        expect(hasil.kandidat[0].skor).toBeGreaterThan(hasil.kandidat[1].skor);
        expect(hasil.embedding).toBe(emb);
    });

    it('BUKAN_PRODUK dengan skor rendah bukan frame kosong', () => {
        const hasil = decide([0.4, 0.3, 0.5], [-0.7, -0.7], meta, classes, ref);
        expect(hasil.id).toBe('BUKAN_PRODUK');
        expect(hasil.empty).toBe(false);
    });
});
