import { describe, expect, it } from 'vitest';
import { buatPeminta } from '../../resources/js/vr-pemandu-minta.js';

describe('buatPeminta', () => {
    it('meminta langkah barang berikutnya dari dalam pemrosesan jawaban barang pertama', async () => {
        const diminta = [];
        const dipakai = [];
        let kelas = 'spidol';
        let minta;
        minta = buatPeminta({
            ambil: async () => { diminta.push(kelas); return { kelas, selesai: kelas === 'spidol' }; },
            terapkan: async (data) => {
                dipakai.push(data.kelas);
                // seperti tampilkanSelesai: barang pertama selesai, lalu pindah ke barang kedua dan minta langkahnya
                if (data.selesai) { kelas = 'oil-pastel'; await minta(); }
            },
        });

        await minta();

        expect(diminta).toEqual(['spidol', 'oil-pastel']);
        expect(dipakai).toEqual(['spidol', 'oil-pastel']);
    });

    it('membuang permintaan ganda yang datang saat permintaan ke server masih berjalan', async () => {
        let jumlah = 0;
        let selesaiAmbil;
        const minta = buatPeminta({
            ambil: () => { jumlah += 1; return new Promise((r) => { selesaiAmbil = r; }); },
            terapkan: async () => {},
        });

        const pertama = minta();
        const kedua = await minta();
        selesaiAmbil({});
        await pertama;

        expect(kedua).toBe(false);
        expect(jumlah).toBe(1);
    });

    it('melepas penjaga bila permintaan ke server gagal', async () => {
        let panggilan = 0;
        const minta = buatPeminta({
            ambil: async () => { panggilan += 1; if (panggilan === 1) throw new Error('jaringan putus'); return {}; },
            terapkan: async () => {},
        });

        await expect(minta()).rejects.toThrow('jaringan putus');
        await expect(minta()).resolves.toBe(true);
    });
});
