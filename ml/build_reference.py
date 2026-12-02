"""Vektor referensi kNN (spec VR 9.5). Memakai embedding foto LATIH dari model yang sama (fitur.npz).

reference.json: {"model_version", "classes", "vectors" (L2, 6 desimal), "labels"}; maksimal 50 vektor per kelas,
dipilih bergiliran antar sesi supaya tersebar. BUKAN_PRODUK ikut menjadi kelas referensi."""
import argparse
import sys
from pathlib import Path

import numpy as np

from common import Progress, load_json, save_json
from evaluate import muat_fitur

MAKS_PER_KELAS = 50


def pilih_indeks(y, sesi, maks=MAKS_PER_KELAS):
    """Indeks vektor yang dipakai: per kelas paling banyak `maks`, bergiliran antar sesi."""
    terpilih = []
    for kelas in np.unique(y):
        per_sesi = {}
        for i in np.where(y == kelas)[0]:
            per_sesi.setdefault(int(sesi[i]), []).append(int(i))
        antrean = [list(v) for _, v in sorted(per_sesi.items())]
        ambil = []
        while len(ambil) < maks and any(antrean):
            for q in antrean:
                if q and len(ambil) < maks:
                    ambil.append(q.pop(0))
        terpilih.extend(ambil)
    return sorted(terpilih)


def bangun_referensi(dataset_dir, out_dir, versi, progress=None):
    dataset_dir, out_dir = Path(dataset_dir), Path(out_dir)
    classes = load_json(dataset_dir / "classes.json")
    tr = muat_fitur(out_dir)["latih"]
    ix = pilih_indeks(tr["y"], tr["sesi"])
    ref = {"model_version": versi, "classes": classes,
           "vectors": tr["emb"][ix].round(6).tolist(), "labels": [classes[i] for i in tr["y"][ix]]}
    save_json(ref, out_dir / "reference.json")
    if progress:
        progress.log(f"reference.json: {len(ix)} vektor")
    return ref


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--dataset", required=True)
    ap.add_argument("--out", required=True)
    ap.add_argument("--versi", required=True)
    a = ap.parse_args()
    bangun_referensi(a.dataset, a.out, a.versi, Progress(Path(a.out) / "progress.json"))
    return 0


if __name__ == "__main__":
    sys.exit(main())
