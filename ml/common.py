"""Kode bersama pipeline VR: model, preprocessing, pembaca manifest, progres.
Disalin dan dirapikan dari spike/common/vrcommon.py (Spike A/B). Python TIDAK mengakses MySQL:
masukan hanya manifest.csv dari Laravel dan berkas foto yang ditunjuknya (spec VR 9.1)."""
import csv
import json
import os
import time
from datetime import datetime, timezone
from pathlib import Path

# Cache bobot pretrained ada di D: (disk C: hampir penuh). Boleh ditimpa lewat variabel lingkungan.
os.environ.setdefault("TORCH_HOME", r"D:\cache\torch")

import numpy as np  # noqa: E402
import torch  # noqa: E402
import torch.nn as nn  # noqa: E402
from PIL import Image  # noqa: E402
from torchvision import transforms as T  # noqa: E402
from torchvision.models import MobileNet_V3_Small_Weights, mobilenet_v3_small  # noqa: E402

ML_DIR = Path(__file__).resolve().parent
PROJECT_ROOT = ML_DIR.parent
# Bisa dipindah lewat env (dipakai server uji blackbox); tanpa env, lokasinya tetap.
STORAGE_ROOT = Path(os.environ.get("VR_STORAGE_DIR") or PROJECT_ROOT / "storage" / "app" / "private")  # akar path di manifest.csv
OUTPUT_DIR = Path(os.environ.get("VR_ML_OUTPUT") or ML_DIR / "output")
DATA_DIR = Path(os.environ.get("VR_ML_DATA") or ML_DIR / "data")
MEAN = [0.485, 0.456, 0.406]
STD = [0.229, 0.224, 0.225]
SIZE = 224
EMPTY_CLASS = "BUKAN_PRODUK"
SPLITS = ("LATIH", "VALIDASI", "UJI")
CROP_RATIO = 0.7
MANIFEST_COLUMNS = ["path", "kelas", "sesi", "split", "asing", "jenis", "sumber"]


class DataError(Exception):
    """Data atau manifest melanggar aturan (spec 8.3, 8.5). Pesan dibuat untuk dibaca pemilik."""


class EmbedNet(nn.Module):
    """MobileNetV3-Small dengan dua keluaran: logits dan embedding (classifier[1], 1024-d, sebelum L2)."""

    def __init__(self, base: nn.Module):
        super().__init__()
        self.features = base.features
        self.avgpool = base.avgpool
        self.fc1 = base.classifier[0]
        self.act = base.classifier[1]
        self.drop = base.classifier[2]
        self.fc2 = base.classifier[3]

    def forward(self, x):
        x = self.avgpool(self.features(x))
        x = torch.flatten(x, 1)
        emb = self.act(self.fc1(x))
        logits = self.fc2(self.drop(emb))
        return logits, emb


def pretrained_net() -> EmbedNet:
    return EmbedNet(mobilenet_v3_small(weights=MobileNet_V3_Small_Weights.IMAGENET1K_V1))


def new_net(num_classes: int) -> EmbedNet:
    net = pretrained_net()
    net.fc2 = nn.Linear(1024, num_classes)
    return net


def load_trained(path, num_classes: int) -> EmbedNet:
    net = new_net(num_classes)
    net.load_state_dict(torch.load(path, map_location="cpu"))
    return net.eval()


def eval_transform():
    """Pipeline evaluasi: 320 -> 224 (bilinear PIL), RGB, [0,1], normalisasi ImageNet (spec 9.3)."""
    return T.Compose([
        T.Resize((SIZE, SIZE), interpolation=T.InterpolationMode.BILINEAR),
        T.ToTensor(),
        T.Normalize(MEAN, STD),
    ])


def load_image(path) -> Image.Image:
    return Image.open(path).convert("RGB")


def set_threads():
    torch.set_num_threads(max(1, (os.cpu_count() or 4) // 2))  # perkiraan core fisik


def build_classes(kelas_iter) -> list:
    """classes.json: kelas barang terurut, BUKAN_PRODUK selalu terakhir (spec 9.2)."""
    barang = sorted({k for k in kelas_iter if k != EMPTY_CLASS})
    return barang + [EMPTY_CLASS]


def read_csv_rows(path) -> list:
    with open(path, newline="", encoding="utf-8-sig") as f:
        return list(csv.DictReader(f))


def read_manifest(path, storage_root=None) -> list:
    """Baca manifest.csv dari Laravel. Menambah kunci `abs` (path absolut berkas). Memeriksa kolom dan nilai dasar."""
    path = Path(path)
    if not path.is_file():
        raise DataError(f"manifest.csv tidak ditemukan: {path}")
    root = Path(storage_root) if storage_root else STORAGE_ROOT
    rows = read_csv_rows(path)
    if not rows:
        raise DataError("manifest.csv kosong.")
    kurang = [c for c in MANIFEST_COLUMNS if c not in rows[0]]
    if kurang:
        raise DataError(f"Kolom manifest.csv tidak lengkap, kurang: {', '.join(kurang)}")
    for i, r in enumerate(rows, start=2):
        r["split"] = (r["split"] or "").strip().upper()
        if r["split"] not in SPLITS:
            raise DataError(f"manifest.csv baris {i}: split '{r['split']}' tidak valid (harus {', '.join(SPLITS)}).")
        r["asing"] = 1 if str(r["asing"]).strip() in ("1", "true", "True") else 0
        r["jenis"] = (r["jenis"] or "").strip()
        r["sumber"] = (r["sumber"] or "dataset").strip()
        r["abs"] = str(root / r["path"])
    return rows


@torch.no_grad()
def forward_all(net: EmbedNet, paths, batch=32):
    """Kembalikan (logits[N,C], emb_l2[N,1024]) memakai pipeline evaluasi."""
    tf = eval_transform()
    net.eval()
    L, E = [], []
    for i in range(0, len(paths), batch):
        x = torch.stack([tf(load_image(p)) for p in paths[i:i + batch]])
        lg, em = net(x)
        L.append(lg.numpy())
        E.append(nn.functional.normalize(em, dim=1).numpy())
    if not L:
        return np.zeros((0, 0), dtype=np.float32), np.zeros((0, 1024), dtype=np.float32)
    return np.concatenate(L), np.concatenate(E)


def softmax(z, T_=1.0):
    z = z / T_
    z = z - z.max(axis=1, keepdims=True)
    e = np.exp(z)
    return e / e.sum(axis=1, keepdims=True)


def save_json(obj, path):
    Path(path).parent.mkdir(parents=True, exist_ok=True)
    with open(path, "w", encoding="utf-8") as f:
        json.dump(obj, f, indent=2, ensure_ascii=False)


def load_json(path):
    with open(path, encoding="utf-8") as f:
        return json.load(f)


class Progress:
    """progress.json (spec 9.1): {tahap, progres 0-100, status BERJALAN|SELESAI|GAGAL, log_tail[], updated_at}."""

    def __init__(self, path):
        self.path = Path(path)
        self.tail = []
        self.tahap = "mulai"
        self.progres = 0
        self.status = "BERJALAN"

    def log(self, pesan):
        print(pesan, flush=True)
        self.tail = (self.tail + [str(pesan)])[-20:]

    def set(self, tahap=None, progres=None, status=None, pesan=None):
        if tahap is not None:
            self.tahap = tahap
        if progres is not None:
            self.progres = int(progres)
        if status is not None:
            self.status = status
        if pesan is not None:
            self.log(pesan)
        save_json({"tahap": self.tahap, "progres": self.progres, "status": self.status, "log_tail": self.tail,
                   "updated_at": datetime.now(timezone.utc).isoformat(timespec="seconds")}, self.path)


def now_ms():
    return time.perf_counter() * 1000
