import json
import tempfile
import unittest
from pathlib import Path

import numpy as np

import helpers  # noqa: F401  (menambah ml/ ke sys.path)
from build_reference import MAKS_PER_KELAS, pilih_indeks
from common import EMPTY_CLASS, build_classes, softmax
from evaluate import kebocoran_persen, knn_predict, passes, rates, rates_rinci, ringkasan_kalibrasi
from calibrate import (cari_temperature, GRID_CONF, GRID_KSIM, GRID_MARGIN, GRID_T, kalibrasi, pilih_stable_frames,
                       SALAH_TERIMA_MAKS, SALAH_TOLAK_MAKS)


def unit(*v):
    v = np.array(v, dtype=float)
    return v / np.linalg.norm(v)


class ScoringTest(unittest.TestCase):
    def test_build_classes_bukan_produk_terakhir(self):
        self.assertEqual(build_classes(["BRG2", EMPTY_CLASS, "BRG1", "BRG2"]), ["BRG1", "BRG2", EMPTY_CLASS])
        self.assertEqual(build_classes([EMPTY_CLASS]), [EMPTY_CLASS])

    def test_knn_suara_berbobot_kemiripan(self):
        R = np.stack([unit(1, 0), unit(1, 0.1), unit(0, 1)])
        ry = np.array([0, 0, 1])
        kc, ks = knn_predict(np.stack([unit(1, 0.05)]), R, ry, 2, k=3)
        self.assertEqual(kc[0], 0)
        self.assertGreater(ks[0], 0.99)

    def test_passes_menerapkan_empat_syarat(self):
        P = np.array([[0.9, 0.05, 0.05],   # lolos
                      [0.9, 0.05, 0.05],   # kNN beda -> tolak
                      [0.5, 0.45, 0.05],   # margin kecil -> tolak
                      [0.05, 0.05, 0.9],   # kelas teratas BUKAN_PRODUK -> tolak
                      [0.9, 0.05, 0.05]])  # sim kNN rendah -> tolak
        kc = np.array([0, 1, 0, 2, 0])
        ks = np.array([0.9, 0.9, 0.9, 0.9, 0.3])
        ok, top = passes(P, kc, ks, empty_idx=2, conf=0.85, margin=0.2, ksim_min=0.7)
        self.assertEqual(ok.tolist(), [True, False, False, False, False])
        self.assertEqual(top.tolist(), [0, 0, 0, 2, 0])

    def test_rates_salah_terima_tolak(self):
        y = np.array([0, 0, 1, 2, 2])          # 2 = BUKAN_PRODUK
        ok = np.array([True, False, True, True, False])
        top = np.array([0, 0, 0, 0, 2])        # foto ke-3 lolos sebagai kelas salah; foto ke-4 (BUKAN) lolos sebagai SKU
        fa, fap, fr = rates(ok, top, y, empty_idx=2)
        self.assertAlmostEqual(fa, 2 / 5)
        self.assertAlmostEqual(fap, 2 / 3)
        self.assertAlmostEqual(fr, 1 / 3)

    def test_rates_rinci_memakai_penyebut_bukan_produk_dan_barang(self):
        y = np.array([0, 0, 1, 1, 2, 2, 2, 2])     # 2 = BUKAN_PRODUK
        ok = np.array([True, True, True, False, True, False, False, False])
        top = np.array([0, 1, 1, 1, 0, 2, 2, 2])   # foto ke-2 lolos sebagai barang lain; foto ke-5 (BUKAN) lolos
        bp, sku = rates_rinci(ok, top, y, empty_idx=2)
        self.assertAlmostEqual(bp, 1 / 4)           # 1 dari 4 foto BUKAN_PRODUK, bukan 1 dari 8 foto
        self.assertAlmostEqual(sku, 1 / 4)          # 1 dari 4 foto barang
        self.assertEqual(rates_rinci(ok[:4], top[:4], y[:4], empty_idx=2)[0], 0.0)  # tanpa foto BUKAN_PRODUK -> 0

    def test_kebocoran_persen(self):
        latih = np.stack([unit(1, 0), unit(0, 1)])
        uji = np.stack([unit(1, 0.01), unit(1, 1), unit(0.01, 1), unit(-1, -1)])
        self.assertAlmostEqual(kebocoran_persen(uji, latih), 50.0)
        self.assertEqual(kebocoran_persen(np.zeros((0, 2)), latih), 0.0)

    def test_pilih_indeks_membatasi_dan_menyebar_antar_sesi(self):
        y = np.array([0] * 120 + [1] * 5)
        sesi = np.array([1] * 60 + [2] * 60 + [3] * 5)
        ix = pilih_indeks(y, sesi)
        self.assertEqual(sum(1 for i in ix if y[i] == 0), MAKS_PER_KELAS)
        self.assertEqual(sum(1 for i in ix if y[i] == 1), 5)
        dipilih = [i for i in ix if y[i] == 0]
        self.assertEqual(sum(1 for i in dipilih if sesi[i] == 1), 25)  # bergiliran antar sesi
        self.assertEqual(sum(1 for i in dipilih if sesi[i] == 2), 25)

    def test_temperature_mentok_terdeteksi_pada_batas_grid(self):
        # Logit sangat yakin dan selalu benar -> NLL terkecil di T terendah (mentok), seperti Spike A
        logits = np.tile(np.array([[20.0, 0.0, 0.0]]), (10, 1))
        self.assertEqual(cari_temperature(logits, np.zeros(10, dtype=int)), float(GRID_T[0]))

    def test_stable_frames_memilih_nilai_terkecil_yang_aman(self):
        # Satu sesi 8 foto: semua lolos sebagai kelas 0 dan benar -> N terkecil (4) aman
        lolos = np.ones(8, dtype=bool)
        top = np.zeros(8, dtype=int)
        y = np.zeros(8, dtype=int)
        n, rinci = pilih_stable_frames(lolos, top, y, np.ones(8, dtype=int), empty_idx=2)
        self.assertEqual(n, 4)
        self.assertEqual(rinci[4]["salah_terima"], 0.0)
        # Semua lolos sebagai kelas 0 tetapi sebenarnya BUKAN_PRODUK -> tidak ada N yang aman -> 6
        n2, _ = pilih_stable_frames(lolos, top, np.full(8, 2), np.ones(8, dtype=int), empty_idx=2)
        self.assertEqual(n2, 6)


class KalibrasiTest(unittest.TestCase):
    classes = ["BRG-A", "BRG-B", EMPTY_CLASS]

    def _fitur(self, n_asing, n_salah, seed=0):
        """Validasi sintetis: A dan B yakin dan benar, BUKAN_PRODUK yakin, asing menyerupai A, plus beberapa foto A yang ragu."""
        rng = np.random.default_rng(seed)
        logits, emb, y, asing, sesi = [], [], [], [], []

        def tambah(lg, e, kelas, a, s):
            logits.append(lg)
            emb.append(unit(*e))
            y.append(kelas)
            asing.append(a)
            sesi.append(s)

        for i in range(30):
            tambah([4.0 + rng.normal(0, .2), 0, 0], [1, 0.05 * rng.normal(), 0], 0, 0, 1 + i // 10)
            tambah([0, 4.0 + rng.normal(0, .2), 0], [0.05 * rng.normal(), 1, 0], 1, 0, 4 + i // 10)
            tambah([0, 0, 4.0 + rng.normal(0, .2)], [0, 0.05 * rng.normal(), 1], 2, 0, 7 + i // 10)
        for i in range(n_asing):
            tambah([1.6, 0.0, 1.0], [0.8, 0.02 * rng.normal(), 0.6], 2, 1, 10)
        for i in range(n_salah):
            tambah([1.0, 0.8, 0.0], [0.7, 0.7, 0.1], 0, 0, 11)  # foto A yang ragu: classifier salah/tipis
        return {"logits": np.array(logits), "emb": np.array(emb), "y": np.array(y), "asing": np.array(asing), "sesi": np.array(sesi)}

    def _ref(self):
        emb = np.stack([unit(1, 0, 0)] * 5 + [unit(0, 1, 0)] * 5 + [unit(0, 0, 1)] * 5)
        return {"emb": emb, "y": np.array([0] * 5 + [1] * 5 + [2] * 5)}

    def _tambah(self, f, logits, emb, kelas, asing, sesi, jumlah):
        f["logits"] = np.vstack([f["logits"], [logits] * jumlah])
        f["emb"] = np.vstack([f["emb"], [unit(*emb)] * jumlah])
        f["y"] = np.concatenate([f["y"], [kelas] * jumlah])
        f["asing"] = np.concatenate([f["asing"], [asing] * jumlah])
        f["sesi"] = np.concatenate([f["sesi"], [sesi] * jumlah])
        return f

    def test_gagal_bila_validasi_tanpa_produk_asing(self):
        hasil = kalibrasi(self._fitur(0, 0), self._ref(), self.classes)
        self.assertEqual(hasil["status"], "GAGAL")
        self.assertIn("tanpa_asing", hasil["alasan_kode"])
        self.assertTrue(any("produk asing" in a for a in hasil["alasan"]))
        self.assertEqual(len(hasil["alasan"]), len(hasil["alasan_kode"]))
        self.assertIn("TIDAK SAH", hasil["pesan"])

    def test_gagal_bila_validasi_tanpa_kesalahan_walau_ada_produk_asing(self):
        # Ada asing, tetapi asing tidak pernah lolos dan tidak ada kesalahan lain: pada ambang paling longgar pun salah terima
        # sudah memenuhi batas, jadi tidak ada ambang yang teruji (seperti Spike A).
        f = self._tambah(self._fitur(0, 0), [0.0, 0.0, 4.0], (0, 0, 1), 2, 1, 12, 5)
        hasil = kalibrasi(f, self._ref(), self.classes)
        self.assertEqual(hasil["status"], "GAGAL")
        self.assertIn("validasi_tanpa_kesalahan", hasil["alasan_kode"])
        self.assertNotIn("tanpa_asing", hasil["alasan_kode"])
        self.assertEqual(hasil["ambang_terlonggar"]["salah_terima_bukan_produk"], 0.0)

    def test_salah_terima_dihitung_dari_foto_bukan_produk_bukan_semua_foto(self):
        # 8 asing lolos pada ambang paling longgar. Dibagi semua foto (498) hanya 1,6% (lolos batas lama 2%), tetapi dibagi
        # foto BUKAN_PRODUK (38) 21%. Aturan baru wajib menyaring kedelapannya.
        f = self._tambah(self._fitur(8, 0), [4.0, 0.0, 0.0], (1, 0, 0), 0, 0, 13, 400)
        hasil = kalibrasi(f, self._ref(), self.classes)
        longgar = hasil["kurva"][0]
        self.assertEqual((longgar["conf"], longgar["margin"], longgar["knn_sim"]),
                         (float(GRID_CONF[0]), float(GRID_MARGIN[0]), float(GRID_KSIM[0])))
        self.assertLessEqual(longgar["salah_terima"], 0.02)
        self.assertAlmostEqual(longgar["salah_terima_bukan_produk"], 8 / 38)
        self.assertEqual(hasil["status"], "OK", hasil["alasan"])
        b = hasil["terpilih"]
        self.assertLessEqual(b["salah_terima_bukan_produk"], SALAH_TERIMA_MAKS)
        self.assertLessEqual(b["salah_terima_antar_barang"], SALAH_TERIMA_MAKS)
        self.assertNotEqual((b["conf"], b["margin"], b["knn_sim"]), (longgar["conf"], longgar["margin"], longgar["knn_sim"]))

    def test_seri_memilih_ambang_paling_ketat(self):
        hasil = kalibrasi(self._fitur(8, 4), self._ref(), self.classes)
        self.assertEqual(hasil["status"], "OK", hasil["alasan"])
        cand = [r for r in hasil["kurva"] if r["salah_terima_bukan_produk"] <= SALAH_TERIMA_MAKS
                and r["salah_terima_antar_barang"] <= SALAH_TERIMA_MAKS and r["salah_tolak"] <= SALAH_TOLAK_MAKS]
        seri = [r for r in cand if r["salah_tolak"] == min(c["salah_tolak"] for c in cand)]
        self.assertGreater(len(seri), 1)
        b = hasil["terpilih"]
        self.assertEqual(b["salah_tolak"], seri[0]["salah_tolak"])
        self.assertAlmostEqual(b["conf"] + b["margin"] + b["knn_sim"], max(r["conf"] + r["margin"] + r["knn_sim"] for r in seri))

    def test_confidence_di_batas_bawah_tidak_menggagalkan_bila_validasi_memuat_kesalahan(self):
        # Keputusan pemilik 2026-11-20: asing disaring oleh kNN, sedangkan foto A yang benar tetapi ragu (skor ±0,52) membuat
        # batas keyakinan harus tetap 0,50. Validasi memuat kesalahan, jadi kalibrasi sah; posisi conf hanya dicatat.
        f = self._tambah(self._fitur(8, 0), [0.7, 0.2, 0.2], (1, 0, 0), 0, 0, 14, 6)
        hasil = kalibrasi(f, self._ref(), self.classes)
        self.assertEqual(hasil["status"], "OK", hasil["alasan"])
        self.assertEqual(hasil["alasan_kode"], [])
        self.assertEqual(hasil["terpilih"]["conf"], float(GRID_CONF[0]))
        self.assertTrue(any(c.startswith("confidence_threshold di batas bawah grid") for c in hasil["catatan"]), hasil["catatan"])
        self.assertIn("Catatan:", hasil["pesan"])
        self.assertGreater(hasil["ambang_terlonggar"]["salah_terima_bukan_produk"], SALAH_TERIMA_MAKS)

    def test_gagal_bila_tidak_ada_kombinasi_yang_memenuhi(self):
        # Asing persis sama dengan A (skor dan embedding): menyaringnya berarti menolak semua A (salah tolak 50% > 40%).
        f = self._tambah(self._fitur(0, 0), [4.0, 0.0, 0.0], (1, 0, 0), 2, 1, 12, 8)
        hasil = kalibrasi(f, self._ref(), self.classes)
        self.assertEqual(hasil["status"], "GAGAL")
        self.assertEqual(hasil["alasan_kode"], ["tanpa_kombinasi"])
        self.assertNotIn("terpilih", hasil)

    def test_hasil_selalu_memuat_kurva_batas_dan_pesan(self):
        hasil = kalibrasi(self._fitur(8, 4), self._ref(), self.classes)
        self.assertIn("kurva", hasil)
        self.assertTrue({"salah_terima_bukan_produk", "salah_terima_antar_barang", "salah_terima", "salah_tolak"} <= set(hasil["kurva"][0]))
        self.assertEqual(hasil["batas"]["salah_terima_bukan_produk"], SALAH_TERIMA_MAKS)
        self.assertTrue(hasil["pesan"])
        self.assertEqual(hasil["status"], "OK")
        b = hasil["terpilih"]
        self.assertLessEqual(b["salah_terima_bukan_produk"], SALAH_TERIMA_MAKS)
        self.assertLessEqual(b["salah_tolak"], SALAH_TOLAK_MAKS)
        self.assertIn(hasil["stable_frames"], (4, 5, 6))

    def test_ringkasan_kalibrasi_untuk_laporan_tanpa_kurva(self):
        hasil = kalibrasi(self._fitur(0, 0), self._ref(), self.classes)
        with tempfile.TemporaryDirectory() as d:
            self.assertIsNone(ringkasan_kalibrasi(d))
            Path(d, "kalibrasi.json").write_text(json.dumps(hasil), encoding="utf-8")
            r = ringkasan_kalibrasi(d)
        self.assertEqual(r["status"], "GAGAL")
        self.assertEqual(r["alasan_kode"], hasil["alasan_kode"])
        self.assertEqual(r["alasan"], hasil["alasan"])
        self.assertEqual(r["batas"]["salah_terima_bukan_produk"], SALAH_TERIMA_MAKS)
        self.assertNotIn("kurva", r)


if __name__ == "__main__":
    unittest.main()
