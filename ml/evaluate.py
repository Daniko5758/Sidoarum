"""Evaluasi (spec VR 9.1, 9.6, 9.8, Fase 3). Disalin dan dirapikan dari spike/a_akurasi/evaluate.py.

Dua langkah (dipanggil run_pipeline.py, atau lewat CLI):
  hitung_fitur(dataset, out)  -> fitur.npz (logits + embedding L2 per split) dan waktu inferensi PyTorch
  tulis_laporan(dataset, out) -> laporan_evaluasi.json memakai ambang.json (hasil calibrate.py) bila sah,
                                 selain itu nilai awal model_meta (ditandai kalibrasi_sah = false)

Definisi:
- Foto "lolos" = aturan keputusan 9.6 poin 1-4: bukan BUKAN_PRODUK, skor >= confidence_threshold (setelah temperature),
  selisih juara 1-2 >= margin_min, kNN sama dengan classifier dan sim >= knn_sim_min.
- Top-1 gabungan: SKU benar bila lolos dengan kelas benar; BUKAN_PRODUK benar bila TIDAK lolos.
- Salah terima (semua foto) = foto lolos sebagai SKU yang salah (termasuk BUKAN_PRODUK yang lolos) / semua foto.
- Salah terima BUKAN_PRODUK = foto BUKAN_PRODUK (termasuk produk asing) yang lolos / semua foto BUKAN_PRODUK. Ukuran gerbang
  Fase 3 (spec 17) dan, sejak 2026-11-20, ukuran kalibrasi (calibrate.py).
- Salah terima antar-barang = foto SKU yang lolos sebagai SKU lain / semua foto SKU.
- Salah tolak = foto SKU asli yang tidak lolos / semua foto SKU asli.
- Kebocoran data = persentase foto UJI dengan kemiripan kosinus embedding >= 0,95 ke satu foto LATIH (spec 8.3).
"""
import argparse
import sys
import time
from pathlib import Path

import numpy as np
import torch

from common import (EMPTY_CLASS, ML_DIR, Progress, eval_transform, forward_all, load_image, load_json, load_trained,
                    read_csv_rows, save_json, set_threads, softmax)

KNN_K = 3
BATAS_KEBOCORAN = 0.95
DEFAULT_AMBANG = {"temperature": 1.0, "confidence_threshold": 0.85, "margin_min": 0.2, "knn_sim_min": 0.7,
                  "knn_k": KNN_K, "stable_frames": 5, "empty_frames": 3}
SPLIT_NAMA = {"LATIH": "latih", "VALIDASI": "validasi", "UJI": "uji"}


# ---------- fungsi murni (diuji di ml/tests) ----------
def knn_predict(Q, R, ry, n_classes, k=KNN_K):
    """Suara berbobot kemiripan dari k tetangga terdekat (acuan Reference.query di spike/b_browser/src/vr.js)."""
    S = Q @ R.T
    k = min(k, R.shape[0])
    order = np.argsort(-S, axis=1)[:, :k]
    top_s = np.take_along_axis(S, order, 1)
    votes = np.zeros((len(Q), n_classes))
    rows = np.arange(len(Q))
    for j in range(k):
        np.add.at(votes, (rows, ry[order[:, j]]), top_s[:, j])
    return votes.argmax(1), top_s[:, 0]


def passes(P, kcls, ksim, empty_idx, conf, margin, ksim_min):
    """Aturan keputusan 9.6 poin 1-4 per frame/foto. Mengembalikan (lolos[bool], kelas teratas)."""
    top = P.argmax(1)
    srt = np.sort(P, axis=1)
    p1, p2 = srt[:, -1], srt[:, -2]
    ok = (top != empty_idx) & (p1 >= conf) & ((p1 - p2) >= margin) & (kcls == top) & (ksim >= ksim_min)
    return ok, top


def rates(ok, top, y, empty_idx):
    """(salah_terima, salah_terima_dari_lolos, salah_tolak)."""
    is_sku = y != empty_idx
    wrong_accept = ok & ((top != y) | ~is_sku)
    return (float(wrong_accept.sum() / max(len(y), 1)), float(wrong_accept.sum() / max(ok.sum(), 1)),
            float((is_sku & ~ok).sum() / max(is_sku.sum(), 1)))


def rates_rinci(ok, top, y, empty_idx):
    """(salah_terima_bukan_produk, salah_terima_antar_barang). Penyebutnya foto BUKAN_PRODUK dan foto SKU, bukan semua foto,
    sehingga sama dengan ukuran gerbang Fase 3. Bila tidak ada foto di satu kelompok, nilainya 0."""
    is_bp = y == empty_idx
    is_sku = ~is_bp
    return (float((ok & is_bp).sum() / max(is_bp.sum(), 1)), float((ok & is_sku & (top != y)).sum() / max(is_sku.sum(), 1)))


def kebocoran_persen(emb_uji, emb_latih, batas=BATAS_KEBOCORAN):
    """Persentase foto uji yang punya kemiripan kosinus >= batas dengan satu foto latih (vektor sudah L2)."""
    if len(emb_uji) == 0 or len(emb_latih) == 0:
        return 0.0
    return float(100.0 * ((emb_uji @ emb_latih.T).max(axis=1) >= batas).mean())


def confusion(y, pred, n):
    M = np.zeros((n, n), int)
    for a, b in zip(y, pred):
        M[a, b] += 1
    return M


# ---------- fitur ----------
def _split_rows(dataset_dir):
    rows = read_csv_rows(Path(dataset_dir) / "dataset.csv")
    return {sp: [r for r in rows if r["split"] == sp] for sp in SPLIT_NAMA}


def hitung_fitur(dataset_dir, out_dir, progress=None):
    dataset_dir, out_dir = Path(dataset_dir), Path(out_dir)
    progress = progress or Progress(out_dir / "progress.json")
    set_threads()
    classes = load_json(dataset_dir / "classes.json")
    idx = {c: i for i, c in enumerate(classes)}
    net = load_trained(out_dir / "best_model.pt", len(classes))
    arrs = {}
    for sp, rs in _split_rows(dataset_dir).items():
        lg, em = forward_all(net, [str(dataset_dir / r["file"]) for r in rs])
        key = SPLIT_NAMA[sp]
        arrs[f"{key}_logits"], arrs[f"{key}_emb"] = lg, em
        arrs[f"{key}_y"] = np.array([idx[r["kelas"]] for r in rs], dtype=int)
        arrs[f"{key}_asing"] = np.array([int(r["asing"]) for r in rs], dtype=int)
        arrs[f"{key}_sesi"] = np.array([int(float(r["sesi"])) for r in rs], dtype=int)
        progress.log(f"Fitur {sp}: {len(rs)} foto")
    np.savez_compressed(out_dir / "fitur.npz", **arrs)

    rows0 = next(r for rs in _split_rows(dataset_dir).values() for r in rs)
    x = eval_transform()(load_image(dataset_dir / rows0["file"])).unsqueeze(0)
    ts = []
    with torch.no_grad():
        for _ in range(5):
            net(x)
        for _ in range(50):
            t0 = time.perf_counter()
            net(x)
            ts.append((time.perf_counter() - t0) * 1000)
    waktu = {"pytorch_cpu": {"median": float(np.median(ts)), "p95": float(np.percentile(ts, 95))}}
    save_json(waktu, out_dir / "waktu_inferensi.json")
    return waktu


def muat_fitur(out_dir):
    z = np.load(Path(out_dir) / "fitur.npz")
    out = {}
    for sp in SPLIT_NAMA.values():
        out[sp] = {k: z[f"{sp}_{k}"] for k in ("logits", "emb", "y", "asing", "sesi")}
    return out


def muat_ambang(out_dir):
    """Ambang terkalibrasi bila sah (ambang.json ada), selain itu nilai awal + penanda tidak sah."""
    p = Path(out_dir) / "ambang.json"
    if p.is_file():
        return {**DEFAULT_AMBANG, **load_json(p)}, True
    return dict(DEFAULT_AMBANG), False


def ringkasan_kalibrasi(out_dir):
    """Ringkasan kalibrasi.json (tanpa kurva) untuk laporan: status, alasan beserta kodenya, catatan, dan batas.
    Dibaca Laravel (Periksa data) untuk memilih pesan dan tindakan yang sesuai penyebab. None bila berkas tidak ada."""
    p = Path(out_dir) / "kalibrasi.json"
    if not p.is_file():
        return None
    k = load_json(p)
    return {"status": k.get("status"), "alasan": list(k.get("alasan", [])), "alasan_kode": list(k.get("alasan_kode", [])),
            "catatan": list(k.get("catatan") or []), "batas": k.get("batas")}


# ---------- laporan ----------
def _kelompok_mirip(classes):
    p = ML_DIR / "kelompok_mirip.json"
    if not p.is_file():
        return {}
    g = load_json(p)
    return {nama: [c for c in anggota if c in classes] for nama, anggota in g.items()}


def tulis_laporan(dataset_dir, out_dir, progress=None):
    dataset_dir, out_dir = Path(dataset_dir), Path(out_dir)
    classes = load_json(dataset_dir / "classes.json")
    meta_data = load_json(dataset_dir / "dataset_meta.json")
    d = muat_fitur(out_dir)
    ambang, kalibrasi_sah = muat_ambang(out_dir)
    n = len(classes)
    empty = classes.index(EMPTY_CLASS)
    tr, va, te = d["latih"], d["validasi"], d["uji"]
    T = ambang["temperature"]

    kc, ks = knn_predict(te["emb"], tr["emb"], tr["y"], n, ambang["knn_k"])
    P = softmax(te["logits"], T)
    ok, top = passes(P, kc, ks, empty, ambang["confidence_threshold"], ambang["margin_min"], ambang["knn_sim_min"])
    y = te["y"]
    pred_cls = te["logits"].argmax(1)
    fa, fap, fr = rates(ok, top, y, empty)
    benar_gab = np.where(y == empty, ~ok, ok & (top == y))
    bp = y == empty
    asing = te["asing"] == 1

    per_sku = {c: {"n": int((y == i).sum()), "top1_classifier": float((pred_cls[y == i] == i).mean()) if (y == i).any() else None,
                   "top1_gabungan": float(benar_gab[y == i].mean()) if (y == i).any() else None} for i, c in enumerate(classes)}
    M = confusion(y, pred_cls, n)
    Mc = confusion(y, np.where(ok, top, n), n + 1)
    pasangan = sorted(((int(M[i, j]), classes[i], classes[j], float(M[i, j] / max(M[i].sum(), 1)))
                       for i in range(n) for j in range(n) if i != j and M[i, j] > 0), reverse=True)[:5]
    kelompok = {}
    for nama, anggota in _kelompok_mirip(classes).items():
        mask = np.isin(y, [classes.index(c) for c in anggota])
        if mask.any():
            kelompok[nama] = {"anggota": anggota, "n": int(mask.sum()), "top1_classifier": float((pred_cls[mask] == y[mask]).mean()),
                              "top1_gabungan": float(benar_gab[mask].mean())}
    worst = max([M[i, j] / max(M[i].sum(), 1) for i in range(n) for j in range(n) if i != j] + [0.0])

    waktu = load_json(out_dir / "waktu_inferensi.json") if (out_dir / "waktu_inferensi.json").is_file() else {}
    kebocoran = kebocoran_persen(te["emb"], tr["emb"])
    top1_uji = float(benar_gab.mean())
    salah_terima_bp = float(ok[bp].mean()) if bp.any() else None
    salah_terima_asing = float(ok[asing].mean()) if asing.any() else None
    kriteria = {
        "data_sah_untuk_gerbang": bool(meta_data.get("sah_untuk_gerbang")),
        "top1_uji>=0.90": bool(top1_uji >= 0.90),
        "salah_terima_bukan_produk_uji<=0.02": bool(salah_terima_bp is not None and salah_terima_bp <= 0.02),
        "ada_produk_asing_di_uji": bool(asing.any()),
        "kebocoran<=30%": bool(kebocoran <= 30.0),
        "kalibrasi_sah": bool(kalibrasi_sah),
    }
    laporan = {
        "versi": meta_data.get("versi"),
        "sah_untuk_gerbang": bool(all(kriteria[k] for k in ("data_sah_untuk_gerbang", "ada_produk_asing_di_uji", "kalibrasi_sah"))),
        "alasan_tidak_sah": list(meta_data.get("alasan_tidak_sah", [])) + ([] if kalibrasi_sah else ["kalibrasi tidak sah (ambang memakai nilai awal)"]),
        "peringatan_data": meta_data.get("peringatan", []),
        "kelas": classes,
        "jumlah_foto": meta_data.get("jumlah_foto"),
        "top1_validasi": float((va["logits"].argmax(1) == va["y"]).mean()),
        "top1_uji": top1_uji,
        "top1_uji_classifier": float((pred_cls == y).mean()),
        "top1_uji_knn": float((kc == y).mean()),
        "per_sku": per_sku,
        "confusion": M.tolist(),
        "confusion_gabungan": Mc.tolist(),
        "salah_terima": fa, "salah_terima_dari_lolos": fap, "salah_tolak": fr,
        "salah_terima_bukan_produk_uji": salah_terima_bp,
        "salah_terima_produk_asing": salah_terima_asing,
        "n_produk_asing_uji": int(asing.sum()),
        "kebocoran_persen": kebocoran,
        "ambang": ambang, "kalibrasi_sah": bool(kalibrasi_sah),
        "kalibrasi": ringkasan_kalibrasi(out_dir),
        "waktu_inferensi_ms": waktu,
        "lima_pasangan_tertukar": [{"jumlah": p[0], "benar": p[1], "prediksi": p[2], "fraksi": p[3]} for p in pasangan],
        "fraksi_tertukar_maks": float(worst),
        "kelompok_mirip": kelompok,
        "seed": (load_json(out_dir / "train_log.json").get("seed") if (out_dir / "train_log.json").is_file() else None),
        "kriteria_gerbang": kriteria,
    }
    np.savetxt(out_dir / "confusion_classifier.csv", M, fmt="%d", delimiter=",", header=",".join(classes), comments="")
    np.savetxt(out_dir / "confusion_gabungan.csv", Mc, fmt="%d", delimiter=",", header=",".join(classes + ["TOLAK"]), comments="")
    save_json(laporan, out_dir / "laporan_evaluasi.json")
    return laporan


def perbarui_laporan(out_dir, **bagian):
    """Gabungkan hasil langkah lain (ONNX, parity) ke laporan_evaluasi.json."""
    p = Path(out_dir) / "laporan_evaluasi.json"
    lap = load_json(p) if p.is_file() else {}
    for k, v in bagian.items():
        if isinstance(v, dict) and isinstance(lap.get(k), dict):
            lap[k].update(v)
        else:
            lap[k] = v
    save_json(lap, p)
    return lap


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--dataset", required=True)
    ap.add_argument("--out", required=True)
    a = ap.parse_args()
    hitung_fitur(a.dataset, a.out)
    lap = tulis_laporan(a.dataset, a.out)
    print(f"Top-1 uji (gabungan): {lap['top1_uji']:.3f}; sah untuk gerbang: {lap['sah_untuk_gerbang']}; alasan: {lap['alasan_tidak_sah']}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
