import { describe, expect, it } from 'vitest';
import { persen, pesanKonfirmasi, pesanLangkahSelesai, rincianKekurangan, rincianPetunjuk, tercapai } from '../../resources/js/vr-pemandu-teks.js';

describe('persen dan tercapai', () => {
    it('menghitung persentase dan menjepit 0-100', () => {
        expect(persen(5, 10)).toBe(50);
        expect(persen(0, 10)).toBe(0);
        expect(persen(12, 10)).toBe(100);
        expect(persen(-1, 10)).toBe(0);
        expect(persen(3, 0)).toBe(0);
    });

    it('langkah tercapai tepat di target, bukan sebelumnya', () => {
        expect(tercapai(9, 10)).toBe(false);
        expect(tercapai(10, 10)).toBe(true);
        expect(tercapai(11, 10)).toBe(true);
        expect(tercapai(0, 0)).toBe(false);
    });
});

describe('pesanKonfirmasi', () => {
    it('barang baru memakai kalimat konfirmasi pengambilan data latih', () => {
        expect(pesanKonfirmasi({ nama: 'Gula 1 kg', aktif: true, selesai: 0, total: 6 }))
            .toBe('Apakah Anda yakin mau mengambil data latih untuk barang Gula 1 kg?');
    });

    it('barang yang VR-nya belum aktif diberi tahu akan diaktifkan', () => {
        expect(pesanKonfirmasi({ nama: 'Gula 1 kg', aktif: false, selesai: 0, total: 6 })).toContain('Pindai Visual untuk barang ini akan diaktifkan.');
    });

    it('barang yang sudah separuh jalan dilanjutkan dari langkah berikutnya', () => {
        expect(pesanKonfirmasi({ nama: 'Gula 1 kg', aktif: true, selesai: 2, total: 6 })).toContain('dilanjutkan dari sesi 3 dari 6');
    });

    it('semua langkah selesai menyebut pemeriksaan data', () => {
        expect(pesanKonfirmasi({ nama: 'Gula 1 kg', aktif: true, selesai: 6, total: 6 })).toContain('sudah selesai');
    });
});

describe('rincianPetunjuk', () => {
    const langkah = { target: 10, kondisi: [['Cahaya', 'Terang'], ['Latar', 'Meja kasir']] };

    it('menaruh sisa foto di baris pertama lalu kondisi dari konfigurasi', () => {
        expect(rincianPetunjuk(langkah, 0)).toEqual([['Foto yang diambil', '10 lagi (dari 10)'], ['Cahaya', 'Terang'], ['Latar', 'Meja kasir']]);
        expect(rincianPetunjuk(langkah, 4)[0][1]).toBe('6 lagi (dari 10)');
    });

    it('sisa foto tidak negatif', () => {
        expect(rincianPetunjuk(langkah, 14)[0][1]).toBe('0 lagi (dari 10)');
    });
});

describe('pesanLangkahSelesai', () => {
    it('sesi biasa menyebut sesi berikutnya beserta jumlah dan jenis fotonya', () => {
        const hasil = pesanLangkahSelesai({ nomor: 1, total: 6, target: 10, split: 'LATIH', berikutnya: { split: 'LATIH', judul: 'Cahaya redup atau berwarna lain', target: 10 } });
        expect(hasil.title).toBe('Sesi 1 selesai');
        expect(hasil.message).toContain('10 foto latihan sudah masuk');
        expect(hasil.message).toContain('Berikutnya sesi 2 dari 6: Cahaya redup atau berwarna lain, 10 foto latihan');
        expect(hasil.confirmLabel).toBe('Lanjut ke sesi 2');
    });

    it('tanpa info berikutnya tetap menyebut nomor sesi berikutnya', () => {
        expect(pesanLangkahSelesai({ nomor: 1, total: 6, target: 10, split: 'LATIH' }).message).toContain('Berikutnya sesi 2 dari 6');
    });

    it('sesi terakhir mengarah ke pemeriksaan data', () => {
        const hasil = pesanLangkahSelesai({ nomor: 6, total: 6, target: 15, split: 'UJI' });
        expect(hasil.message).toContain('Semua foto untuk barang ini sudah terkumpul');
        expect(hasil.confirmLabel).toBe('Periksa data');
    });
});

describe('rincianKekurangan', () => {
    it('menyebut langkah, split, dan jumlah foto yang kurang', () => {
        expect(rincianKekurangan([{ nomor: 3, split: 'LATIH', kurang: 4 }, { nomor: 6, split: 'UJI', kurang: 15 }]))
            .toEqual([['Sesi 3 (Latihan)', 'kurang 4 foto'], ['Sesi 6 (Uji akhir)', 'kurang 15 foto']]);
    });
});

describe('label sesi tetap dan tambahan', () => {
    it('sesi tetap memakai kata Sesi dan tambahan memakai kata Sesi tambahan', async () => {
        const { labelLangkah } = await import('../../resources/js/vr-pemandu-teks.js');
        expect(labelLangkah({ nomor: 2, total: 6 })).toBe('Sesi 2 dari 6');
        expect(labelLangkah({ nomor: 1, total: 2, jenis: 'tambahan' })).toBe('Sesi tambahan 1 dari 2');
    });

    it('pesan selesai untuk sesi tambahan memakai kata sesi tambahan', () => {
        const hasil = pesanLangkahSelesai({ nomor: 1, total: 3, target: 10, split: 'LATIH', jenis: 'tambahan' });
        expect(hasil.title).toBe('Sesi tambahan 1 selesai');
        expect(hasil.confirmLabel).toBe('Lanjut ke sesi tambahan 2');
        expect(pesanLangkahSelesai({ nomor: 3, total: 3, target: 15, split: 'UJI', jenis: 'tambahan' }).message).toContain('memeriksa datanya lagi');
    });

    it('nama dan arti jenis foto mudah dibaca', async () => {
        const { namaSplit, artiSplit, pesanPetunjuk } = await import('../../resources/js/vr-pemandu-teks.js');
        expect(namaSplit('VALIDASI')).toBe('Pengecekan');
        expect(artiSplit('UJI')).toBe('foto untuk menguji hasil akhir');
        expect(pesanPetunjuk({ judul: 'Cahaya terang', split: 'LATIH' })).toBe('Cahaya terang. Ini foto untuk mengajari sistem mengenali barang. Ikuti kondisi di bawah, lalu ambil fotonya.');
    });

    it('barang yang hanya butuh sesi tambahan tidak diajak mengulang enam langkah', () => {
        const teks = pesanKonfirmasi({ nama: 'Gula', aktif: true, tetap: false, selesai: 0, total: 6, tambahan: 2 });
        expect(teks).toBe('Barang Gula perlu 2 sesi foto tambahan hasil pemeriksaan data. Lanjutkan?');
    });
});

describe('hasil pemeriksaan data', () => {
    const dasar = { batas_top1: 0.85, top1_uji: 0.88, bisa_dilatih: true, masalah_global: [], barang: {}, tindakan: [] };

    it('teks tahap proses dan persennya dijepit', async () => {
        const { teksTahapCek } = await import('../../resources/js/vr-pemandu-teks.js');
        expect(teksTahapCek('training', 42)).toBe('Latihan percobaan (42%)');
        expect(teksTahapCek('tidak-dikenal', 150)).toBe('Memproses (100%)');
        expect(teksTahapCek('kalibrasi', undefined)).toBe('Mengatur tingkat yakin sistem (0%)');
    });

    it('mengelompokkan sesi tambahan per barang dengan nomor sesi, jenis foto, dan total', async () => {
        const { grupTindakan } = await import('../../resources/js/vr-pemandu-teks.js');
        const hasil = {
            ...dasar,
            tindakan: [
                { kelas: 'B1', nama: 'Gula', split: 'LATIH', foto: 10 },
                { kelas: 'B1', nama: 'Gula', split: 'VALIDASI', foto: 15 },
                { kelas: 'B2', nama: 'Teh', split: 'LATIH', foto: 10 },
            ],
        };
        expect(grupTindakan(hasil)).toEqual([
            { kelas: 'B1', title: 'Gula', meta: 'Total 25 foto · 2 sesi', lines: [['Sesi 1 · Latihan', '10 foto'], ['Sesi 2 · Pengecekan', '15 foto']], sesi: 2, foto: 25, aksi: 'Ambil', nilai: 'B1' },
            { kelas: 'B2', title: 'Teh', meta: 'Total 10 foto · 1 sesi', lines: [['Sesi 1 · Latihan', '10 foto']], sesi: 1, foto: 10, aksi: 'Ambil', nilai: 'B2' },
        ]);
    });

    it('data lolos mengarah ke halaman latih ulang tanpa memaksa', async () => {
        const { modalHasilCek } = await import('../../resources/js/vr-pemandu-teks.js');
        const isi = modalHasilCek({ ...dasar, lolos_semua: true });
        expect(isi).toMatchObject({ lolos: true, tindakan: false, title: 'Data sudah bagus', confirmLabel: 'Buka halaman Latih ulang', cancelLabel: 'Nanti saja', wide: false });
        expect(isi.message).toContain('tidak dijalankan otomatis');
    });

    it('data belum lolos menampilkan daftar barang, sesi, jenis foto, total, dan tombol Proses tanpa istilah teknis', async () => {
        const { modalHasilCek } = await import('../../resources/js/vr-pemandu-teks.js');
        const isi = modalHasilCek({
            ...dasar,
            lolos_semua: false,
            masalah_global: ['Foto uji terlalu mirip.'],
            barang: { B1: { masalah: ['Sering tertukar dengan Teh (8 foto).'] } },
            tindakan: [{ kelas: 'B1', nama: 'Gula', split: 'LATIH', foto: 10 }, { kelas: 'B1', nama: 'Gula', split: 'VALIDASI', foto: 15 }],
        });
        expect(isi).toMatchObject({ lolos: false, tindakan: true, title: 'Perlu foto tambahan', confirmLabel: 'Proses', cancelLabel: 'Nanti saja', wide: true, kelas: 'B1' });
        expect(isi.summary).toBe('Total 1 barang · 2 sesi · 25 foto');
        expect(isi.groups).toHaveLength(1);
        expect(isi.groups[0].aksi).toBeUndefined(); // satu barang: tombol Ambil tidak perlu
        expect(isi.groups[0].lines).toEqual([['Sesi 1 · Latihan', '10 foto'], ['Sesi 2 · Pengecekan', '15 foto']]);
        expect(JSON.stringify(isi)).not.toMatch(/Top-1|kalibrasi|Kebocoran|85%|Perhatian/i);
    });

    it('banyak barang menyebut jumlah barang pada pesan dan ringkasan', async () => {
        const { modalHasilCek } = await import('../../resources/js/vr-pemandu-teks.js');
        const isi = modalHasilCek({
            ...dasar,
            lolos_semua: false,
            tindakan: [{ kelas: 'B1', nama: 'Gula', split: 'LATIH', foto: 10 }, { kelas: 'B2', nama: 'Teh', split: 'LATIH', foto: 10 }, { kelas: 'B2', nama: 'Teh', split: 'VALIDASI', foto: 15 }],
        });
        expect(isi.message).toContain('2 barang');
        expect(isi.message).toContain('Ambil untuk satu barang saja');
        expect(isi.groups.map((g) => [g.aksi, g.nilai])).toEqual([['Ambil', 'B1'], ['Ambil', 'B2']]);
        expect(isi.summary).toBe('Total 2 barang · 3 sesi · 35 foto');
    });

    it('tanpa sesi tambahan otomatis hanya memberi tahu masalahnya', async () => {
        const { modalHasilCek } = await import('../../resources/js/vr-pemandu-teks.js');
        const isi = modalHasilCek({ ...dasar, lolos_semua: false, masalah_global: ['Foto uji terlalu mirip.'] });
        expect(isi).toMatchObject({ tindakan: false, lolos: false, confirmLabel: 'Mengerti' });
        expect(isi.items).toEqual(['Foto uji terlalu mirip.']);
    });
});

describe('pesanLangkahSelesai dengan barang lain yang menunggu', () => {
    const terakhir = { jenis: 'tambahan', nomor: 2, total: 2, split: 'VALIDASI', target: 15, berikutnya: null };

    it('sesi terakhir menyebut barang berikutnya, bukan pemeriksaan data', () => {
        const isi = pesanLangkahSelesai(terakhir, [{ kelas: 'BRG015', nama: 'Joyko Oil Pastel', sesi: 2 }]);
        expect(isi.confirmLabel).toBe('Lanjut ke Joyko Oil Pastel');
        expect(isi.message).toContain('Joyko Oil Pastel');
        expect(isi.message).not.toContain('memeriksa datanya');
    });

    it('lebih dari satu barang menunggu: sebut jumlah dan yang pertama', () => {
        const isi = pesanLangkahSelesai(terakhir, [{ nama: 'A', sesi: 1 }, { nama: 'B', sesi: 1 }]);
        expect(isi.message).toContain('2 barang lain');
        expect(isi.confirmLabel).toBe('Lanjut ke A');
    });

    it('tanpa barang lain tetap mengarah ke pemeriksaan data; sesi bukan terakhir tidak berubah', () => {
        expect(pesanLangkahSelesai(terakhir, []).confirmLabel).toBe('Periksa data');
        const tengah = { ...terakhir, nomor: 1, berikutnya: { judul: 'Validasi', target: 15, split: 'VALIDASI' } };
        expect(pesanLangkahSelesai(tengah, [{ nama: 'A', sesi: 1 }]).confirmLabel).toBe('Lanjut ke sesi tambahan 2');
    });
});
