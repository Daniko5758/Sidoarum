import { afterEach, describe, expect, it, vi } from 'vitest';
import { GalatVr, PemindaiVr, muatModel } from '../../resources/js/scanner/visual-recognition.js';
import { STATUS, awal } from '../../resources/js/scanner/vr-state.js';

const json = (obj, status = 200) => ({ ok: status >= 200 && status < 300, status, json: async () => obj, arrayBuffer: async () => new ArrayBuffer(8) });
const meta = { version: 'v1', empty_class: 'BUKAN_PRODUK' };
const classes = ['BRG001', 'BUKAN_PRODUK'];
const ref = { model_version: 'v1', classes, vectors: [[1, 0], [0, 1]], labels: ['BRG001', 'BUKAN_PRODUK'] };

/** fetch tiruan: peta path (tanpa query) -> respons; mencatat permintaan. */
const buatAmbil = (peta) => {
    const dipanggil = [];
    const ambil = async (url, opsi) => {
        dipanggil.push({ url, opsi });
        const kunci = url.split('?')[0];
        if (!(kunci in peta)) return json({}, 404);
        const nilai = peta[kunci];
        return typeof nilai === 'function' ? nilai() : nilai;
    };
    return { ambil, dipanggil };
};

const lengkap = () => ({
    '/models/model_meta.json': json(meta),
    '/models/classes.json': json(classes),
    '/models/reference.json': json(ref),
    '/models/product_classifier.onnx': json({}),
});

describe('muatModel', () => {
    it('memuat model, meta tanpa cache dan berkas lain dengan ?v=<versi>', async () => {
        const { ambil, dipanggil } = buatAmbil(lengkap());
        const model = await muatModel('/models', ambil);

        expect(model.meta.version).toBe('v1');
        expect(model.classes).toEqual(classes);
        expect(model.ref.n).toBe(2);
        expect(model.onnx).toBeInstanceOf(Uint8Array);
        expect(dipanggil[0]).toMatchObject({ url: '/models/model_meta.json', opsi: { cache: 'no-store' } });
        expect(dipanggil.slice(1).map((p) => p.url).sort()).toEqual([
            '/models/classes.json?v=v1',
            '/models/product_classifier.onnx?v=v1',
            '/models/reference.json?v=v1',
        ]);
    });

    it('reference_rev di meta memaksa reference.json diunduh ulang (vektor umpan balik)', async () => {
        const { ambil, dipanggil } = buatAmbil({ ...lengkap(), '/models/model_meta.json': json({ ...meta, reference_rev: 3 }) });
        await muatModel('/models', ambil);
        expect(dipanggil.map((p) => p.url)).toContain('/models/reference.json?v=v1.3');
        expect(dipanggil.map((p) => p.url)).toContain('/models/classes.json?v=v1');
    });

    it('model belum ada (meta 404) -> galat "tidak_ada"', async () => {
        const { ambil } = buatAmbil({});
        await expect(muatModel('/models', ambil)).rejects.toMatchObject({ kode: 'tidak_ada', message: 'Model PV belum tersedia.' });
    });

    it('versi referensi berbeda dari meta -> "Model tidak konsisten"', async () => {
        const { ambil } = buatAmbil({ ...lengkap(), '/models/reference.json': json({ ...ref, model_version: 'v0' }) });
        await expect(muatModel('/models', ambil)).rejects.toMatchObject({
            kode: 'tidak_konsisten',
            message: 'Data Pindai Visual tidak lengkap. Minta pemilik mengaktifkan ulang model di halaman Model PV.',
        });
    });

    it('kelas kosong (BUKAN_PRODUK) tidak ada di classes.json -> tidak konsisten', async () => {
        const { ambil } = buatAmbil({ ...lengkap(), '/models/classes.json': json(['BRG001']) });
        await expect(muatModel('/models', ambil)).rejects.toMatchObject({ kode: 'tidak_konsisten' });
    });

    it('berkas model gagal diunduh -> "gagal_muat"', async () => {
        const { ambil } = buatAmbil({ ...lengkap(), '/models/product_classifier.onnx': json({}, 500) });
        await expect(muatModel('/models', ambil)).rejects.toMatchObject({ kode: 'gagal_muat' });
    });

    it('jaringan putus -> galat jaringan, bukan "belum tersedia"', async () => {
        const ambil = async () => { throw new TypeError('network'); };
        const galat = await muatModel('/models', ambil).catch((e) => e);
        expect(galat).toBeInstanceOf(GalatVr);
        expect(galat.kode).toBe('jaringan');
    });
});

describe('PemindaiVr (loop relay)', () => {
    const kanvas = { getContext: () => ({ drawImage() {}, getImageData: () => ({ data: new Uint8ClampedArray(224 * 224 * 4) }) }) };
    const model = { meta: {}, classes: [], ref: {} };
    const frame200 = (seq) => ({ status: 200, json: async () => ({ seq, image: 'AAAA' }) });
    const buatPemindai = (ambil, penjalan, callback = {}) => new PemindaiVr({ model, penjalan, pollPath: '/poll', pollMs: 1, callback, ambil, kanvas });

    afterEach(() => {
        delete globalThis.document;
        delete globalThis.createImageBitmap;
    });

    it('hentikan() saat frame sedang di-decode tidak mengirim pekerjaan ke worker yang sudah dihentikan', async () => {
        globalThis.document = { hidden: false };
        let selesaiDecode;
        globalThis.createImageBitmap = () => new Promise((resolve) => { selesaiDecode = () => resolve({ close() {} }); });
        const penjalan = { jalankan: vi.fn(), hentikan: vi.fn() };
        let nomor = 0;
        const ambil = async () => (nomor++ === 0 ? frame200(1) : { status: 204 });
        const pemindai = buatPemindai(ambil, penjalan);

        const loop = pemindai.mulai();
        await vi.waitFor(() => expect(selesaiDecode).toBeTypeOf('function'));
        pemindai.hentikan();
        selesaiDecode();
        await loop;

        expect(penjalan.jalankan).not.toHaveBeenCalled();
    });

    it.each([401, 404, 419])('respons %i dari relay menghentikan loop dan memanggil onSesiHabis', async (kode) => {
        globalThis.document = { hidden: false };
        const onSesiHabis = vi.fn();
        const ambil = vi.fn(async () => ({ status: kode }));
        const pemindai = buatPemindai(ambil, { jalankan: vi.fn(), hentikan: vi.fn() }, { onSesiHabis });

        await pemindai.mulai();

        expect(onSesiHabis).toHaveBeenCalledTimes(1);
        expect(ambil).toHaveBeenCalledTimes(1); // tidak mencoba lagi
        expect(pemindai.aktif).toBe(false);
    });

    it('frame yang datang saat KARTU tidak diproses, tetapi pratinjau dan koneksi tetap diperbarui', async () => {
        globalThis.document = { hidden: false };
        const penjalan = { jalankan: vi.fn(), hentikan: vi.fn() };
        const onFrame = vi.fn();
        const onKoneksi = vi.fn();
        const pemindai = buatPemindai(async () => frame200(7), penjalan, { onFrame: (b64) => { onFrame(b64); pemindai.hentikan(); }, onKoneksi });
        pemindai.state = { ...awal(), status: STATUS.KARTU, idKartu: 'BRG001' };

        await pemindai.mulai();

        expect(penjalan.jalankan).not.toHaveBeenCalled();
        expect(onFrame).toHaveBeenCalledWith('AAAA');
        expect(onKoneksi).toHaveBeenCalledWith(true);
        expect(pemindai.seq).toBe(7);
    });

    it('loop dijeda (tanpa memanggil relay) selama tab tersembunyi', async () => {
        globalThis.document = { hidden: true };
        const onJeda = vi.fn();
        const ambil = vi.fn(async () => ({ status: 204 }));
        const pemindai = buatPemindai(ambil, { jalankan: vi.fn(), hentikan: vi.fn() }, { onJeda });

        const loop = pemindai.mulai();
        await vi.waitFor(() => expect(onJeda).toHaveBeenCalledWith(true));
        pemindai.hentikan();
        await loop;

        expect(ambil).not.toHaveBeenCalled();
    });
});
