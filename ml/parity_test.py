"""Uji kesamaan preprocessing browser vs Python (spec VR 9.3, Fase 3).

Dua langkah:
  1. siapkan  : pilih foto dataset, hitung keluaran acuan PyTorch dua jalur, simpan di ml/output/<versi>/parity/
                  - jalur latih : 320 -> Resize 224 bilinear PIL -> tensor
                  - jalur kasir : jalur latih + JPEG kualitas 0,9 (jejak kompresi frame HP)
  2. bandingkan: baca hasil browser (hasil_browser.json: keluaran ONNX Runtime Web untuk varian browser) dan nilai
                  kriteria: argmax sama >= 99% dan rata-rata |delta softmax| <= 0,01 untuk varian utama (kasir:
                  drawImage 224 smoothing high -> JPEG 0,9 -> decode -> tensor). Hasil ditulis ke laporan_evaluasi.json.

  ml\\.venv\\Scripts\\python.exe ml\\parity_test.py siapkan --versi <versi> [--n 20]
  ml\\.venv\\Scripts\\python.exe ml\\parity_test.py bandingkan --versi <versi>
"""
import argparse
import io
import shutil
import sys
from pathlib import Path

import numpy as np
import torch
from PIL import Image

from common import DATA_DIR, OUTPUT_DIR, eval_transform, load_image, load_json, load_trained, read_csv_rows, save_json, softmax
from evaluate import muat_ambang, perbarui_laporan

KRITERIA_ARGMAX = 0.99
KRITERIA_DSOFTMAX = 0.01
VARIAN_UTAMA = "kasir: drawImage 224 smoothing high -> JPEG 0.9 -> decode"


def jalur_kasir_python(img: Image.Image) -> Image.Image:
    """Simulasi sisi Python untuk jalur kasir: perkecil 224 lalu JPEG 0,9 (tanpa potong; foto sudah persegi)."""
    kecil = img.resize((224, 224), Image.BILINEAR)
    buf = io.BytesIO()
    kecil.save(buf, "JPEG", quality=90)
    buf.seek(0)
    return Image.open(buf).convert("RGB")


@torch.no_grad()
def _keluaran(net, tensor, T):
    lg, em = net(tensor.unsqueeze(0))
    lg, em = lg[0].numpy(), em[0].numpy()
    return {"logits": lg.tolist(), "softmax": softmax(lg[None], T)[0].tolist(), "embedding": em.tolist()}


def siapkan(versi, n=20):
    out = OUTPUT_DIR / versi
    data = DATA_DIR / versi
    classes = load_json(data / "classes.json")
    net = load_trained(out / "best_model.pt", len(classes)).eval()
    ambang, _ = muat_ambang(out)
    T = ambang["temperature"]

    rows = [r for r in read_csv_rows(data / "dataset.csv") if r["split"] == "UJI"] or read_csv_rows(data / "dataset.csv")
    langkah = max(1, len(rows) // n)
    rows = rows[::langkah][:n]
    pdir = out / "parity"
    if pdir.exists():
        shutil.rmtree(pdir)
    pdir.mkdir(parents=True)

    tf = eval_transform()
    from torchvision import transforms as TV  # noqa: PLC0415
    tf_224 = TV.Compose([TV.ToTensor(), TV.Normalize([0.485, 0.456, 0.406], [0.229, 0.224, 0.225])])
    items = []
    for i, r in enumerate(rows):
        nama = f"p{i:03d}.jpg"
        shutil.copyfile(data / r["file"], pdir / nama)
        img = load_image(pdir / nama)
        assert img.size == (320, 320), f"{r['file']}: ukuran {img.size}, harus 320x320"
        latih = _keluaran(net, tf(img), T)
        kasir = _keluaran(net, tf_224(jalur_kasir_python(img)), T)
        items.append({"file": nama, "kelas": r["kelas"], "argmax": int(np.argmax(latih["softmax"])),
                      "argmax_kasir": int(np.argmax(kasir["softmax"])), "latih": latih, "kasir": kasir})
    save_json({"versi": versi, "temperature": T, "classes": classes, "items": items}, pdir / "expected.json")
    print(f"OK: {len(items)} gambar -> {pdir}")
    return pdir


def metrik(acuan, hasil, kunci_acuan):
    """acuan: item expected.json; hasil: list keluaran browser (softmax, embedding) urut sama."""
    same, dsm, dsx, cos = 0, [], 0.0, []
    for it, b in zip(acuan, hasil):
        a = it[kunci_acuan]
        sm_a, sm_b = np.array(a["softmax"]), np.array(b["softmax"])
        same += int(sm_a.argmax() == sm_b.argmax())
        d = np.abs(sm_a - sm_b)
        dsm.append(float(d.mean()))
        dsx = max(dsx, float(d.max()))
        ea, eb = np.array(a["embedding"]), np.array(b["embedding"])
        cos.append(float(1 - (ea @ eb) / (np.linalg.norm(ea) * np.linalg.norm(eb))))
    n = len(acuan)
    return {"argmax_sama": same / n, "rata_dsoftmax": float(np.mean(dsm)), "maks_dsoftmax": dsx,
            "rata_1_kosinus_embedding": float(np.mean(cos)), "n": n}


def bandingkan(versi, hasil_path=None):
    out = OUTPUT_DIR / versi
    pdir = out / "parity"
    exp = load_json(pdir / "expected.json")
    hasil = load_json(hasil_path or (pdir / "hasil_browser.json"))
    ringkas = {}
    for nama, items in hasil["varian"].items():
        if len(items) != len(exp["items"]):
            raise SystemExit(f"Varian '{nama}': {len(items)} hasil, seharusnya {len(exp['items'])}.")
        ringkas[nama] = {
            "terhadap_jalur_latih": metrik(exp["items"], items, "latih"),
            "terhadap_jalur_kasir_python": metrik(exp["items"], items, "kasir"),
        }
    utama = ringkas.get(VARIAN_UTAMA)
    if utama is None:
        raise SystemExit(f"Varian utama tidak ada di hasil browser: {VARIAN_UTAMA}")
    m = utama["terhadap_jalur_latih"]
    lulus = m["argmax_sama"] >= KRITERIA_ARGMAX and m["rata_dsoftmax"] <= KRITERIA_DSOFTMAX
    laporan = {"versi": versi, "varian_utama": VARIAN_UTAMA, "kriteria": {"argmax_sama>=": KRITERIA_ARGMAX, "rata_dsoftmax<=": KRITERIA_DSOFTMAX},
               "lulus": bool(lulus), "ringkasan": ringkas, "n_gambar": len(exp["items"]),
               "argmax_jalur_latih_vs_kasir_python": float(np.mean([it["argmax"] == it["argmax_kasir"] for it in exp["items"]]))}
    save_json(laporan, pdir / "parity_hasil.json")
    perbarui_laporan(out, parity={"lulus": bool(lulus), "varian_utama": VARIAN_UTAMA, "argmax_sama": m["argmax_sama"],
                                  "rata_dsoftmax": m["rata_dsoftmax"], "n_gambar": len(exp["items"])})
    print(f"Parity ({VARIAN_UTAMA}): argmax sama {m['argmax_sama']*100:.1f}%, rata-rata |dsoftmax| {m['rata_dsoftmax']:.2e} -> {'LULUS' if lulus else 'GAGAL'}")
    return lulus


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = ap.add_subparsers(dest="cmd", required=True)
    s = sub.add_parser("siapkan")
    s.add_argument("--versi", required=True)
    s.add_argument("--n", type=int, default=20)
    b = sub.add_parser("bandingkan")
    b.add_argument("--versi", required=True)
    b.add_argument("--hasil", default=None)
    a = ap.parse_args()
    if a.cmd == "siapkan":
        siapkan(a.versi, a.n)
        return 0
    return 0 if bandingkan(a.versi, a.hasil) else 5


if __name__ == "__main__":
    sys.exit(main())
