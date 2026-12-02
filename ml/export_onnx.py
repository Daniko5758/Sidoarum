"""Ekspor ONNX + model_meta.json + validasi terhadap PyTorch (spec VR 9.7, 9.8).

- opset 18 (torch 2.15 memaksa 18; konversi turun ke 17 gagal; ONNX Runtime Web 1.30 menjalankan opset 18, terbukti di
  Spike B), SATU file (bobot .onnx.data digabung), input `input` [1,3,224,224], keluaran `logits` [1,K] dan
  `embedding` [1,1024] (sebelum L2).
- Selisih maksimum logits/embedding terhadap PyTorch harus < 1e-4 (gambar acak + foto latih nyata).
- model_meta.json memakai ambang hasil kalibrasi bila sah; bila tidak, nilai awal 9.8 dan kalibrasi_sah = false."""
import argparse
import sys
import time
from pathlib import Path

import numpy as np
import onnxruntime as ort
import torch

from common import (CROP_RATIO, MEAN, SIZE, STD, EMPTY_CLASS, Progress, eval_transform, load_image, load_json,
                    load_trained, read_csv_rows, save_json)
from evaluate import muat_ambang, perbarui_laporan

TOLERANSI = 1e-4
ONNX_NAMA = "product_classifier.onnx"


OPSET = 18


def export(net, out_path, opset=OPSET):
    net.eval()
    dummy = torch.randn(1, 3, SIZE, SIZE)
    torch.onnx.export(net, dummy, str(out_path), input_names=["input"], output_names=["logits", "embedding"],
                      opset_version=opset, dynamic_axes=None)
    # Eksporter torch 2.15 menaruh bobot di .onnx.data terpisah; browser hanya memuat satu berkas.
    import onnx
    m = onnx.load(str(out_path), load_external_data=True)
    onnx.save_model(m, str(out_path), save_as_external_data=False)
    side = Path(str(out_path) + ".data")
    if side.exists():
        side.unlink()


def validasi(net, onnx_path, gambar_nyata, n_acak=5):
    """Selisih maksimum PyTorch vs ONNX Runtime (CPU). Mengembalikan (selisih, waktu_ms{median,p95})."""
    sess = ort.InferenceSession(str(onnx_path), providers=["CPUExecutionProvider"])
    xs = [torch.randn(1, 3, SIZE, SIZE) for _ in range(n_acak)] + gambar_nyata
    worst = 0.0
    for x in xs:
        with torch.no_grad():
            lg, em = net(x)
        olg, oem = sess.run(["logits", "embedding"], {"input": x.numpy()})
        worst = max(worst, float(np.abs(lg.numpy() - olg).max()), float(np.abs(em.numpy() - oem).max()))
    ts = []
    x = xs[0].numpy()
    for _ in range(5):
        sess.run(None, {"input": x})
    for _ in range(50):
        t0 = time.perf_counter()
        sess.run(None, {"input": x})
        ts.append((time.perf_counter() - t0) * 1000)
    return worst, {"median": float(np.median(ts)), "p95": float(np.percentile(ts, 95))}


def buat_meta(versi, ambang, kalibrasi_sah):
    return {"name": "product_classifier", "architecture": "MobileNetV3-Small", "version": versi,
            "input_width": SIZE, "input_height": SIZE, "crop_ratio": CROP_RATIO, "mean": MEAN, "std": STD,
            "stable_frames": ambang["stable_frames"], "empty_frames": ambang["empty_frames"],
            "confidence_threshold": ambang["confidence_threshold"], "margin_min": ambang["margin_min"],
            "temperature": ambang["temperature"], "knn_k": ambang["knn_k"], "knn_sim_min": ambang["knn_sim_min"],
            "empty_class": EMPTY_CLASS, "kalibrasi_sah": bool(kalibrasi_sah)}


def ekspor(dataset_dir, out_dir, versi, progress=None):
    dataset_dir, out_dir = Path(dataset_dir), Path(out_dir)
    classes = load_json(dataset_dir / "classes.json")
    net = load_trained(out_dir / "best_model.pt", len(classes)).eval()
    onnx_path = out_dir / ONNX_NAMA
    export(net, onnx_path)

    rows = [r for r in read_csv_rows(dataset_dir / "dataset.csv") if r["split"] == "LATIH"][:5]
    tf = eval_transform()
    nyata = [tf(load_image(dataset_dir / r["file"])).unsqueeze(0) for r in rows]
    worst, waktu = validasi(net, onnx_path, nyata)
    lulus = worst < TOLERANSI
    ambang, sah = muat_ambang(out_dir)
    save_json(classes, out_dir / "classes.json")
    save_json(buat_meta(versi, ambang, sah), out_dir / "model_meta.json")
    ukuran = onnx_path.stat().st_size
    import onnx
    opset = max(o.version for o in onnx.load(str(onnx_path)).opset_import if o.domain in ("", "ai.onnx"))
    if progress:
        progress.log(f"ONNX {ukuran / 1e6:.2f} MB; selisih maks vs PyTorch {worst:.2e} ({'lulus' if lulus else 'GAGAL'}); "
                     f"inferensi ONNX CPU median {waktu['median']:.1f} ms, p95 {waktu['p95']:.1f} ms")
    perbarui_laporan(out_dir, onnx={"selisih_maks": worst, "toleransi": TOLERANSI, "lulus": lulus, "ukuran_byte": ukuran, "opset": opset},
                     waktu_inferensi_ms={"onnx_cpu": waktu})
    return lulus


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--dataset", required=True)
    ap.add_argument("--out", required=True)
    ap.add_argument("--versi", required=True)
    a = ap.parse_args()
    return 0 if ekspor(a.dataset, a.out, a.versi, Progress(Path(a.out) / "progress.json")) else 4


if __name__ == "__main__":
    sys.exit(main())
