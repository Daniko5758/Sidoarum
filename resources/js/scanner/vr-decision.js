// Aturan keputusan VR (spec VR 9.6 dan 10.7). Fungsi murni tanpa DOM; disalin dan dirapikan dari spike/b_browser/src/vr.js.

/** Skor kelas BUKAN_PRODUK minimal agar frame dianggap kosong (spec 9.6, usulan). */
export const KOSONG_MIN = 0.6;

export function softmax(logits, suhu = 1) {
    const t = suhu > 0 ? suhu : 1;
    let maks = -Infinity;
    for (const v of logits) maks = Math.max(maks, v / t);
    const e = new Float32Array(logits.length);
    let jumlah = 0;
    for (let i = 0; i < logits.length; i += 1) {
        e[i] = Math.exp(logits[i] / t - maks);
        jumlah += e[i];
    }
    for (let i = 0; i < e.length; i += 1) e[i] /= jumlah;
    return e;
}

export function l2norm(v) {
    let s = 0;
    for (let i = 0; i < v.length; i += 1) s += v[i] * v[i];
    s = Math.sqrt(s) || 1;
    const o = new Float32Array(v.length);
    for (let i = 0; i < v.length; i += 1) o[i] = v[i] / s;
    return o;
}

export function argmax(a) {
    let terbaik = 0;
    for (let i = 1; i < a.length; i += 1) if (a[i] > a[terbaik]) terbaik = i;
    return terbaik;
}

/** Vektor acuan kNN. Semua vektor sudah L2; kemiripan = hasil kali dalam. */
export class Reference {
    /** vectors: Float32Array datar N*dim; labels: Array<number> indeks kelas */
    constructor(vectors, labels, dim = 1024) {
        this.v = vectors;
        this.labels = labels;
        this.dim = dim;
        this.n = labels.length;
    }

    /** Dari isi reference.json ({model_version, classes, vectors, labels}); label teks dipetakan ke indeks classes. */
    static dariJson(json, classes) {
        const dim = json.vectors.length ? json.vectors[0].length : 0;
        const rata = new Float32Array(json.vectors.length * dim);
        json.vectors.forEach((baris, i) => rata.set(baris, i * dim));

        return new Reference(rata, json.labels.map((l) => classes.indexOf(l)), dim);
    }

    /** emb: sudah L2. Mengembalikan {cls, sim}: suara berbobot kemiripan k tetangga; sim = tetangga terdekat. */
    query(emb, k = 3) {
        const { v, dim, n } = this;
        const atas = []; // {s, i}, urut menurun, panjang <= k
        for (let r = 0; r < n; r += 1) {
            let s = 0;
            const o = r * dim;
            for (let d = 0; d < dim; d += 1) s += emb[d] * v[o + d];
            if (atas.length < k || s > atas[atas.length - 1].s) {
                atas.push({ s, i: r });
                atas.sort((a, b) => b.s - a.s);
                if (atas.length > k) atas.pop();
            }
        }
        if (!atas.length) return { cls: -1, sim: 0 };
        const suara = new Map();
        for (const t of atas) suara.set(this.labels[t.i], (suara.get(this.labels[t.i]) || 0) + t.s);
        let cls = -1;
        let terbaik = -Infinity;
        for (const [c, bobot] of suara) {
            if (bobot > terbaik) {
                terbaik = bobot;
                cls = c;
            }
        }

        return { cls, sim: atas[0].s };
    }
}

/**
 * Keputusan satu frame. Lolos bila semua terpenuhi (9.6): juara 1 bukan BUKAN_PRODUK, skor >= confidence_threshold,
 * selisih juara 1 dan 2 >= margin_min, dan kelas kNN sama dengan classifier dengan sim >= knn_sim_min.
 * @returns {{id: string, p1: number, margin: number, knnCls: string|null, knnSim: number, pass: boolean, empty: boolean, kandidat: Array<{id: string, skor: number}>, embedding: ArrayLike<number>}}
 */
export function decide(logits, embedding, meta, classes, ref) {
    const p = softmax(logits, meta.temperature || 1);
    const top = argmax(p);
    let p2 = 0;
    for (let i = 0; i < p.length; i += 1) if (i !== top && p[i] > p2) p2 = p[i];
    const p1 = p[top];
    const kosongIdx = classes.indexOf(meta.empty_class || 'BUKAN_PRODUK');
    const knn = ref.query(l2norm(embedding), meta.knn_k || 3);
    const teratasKosong = top === kosongIdx;
    const pass = !teratasKosong
        && p1 >= meta.confidence_threshold
        && p1 - p2 >= meta.margin_min
        && knn.cls === top
        && knn.sim >= meta.knn_sim_min;

    // Kandidat untuk panel label (spec 10.4): kelas barang berurut skor, tanpa kelas kosong.
    const kandidat = Array.from(p, (skor, i) => ({ id: classes[i], skor }))
        .filter((k, i) => i !== kosongIdx)
        .sort((a, b) => b.skor - a.skor)
        .slice(0, 4);

    return {
        id: classes[top],
        p1,
        margin: p1 - p2,
        knnCls: knn.cls >= 0 ? classes[knn.cls] : null,
        knnSim: knn.sim,
        pass,
        empty: teratasKosong && p1 >= KOSONG_MIN,
        kandidat,
        embedding, // mentah (sebelum L2); dikirim bersama umpan balik untuk vektor kNN
    };
}
