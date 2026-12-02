// Perekat mode VR (spec VR 10.1, 10.5 dan 10.7): memuat model, mengambil frame HP lewat relay, menjalankan
// inferensi di worker, lalu menjalankan keputusan dan mesin status. Tidak menyentuh DOM maupun keranjang;
// antarmuka ada di resources/js/vr.js.
import { pikselKeTensor } from './image-preprocess.js';
import { Reference, decide } from './vr-decision.js';
import { STATUS, awal, step } from './vr-state.js';

export class GalatVr extends Error {
    constructor(kode, pesan) {
        super(pesan);
        this.kode = kode;
    }
}

const FRAME = 224;

/** Muat model aktif. Meta selalu segar (no-store); berkas lain memakai ?v=<versi> (spec 10.1). */
export async function muatModel(base = '/models', ambil = (...args) => fetch(...args)) {
    let metaRes;
    try {
        metaRes = await ambil(`${base}/model_meta.json`, { cache: 'no-store' });
    } catch {
        throw new GalatVr('jaringan', 'Pindai Visual gagal disiapkan. Periksa koneksi ke laptop.');
    }
    if (!metaRes.ok) throw new GalatVr('tidak_ada', 'Model PV belum tersedia.');
    const meta = await metaRes.json().catch(() => null);
    if (!meta || !meta.version) throw new GalatVr('tidak_konsisten', 'Data Pindai Visual tidak lengkap. Minta pemilik mengaktifkan ulang model di halaman Model PV.');

    const v = encodeURIComponent(meta.version);
    // reference.json bertambah isi (vektor umpan balik) tanpa ganti versi model: reference_rev memaksa unduh ulang.
    const vRef = meta.reference_rev ? `${v}.${encodeURIComponent(meta.reference_rev)}` : v;
    let classesRes;
    let refRes;
    let onnxRes;
    try {
        [classesRes, refRes, onnxRes] = await Promise.all([
            ambil(`${base}/classes.json?v=${v}`),
            ambil(`${base}/reference.json?v=${vRef}`),
            ambil(`${base}/product_classifier.onnx?v=${v}`),
        ]);
    } catch {
        throw new GalatVr('jaringan', 'Pindai Visual gagal disiapkan. Periksa koneksi ke laptop.');
    }
    if (!classesRes.ok || !refRes.ok || !onnxRes.ok) throw new GalatVr('gagal_muat', 'Pindai Visual gagal disiapkan.');

    const classes = await classesRes.json();
    const refJson = await refRes.json();
    if (refJson.model_version !== meta.version) throw new GalatVr('tidak_konsisten', 'Data Pindai Visual tidak lengkap. Minta pemilik mengaktifkan ulang model di halaman Model PV.');
    if (!Array.isArray(classes) || !classes.includes(meta.empty_class || 'BUKAN_PRODUK')) {
        throw new GalatVr('tidak_konsisten', 'Data Pindai Visual tidak lengkap. Minta pemilik mengaktifkan ulang model di halaman Model PV.');
    }

    return { meta, classes, ref: Reference.dariJson(refJson, classes), onnx: new Uint8Array(await onnxRes.arrayBuffer()) };
}

/** Adapter worker: satu pekerjaan pada satu waktu, buffer tensor dipindahkan. */
export class PenjalanModel {
    constructor() {
        this.worker = new Worker(new URL('./vr-worker.js', import.meta.url), { type: 'module' });
        this.menunggu = new Map();
        this.nomor = 0;
        this.worker.onmessage = (e) => {
            const p = this.menunggu.get(e.data.id);
            if (!p) return;
            this.menunggu.delete(e.data.id);
            if (e.data.type === 'error') p.reject(new Error(e.data.message));
            else p.resolve(e.data);
        };
        this.worker.onerror = (e) => {
            for (const p of this.menunggu.values()) p.reject(new Error(e.message || 'Pindai Visual mengalami gangguan. Tutup lalu buka lagi Pindai Visual.'));
            this.menunggu.clear();
        };
    }

    #panggil(pesan, transfer = []) {
        return new Promise((resolve, reject) => {
            const id = (this.nomor += 1);
            this.menunggu.set(id, { resolve, reject });
            this.worker.postMessage({ ...pesan, id }, transfer);
        });
    }

    init(onnx) {
        return this.#panggil({ type: 'init', model: onnx });
    }

    /** x: Float32Array; buffernya dipindahkan, jangan dipakai lagi. */
    jalankan(x) {
        return this.#panggil({ type: 'run', buffer: x.buffer }, [x.buffer]);
    }

    hentikan() {
        this.worker.terminate();
        for (const p of this.menunggu.values()) p.reject(new Error('Dihentikan.'));
        this.menunggu.clear();
    }
}

const base64KeBlob = (b64) => {
    const bin = atob(b64);
    const bytes = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i += 1) bytes[i] = bin.charCodeAt(i);
    return new Blob([bytes], { type: 'image/jpeg' });
};

/** Frame HP (JPEG 224x224, sudah dipotong di HP) -> tensor NCHW. Tanpa cermin. */
export async function frameKeTensor(base64, kanvas) {
    const bitmap = await createImageBitmap(base64KeBlob(base64));
    try {
        const ctx = kanvas.getContext('2d', { willReadFrequently: true });
        ctx.imageSmoothingEnabled = true;
        ctx.imageSmoothingQuality = 'high';
        ctx.drawImage(bitmap, 0, 0, FRAME, FRAME);
        return pikselKeTensor(ctx.getImageData(0, 0, FRAME, FRAME).data, FRAME, FRAME);
    } finally {
        bitmap.close?.();
    }
}

const median = (a) => {
    if (!a.length) return 0;
    const s = [...a].sort((x, y) => x - y);
    return s[Math.floor(s.length / 2)];
};

/**
 * Loop mode VR. Callback: onStatus(state), onFrame(base64), onKoneksi(bool), onEfek(efek),
 * onSesiHabis(), onGalat(pesan). Frame yang datang saat KARTU/PANEL_LABEL tidak diproses (polling tetap jalan
 * agar indikator kamera benar); loop dijeda saat tab tidak tampil.
 */
export class PemindaiVr {
    constructor({ model, penjalan, pollPath, pollMs = 150, frameTtlMs = 10000, callback, ambil = (...a) => fetch(...a), kanvas = null }) {
        this.model = model;
        this.penjalan = penjalan;
        this.pollPath = pollPath;
        this.pollMs = pollMs;
        this.frameTtlMs = frameTtlMs;
        this.cb = callback;
        this.ambil = ambil;
        this.kanvas = kanvas ?? Object.assign(document.createElement('canvas'), { width: FRAME, height: FRAME });
        this.state = awal();
        this.aktif = false;
        this.dijeda = false;
        this.adaGalat = false;
        this.snapshot = null;
        this.seq = 0;
        this.terakhirAt = 0;
        this.terhubung = false;
        this.inferensi = [];
        this.jumlahFrame = 0;
        this.mulaiMengamatiAt = 0;
        this.waktuKartu = [];
    }

    /** Teruskan event (setuju/tolak/pilih_label/lewati/tambah_selesai/reset) ke mesin status. */
    kirim(event) {
        const hasil = step(this.state, event, this.model.meta);
        this.#terapkan(hasil);
    }

    #terapkan({ state, efek }) {
        const lama = this.state.status;
        this.state = state;
        if (lama !== STATUS.MENGAMATI && state.status === STATUS.MENGAMATI) this.mulaiMengamatiAt = performance.now();
        for (const e of efek) {
            if (e.tipe === 'kartu' && this.mulaiMengamatiAt) this.waktuKartu.push(performance.now() - this.mulaiMengamatiAt);
            this.cb.onEfek?.(e);
        }
        // Pakai this.state (bukan state): handler efek boleh mengirim event baru dan mengubah status.
        if (lama !== this.state.status || efek.length) this.cb.onStatus?.(this.state);
    }

    statistik() {
        return {
            frame: this.jumlahFrame,
            inferensiMedianMs: median(this.inferensi),
            kartuMs: [...this.waktuKartu],
        };
    }

    async mulai() {
        if (this.aktif) return;
        this.aktif = true;
        this.cb.onStatus?.(this.state);
        while (this.aktif) {
            const t0 = performance.now();
            if (document.hidden) {
                if (!this.dijeda) { this.dijeda = true; this.cb.onJeda?.(true); }
                await new Promise((r) => setTimeout(r, 500));
                continue;
            }
            if (this.dijeda) { this.dijeda = false; this.cb.onJeda?.(false); }
            try {
                await this.#satuPutaran();
                if (this.adaGalat) { this.adaGalat = false; this.cb.onGalat?.(null); } // pulih
            } catch (error) {
                if (!this.aktif) return; // dihentikan saat putaran berjalan
                if (error.sesiHabis) {
                    this.aktif = false;
                    this.cb.onSesiHabis?.();
                    return;
                }
                this.adaGalat = true;
                this.cb.onGalat?.(error.message || 'Pindai Visual mengalami gangguan. Tutup lalu buka lagi Pindai Visual.');
                await new Promise((r) => setTimeout(r, 1000));
            }
            const sisa = this.pollMs - (performance.now() - t0);
            if (sisa > 0) await new Promise((r) => setTimeout(r, sisa));
        }
    }

    async #satuPutaran() {
        const respons = await this.ambil(`${this.pollPath}?after=${this.seq}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });
        if ([401, 404, 419].includes(respons.status)) throw Object.assign(new Error('Sesi habis.'), { sesiHabis: true });
        const sekarang = performance.now();
        if (respons.status === 200) {
            const data = await respons.json();
            if (!this.aktif) return; // ditutup saat menunggu respons
            this.seq = data.seq;
            this.terakhirAt = sekarang;
            this.#setTerhubung(true);
            this.cb.onFrame?.(data.image);
            const diproses = this.state.status !== STATUS.KARTU && this.state.status !== STATUS.PANEL_LABEL;
            if (diproses) await this.#proses(data.image);
            return;
        }
        if (respons.status !== 204) throw new Error('Pindai Visual mengalami gangguan. Tutup lalu buka lagi Pindai Visual.');
        if (this.terhubung && sekarang - this.terakhirAt > this.frameTtlMs) this.#setTerhubung(false);
    }

    async #proses(base64) {
        const x = await frameKeTensor(base64, this.kanvas);
        if (!this.aktif) return; // ditutup saat decode: worker sudah dihentikan, pekerjaan baru tidak akan pernah dibalas
        const t0 = performance.now();
        const out = await this.penjalan.jalankan(x);
        this.inferensi.push(performance.now() - t0);
        if (this.inferensi.length > 100) this.inferensi.shift();
        this.jumlahFrame += 1;
        if (!this.aktif) return; // ditutup saat inferensi berjalan
        const hasil = decide(out.logits, out.embedding, this.model.meta, this.model.classes, this.model.ref);
        // Frame dan hasil terakhir: bila frame ini memicu kartu lalu ✗, inilah bahan umpan balik (spec 11 butir 1).
        this.snapshot = { frame: base64, hasil, terkirim: false };
        this.cb.onHasil?.(hasil);
        this.#terapkan(step(this.state, { tipe: 'frame', hasil }, this.model.meta));
    }

    #setTerhubung(nilai) {
        if (this.terhubung === nilai) return;
        this.terhubung = nilai;
        this.cb.onKoneksi?.(nilai);
    }

    hentikan() {
        this.aktif = false;
        this.penjalan?.hentikan();
    }
}
