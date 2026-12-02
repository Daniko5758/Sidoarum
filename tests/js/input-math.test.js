import { describe, expect, it } from 'vitest';
import {
    blocksKey,
    decimalsOf,
    nextStepValue,
    settleText,
    stepMismatchText,
    tidyIntegerText,
} from '../../resources/js/input-math.js';

describe('decimalsOf', () => {
    it('menghitung angka di belakang titik', () => {
        expect(decimalsOf(1)).toBe(0);
        expect(decimalsOf('0.01')).toBe(2);
        expect(decimalsOf(2.5)).toBe(1);
        expect(decimalsOf(Number.NaN)).toBe(0);
    });
});

describe('nextStepValue', () => {
    const base = { min: 1, max: 10, step: 1 };

    it('menambah dan mengurangi sebesar step', () => {
        expect(nextStepValue({ ...base, value: 5, dir: 1 })).toBe(6);
        expect(nextStepValue({ ...base, value: 5, dir: -1 })).toBe(4);
    });

    it('tidak melewati min dan max', () => {
        expect(nextStepValue({ ...base, value: 10, dir: 1 })).toBe(10);
        expect(nextStepValue({ ...base, value: 1, dir: -1 })).toBe(1);
    });

    it('kolom kosong (NaN) mulai dari min, atau 0 bila tidak ada min', () => {
        expect(nextStepValue({ ...base, value: Number.NaN, dir: 1 })).toBe(1);
        expect(nextStepValue({ ...base, value: Number.NaN, dir: -1 })).toBe(1);
        expect(nextStepValue({ min: -Infinity, max: Infinity, step: 1, value: Number.NaN, dir: 1 })).toBe(0);
    });

    it('step desimal tidak menumpuk galat pecahan', () => {
        let value = 0;
        for (let i = 0; i < 10; i += 1) value = nextStepValue({ min: 0, max: Infinity, step: 0.1, value, dir: 1 });
        expect(value).toBe(1);
    });

    it('tanpa batas atas, nilai besar tetap naik', () => {
        expect(nextStepValue({ min: 0, max: Infinity, step: 1, value: 999, dir: 1 })).toBe(1000);
    });
});

describe('tidyIntegerText', () => {
    const bounds = { max: 10, step: 1 };

    it('membuang nol di depan', () => {
        expect(tidyIntegerText('007', bounds)).toBe('7');
        expect(tidyIntegerText('05', bounds)).toBe('5');
    });

    it('membuang desimal dan memotong ke max', () => {
        expect(tidyIntegerText('3.9', bounds)).toBe('3');
        expect(tidyIntegerText('250', bounds)).toBe('10');
        expect(tidyIntegerText('1e2', { max: Infinity, step: 1 })).toBe('100');
    });

    it('nilai yang sudah rapi, kosong, atau kolom desimal tidak diubah', () => {
        expect(tidyIntegerText('7', bounds)).toBeNull();
        expect(tidyIntegerText('0', bounds)).toBeNull();
        expect(tidyIntegerText('', bounds)).toBeNull();
        expect(tidyIntegerText('12.345', { max: Infinity, step: 0.01 })).toBeNull();
    });

    it('nol negatif menjadi 0', () => {
        expect(tidyIntegerText('-0', { max: Infinity, step: 1 })).toBe('0');
    });
});

describe('settleText', () => {
    it('menjepit ke min dan max', () => {
        expect(settleText('0', { min: 1, max: 10 })).toBe('1');
        expect(settleText('99', { min: 1, max: 10 })).toBe('10');
        expect(settleText('5', { min: 1, max: 10 })).toBeNull();
    });

    it('kolom biasa yang kosong dibiarkan (boleh kosong atau diperiksa required)', () => {
        expect(settleText('', { min: 0, max: Infinity })).toBeNull();
    });

    it('kolom ringkas yang kosong kembali ke nilai sahih terakhir, lalu ke min', () => {
        expect(settleText('', { min: 1, max: 10, compact: true, valid: '3' })).toBe('3');
        expect(settleText('', { min: 1, max: 10, compact: true })).toBe('1');
        expect(settleText('', { min: -Infinity, max: Infinity, compact: true })).toBeNull();
    });

    it('tanpa batas apa pun tidak mengubah angka', () => {
        expect(settleText('-5', { min: -Infinity, max: Infinity })).toBeNull();
    });
});

describe('blocksKey', () => {
    const bounds = { min: 0, step: 1 };

    it('memblokir e E + . , pada kolom bilangan bulat', () => {
        ['e', 'E', '+', '.', ','].forEach((key) => expect(blocksKey({ key }, bounds)).toBe(true));
    });

    it('memblokir minus hanya bila min >= 0', () => {
        expect(blocksKey({ key: '-' }, { min: 0, step: 1 })).toBe(true);
        expect(blocksKey({ key: '-' }, { min: 1, step: 1 })).toBe(true);
        expect(blocksKey({ key: '-' }, { min: -Infinity, step: 1 })).toBe(false);
        expect(blocksKey({ key: '-' }, { min: -5, step: 1 })).toBe(false);
    });

    it('angka dan tombol navigasi lolos', () => {
        ['0', '5', 'Backspace', 'Tab', 'ArrowLeft'].forEach((key) => expect(blocksKey({ key }, bounds)).toBe(false));
    });

    it('kolom desimal (step pecahan) tidak memblokir apa pun', () => {
        expect(blocksKey({ key: '.' }, { min: 0, step: 0.01 })).toBe(false);
        expect(blocksKey({ key: ',' }, { min: 0, step: 0.01 })).toBe(false);
    });

    it('kombinasi dengan Ctrl, Cmd, atau Alt tidak disentuh (mis. Ctrl+E, zoom Ctrl++)', () => {
        expect(blocksKey({ key: 'e', ctrlKey: true }, bounds)).toBe(false);
        expect(blocksKey({ key: '+', ctrlKey: true }, bounds)).toBe(false);
        expect(blocksKey({ key: 'e', metaKey: true }, bounds)).toBe(false);
        expect(blocksKey({ key: '.', altKey: true }, bounds)).toBe(false);
    });
});

describe('stepMismatchText', () => {
    it('kolom bilangan bulat', () => {
        expect(stepMismatchText('Jumlah', '1')).toBe('Jumlah harus bilangan bulat');
        expect(stepMismatchText('Jumlah', '')).toBe('Jumlah harus bilangan bulat');
    });

    it('kolom desimal tidak disebut bilangan bulat', () => {
        expect(stepMismatchText('Margin (%)', '0.01')).toBe('Margin (%) harus kelipatan 0,01');
        expect(stepMismatchText('Berat', '0.5')).toBe('Berat harus kelipatan 0,5');
    });
});

describe('batas tidak masuk akal (max < min), mis. stok 0 pada kolom min 1', () => {
    it('settleText membiarkan nilai', () => {
        expect(settleText('3', { min: 1, max: 0 })).toBeNull();
    });
    it('tidyIntegerText tidak memotong ke max', () => {
        expect(tidyIntegerText('3', { min: 1, max: 0, step: 1 })).toBeNull();
    });
});
