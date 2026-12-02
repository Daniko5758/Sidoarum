"""Training dua tahap (spec VR 9.4). Disalin dan dirapikan dari spike/a_akurasi/train.py.

  ml\\.venv\\Scripts\\python.exe ml\\train.py --dataset ml\\data\\<versi> --out ml\\output\\<versi> [--seed 42]

Tahap 1: fitur dibekukan, hanya kepala (lr 1e-3). Tahap 2: buka 3 blok fitur terakhir (lr 1e-4).
Early stopping pada akurasi validasi. Augmentasi (tanpa flip horizontal) dikerjakan pada gambar 320x320,
baru dikecilkan ke 224x224. Seed dicatat di train_log.json."""
import argparse
import io
import random
import sys
import time
from pathlib import Path

import numpy as np
import torch
import torch.nn as nn
from PIL import Image
from torch.utils.data import DataLoader, Dataset
from torchvision import transforms as T

from common import (MEAN, SIZE, STD, Progress, eval_transform, load_image, load_json, new_net, read_csv_rows,
                    save_json, set_threads)


class JpegCompress:
    def __init__(self, qmin=60, qmax=95, p=0.5):
        self.qmin, self.qmax, self.p = qmin, qmax, p

    def __call__(self, img):
        if random.random() > self.p:
            return img
        buf = io.BytesIO()
        img.save(buf, "JPEG", quality=random.randint(self.qmin, self.qmax))
        buf.seek(0)
        return Image.open(buf).convert("RGB")


def train_transform():
    # Tanpa flip horizontal (spec 9.4). Urutan: augmentasi di 320, lalu Resize ke 224.
    return T.Compose([
        T.RandomAffine(degrees=10, translate=(0.12, 0.12), scale=(0.87, 1.13)),
        T.ColorJitter(brightness=0.3, contrast=0.3),
        T.RandomApply([T.GaussianBlur(5, sigma=(0.1, 1.5))], p=0.3),
        JpegCompress(),
        T.Resize((SIZE, SIZE), interpolation=T.InterpolationMode.BILINEAR),
        T.ToTensor(),
        T.Normalize(MEAN, STD),
    ])


class DS(Dataset):
    def __init__(self, items, tf):
        self.items, self.tf = items, tf  # items: list[(PIL, idx)]

    def __len__(self):
        return len(self.items)

    def __getitem__(self, i):
        img, y = self.items[i]
        return self.tf(img), y


def batasi_per_kelas(rows, n):
    """n > 0: ambil paling banyak n foto per kelas (2n untuk BUKAN_PRODUK), urutan tetap (spec 9.4)."""
    if n <= 0:
        return rows
    out, seen = [], {}
    for r in rows:
        cap = 2 * n if r["kelas"] == "BUKAN_PRODUK" else n
        seen[r["kelas"]] = seen.get(r["kelas"], 0) + 1
        if seen[r["kelas"]] <= cap:
            out.append(r)
    return out


@torch.no_grad()
def evaluate_loader(net, loader, crit=None):
    crit = crit or nn.CrossEntropyLoss()
    net.eval()
    tot, ok, loss = 0, 0, 0.0
    for x, y in loader:
        lg, _ = net(x)
        loss += crit(lg, y).item() * len(y)
        ok += (lg.argmax(1) == y).sum().item()
        tot += len(y)
    return ok / tot, loss / tot


def run_stage(name, net, params, lr, max_epochs, patience, tl, vl, crit, best, log, out_dir, progress, p0, p1):
    opt = torch.optim.AdamW(params, lr=lr)
    bad = 0
    t_stage = time.time()
    for ep in range(1, max_epochs + 1):
        t0 = time.time()
        net.train()
        net.features.eval()  # BN fitur tetap mode eval (batch kecil)
        tr_loss, n = 0.0, 0
        for x, y in tl:
            opt.zero_grad()
            lg, _ = net(x)
            loss = crit(lg, y)
            loss.backward()
            opt.step()
            tr_loss += loss.item() * len(y)
            n += len(y)
        acc, vloss = evaluate_loader(net, vl)
        dt = time.time() - t0
        improved = acc > best["acc"] or (acc == best["acc"] and vloss < best["loss"])
        if improved:
            best.update(acc=acc, loss=vloss, stage=name, epoch=ep)
            torch.save(net.state_dict(), Path(out_dir) / "best_model.pt")
            bad = 0
        else:
            bad += 1
        log["epochs"].append({"stage": name, "epoch": ep, "train_loss": tr_loss / n, "val_acc": acc,
                              "val_loss": vloss, "seconds": round(dt, 2), "best": improved})
        progress.set(progres=p0 + (p1 - p0) * ep / max_epochs,
                     pesan=f"[{name}] ep{ep:02d} train_loss={tr_loss/n:.4f} val_acc={acc:.3f} val_loss={vloss:.4f} {dt:.1f}s{' *' if improved else ''}")
        if bad >= patience:
            progress.log(f"[{name}] early stop (sabar {patience})")
            break
    log["stage_seconds"][name] = round(time.time() - t_stage, 1)


def run_training(dataset_dir, out_dir, seed=42, max_per_class=0, e1=15, e2=10, bs=16, patience=4, progress=None):
    dataset_dir, out_dir = Path(dataset_dir), Path(out_dir)
    out_dir.mkdir(parents=True, exist_ok=True)
    progress = progress or Progress(out_dir / "progress.json")
    random.seed(seed)
    np.random.seed(seed)
    torch.manual_seed(seed)
    set_threads()

    classes = load_json(dataset_dir / "classes.json")
    idx = {c: i for i, c in enumerate(classes)}
    rows = read_csv_rows(dataset_dir / "dataset.csv")
    tr = batasi_per_kelas([r for r in rows if r["split"] == "LATIH"], max_per_class)
    va = [r for r in rows if r["split"] == "VALIDASI"]
    if not tr or not va:
        raise ValueError("Training butuh foto LATIH dan VALIDASI.")
    load = lambda rs: [(load_image(dataset_dir / r["file"]), idx[r["kelas"]]) for r in rs]  # noqa: E731
    tr_items, va_items = load(tr), load(va)
    tl = DataLoader(DS(tr_items, train_transform()), batch_size=bs, shuffle=True)
    vl = DataLoader(DS(va_items, eval_transform()), batch_size=32)

    counts = np.bincount([y for _, y in tr_items], minlength=len(classes)).astype(float)
    w = counts.sum() / (len(counts) * np.maximum(counts, 1))
    crit = nn.CrossEntropyLoss(weight=torch.tensor(w, dtype=torch.float32))

    net = new_net(len(classes))
    log = {"seed": seed, "max_per_class": max_per_class, "n_train": len(tr_items), "n_val": len(va_items),
           "kelas": classes, "epochs": [], "stage_seconds": {}}
    best = {"acc": -1.0, "loss": 9e9}

    for p in net.features.parameters():
        p.requires_grad = False
    head = list(net.fc1.parameters()) + list(net.fc2.parameters())
    run_stage("tahap1", net, head, 1e-3, e1, patience, tl, vl, crit, best, log, out_dir, progress, 10, 40)

    net.load_state_dict(torch.load(out_dir / "best_model.pt"))
    for p in net.features[-3:].parameters():
        p.requires_grad = True
    params = head + list(net.features[-3:].parameters())
    run_stage("tahap2", net, params, 1e-4, e2, patience, tl, vl, crit, best, log, out_dir, progress, 40, 60)

    log["best"] = best
    save_json(log, out_dir / "train_log.json")
    save_json(classes, out_dir / "classes.json")
    progress.log(f"Terbaik: {best}")
    return best


if __name__ == "__main__":
    ap = argparse.ArgumentParser()
    ap.add_argument("--dataset", required=True)
    ap.add_argument("--out", required=True)
    ap.add_argument("--seed", type=int, default=42)
    ap.add_argument("--maks-per-kelas", type=int, default=0)
    ap.add_argument("--epochs1", type=int, default=15)
    ap.add_argument("--epochs2", type=int, default=10)
    a = ap.parse_args()
    run_training(a.dataset, a.out, a.seed, a.maks_per_kelas, a.epochs1, a.epochs2)
    sys.exit(0)
