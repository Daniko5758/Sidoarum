import { describe, expect, it } from 'vitest';
import { hitungCrop, kotakPanduanPersen } from '../../resources/js/scanner/image-preprocess.js';

describe('hitungCrop', () => {
    it('memotong persegi di tengah frame landscape', () => {
        // 1280x720, rasio 0,7 -> sisi 504, titik tengah sama dengan tengah frame
        expect(hitungCrop(1280, 720, 0.7)).toEqual({ sx: 388, sy: 108, sisi: 504 });
    });

    it('memotong persegi di tengah frame portrait', () => {
        expect(hitungCrop(720, 1280, 0.7)).toEqual({ sx: 108, sy: 388, sisi: 504 });
    });

    it('rasio 1 memakai sisi terpendek penuh', () => {
        expect(hitungCrop(640, 480, 1)).toEqual({ sx: 80, sy: 0, sisi: 480 });
    });

    it('menolak ukuran atau rasio tidak valid', () => {
        expect(() => hitungCrop(0, 480, 0.7)).toThrow(RangeError);
        expect(() => hitungCrop(640, 480, 0)).toThrow(RangeError);
        expect(() => hitungCrop(640, 480, 1.2)).toThrow(RangeError);
    });

    it('selalu berada di dalam frame', () => {
        for (const [w, h] of [[1280, 720], [1920, 1080], [640, 480], [321, 513]]) {
            const { sx, sy, sisi } = hitungCrop(w, h, 0.7);
            expect(sx).toBeGreaterThanOrEqual(0);
            expect(sy).toBeGreaterThanOrEqual(0);
            expect(sx + sisi).toBeLessThanOrEqual(w);
            expect(sy + sisi).toBeLessThanOrEqual(h);
        }
    });
});

describe('kotakPanduanPersen', () => {
    it('sama dengan area potong dalam persen frame', () => {
        const k = kotakPanduanPersen(1280, 720, 0.7);
        expect(k.kiri).toBeCloseTo((388 / 1280) * 100, 6);
        expect(k.atas).toBeCloseTo((108 / 720) * 100, 6);
        expect(k.lebar).toBeCloseTo((504 / 1280) * 100, 6);
        expect(k.tinggi).toBeCloseTo((504 / 720) * 100, 6);
    });

    it('kotak berada di tengah (kiri + lebar/2 = 50%)', () => {
        const k = kotakPanduanPersen(1280, 720, 0.7);
        expect(k.kiri + k.lebar / 2).toBeCloseTo(50, 0);
        expect(k.atas + k.tinggi / 2).toBeCloseTo(50, 0);
    });
});

import { pikselKeTensor } from '../../resources/js/scanner/image-preprocess.js';

describe('pikselKeTensor', () => {
    it('menyusun NCHW dengan normalisasi ImageNet dan mengabaikan alfa', () => {
        // 2 piksel (1×2): merah penuh dan abu-abu 128, alfa 77 diabaikan
        const data = new Uint8ClampedArray([255, 0, 0, 77, 128, 128, 128, 255]);
        const t = pikselKeTensor(data, 2, 1);
        expect(t).toBeInstanceOf(Float32Array);
        expect(t.length).toBe(6);
        // kanal R: piksel0 = (1 − 0,485)/0,229, piksel1 = (128/255 − 0,485)/0,229
        expect(t[0]).toBeCloseTo((1 - 0.485) / 0.229, 5);
        expect(t[1]).toBeCloseTo((128 / 255 - 0.485) / 0.229, 5);
        // kanal G piksel0 = (0 − 0,456)/0,224 ; kanal B piksel0 = (0 − 0,406)/0,225
        expect(t[2]).toBeCloseTo((0 - 0.456) / 0.224, 5);
        expect(t[4]).toBeCloseTo((0 - 0.406) / 0.225, 5);
    });

    it('menolak data yang terlalu pendek', () => {
        expect(() => pikselKeTensor(new Uint8ClampedArray(7), 2, 1)).toThrow(RangeError);
    });
});
