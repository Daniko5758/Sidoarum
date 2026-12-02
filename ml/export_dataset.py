"""Baca manifest.csv dari Laravel, periksa aturan data (spec 8.3, 8.5), susun folder di ml/data/{versi}/.

Keluaran di ml/data/{versi}/: {SPLIT}/{kelas}/<sesi>_<nama>.jpg (salinan; foto asli di storage tidak diubah),
dataset.csv, classes.json, dataset_meta.json.

Menolak (galat jelas) bila:
- berkas foto hilang, split/kolom tidak valid, atau satu sesi tersebar ke lebih dari satu split;
- satu nama jenis produk asing muncul di lebih dari satu split;
- sesi UJI yang pernah terkunci berubah (pindah split atau fotonya berkurang). Pengecualian: sesi terkunci yang
  kelasnya tidak lagi ada di manifest (barang dihapus, VR-nya dimatikan, atau datanya belum cukup) dilewati dengan
  catatan, karena barang itu memang tidak ikut model; kuncinya tetap disimpan bila barang diaktifkan lagi;
- foto umpan balik (sumber=feedback) berada di split UJI;
- tidak ada split LATIH/VALIDASI/UJI (kecuali --uji-asap, hanya untuk uji teknis; hasilnya TIDAK sah untuk gerbang).
"""
import argparse
import csv
import shutil
import sys
from collections import defaultdict
from pathlib import Path

from common import (DATA_DIR, DataError, EMPTY_CLASS, SPLITS, build_classes, read_manifest, save_json, load_json)

KUNCI_UJI = "uji_terkunci.json"


def _per_sesi(rows):
    sesi = defaultdict(list)
    for r in rows:
        sesi[r["sesi"]].append(r)
    return sesi


def _kelas_dari_path(paths):
    """Kelas dari path foto di storage (vr/dataset/<kelas>/<sesi>/<berkas>); None bila bentuknya lain."""
    for p in paths:
        bagian = str(p).split("/")
        if len(bagian) >= 4 and bagian[0] == "vr" and bagian[1] == "dataset":
            return bagian[2]
    return None


def periksa(rows, lock=None, dilewati=None):
    """Periksa aturan data. Mengembalikan daftar peringatan; melempar DataError bila ada pelanggaran.
    `dilewati` (opsional, list) diisi catatan sesi UJI terkunci yang dilewati karena kelasnya tidak lagi di manifest."""
    galat = []
    hilang = [r["path"] for r in rows if not Path(r["abs"]).is_file()]
    if hilang:
        galat.append(f"{len(hilang)} berkas foto tidak ditemukan, contoh: {hilang[0]}")

    # Satu sesi = satu split (split per sesi, bukan per foto)
    for sesi, rs in _per_sesi(rows).items():
        splits = {r["split"] for r in rs}
        if len(splits) > 1:
            galat.append(f"Sesi {sesi} tersebar ke lebih dari satu split ({', '.join(sorted(splits))}); split harus per sesi.")

    # Produk asing
    jenis_split = defaultdict(set)
    for r in rows:
        if r["asing"]:
            if r["kelas"] != EMPTY_CLASS:
                galat.append(f"Foto asing sesi {r['sesi']} harus berkelas {EMPTY_CLASS}, bukan {r['kelas']}.")
            if not r["jenis"]:
                galat.append(f"Foto asing sesi {r['sesi']} tidak punya nama jenis.")
            jenis_split[r["jenis"]].add(r["split"])
    for jenis, sp in sorted(jenis_split.items()):
        if len(sp) > 1:
            galat.append(f"Jenis produk asing '{jenis}' muncul di lebih dari satu split ({', '.join(sorted(sp))}); satu jenis hanya boleh di satu split.")

    # Umpan balik tidak boleh masuk UJI
    if any(r["sumber"] == "feedback" and r["split"] == "UJI" for r in rows):
        galat.append("Foto umpan balik (sumber=feedback) tidak boleh berada di split UJI.")

    # Sesi UJI terkunci tidak boleh berubah
    if lock:
        sekarang = _per_sesi(rows)
        kelas_ada = {r["kelas"] for r in rows}
        for sesi, paths in lock.items():
            rs = sekarang.get(sesi)
            kelas_kunci = _kelas_dari_path(paths)
            if not rs and kelas_kunci is not None and kelas_kunci not in kelas_ada:
                if dilewati is not None:
                    dilewati.append(f"Sesi UJI terkunci {sesi} (kelas {kelas_kunci}) dilewati: kelas itu tidak ada di manifest ini (barang dihapus, VR dimatikan, atau data belum cukup).")
                continue
            if not rs or {r["split"] for r in rs} != {"UJI"}:
                galat.append(f"Sesi UJI terkunci {sesi} berubah: tidak lagi berada di split UJI.")
                continue
            kini = {r["path"] for r in rs}
            lenyap = [p for p in paths if p not in kini]
            if lenyap:
                galat.append(f"Sesi UJI terkunci {sesi} berubah: {len(lenyap)} foto hilang dari data uji.")

    if galat:
        raise DataError("Data tidak memenuhi aturan:\n- " + "\n- ".join(galat))

    peringatan = []
    ada = {sp: [r for r in rows if r["split"] == sp] for sp in SPLITS}
    for sp in SPLITS:
        if not ada[sp]:
            peringatan.append(f"Tidak ada foto split {sp}.")
        elif not any(r["asing"] for r in ada[sp]) and sp in ("VALIDASI", "UJI"):
            peringatan.append(f"Split {sp} tidak memuat produk asing (8.5).")
    kelas_latih = {r["kelas"] for r in ada["LATIH"]}
    for kelas in sorted({r["kelas"] for r in rows} - kelas_latih):
        peringatan.append(f"Kelas {kelas} tidak punya foto LATIH.")
    return peringatan


def bagi_ulang_uji_asap(rows):
    """HANYA uji teknis: per kelas, sesi terakhir = UJI, sebelumnya = VALIDASI, sisanya LATIH (seperti Spike A).
    Foto latih dan uji berasal dari kondisi serupa sehingga kebocoran data tinggi; hasil tidak sah untuk gerbang."""
    per_kelas = defaultdict(list)
    for r in rows:
        per_kelas[r["kelas"]].append(r["sesi"])
    peta = {}
    for kelas, sesi_list in per_kelas.items():
        urut = sorted(set(sesi_list), key=lambda s: int(s) if str(s).isdigit() else str(s))
        for i, s in enumerate(urut):
            if len(urut) >= 3 and i == len(urut) - 1:
                peta[(kelas, s)] = "UJI"
            elif len(urut) >= 3 and i == len(urut) - 2:
                peta[(kelas, s)] = "VALIDASI"
            else:
                peta[(kelas, s)] = "LATIH"
    for r in rows:
        r["split_asli"] = r["split"]
        r["split"] = peta[(r["kelas"], r["sesi"])]
    return rows


def export_dataset(manifest, versi, storage_root=None, uji_asap=False, data_root=None, simpan_kunci=True):
    data_root = Path(data_root) if data_root else DATA_DIR
    rows = read_manifest(manifest, storage_root)
    lock_path = data_root / KUNCI_UJI
    lock = load_json(lock_path) if (lock_path.is_file() and not uji_asap) else None

    kunci_dilewati = []
    peringatan = periksa(rows, lock, kunci_dilewati)
    for r in rows:
        r.setdefault("split_asli", r["split"])

    ada = {sp: any(r["split"] == sp for r in rows) for sp in SPLITS}
    alasan_tidak_sah = []
    asap_dipakai = False
    if uji_asap:  # selalu membagi ulang, apa pun split asli (hanya uji teknis)
        rows = bagi_ulang_uji_asap(rows)
        asap_dipakai = True
        peringatan.append("MODE UJI-ASAP: split dibagi ulang per kelas dari sesi yang ada (bukan data terpisah). Hasil tidak sah untuk gerbang.")
        alasan_tidak_sah.append("uji-asap: split dibagi ulang dari sesi yang ada")
    elif not (ada["LATIH"] and ada["VALIDASI"] and ada["UJI"]):
        raise DataError("Tidak ada foto split " + ", ".join(sp for sp in SPLITS if not ada[sp])
                        + ". Kumpulkan sesi VALIDASI/UJI (Fase 2) atau jalankan dengan --uji-asap (hanya uji teknis).")

    sp_asing = {sp: any(r["asing"] and r["split"] == sp for r in rows) for sp in SPLITS}
    if not sp_asing["VALIDASI"]:
        alasan_tidak_sah.append("validasi tanpa produk asing")
    if not sp_asing["UJI"]:
        alasan_tidak_sah.append("uji tanpa produk asing")

    out = data_root / versi
    if out.exists():
        shutil.rmtree(out)
    classes = build_classes(r["kelas"] for r in rows)
    baris = []
    for r in rows:
        nama = f"{r['sesi']}_{Path(r['path']).name}"
        rel = Path(r["split"]) / r["kelas"] / nama
        (out / rel.parent).mkdir(parents=True, exist_ok=True)
        shutil.copyfile(r["abs"], out / rel)
        baris.append({"file": rel.as_posix(), "kelas": r["kelas"], "sesi": r["sesi"], "split": r["split"],
                      "split_asli": r["split_asli"], "asing": r["asing"], "jenis": r["jenis"], "sumber": r["sumber"],
                      "path_asal": r["path"]})
    with open(out / "dataset.csv", "w", newline="", encoding="utf-8") as f:
        w = csv.DictWriter(f, fieldnames=list(baris[0].keys()))
        w.writeheader()
        w.writerows(baris)
    save_json(classes, out / "classes.json")

    jumlah = {sp: sum(1 for r in rows if r["split"] == sp) for sp in SPLITS}
    meta = {"versi": versi, "uji_asap": asap_dipakai,
            "jumlah_foto": jumlah, "jumlah_per_kelas": {c: {sp: sum(1 for r in rows if r["kelas"] == c and r["split"] == sp) for sp in SPLITS} for c in classes},
            "jenis_asing": sorted({r["jenis"] for r in rows if r["asing"]}), "peringatan": peringatan, "kunci_dilewati": kunci_dilewati,
            "sah_untuk_gerbang": not alasan_tidak_sah and not peringatan, "alasan_tidak_sah": alasan_tidak_sah}
    save_json(meta, out / "dataset_meta.json")

    if simpan_kunci and not asap_dipakai:
        kunci = dict(lock or {})
        for sesi, rs in _per_sesi(rows).items():
            if rs[0]["split"] == "UJI":
                kunci[sesi] = sorted({r["path"] for r in rs} | set(kunci.get(sesi, [])))
        save_json(kunci, lock_path)
    return meta


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--manifest", required=True)
    ap.add_argument("--versi", required=True)
    ap.add_argument("--storage-root", default=None, help="Akar path di manifest (bawaan: storage/app/private)")
    ap.add_argument("--uji-asap", action="store_true", help="Hanya uji teknis: bagi ulang split per kelas dari sesi yang ada")
    a = ap.parse_args()
    try:
        meta = export_dataset(a.manifest, a.versi, a.storage_root, a.uji_asap)
    except DataError as e:
        print(f"GALAT DATA: {e}", file=sys.stderr)
        return 2
    print(f"Dataset siap di ml/data/{a.versi}: {meta['jumlah_foto']}")
    for p in meta["peringatan"]:
        print(f"PERINGATAN: {p}")
    for p in meta.get("kunci_dilewati", []):
        print(f"CATATAN: {p}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
