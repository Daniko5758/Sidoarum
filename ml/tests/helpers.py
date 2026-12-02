"""Pembantu tes: tambahkan ml/ ke sys.path dan buat dataset/manifest kecil di folder sementara."""
import csv
import sys
import tempfile
from pathlib import Path

ML = Path(__file__).resolve().parents[1]
if str(ML) not in sys.path:
    sys.path.insert(0, str(ML))

from PIL import Image  # noqa: E402

KOLOM = ["path", "kelas", "sesi", "split", "asing", "jenis", "sumber"]


class Dunia:
    """Folder sementara berisi storage palsu (foto JPEG kecil) dan fungsi menulis manifest."""

    def __init__(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.root = Path(self.tmp.name)
        self.storage = self.root / "storage"
        self.data = self.root / "data"
        self.baris = []

    def tutup(self):
        self.tmp.cleanup()

    def foto(self, kelas, sesi, split, nama="a.jpg", asing=0, jenis="", sumber="dataset", buat_berkas=True):
        path = f"vr/dataset/{kelas}/{sesi}/{nama}"
        if buat_berkas:
            f = self.storage / path
            f.parent.mkdir(parents=True, exist_ok=True)
            Image.new("RGB", (32, 32), (sesi * 20 % 255, 100, 50)).save(f, "JPEG")
        self.baris.append({"path": path, "kelas": kelas, "sesi": sesi, "split": split, "asing": asing, "jenis": jenis, "sumber": sumber})
        return path

    def manifest(self, nama="manifest.csv"):
        p = self.root / nama
        with open(p, "w", newline="", encoding="utf-8") as f:
            w = csv.DictWriter(f, fieldnames=KOLOM)
            w.writeheader()
            w.writerows(self.baris)
        return p

    def dataset_lengkap(self):
        """BRG-A: sesi 1 LATIH, 2 VALIDASI, 3 UJI. BUKAN_PRODUK: 4 LATIH, 5 VALIDASI asing X, 6 UJI asing Y."""
        for i, (sesi, split) in enumerate([(1, "LATIH"), (2, "VALIDASI"), (3, "UJI")]):
            self.foto("BRG-A", sesi, split, f"{i}a.jpg")
            self.foto("BRG-A", sesi, split, f"{i}b.jpg")
        self.foto("BUKAN_PRODUK", 4, "LATIH", "a.jpg")
        self.foto("BUKAN_PRODUK", 5, "VALIDASI", "a.jpg", asing=1, jenis="sabun X")
        self.foto("BUKAN_PRODUK", 6, "UJI", "a.jpg", asing=1, jenis="sabun Y")
        return self
