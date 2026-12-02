"""Evaluasi foto uji untuk sesi tertentu (skripsi subbab 4.3.2, Tabel 4.47).

Hanya MEMBACA hasil Latih ulang (data/{versi}/dataset.csv, output/{versi}/fitur.npz dan ambang.json), lalu menghitung
metrik untuk foto UJI dari sesi yang disebut. Model, ambang, foto, dan database tidak diubah.
Aturan terima/tolak memakai fungsi yang sama dengan evaluate.py (passes dan knn_predict).

Contoh (dari folder ml):
  .venv\\Scripts\\python.exe evaluasi_sesi.py --versi 20261128-0900 --sesi 190,191,192

Keluaran di output/{versi}/evaluasi_sesi/ (pemisah kolom ';' dan desimal ',' agar langsung terbuka di Excel):
  per_foto.csv          satu baris per foto: sesi, kelas asli, tebakan, keyakinan, diterima/ditolak, benar/salah
  ringkasan.csv         metrik Tabel 4.47 beserta jumlah foto pembilang dan penyebutnya
  per_barang.csv        akurasi tiap barang
  confusion_matrix.csv  baris = kelas asli, kolom = kelas yang diterima, ditambah kolom TOLAK
"""
import argparse
import csv
import sys
from pathlib import Path

import numpy as np

from common import EMPTY_CLASS, ML_DIR, load_json, read_csv_rows, softmax
from evaluate import confusion, kebocoran_persen, knn_predict, muat_ambang, muat_fitur, passes


def bagi(a, b):
    """a / b dalam persen; None bila tidak ada foto."""
    return None if b == 0 else 100.0 * a / b


def hitung_metrik(y, tebakan_model, top, lolos, asing, empty_idx):
    """Daftar (nama metrik, pembilang, penyebut, persen, target, tercapai) sesuai Tabel 4.47."""
    barang = y != empty_idx
    bukan = ~barang
    benar = np.where(bukan, ~lolos, lolos & (top == y))
    baris = [
        ("Akurasi Top-1 gabungan", benar.sum(), len(y), ">=", 90.0),
        ("Akurasi Top-1 model", (tebakan_model == y).sum(), len(y), None, None),
        ("Salah tolak", (barang & ~lolos).sum(), barang.sum(), None, None),
        ("Tertukar antarbarang", (barang & lolos & (top != y)).sum(), barang.sum(), None, None),
        ("Salah terima BUKAN_PRODUK", (bukan & lolos).sum(), bukan.sum(), "<=", 5.0),
        ("Salah terima produk asing", (asing & lolos).sum(), asing.sum(), None, None),
    ]
    hasil = []
    for nama, a, b, arah, batas in baris:
        p = bagi(int(a), int(b))
        tercapai = None if arah is None or p is None else (p >= batas if arah == ">=" else p <= batas)
        hasil.append((nama, int(a), int(b), p, "" if arah is None else f"{arah} {batas:g}%", tercapai))
    return hasil


def angka(x, desimal=1):
    return "-" if x is None else f"{x:.{desimal}f}".replace(".", ",")


def tulis_csv(path, baris):
    with open(path, "w", newline="", encoding="utf-8-sig") as f:
        csv.writer(f, delimiter=";").writerows(baris)


def evaluasi(versi, sesi, ml_dir=ML_DIR):
    ml_dir = Path(ml_dir)
    data_dir, out_dir = ml_dir / "data" / versi, ml_dir / "output" / versi
    if not (data_dir / "dataset.csv").is_file() or not (out_dir / "fitur.npz").is_file():
        raise SystemExit(f"Versi '{versi}' tidak ditemukan. Pakai versi yang tertulis di halaman Model PV.")

    classes = load_json(data_dir / "classes.json")
    empty = classes.index(EMPTY_CLASS)
    uji = [r for r in read_csv_rows(data_dir / "dataset.csv") if r["split"] == "UJI"]
    fitur = muat_fitur(out_dir)
    te, tr = fitur["uji"], fitur["latih"]
    nomor = np.array([int(float(r["sesi"])) for r in uji])
    # Urutan baris fitur harus sama dengan urutan baris UJI di dataset.csv.
    if not (np.array_equal(nomor, te["sesi"]) and np.array_equal([classes.index(r["kelas"]) for r in uji], te["y"])):
        raise SystemExit("dataset.csv dan fitur.npz tidak cocok. Latih ulang lalu coba lagi.")

    tidak_ada = sorted(set(sesi) - set(nomor.tolist()))
    if tidak_ada:
        raise SystemExit(f"Sesi {tidak_ada} bukan sesi uji pada versi {versi}. Sesi uji yang ada: {sorted(set(nomor.tolist()))}")
    pilih = np.isin(nomor, sesi)

    ambang, sah = muat_ambang(out_dir)
    emb, y, asing = te["emb"][pilih], te["y"][pilih], te["asing"][pilih] == 1
    logits = te["logits"][pilih]
    kelas_knn, mirip = knn_predict(emb, tr["emb"], tr["y"], len(classes), ambang["knn_k"])
    prob = softmax(logits, ambang["temperature"])
    lolos, top = passes(prob, kelas_knn, mirip, empty, ambang["confidence_threshold"], ambang["margin_min"],
                        ambang["knn_sim_min"])
    benar = np.where(y == empty, ~lolos, lolos & (top == y))

    keluar = out_dir / "evaluasi_sesi"
    keluar.mkdir(exist_ok=True)

    urut = np.sort(prob, axis=1)
    per_foto = [["no", "foto", "sesi", "produk_asing", "kelas_asli", "tebakan_model", "keyakinan_persen",
                 "selisih_tebakan_kedua_persen", "kelas_foto_latih_mirip", "kemiripan", "keputusan", "hasil"]]
    for i, r in enumerate(r for r, p in zip(uji, pilih) if p):
        per_foto.append([i + 1, r["path_asal"], r["sesi"], r["jenis"] if asing[i] else "", classes[y[i]], classes[top[i]],
                         angka(100 * urut[i, -1]), angka(100 * (urut[i, -1] - urut[i, -2])), classes[kelas_knn[i]],
                         angka(float(mirip[i]), 3), "DITERIMA" if lolos[i] else "DITOLAK", "BENAR" if benar[i] else "SALAH"])
    tulis_csv(keluar / "per_foto.csv", per_foto)

    metrik = hitung_metrik(y, logits.argmax(1), top, lolos, asing, empty)
    bocor = kebocoran_persen(emb, tr["emb"])
    ringkasan = [["metrik", "pembilang", "penyebut", "hasil_persen", "target", "status"]]
    for nama, a, b, p, target, ok in metrik:
        ringkasan.append([nama, a, b, angka(p), target, "" if ok is None else ("Tercapai" if ok else "Tidak tercapai")])
    ringkasan.append(["Kebocoran data", int(round(bocor * len(y) / 100)), len(y), angka(bocor), "<= 30%",
                      "Tercapai" if bocor <= 30 else "Tidak tercapai"])
    tulis_csv(keluar / "ringkasan.csv", ringkasan)

    per_barang = [["kelas", "benar", "jumlah_foto", "akurasi_persen"]]
    for i, c in enumerate(classes):
        if i != empty and (y == i).any():
            per_barang.append([c, int(benar[y == i].sum()), int((y == i).sum()), angka(bagi(benar[y == i].sum(), (y == i).sum()))])
    tulis_csv(keluar / "per_barang.csv", per_barang)

    n = len(classes)
    matriks = confusion(y, np.where(lolos, top, n), n + 1)[:n]
    tulis_csv(keluar / "confusion_matrix.csv",
              [["kelas_asli \\ diterima_sebagai", *classes, "TOLAK"]] + [[c, *matriks[i].tolist()] for i, c in enumerate(classes)])

    print(f"Versi {versi}; sesi {sorted(set(sesi))}; {len(y)} foto")
    print(f"Ambang: keyakinan {ambang['confidence_threshold']}, selisih {ambang['margin_min']}, kemiripan {ambang['knn_sim_min']}")
    if not sah:
        print("PERINGATAN: kalibrasi versi ini tidak sah (ambang memakai nilai awal).")
    print("\nJumlah foto per kelas:")
    for i, c in enumerate(classes):
        print(f"  {c}: {int((y == i).sum())}" + (f" (produk asing {int(asing.sum())})" if i == empty else ""))
    print("\nMetrik:")
    for nama, a, b, p, target, status in ringkasan[1:]:
        print(f"  {nama}: {p}% ({a} dari {b}) {('target ' + target + ', ' + status) if status else ''}".rstrip())
    print("\nAkurasi per barang:")
    for c, a, b, p in per_barang[1:]:
        print(f"  {c}: {p}% ({a} dari {b})")
    print("\nWaktu inferensi tidak dihitung di sini: baca median di panel Pindai Visual pada laptop.")
    print(f"Berkas tersimpan di: {keluar}")
    return metrik


def main():
    ap = argparse.ArgumentParser(description="Evaluasi foto uji untuk sesi tertentu (skripsi Tabel 4.47).")
    ap.add_argument("--versi", required=True, help="versi model, mis. 20261128-0900")
    ap.add_argument("--sesi", required=True, help="nomor sesi uji dipisah koma, mis. 190,191,192")
    a = ap.parse_args()
    try:
        sesi = [int(s.strip().lstrip("#")) for s in a.sesi.split(",") if s.strip()]
    except ValueError:
        raise SystemExit("--sesi harus berisi angka dipisah koma, mis. 190,191,192")
    if not sesi:
        raise SystemExit("--sesi kosong.")
    evaluasi(a.versi, sesi)
    return 0


if __name__ == "__main__":
    sys.exit(main())
