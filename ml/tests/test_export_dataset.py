import unittest

from helpers import Dunia  # noqa: I001  (helpers menambah ml/ ke sys.path)

from common import DataError, read_manifest
from export_dataset import export_dataset


class ExportDatasetTest(unittest.TestCase):
    def setUp(self):
        self.d = Dunia()

    def tearDown(self):
        self.d.tutup()

    def _export(self, versi="v1", **kw):
        return export_dataset(self.d.manifest(), versi, self.d.storage, data_root=self.d.data, **kw)

    def test_dataset_sah_disusun_per_split_dan_kelas(self):
        self.d.dataset_lengkap()
        meta = self._export()
        self.assertEqual(meta["jumlah_foto"], {"LATIH": 3, "VALIDASI": 3, "UJI": 3})
        self.assertTrue(meta["sah_untuk_gerbang"])
        self.assertEqual(meta["jenis_asing"], ["sabun X", "sabun Y"])
        self.assertTrue((self.d.data / "v1" / "UJI" / "BRG-A").is_dir())
        self.assertEqual(["BRG-A", "BUKAN_PRODUK"], __import__("json").loads((self.d.data / "v1" / "classes.json").read_text()))

    def test_bukan_produk_selalu_terakhir_di_classes(self):
        self.d.dataset_lengkap()
        self.d.foto("BRG-0", 7, "LATIH", "z.jpg")  # urutan abjad lebih kecil dari BRG-A
        self._export()
        classes = __import__("json").loads((self.d.data / "v1" / "classes.json").read_text())
        self.assertEqual(classes, ["BRG-0", "BRG-A", "BUKAN_PRODUK"])

    def test_tolak_jenis_asing_di_lebih_dari_satu_split(self):
        self.d.dataset_lengkap()
        self.d.foto("BUKAN_PRODUK", 7, "UJI", "b.jpg", asing=1, jenis="sabun X")  # sabun X sudah di VALIDASI
        with self.assertRaisesRegex(DataError, "sabun X.*lebih dari satu split"):
            self._export()

    def test_tolak_sesi_tersebar_ke_dua_split(self):
        self.d.dataset_lengkap()
        self.d.foto("BRG-A", 1, "UJI", "c.jpg")
        with self.assertRaisesRegex(DataError, "Sesi 1 tersebar"):
            self._export()

    def test_tolak_umpan_balik_di_uji(self):
        self.d.dataset_lengkap()
        self.d.foto("BRG-A", 9, "UJI", "f.jpg", sumber="feedback")
        with self.assertRaisesRegex(DataError, "umpan balik"):
            self._export()

    def test_tolak_foto_asing_tanpa_jenis_atau_bukan_kelas_bukan_produk(self):
        self.d.dataset_lengkap()
        self.d.foto("BRG-A", 8, "LATIH", "g.jpg", asing=1, jenis="")
        with self.assertRaises(DataError) as c:
            self._export()
        self.assertIn("tidak punya nama jenis", str(c.exception))
        self.assertIn("harus berkelas BUKAN_PRODUK", str(c.exception))

    def test_tolak_berkas_hilang(self):
        self.d.dataset_lengkap()
        self.d.foto("BRG-A", 1, "LATIH", "hilang.jpg", buat_berkas=False)
        with self.assertRaisesRegex(DataError, "tidak ditemukan"):
            self._export()

    def test_sesi_uji_terkunci_tidak_boleh_berubah(self):
        self.d.dataset_lengkap()
        self._export("v1")  # menulis uji_terkunci.json
        # sesi 3 (UJI) dipindah ke LATIH pada manifest baru
        for b in self.d.baris:
            if b["sesi"] == 3:
                b["split"] = "LATIH"
        self.d.foto("BRG-A", 10, "UJI", "u.jpg")
        with self.assertRaisesRegex(DataError, "Sesi UJI terkunci 3 berubah"):
            self._export("v2")

    def test_sesi_uji_terkunci_boleh_bertambah_foto_dan_ada_sesi_uji_baru(self):
        self.d.dataset_lengkap()
        self._export("v1")
        self.d.foto("BRG-A", 3, "UJI", "tambahan.jpg")
        self.d.foto("BRG-A", 11, "UJI", "baru.jpg")
        meta = self._export("v2")
        self.assertEqual(meta["jumlah_foto"]["UJI"], 5)

    def test_sesi_uji_terkunci_barang_yang_tidak_lagi_ikut_model_dilewati(self):
        self.d.dataset_lengkap()
        # BRG-B punya sesi UJI 20 yang terkunci pada ekspor pertama
        self.d.foto("BRG-B", 18, "LATIH", "l.jpg")
        self.d.foto("BRG-B", 19, "VALIDASI", "v.jpg")
        self.d.foto("BRG-B", 20, "UJI", "u.jpg")
        self._export("v1")
        # BRG-B dihapus atau VR-nya dimatikan: seluruh barisnya hilang dari manifest berikutnya
        self.d.baris = [b for b in self.d.baris if b["kelas"] != "BRG-B"]
        meta = self._export("v2")
        self.assertEqual(len(meta["kunci_dilewati"]), 1)
        self.assertIn("Sesi UJI terkunci 20 (kelas BRG-B) dilewati", meta["kunci_dilewati"][0])
        self.assertTrue(meta["sah_untuk_gerbang"])  # catatan bukan peringatan gerbang
        self.assertNotIn("BRG-B", __import__("json").loads((self.d.data / "v2" / "classes.json").read_text()))
        # kunci tetap disimpan: bila BRG-B dikembalikan dengan sesi UJI yang sama, kunci kembali berlaku
        kunci = __import__("json").loads((self.d.data / "uji_terkunci.json").read_text())
        self.assertIn("20", kunci)

    def test_sesi_uji_terkunci_hilang_dari_kelas_yang_masih_ikut_tetap_ditolak(self):
        self.d.dataset_lengkap()
        self._export("v1")
        # sesi UJI 3 (BRG-A) lenyap padahal BRG-A masih ikut model: tetap galat
        self.d.baris = [b for b in self.d.baris if b["sesi"] != 3]
        self.d.foto("BRG-A", 10, "UJI", "u.jpg")
        with self.assertRaisesRegex(DataError, "Sesi UJI terkunci 3 berubah"):
            self._export("v2")

    def test_tanpa_validasi_atau_uji_ditolak_kecuali_uji_asap(self):
        for sesi in (1, 2, 3, 4):
            self.d.foto("BRG-A", sesi, "LATIH", f"{sesi}.jpg")
            self.d.foto("BUKAN_PRODUK", sesi + 10, "LATIH", f"{sesi}.jpg")
        with self.assertRaisesRegex(DataError, "VALIDASI, UJI"):
            self._export()
        meta = self._export("asap", uji_asap=True)
        self.assertTrue(meta["uji_asap"])
        self.assertFalse(meta["sah_untuk_gerbang"])
        self.assertGreater(meta["jumlah_foto"]["UJI"], 0)
        self.assertGreater(meta["jumlah_foto"]["VALIDASI"], 0)
        self.assertTrue(any("uji-asap" in a for a in meta["alasan_tidak_sah"]))
        # mode uji-asap tidak menulis kunci uji
        self.assertFalse((self.d.data / "uji_terkunci.json").exists())

    def test_manifest_kolom_kurang_atau_split_salah(self):
        self.d.dataset_lengkap()
        self.d.baris[0]["split"] = "TEST"
        with self.assertRaisesRegex(DataError, "split 'TEST' tidak valid"):
            read_manifest(self.d.manifest(), self.d.storage)


if __name__ == "__main__":
    unittest.main()
