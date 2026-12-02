"""Kalibrasi ambang keputusan di data VALIDASI (spec VR 9.6). Menolak hasil yang tidak sah.

Dipilih: temperature (NLL), confidence_threshold, margin_min, knn_sim_min, dan stable_frames (4-6).

Aturan pilih (keputusan pemilik 2026-11-20). Salah terima diukur dengan penyebut yang sama seperti gerbang Fase 3:
- salah terima BUKAN_PRODUK = foto BUKAN_PRODUK validasi (termasuk produk asing) yang lolos / semua foto BUKAN_PRODUK validasi;
- salah terima antar-barang = foto barang yang lolos sebagai barang lain / semua foto barang validasi.
Kandidat = kombinasi dengan keduanya <= 1% dan salah tolak <= 40%. Batas 1% adalah ruang aman di bawah gerbang 2%: angka
validasi yang dipakai memilih ambang cenderung terlalu optimis (uji silang 5 model: batas 2% di validasi memberi rata-rata 4,2%
di data lain, batas 1% memberi 1,9%). Dari kandidat diambil salah tolak terkecil; bila seri, ambang PALING KETAT (jumlah
conf + margin + knn_sim terbesar), karena validasi tidak bisa membedakan kombinasi yang seri dan salah terima lebih merugikan
daripada salah tolak. Sebelum 2026-11-20: salah terima dibagi semua foto validasi, batas 2%, dan seri memilih ambang terendah.

Kalibrasi TIDAK SAH (status GAGAL, ambang.json tidak ditulis) bila (kode di hasil["alasan_kode"]):
- tanpa_asing: validasi tidak memuat satu pun foto produk asing (8.5);
- temperature_mentok: temperature jatuh ke batas grid;
- validasi_tanpa_kesalahan: pada ambang paling longgar (batas bawah ketiga grid) salah terima validasi sudah <= batas, jadi
  validasi tidak memuat kesalahan yang perlu disaring dan ambang tidak teruji (seperti Spike A);
- tanpa_kombinasi: tidak ada kombinasi yang memenuhi batas salah terima dan salah tolak.
Ambang terpilih di batas bawah grid tidak menggagalkan (keputusan pemilik 2026-11-17 untuk margin_min dan knn_sim_min;
2026-11-20 juga untuk confidence_threshold, karena posisinya tidak membuktikan validasi tanpa kesalahan); dicatat di
hasil["catatan"]. Hasil (sah atau tidak) selalu ditulis ke kalibrasi.json beserta kurva salah terima/salah tolak."""
import argparse
import itertools
import sys
from pathlib import Path

import numpy as np

from common import EMPTY_CLASS, Progress, load_json, save_json, softmax
from evaluate import DEFAULT_AMBANG, KNN_K, knn_predict, muat_fitur, passes, rates, rates_rinci

GRID_CONF = np.round(np.arange(0.50, 0.9501, 0.05), 2)
GRID_MARGIN = np.round(np.arange(0.05, 0.4001, 0.05), 2)
GRID_KSIM = np.round(np.arange(0.50, 0.9001, 0.05), 2)
GRID_T = np.round(np.arange(0.3, 5.0001, 0.05), 2)
SALAH_TERIMA_MAKS = 0.01  # per foto, untuk salah terima BUKAN_PRODUK dan antar-barang (keputusan pemilik 2026-11-20)
SALAH_TERIMA_JENDELA_MAKS = 0.02  # untuk stable_frames (spec 9.6), tidak berubah
SALAH_TOLAK_MAKS = 0.40
FPS_HP = 4.5  # frame/detik dari HP (Spike D)
STABLE_RANGE = (4, 5, 6)


def _nll(logits, y, T):
    P = softmax(logits, T)
    return float(-np.log(np.clip(P[np.arange(len(y)), y], 1e-12, 1)).mean())


def cari_temperature(logits, y):
    nll = [_nll(logits, y, t) for t in GRID_T]
    return float(GRID_T[int(np.argmin(nll))])


def pilih_stable_frames(lolos, top, y, sesi, empty_idx):
    """Jendela N foto berurutan dalam satu sesi dianggap 'diterima' bila semuanya lolos dengan kelas yang sama.
    Pilih N (4-6) terkecil dengan salah terima jendela <= 2%. Pendekatan: foto sesi bukan video, jadi ini perkiraan
    konservatif yang harus dikonfirmasi lewat uji langsung di Fase 5."""
    hasil = {}
    for N in STABLE_RANGE:
        jendela = salah = 0
        for s in np.unique(sesi):
            ix = np.where(sesi == s)[0]
            for i in range(0, len(ix) - N + 1):
                w = ix[i:i + N]
                jendela += 1
                if lolos[w].all() and len(set(top[w])) == 1:
                    kelas = top[w][0]
                    if y[w[0]] != kelas or kelas == empty_idx:
                        salah += 1
        hasil[N] = {"jendela": jendela, "salah_terima": (salah / jendela) if jendela else None,
                    "waktu_ke_kartu_detik": round(N / FPS_HP, 2)}
    layak = [N for N in STABLE_RANGE if hasil[N]["salah_terima"] is not None and hasil[N]["salah_terima"] <= SALAH_TERIMA_JENDELA_MAKS]
    return (min(layak) if layak else max(STABLE_RANGE)), hasil


def kalibrasi(val, ref, classes):
    """val: dict(logits, emb, y, asing, sesi) split VALIDASI; ref: dict(emb, y) split LATIH. Mengembalikan dict hasil."""
    n = len(classes)
    empty = classes.index(EMPTY_CLASS)
    batas_teks = f"{SALAH_TERIMA_MAKS:.0%}"
    hasil = {"status": "GAGAL", "pesan": "", "alasan": [], "alasan_kode": [], "catatan": [],
             "batas": {"salah_terima_bukan_produk": SALAH_TERIMA_MAKS, "salah_terima_antar_barang": SALAH_TERIMA_MAKS,
                       "salah_tolak": SALAH_TOLAK_MAKS, "salah_terima_jendela": SALAH_TERIMA_JENDELA_MAKS}}
    y = val["y"]

    def tolak(kode, teks):
        hasil["alasan_kode"].append(kode)
        hasil["alasan"].append(teks)

    if int((val["asing"] == 1).sum()) == 0:
        tolak("tanpa_asing", "validasi tidak memuat satu pun foto produk asing (8.5)")
    T = cari_temperature(val["logits"], y)
    if T <= GRID_T[0] or T >= GRID_T[-1]:
        tolak("temperature_mentok", f"temperature jatuh ke batas grid (T = {T}); validasi tidak informatif")
    kc, ks = knn_predict(val["emb"], ref["emb"], ref["y"], n, KNN_K)
    P = softmax(val["logits"], T)

    sweep = []
    for c, m, s in itertools.product(GRID_CONF, GRID_MARGIN, GRID_KSIM):
        ok, top = passes(P, kc, ks, empty, c, m, s)
        fa, fap, fr = rates(ok, top, y, empty)
        fbp, fsku = rates_rinci(ok, top, y, empty)
        sweep.append({"conf": float(c), "margin": float(m), "knn_sim": float(s), "salah_terima_bukan_produk": fbp,
                      "salah_terima_antar_barang": fsku, "salah_terima": fa, "salah_terima_dari_lolos": fap, "salah_tolak": fr})
    hasil.update(temperature=T, kurva=sweep)

    def memenuhi(r):
        return r["salah_terima_bukan_produk"] <= SALAH_TERIMA_MAKS and r["salah_terima_antar_barang"] <= SALAH_TERIMA_MAKS

    # Ambang paling longgar = batas bawah ketiga grid (baris pertama itertools.product). Bila di sini pun salah terima sudah
    # memenuhi batas, validasi tidak punya kesalahan untuk disaring: ambang apa pun "aman" dan tidak ada yang teruji.
    longgar = sweep[0]
    hasil["ambang_terlonggar"] = {k: longgar[k] for k in ("conf", "margin", "knn_sim", "salah_terima_bukan_produk",
                                                         "salah_terima_antar_barang", "salah_tolak")}
    if memenuhi(longgar):
        tolak("validasi_tanpa_kesalahan",
              f"pada ambang paling longgar ({longgar['conf']}/{longgar['margin']}/{longgar['knn_sim']}) salah terima validasi "
              f"sudah <= {batas_teks} (BUKAN_PRODUK {longgar['salah_terima_bukan_produk']:.1%}, antar-barang "
              f"{longgar['salah_terima_antar_barang']:.1%}); validasi tidak memuat kesalahan yang perlu disaring")

    cand = [r for r in sweep if memenuhi(r) and r["salah_tolak"] <= SALAH_TOLAK_MAKS]
    if not cand:
        tolak("tanpa_kombinasi", f"tidak ada kombinasi ambang dengan salah terima BUKAN_PRODUK dan antar-barang <= {batas_teks} "
                                 f"serta salah tolak <= {SALAH_TOLAK_MAKS:.0%} pada validasi")
    else:
        # Salah tolak terkecil; seri -> paling ketat. Sisa seri (jumlah sama) mengikuti urutan grid, jadi hasil tetap sama tiap kali.
        best = min(cand, key=lambda r: (r["salah_tolak"], -round(r["conf"] + r["margin"] + r["knn_sim"], 4)))
        hasil["terpilih"] = best
        for nama, nilai, batas in (("confidence_threshold", best["conf"], GRID_CONF[0]), ("margin_min", best["margin"], GRID_MARGIN[0]),
                                   ("knn_sim_min", best["knn_sim"], GRID_KSIM[0])):
            if nilai <= batas:
                hasil["catatan"].append(f"{nama} di batas bawah grid ({nilai}): penyaring lain sudah menjaga salah terima")
        ok, top = passes(P, kc, ks, empty, best["conf"], best["margin"], best["knn_sim"])
        sf, rinci = pilih_stable_frames(ok, top, y, val["sesi"], empty)
        hasil["stable_frames"] = sf
        hasil["stable_frames_rinci"] = {str(k): v for k, v in rinci.items()}
        hasil["stable_frames_catatan"] = ("Perkiraan dari jendela foto berurutan dalam satu sesi (bukan video); "
                                          "konfirmasi lewat uji langsung Fase 5.")

    if hasil["alasan"]:
        hasil["pesan"] = "Kalibrasi TIDAK SAH, ambang tidak disimpan: " + "; ".join(hasil["alasan"]) + "."
    else:
        hasil["status"] = "OK"
        b = hasil["terpilih"]
        hasil["pesan"] = (f"Kalibrasi sah: T={T}, conf={b['conf']}, margin={b['margin']}, knn_sim={b['knn_sim']}, "
                          f"stable_frames={hasil['stable_frames']}; validasi: salah terima BUKAN_PRODUK "
                          f"{b['salah_terima_bukan_produk']:.1%}, antar-barang {b['salah_terima_antar_barang']:.1%}, "
                          f"salah tolak {b['salah_tolak']:.1%}.")
        if hasil["catatan"]:
            hasil["pesan"] += " Catatan: " + "; ".join(hasil["catatan"]) + "."
    return hasil


def jalankan(dataset_dir, out_dir, progress=None):
    dataset_dir, out_dir = Path(dataset_dir), Path(out_dir)
    progress = progress or Progress(out_dir / "progress.json")
    classes = load_json(dataset_dir / "classes.json")
    d = muat_fitur(out_dir)
    hasil = kalibrasi(d["validasi"], {"emb": d["latih"]["emb"], "y": d["latih"]["y"]}, classes)
    ambang_p = out_dir / "ambang.json"
    if ambang_p.exists():
        ambang_p.unlink()
    if hasil["status"] == "OK":
        b = hasil["terpilih"]
        save_json({"temperature": hasil["temperature"], "confidence_threshold": b["conf"], "margin_min": b["margin"],
                   "knn_sim_min": b["knn_sim"], "knn_k": KNN_K, "stable_frames": hasil["stable_frames"],
                   "empty_frames": DEFAULT_AMBANG["empty_frames"]}, ambang_p)
    save_json(hasil, out_dir / "kalibrasi.json")
    progress.log(hasil["pesan"])
    return hasil


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--dataset", required=True)
    ap.add_argument("--out", required=True)
    a = ap.parse_args()
    hasil = jalankan(a.dataset, a.out)
    return 0 if hasil["status"] == "OK" else 3


if __name__ == "__main__":
    sys.exit(main())
