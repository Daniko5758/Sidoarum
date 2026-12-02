import { describe, expect, it } from 'vitest';
import { STATUS, awal, step } from '../../resources/js/scanner/vr-state.js';

const meta = { stable_frames: 3, empty_frames: 2 };
const lolos = (id) => ({ tipe: 'frame', hasil: { id, pass: true, empty: false } });
const gagal = { tipe: 'frame', hasil: { id: 'X', pass: false, empty: false } };
const kosong = { tipe: 'frame', hasil: { id: 'BUKAN_PRODUK', pass: false, empty: true } };

const jalankan = (state, events) => events.reduce((acc, e) => {
    const r = step(acc.state, e, meta);
    return { state: r.state, efek: [...acc.efek, ...r.efek] };
}, { state, efek: [] });

/** Sampai KARTU untuk id tertentu. */
const sampaiKartu = (id = 'BRG001') => jalankan(awal(), [lolos(id), lolos(id), lolos(id), lolos(id)]);

describe('SIAP dan MENGAMATI', () => {
    it('frame kosong membiarkan status SIAP', () => {
        expect(jalankan(awal(), [kosong, kosong]).state.status).toBe(STATUS.SIAP);
    });

    it('frame bukan kosong pindah ke MENGAMATI tanpa menghitung stabil', () => {
        const { state } = jalankan(awal(), [lolos('BRG001')]);
        expect(state.status).toBe(STATUS.MENGAMATI);
        expect(state.stabil).toBe(0);
    });

    it('stable_frames lolos berturut-turut dengan id sama menghasilkan KARTU satu kali', () => {
        const { state, efek } = sampaiKartu('BRG001');
        expect(state.status).toBe(STATUS.KARTU);
        expect(state.idKartu).toBe('BRG001');
        expect(efek).toEqual([{ tipe: 'kartu', id: 'BRG001' }]);
    });

    it('satu frame gagal mengosongkan penghitung', () => {
        const { state, efek } = jalankan(awal(), [lolos('A'), lolos('A'), lolos('A'), gagal, lolos('A'), lolos('A')]);
        expect(state.status).toBe(STATUS.MENGAMATI);
        expect(efek).toEqual([]);
    });

    it('id berganti di tengah mengulang hitungan dari 1', () => {
        const { state } = jalankan(awal(), [lolos('A'), lolos('A'), lolos('A'), lolos('B')]);
        expect(state.idTerakhir).toBe('B');
        expect(state.stabil).toBe(1);
    });

    it('empty_frames kosong berturut-turut di MENGAMATI kembali ke SIAP', () => {
        const { state } = jalankan(awal(), [lolos('A'), lolos('A'), kosong, kosong]);
        expect(state.status).toBe(STATUS.SIAP);
    });

    it('frame kosong tunggal tidak cukup untuk kembali ke SIAP', () => {
        const { state } = jalankan(awal(), [lolos('A'), lolos('A'), kosong, lolos('A')]);
        expect(state.status).toBe(STATUS.MENGAMATI);
    });
});

describe('KARTU: setuju dan tolak', () => {
    it('frame dibuang selama KARTU (tidak ada kartu ganda)', () => {
        const dasar = sampaiKartu().state;
        const { state, efek } = jalankan(dasar, [lolos('BRG001'), lolos('BRG001'), lolos('BRG002'), kosong, kosong]);
        expect(state.status).toBe(STATUS.KARTU);
        expect(efek).toEqual([]);
    });

    it('setuju memicu efek tambah dan tetap KARTU sampai tambah_selesai', () => {
        const { state, efek } = jalankan(sampaiKartu().state, [{ tipe: 'setuju' }]);
        expect(state.status).toBe(STATUS.KARTU);
        expect(state.menambah).toBe(true);
        expect(efek).toEqual([{ tipe: 'tambah', id: 'BRG001' }]);
    });

    it('ketukan ganda pada setuju hanya memicu satu penambahan', () => {
        const { efek } = jalankan(sampaiKartu().state, [{ tipe: 'setuju' }, { tipe: 'setuju' }]);
        expect(efek.filter((e) => e.tipe === 'tambah')).toHaveLength(1);
    });

    it('tolak diabaikan selama penambahan berjalan', () => {
        const { state } = jalankan(sampaiKartu().state, [{ tipe: 'setuju' }, { tipe: 'tolak' }]);
        expect(state.status).toBe(STATUS.KARTU);
    });

    it('tambah_selesai ok pindah ke MENUNGGU_KOSONG', () => {
        const { state } = jalankan(sampaiKartu().state, [{ tipe: 'setuju' }, { tipe: 'tambah_selesai', ok: true }]);
        expect(state.status).toBe(STATUS.MENUNGGU_KOSONG);
    });

    it('tambah_selesai gagal tetap KARTU dan tombol aktif lagi', () => {
        const { state } = jalankan(sampaiKartu().state, [{ tipe: 'setuju' }, { tipe: 'tambah_selesai', ok: false }]);
        expect(state.status).toBe(STATUS.KARTU);
        expect(state.menambah).toBe(false);
    });

    it('tambah_selesai tanpa penambahan berjalan diabaikan', () => {
        const dasar = sampaiKartu().state;
        expect(step(dasar, { tipe: 'tambah_selesai', ok: true }, meta).state).toEqual(dasar);
    });
});

describe('MENUNGGU_KOSONG', () => {
    const menunggu = () => jalankan(sampaiKartu().state, [{ tipe: 'setuju' }, { tipe: 'tambah_selesai', ok: true }]).state;

    it('produk yang sama tidak menghasilkan kartu baru sebelum diangkat', () => {
        const { state, efek } = jalankan(menunggu(), [lolos('BRG001'), lolos('BRG001'), lolos('BRG001'), lolos('BRG001')]);
        expect(state.status).toBe(STATUS.MENUNGGU_KOSONG);
        expect(efek).toEqual([]);
    });

    it('empty_frames kosong berturut-turut kembali ke SIAP', () => {
        expect(jalankan(menunggu(), [kosong, kosong]).state.status).toBe(STATUS.SIAP);
    });

    it('frame tidak kosong mengulang hitungan kosong', () => {
        expect(jalankan(menunggu(), [kosong, lolos('BRG001'), kosong]).state.status).toBe(STATUS.MENUNGGU_KOSONG);
    });

    it('setelah SIAP produk bisa dipindai lagi (qty naik di server, bukan baris baru)', () => {
        const { efek } = jalankan(menunggu(), [kosong, kosong, lolos('BRG001'), lolos('BRG001'), lolos('BRG001'), lolos('BRG001')]);
        expect(efek).toEqual([{ tipe: 'kartu', id: 'BRG001' }]);
    });
});

describe('PANEL_LABEL', () => {
    const panel = () => jalankan(sampaiKartu().state, [{ tipe: 'tolak' }]);

    it('tolak membuka panel label dan frame dibuang', () => {
        const { state, efek } = panel();
        expect(state.status).toBe(STATUS.PANEL_LABEL);
        expect(efek).toEqual([{ tipe: 'panel', ditolak: 'BRG001' }]);
        expect(jalankan(state, [lolos('BRG002'), kosong, kosong]).state.status).toBe(STATUS.PANEL_LABEL);
    });

    it('pilih_label kembali ke KARTU untuk produk terpilih', () => {
        const { state, efek } = jalankan(panel().state, [{ tipe: 'pilih_label', id: 'BRG002' }]);
        expect(state.status).toBe(STATUS.KARTU);
        expect(state.idKartu).toBe('BRG002');
        expect(efek).toEqual([{ tipe: 'kartu', id: 'BRG002' }]);
    });

    it('lewati pindah ke MENUNGGU_KOSONG (produk ditolak tidak ditawarkan sampai kosong)', () => {
        const { state } = jalankan(panel().state, [{ tipe: 'lewati' }]);
        expect(state.status).toBe(STATUS.MENUNGGU_KOSONG);
        expect(jalankan(state, [lolos('BRG001'), lolos('BRG001'), lolos('BRG001'), lolos('BRG001')]).efek).toEqual([]);
    });

    it('event panel diabaikan di luar PANEL_LABEL', () => {
        const dasar = sampaiKartu().state;
        expect(step(dasar, { tipe: 'pilih_label', id: 'BRG002' }, meta).state).toEqual(dasar);
        expect(step(dasar, { tipe: 'lewati' }, meta).state).toEqual(dasar);
    });
});

describe('reset dan kemurnian', () => {
    it('reset kembali ke status awal dari mana pun', () => {
        expect(step(sampaiKartu().state, { tipe: 'reset' }, meta).state).toEqual(awal());
    });

    it('step tidak mengubah state masukan', () => {
        const dasar = Object.freeze({ ...awal() });
        expect(() => step(dasar, lolos('A'), meta)).not.toThrow();
        expect(dasar).toEqual(awal());
    });

    it('memakai nilai awal bila meta tidak menyebut stable_frames/empty_frames', () => {
        const hasil = jalankan(awal(), [lolos('A'), lolos('A'), lolos('A'), lolos('A'), lolos('A'), lolos('A')]);
        expect(hasil.state.status).toBe(STATUS.KARTU);
    });
});
