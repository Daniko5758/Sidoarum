"""Satu retrain berurutan (spec VR 9.1). Dipanggil dengan perintah tetap dari root proyek:

  ml\\.venv\\Scripts\\python.exe ml\\run_pipeline.py --versi <versi> --manifest <path manifest.csv>

Tahap (ditulis ke ml/output/<versi>/progress.json): ekspor_dataset -> training -> evaluasi -> kalibrasi
-> ekspor_onnx -> vektor_referensi. Akhir: status SELESAI hanya bila kalibrasi sah dan ONNX cocok dengan PyTorch;
selain itu GAGAL dengan pesan (model tidak boleh diaktifkan), tetapi berkas keluaran tetap ada untuk diagnosis.
Kode keluar: 0 selesai, 2 data tidak memenuhi aturan, 3 kalibrasi tidak sah, 4 ONNX tidak cocok, 1 galat lain.

Mode --cek (pemeriksaan data dari halaman Foto Training VR): sama sampai laporan evaluasi, tetapi kunci sesi UJI tidak
disimpan ke ml/data/uji_terkunci.json dan ONNX serta vektor referensi tidak dibuat. Hasilnya hanya dibaca Laravel."""
import argparse
import sys
import traceback
from pathlib import Path

import calibrate
import evaluate
from build_reference import bangun_referensi
from common import DATA_DIR, OUTPUT_DIR, DataError, Progress
from export_dataset import export_dataset
from export_onnx import ekspor
from train import run_training


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--versi", required=True)
    ap.add_argument("--manifest", required=True)
    ap.add_argument("--storage-root", default=None)
    ap.add_argument("--seed", type=int, default=42)
    ap.add_argument("--epochs1", type=int, default=15)
    ap.add_argument("--epochs2", type=int, default=10)
    ap.add_argument("--maks-per-kelas", type=int, default=0)
    ap.add_argument("--uji-asap", action="store_true", help="Hanya uji teknis; hasil tidak sah untuk gerbang")
    ap.add_argument("--cek", action="store_true", help="Pemeriksaan data: tanpa menyimpan kunci UJI, berhenti sesudah laporan evaluasi")
    a = ap.parse_args(argv)
    # Proses terlepas di Windows memakai cp1252; eksporter ONNX mencetak emoji -> UnicodeEncodeError tanpa ini.
    for stream in (sys.stdout, sys.stderr):
        if hasattr(stream, "reconfigure"):
            stream.reconfigure(encoding="utf-8", errors="replace")

    out = OUTPUT_DIR / a.versi
    data = DATA_DIR / a.versi
    out.mkdir(parents=True, exist_ok=True)
    pr = Progress(out / "progress.json")
    kode = 0
    try:
        pr.set("ekspor_dataset", 2, "BERJALAN", f"Versi {a.versi}: memeriksa dan menyusun dataset")
        meta = export_dataset(a.manifest, a.versi, a.storage_root, a.uji_asap, simpan_kunci=not a.cek)
        pr.log(f"Dataset: {meta['jumlah_foto']}; sah untuk gerbang: {meta['sah_untuk_gerbang']}")
        for p in meta["peringatan"]:
            pr.log(f"PERINGATAN: {p}")

        pr.set("training", 10, pesan="Training tahap 1 dan 2")
        run_training(data, out, a.seed, a.maks_per_kelas, a.epochs1, a.epochs2, progress=pr)

        pr.set("evaluasi", 65, pesan="Evaluasi: fitur dan waktu inferensi")
        evaluate.hitung_fitur(data, out, pr)

        pr.set("kalibrasi", 75, pesan="Kalibrasi ambang di data validasi")
        kal = calibrate.jalankan(data, out, pr)
        lap = evaluate.tulis_laporan(data, out, pr)
        pr.log(f"Top-1 uji (gabungan) {lap['top1_uji']:.3f}; kebocoran {lap['kebocoran_persen']:.1f}%; "
               f"sah untuk gerbang: {lap['sah_untuk_gerbang']}")

        if a.cek:
            if kal["status"] != "OK":
                kode = 3
                pr.set("selesai", 100, "GAGAL", "Pemeriksaan: kalibrasi TIDAK sah. " + kal["pesan"])
            else:
                pr.set("selesai", 100, "SELESAI", "Pemeriksaan data selesai.")
            return kode

        pr.set("ekspor_onnx", 85, pesan="Ekspor ONNX dan validasi terhadap PyTorch")
        onnx_ok = ekspor(data, out, a.versi, pr)

        pr.set("vektor_referensi", 95, pesan="Vektor referensi kNN")
        bangun_referensi(data, out, a.versi, pr)

        if kal["status"] != "OK":
            kode = 3
            pr.set("selesai", 100, "GAGAL", "Model TIDAK boleh diaktifkan: " + kal["pesan"])
        elif not onnx_ok:
            kode = 4
            pr.set("selesai", 100, "GAGAL", "Model TIDAK boleh diaktifkan: keluaran ONNX tidak cocok dengan PyTorch.")
        else:
            pr.set("selesai", 100, "SELESAI", "Selesai. Periksa laporan_evaluasi.json untuk status gerbang.")
    except DataError as e:
        kode = 2
        pr.set(progres=pr.progres, status="GAGAL", pesan=f"GALAT DATA: {e}")
    except Exception as e:  # noqa: BLE001 - dilaporkan ke progress.json lalu dilempar ulang sebagai kode keluar
        kode = 1
        pr.set(progres=pr.progres, status="GAGAL", pesan=f"GALAT: {e}")
        traceback.print_exc()
    return kode


if __name__ == "__main__":
    sys.exit(main())
