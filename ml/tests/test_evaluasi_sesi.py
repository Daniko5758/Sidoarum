import unittest

import numpy as np

import helpers  # noqa: F401  (menambah ml/ ke sys.path)
from evaluasi_sesi import angka, hitung_metrik


class EvaluasiSesiTest(unittest.TestCase):
    def test_metrik_sesuai_tabel_447(self):
        # kelas 0 dan 1 = barang, 2 = BUKAN_PRODUK
        y = np.array([0, 0, 1, 1, 2, 2])
        top = np.array([0, 1, 1, 1, 0, 2])
        lolos = np.array([True, True, True, False, True, False])
        asing = np.array([False, False, False, False, True, False])
        m = {nama: (a, b, tercapai) for nama, a, b, _, _, tercapai in hitung_metrik(y, top, top, lolos, asing, 2)}

        self.assertEqual(m["Akurasi Top-1 gabungan"], (3, 6, False))  # foto 1, 3, 6
        self.assertEqual(m["Akurasi Top-1 model"][:2], (4, 6))
        self.assertEqual(m["Salah tolak"][:2], (1, 4))
        self.assertEqual(m["Tertukar antarbarang"][:2], (1, 4))
        self.assertEqual(m["Salah terima BUKAN_PRODUK"], (1, 2, False))
        self.assertEqual(m["Salah terima produk asing"][:2], (1, 1))

    def test_tanpa_foto_tidak_membagi_nol(self):
        kosong = np.array([False])
        m = hitung_metrik(np.array([0]), np.array([0]), np.array([0]), np.array([True]), kosong, 1)
        self.assertIsNone(m[-1][3])
        self.assertEqual(angka(None), "-")
        self.assertEqual(angka(88.372), "88,4")


if __name__ == "__main__":
    unittest.main()
