# Modul Belajar: Cara Kerja Pindai Visual di Kasir

Modul ini menjelaskan apa yang terjadi **di balik layar** saat kasir memakai Pindai Visual (PV). Di dalam kode, fitur ini disebut **VR** (Visual Recognition).
Yang dibahas hanya bagian kasir. Cara melatih ulang model ada di bagian "Pindai Visual" pada [README](../README.md).

**Cara membaca modul ini**
- Kita mengikuti **satu gambar barang** dari kamera HP sampai masuk keranjang.
- Tiap tahap menjawab tiga hal: apa yang masuk, diapakan, dan apa yang keluar.
- Angka yang ditulis adalah angka **tetap** dari kode. Angka yang berubah mengikuti data atau pelatihan tidak ditulis nilainya.
- Angka yang dibuat hanya untuk latihan diberi tanda **(contoh buatan)**.

## Daftar isi
- [Gambaran besar](#gambaran-besar)
- [Tahap 1: Persiapan](#tahap-1-persiapan)
- [Tahap 2: HP menyiapkan gambar](#tahap-2-hp-menyiapkan-gambar)
- [Tahap 3: Server menyimpan sebentar](#tahap-3-server-menyimpan-sebentar)
- [Tahap 4: Laptop mengambil gambar](#tahap-4-laptop-mengambil-gambar)
- [Tahap 5: Gambar ditulis menjadi angka](#tahap-5-gambar-ditulis-menjadi-angka)
- [Tahap 6: Model menghitung](#tahap-6-model-menghitung)
- [Tahap 7: Dua pemeriksaan](#tahap-7-dua-pemeriksaan)
- [Tahap 8: Cek 4 syarat](#tahap-8-cek-4-syarat)
- [Tahap 9: Harus lolos berturut-turut](#tahap-9-harus-lolos-berturut-turut)
- [Tahap 10: Kartu muncul](#tahap-10-kartu-muncul)
- [Tahap 11: Kasir memilih](#tahap-11-kasir-memilih)
- [Lima status VR](#lima-status-vr)
- [Urutan lengkap](#urutan-lengkap)
- [Kalau kartu tidak muncul](#kalau-kartu-tidak-muncul)
- [Angka tetap dan angka berubah](#angka-tetap-dan-angka-berubah)
- [Cek pemahaman](#cek-pemahaman)
- [Letak kode](#letak-kode)

---

## Gambaran besar

Ada tiga pihak yang bekerja:

| Pihak | Tugasnya | Yang tidak dikerjakan |
|---|---|---|
| **HP** | Mengambil gambar, memotong, mengecilkan, mengirim | Tidak mengenali barang |
| **Server** (program Laravel di laptop) | Menyimpan gambar terakhir sebentar, memberi data barang, mengurus keranjang | Tidak mengenali barang |
| **Laptop** (browser kasir) | **Mengenali barang**, menampilkan kartu | Tidak memakai kamera laptop |

Semua berjalan di perangkat toko. Tidak memakai internet dan tidak memakai layanan AI dari luar.

```mermaid
flowchart TD
    subgraph HP
        A["Gambar dari kamera"] --> B["Dipotong dan dikecilkan<br/>menjadi 224 × 224 titik"]
    end
    subgraph Server
        C["Simpan 1 gambar terakhir"]
    end
    subgraph Laptop
        D["150.528 angka masukan"] --> E["Model menghitung"]
        E --> F["1.024 angka ciri"]
        F --> G["Satu nilai untuk tiap kelas"]
        G --> H["Pemeriksaan 1:<br/>nilai diubah menjadi skor"]
        F --> I["Pemeriksaan 2:<br/>dibandingkan dengan data acuan"]
        H --> J["Cek 4 syarat"]
        I --> J
        J --> K["Lolos berturut-turut"]
        K --> L["Kartu hasil"]
    end
    HP --> Server
    Server --> Laptop
    Laptop --> M["Kasir memilih<br/>Setujui atau Tolak"]
```

Ingat urutan perubahan bentuk ini, karena inilah inti seluruh modul:

```
gambar 224×224 titik
      ↓
150.528 angka masukan    (warna tiap titik)
      ↓
1.024 angka ciri         (pola, bentuk, warna kemasan)
      ↓
satu nilai tiap kelas    (satu kelas = satu pilihan jawaban)
      ↓
skor persen
```

---

## Tahap 1: Persiapan

**Masuk:** kasir menekan tombol "Pindai Visual".
**Keluar:** model siap dipakai dan QR muncul di layar laptop.

### 1.1 Alur persiapan

```mermaid
flowchart TD
    A["Kasir menekan Pindai Visual"] --> B["Laptop mengunduh model_meta.json"]
    B --> C{"Berkas ada?"}
    C -- "Tidak" --> X1["Pesan: Model PV belum tersedia"]
    C -- "Ya" --> D["Laptop mengunduh 3 berkas lain"]
    D --> E{"Versi model_meta.json dan<br/>reference.json sama, dan<br/>classes.json berisi BUKAN_PRODUK?"}
    E -- "Tidak" --> X2["Pesan: Data Pindai Visual tidak lengkap"]
    E -- "Ya" --> F["Model dinyalakan di browser"]
    F --> G["Server membuat sesi dan kode rahasia"]
    G --> H["QR muncul di laptop"]
    H --> I["HP membuka tautan QR"]
    I --> J{"HP login dengan<br/>akun yang sama?"}
    J -- "Tidak" --> X3["HP ditolak"]
    J -- "Ya" --> K["Kasir mengetuk Mulai kirim di HP"]
    K --> L["Scan dimulai"]
```

**Kenapa versinya harus sama?** Angka di `reference.json` dibuat oleh satu versi model. Kalau modelnya beda versi, angkanya tidak bisa dibandingkan.

Ada empat berkas yang diunduh dari folder `public/models/`:

| Berkas | Isinya | Bentuknya |
|---|---|---|
| `product_classifier.onnx` | Model | Biner (tidak bisa dibaca manusia) |
| `reference.json` | Data acuan | Teks berisi angka |
| `classes.json` | Daftar pilihan jawaban | Teks |
| `model_meta.json` | Batas dan keterangan model | Teks |

Kita lihat satu per satu.

### 1.2 `product_classifier.onnx`: model

**Model** adalah berkas yang menghitung tebakan barang dari sebuah gambar.

**Apa isinya?** Dua hal:

```
product_classifier.onnx
   ├── daftar langkah  → urutan hitungan, lebih dari 100 langkah
   └── angka           → dipakai di langkah itu, sekitar 1,5 juta angka
```

Model **bukan** kode program seperti PHP atau JavaScript. Di dalamnya juga **tidak ada foto**.

**Seperti apa kalau dibuka di Notepad?** Huruf acak dengan beberapa kata yang terbaca:

```
....pytorch.....input..features.0.0.weight....getitem..node_Conv....kernel_shape...
```

Terlihat acak karena disimpan dalam bentuk **biner**, yaitu bentuk yang dibuat untuk dibaca program.

**Seperti apa kalau dibaca program?**

```
langkah 1   : hitung masukan dengan kumpulan angka ke-1
langkah 2   : hitung hasilnya dengan kumpulan angka ke-2
...
langkah akhir: keluar satu nilai untuk tiap kelas
```

Hitungannya kebanyakan **perkalian dan penjumlahan**.

| Bagian | Berubah saat dilatih ulang? |
|---|---|
| Urutan langkah | Tidak. Rancangannya tetap, bernama MobileNetV3-Small |
| Angka di dalamnya | Sebagian. Inilah arti "model belajar" |

**Siapa yang menjalankan berkas ini?** Program bernama ONNX Runtime Web di dalam browser. Program ini membaca daftar langkah, lalu menghitungnya. Hitungan dijalankan di jalur terpisah supaya halaman kasir tidak macet.

### 1.3 `reference.json`: data acuan

**Data acuan** adalah kumpulan angka ciri dari foto latihan yang barangnya sudah diketahui.

```
satu foto latihan → model → 1.024 angka ciri → masuk reference.json
```

Bentuknya (contoh buatan):

```
vectors: [ [0.07, -0.01, 0.04, ... sampai 1.024 angka],    ← foto latihan ke-1
           [0.01,  0.02, 0.05, ... sampai 1.024 angka],    ← foto latihan ke-2
           ... ]
labels:  [ "kode barang A",                                ← milik foto ke-1
           "kode barang B",                                ← milik foto ke-2
           ... ]
```

| Bagian | Fungsi |
|---|---|
| `model_version` | Versi model yang membuat angka ini |
| `classes` | Daftar kelas |
| `vectors` | Daftar angka ciri. Satu baris = satu foto |
| `labels` | Memberi tahu tiap baris itu milik kelas apa |

- Saat pelatihan, paling banyak **50 foto per kelas** yang dimasukkan.
- Koreksi kasir yang disetujui pemilik bisa menambah, sampai **60 per kelas**.

### 1.4 `classes.json`: daftar kelas

**Kelas** adalah satu pilihan jawaban. Isinya semua kode barang yang dikenal model, ditambah `BUKAN_PRODUK`.

```
[ "kode barang A", "kode barang B", ..., "BUKAN_PRODUK" ]
```

**Urutannya penting.** Model hanya mengeluarkan deretan nilai tanpa nama. Nilai ke-1 milik kelas urutan ke-1, nilai ke-2 milik kelas urutan ke-2, dan seterusnya. `BUKAN_PRODUK` selalu terakhir.

**Kenapa ada `BUKAN_PRODUK`?** Supaya model punya jawaban saat yang terlihat hanya meja kosong, tangan, atau benda lain.

### 1.5 `model_meta.json`: batas dan keterangan

Berkas ini berisi keterangan model dan batas-batas untuk mengambil keputusan.

#### Kelompok A: identitas model

| Isi | Artinya | Dipakai untuk |
|---|---|---|
| `name` | Nama model | Keterangan saja |
| `architecture` | Nama rancangan model | Keterangan saja |
| `version` | Versi model | Mencocokkan dengan `reference.json`, dan memastikan browser memakai berkas terbaru |
| `reference_rev` | Berapa kali data acuan ditambah dari koreksi kasir. Baru muncul setelah ada koreksi yang disetujui | Memberi tahu browser bahwa `reference.json` berubah dan harus diunduh lagi |

#### Kelompok B: bentuk gambar yang masuk

| Isi | Artinya | Nilai tetap |
|---|---|---|
| `input_width` | Lebar gambar | 224 |
| `input_height` | Tinggi gambar | 224 |
| `crop_ratio` | Besar kotak potongan dibanding sisi terpendek | 0,7 (70%) |
| `mean` | Rata-rata warna merah, hijau, biru | 0,485 · 0,456 · 0,406 |
| `std` | Seberapa jauh warna biasanya menyebar dari rata-rata | 0,229 · 0,224 · 0,225 |

`mean` dan `std` dipakai untuk menyesuaikan angka warna. Cara hitungnya ada di [Tahap 5](#tahap-5-gambar-ditulis-menjadi-angka).

> **Catatan:** isi kelompok B, `name`, dan `architecture` **tidak dibaca** kode kasir. Nilai kelompok B ditulis langsung di kode dengan angka yang sama. Jadi di berkas ini fungsinya sebagai catatan.

#### Kelompok C: batas keputusan

| Isi | Artinya | Dipakai di |
|---|---|---|
| `temperature` | Pembagi nilai kelas sebelum diubah menjadi skor. Makin besar, skor makin merata | Tahap 7 |
| `confidence_threshold` | Skor minimal juara 1 | Tahap 8, syarat 2 |
| `margin_min` | Selisih minimal juara 1 dan juara 2 | Tahap 8, syarat 3 |
| `knn_k` | Berapa data acuan paling mirip yang diambil. Selalu 3 | Tahap 7 |
| `knn_sim_min` | Kemiripan minimal | Tahap 8, syarat 4 |
| `stable_frames` | Berapa gambar harus lolos berturut-turut | Tahap 9 |
| `empty_frames` | Berapa gambar kosong berturut-turut supaya dianggap tidak ada barang. Selalu 3 | Tahap 9 dan 11 |

Lima batas berikut **dihitung ulang setiap pelatihan**. Nilainya dicari dalam rentang ini:

| Isi | Rentang yang dicoba |
|---|---|
| `temperature` | 0,30 sampai 5,00 |
| `confidence_threshold` | 50% sampai 95% |
| `margin_min` | 5% sampai 40% |
| `knn_sim_min` | 50% sampai 90% |
| `stable_frames` | 4 sampai 6 |

#### Kelompok D: lain-lain

| Isi | Artinya |
|---|---|
| `empty_class` | Nama kelas untuk "tidak ada barang", yaitu `BUKAN_PRODUK` |
| `kalibrasi_sah` | Apakah batas di kelompok C hasil hitungan yang sah. Model yang kalibrasinya tidak sah berstatus GAGAL dan tidak bisa diaktifkan di halaman Model PV. Kalau model seperti itu tetap terpasang di `public/models/`, kasir melihat peringatan "Hasil Pindai Visual mungkin belum tepat. Selalu periksa kartu sebelum menekan Setujui." |

### 1.6 Menyambungkan HP

Server membuat **sesi**, yaitu catatan sementara untuk satu sambungan HP dan laptop. Isinya:

| Isi sesi | Fungsi |
|---|---|
| Pemilik | Akun yang menekan Pindai Visual |
| Nomor urut | Mulai dari 0, naik 1 tiap gambar masuk |
| Gambar terakhir | Awalnya kosong |
| Waktu gambar | Kapan gambar terakhir masuk |

Sesi dikenali lewat **kode rahasia** 64 huruf dan angka. Kode ini ada di dalam QR.

HP harus login dengan akun yang sama. Jadi orang lain yang mendapat tautannya tetap ditolak.

---

## Tahap 2: HP menyiapkan gambar

**Masuk:** gambar dari kamera belakang HP.
**Keluar:** gambar kecil 224×224 titik yang dikirim ke server.

```
gambar kamera → potong kotak tengah → kecilkan 224×224 → simpan sebagai JPEG → kirim
```

| Langkah | Penjelasan | Kenapa |
|---|---|---|
| Potong | Ambil kotak di tengah, 70% dari sisi terpendek | Latar di luar kotak tidak ikut, barang tampak lebih besar |
| Kecilkan | Menjadi 224×224 titik | Model hanya menerima ukuran itu |
| JPEG kualitas 90% | Gambar dimampatkan | Ukuran kecil, cepat dikirim |
| Kirim | Paling banyak 5 gambar per detik | Server tidak kewalahan |

Kotak di layar HP **sama persis** dengan bagian yang dipotong.

```mermaid
flowchart TD
    A["Ambil satu gambar dari kamera"] --> B["Potong dan kecilkan 224 × 224"]
    B --> C["Kirim ke server"]
    C --> D{"Jawaban server?"}
    D -- "Diterima" --> E["Tunggu sampai jatah waktunya<br/>maksimal 5 gambar per detik"]
    E --> A
    D -- "Sesi habis atau ditutup" --> F["Berhenti, kamera dimatikan"]
    D -- "Gagal" --> G["Tunggu 1 detik"]
    G --> A
```

Gambar berikutnya baru dikirim **setelah** gambar sebelumnya dijawab server.

Kalau gagal 3 kali berturut-turut, HP menampilkan "Koneksi ke laptop terputus. Mencoba lagi...".

Kalau halaman HP ditutup atau pindah aplikasi, kamera langsung dimatikan. Kasir mengetuk Mulai kirim lagi untuk melanjutkan.

---

## Tahap 3: Server menyimpan sebentar

**Masuk:** gambar dari HP.
**Keluar:** satu gambar terakhir yang siap diambil laptop.

### 3.1 Kenapa harus lewat server?

HP dan browser laptop tidak saling mengirim langsung. Keduanya hanya terhubung ke server. Jadi alurnya:

```
HP  →  menaruh gambar di server
Laptop  →  mengambil gambar dari server
```

### 3.2 Saat HP mengirim gambar

Server tidak langsung percaya. Server memeriksa dulu satu per satu.

```mermaid
flowchart TD
    A["Gambar datang dari HP"] --> B{"Sudah login, sesi masih ada,<br/>dan milik akun ini?"}
    B -- "Tidak" --> X["Ditolak"]
    B -- "Ya" --> C{"Ukuran berkas<br/>paling besar 100 KB?"}
    C -- "Tidak" --> X
    C -- "Ya" --> D{"Benar-benar JPEG?"}
    D -- "Tidak" --> X
    D -- "Ya" --> E{"Tepat 224 × 224 titik?"}
    E -- "Tidak" --> X
    E -- "Ya" --> F["Nomor urut ditambah 1"]
    F --> G["Gambar lama ditimpa gambar baru"]
    G --> H["Waktu masuk dicatat"]
    H --> I["Umur sesi diperpanjang 10 menit"]
```

| Pemeriksaan | Kenapa perlu |
|---|---|
| Login, sesi, dan pemilik | Orang lain tidak bisa menaruh gambar |
| Ukuran berkas | Server tidak dibebani berkas besar |
| Benar-benar JPEG | Tiga tanda di awal berkas diperiksa, bukan hanya nama berkasnya |
| Tepat 224×224 | Sesuai dengan yang diterima model |

Kalau selama 10 menit tidak ada gambar yang masuk, sesi habis dengan sendirinya.

### 3.3 Apa yang disimpan

Hanya **satu gambar**, yaitu yang paling baru. Perhatikan perubahannya (contoh buatan):

| Kejadian | Nomor urut | Gambar yang tersimpan |
|---|---|---|
| Sesi baru dibuat | 0 | Kosong |
| Gambar pertama masuk | 1 | Gambar pertama |
| Gambar kedua masuk | 2 | Gambar kedua (gambar pertama hilang) |
| Gambar ketiga masuk | 3 | Gambar ketiga (gambar kedua hilang) |

**Kenapa hanya satu?** Laptop hanya butuh keadaan terbaru. Gambar lama sudah tidak berguna.

**Kenapa perlu nomor urut?** Supaya laptop tahu mana gambar yang sudah diambil dan mana yang belum.

### 3.4 Di mana disimpan

Di tempat penyimpanan sementara Laravel yang bernama **cache**. Jenisnya diatur lewat `CACHE_STORE` di `.env`. Kalau `CACHE_STORE=file`, cache berbentuk berkas di folder `storage/framework/cache/data`. Kalau `CACHE_STORE=database`, cache disimpan di tabel `cache`.

- Gambar ditulis sebagai teks, karena dikirim ke laptop dalam bentuk teks (JSON).
- Sesi dan gambarnya dihapus saat Pindai Visual ditutup, atau saat halaman kasir ditutup, dimuat ulang, atau ditinggalkan.
- Kalau Pindai Visual tidak sempat ditutup dengan benar, datanya bisa tertinggal sampai cache dibersihkan.

### 3.5 Saat laptop mengambil gambar

```mermaid
flowchart TD
    A["Laptop bertanya:<br/>ada gambar setelah nomor sekian?"] --> B{"Sesi masih ada dan<br/>milik akun ini?"}
    B -- "Tidak" --> X["Ditolak, sesi dianggap habis"]
    B -- "Ya" --> C{"Nomor gambar di server<br/>lebih besar?"}
    C -- "Tidak" --> N["Jawaban: belum ada"]
    C -- "Ya" --> D{"Umur gambar paling lama<br/>10 detik?"}
    D -- "Tidak" --> N
    D -- "Ya" --> E["Kirim gambar dan nomornya"]
```

**Kenapa dibatasi 10 detik?** Kalau HP terputus, gambar lama tidak boleh dianggap sebagai keadaan sekarang.

**Yang perlu diingat:** di tahap ini server tidak mengenali barang. Server hanya memeriksa, menyimpan, dan memberikan.

---

## Tahap 4: Laptop mengambil gambar

**Masuk:** gambar terakhir di server.
**Keluar:** gambar siap diproses di browser laptop.

```
tiap 0,15 detik:
   "ada gambar setelah nomor 20?"
      ├── ada   → ambil, ingat nomornya, proses
      └── belum → tanya lagi nanti
```

- Laptop tidak mengambil gambar yang sama dua kali, karena mengingat nomor terakhir.
- Selama kartu atau panel Tolak tampil, gambar tetap diambil tetapi **tidak diproses**.
- Kalau tab kasir tidak tampil di layar, pengambilan gambar dijeda.
- Kalau lebih dari 10 detik tidak ada gambar baru, laptop menganggap kamera HP terputus. Pesannya berubah menjadi "Menunggu kamera HP…" dan QR ditampilkan lagi. Sesinya masih sama, jadi HP cukup mengetuk Mulai kirim lagi atau membuka tautan yang sama.
- Kalau kasir pindah ke halaman lain di aplikasi (misalnya Barang atau Laporan), sesi ditutup. Saat kembali ke halaman kasir, Pindai Visual harus dibuka lagi dan HP disambungkan ulang lewat QR yang baru.

---

## Tahap 5: Gambar ditulis menjadi angka

**Masuk:** gambar 224×224 titik.
**Keluar:** 150.528 angka masukan.

### 5.1 Dari mana 150.528

Tiap titik punya 3 angka warna: merah, hijau, biru. Masing-masing antara 0 sampai 255.

```
224 × 224 titik = 50.176 titik
50.176 titik × 3 warna = 150.528 angka
```

**Kenapa harus diubah?** Model tidak bisa membaca berkas gambar. Model hanya bisa menghitung angka.

### 5.2 Angka warna disesuaikan

Angka 0 sampai 255 tidak langsung dimasukkan. Ada dua langkah:

```
langkah 1: angka warna ÷ 255            → menjadi 0 sampai 1
langkah 2: (hasilnya − mean) ÷ std      → angka di sekitar 0
```

`mean` dan `std` punya tiga nilai, satu untuk tiap warna:

| Warna | `mean` | `std` |
|---|---|---|
| Merah | 0,485 | 0,229 |
| Hijau | 0,456 | 0,224 |
| Biru | 0,406 | 0,225 |

Contoh satu titik berwarna oranye **(contoh buatan)**:

| Warna | Angka awal | ÷ 255 | − `mean` | ÷ `std` |
|---|---|---|---|---|
| Merah | 255 | 1,00 | 0,515 | **2,25** |
| Hijau | 128 | 0,50 | 0,046 | **0,21** |
| Biru | 0 | 0,00 | -0,406 | **-1,80** |

**Cara membacanya:** angka positif berarti warna itu lebih terang dari rata-rata. Angka negatif berarti lebih gelap.

**Dari mana nilai `mean` dan `std`?** Dari ImageNet, yaitu kumpulan foto besar yang dipakai untuk melatih awal MobileNetV3-Small.

**Kenapa perlu disesuaikan?** Saat dilatih, model menerima angka yang sudah disesuaikan seperti ini. Saat scan harus sama. Kalau berbeda, tebakan model menjadi kacau.

### 5.3 Susunannya

Angka disusun per warna, bukan per titik:

```
[ 50.176 angka merah ][ 50.176 angka hijau ][ 50.176 angka biru ]
```

**Yang perlu diingat:** sampai sini angka baru menyatakan **warna tiap titik**. Belum ada informasi barangnya apa.

---

## Tahap 6: Model menghitung

**Masuk:** 150.528 angka masukan.
**Keluar:** 1.024 angka ciri **dan** satu nilai untuk tiap kelas.

```mermaid
flowchart TD
    A["150.528 angka masukan<br/>warna tiap titik"] --> B["Banyak langkah hitungan<br/>mencari garis, warna, bentuk, pola"]
    B --> C["576 angka"]
    C --> D["1.024 angka ciri"]
    D --> E["Satu nilai untuk tiap kelas"]
    D --> P2["Dipakai pemeriksaan 2"]
    E --> P1["Dipakai pemeriksaan 1"]
```

- Semua ini terjadi dalam **satu kali jalan**.
- **1.024 angka ciri** adalah ringkasan isi gambar. Dua gambar barang yang sama menghasilkan angka ciri yang mirip.
- 150.528 angka masukan tidak dipakai lagi setelah tahap ini.

**Kenapa tidak langsung membandingkan warna dengan foto latihan?** Kalau barang digeser sedikit atau lampu berubah, hampir semua angka warna ikut berubah padahal barangnya sama. Angka ciri lebih tahan terhadap perubahan itu.

---

## Tahap 7: Dua pemeriksaan

**Masuk:** nilai tiap kelas dan 1.024 angka ciri.
**Keluar:** jawaban 1 dan jawaban 2.

### 7.1 Pemeriksaan 1: skor

**Skor** adalah seberapa yakin model pada satu kelas **dibanding kelas lain**, dalam persen.

Skor tidak keluar langsung dari model. Ada empat langkah untuk mendapatkannya.

```mermaid
flowchart LR
    A["1.024 angka ciri"] --> B["Langkah 1:<br/>nilai tiap kelas"]
    B --> C["Langkah 2:<br/>dibagi temperature"]
    C --> D["Langkah 3:<br/>dijadikan positif"]
    D --> E["Langkah 4:<br/>dijadikan persen"]
    E --> F["Skor tiap kelas"]
```

Kita hitung dengan contoh kecil: 3 kelas dan hanya 3 angka ciri. Semua angka di bawah ini **contoh buatan**. Aslinya ada 1.024 angka ciri dan kelasnya lebih banyak, tetapi cara hitungnya sama.

#### Langkah 1: dari mana nilai tiap kelas

Di dalam model, tiap kelas punya 1.024 angka sendiri yang disebut **bobot**, ditambah satu angka tambahan. Bobot terbentuk saat pelatihan.

```
nilai kelas = (angka ciri × bobot kelas, semuanya dijumlahkan) + angka tambahan
```

Misalnya angka ciri gambar kasir adalah `2, 0, 3`:

| Kelas | Bobot | Angka tambahan | Hitungan | Nilai kelas |
|---|---|---|---|---|
| Barang A | 1, -1, 0,5 | 0,5 | (2×1) + (0×-1) + (3×0,5) + 0,5 | **4** |
| Barang B | 0,5, 2, 0 | 1 | (2×0,5) + (0×2) + (3×0) + 1 | **2** |
| BUKAN_PRODUK | -1, 1, 1 | 0 | (2×-1) + (0×1) + (3×1) + 0 | **1** |

Makin cocok angka ciri dengan bobot sebuah kelas, makin besar nilainya. Nilai ini belum berupa persen dan bisa negatif.

#### Langkah 2: dibagi `temperature`

```
nilai kelas ÷ temperature
```

Misalnya `temperature` = 2:

| Kelas | Nilai | ÷ 2 |
|---|---|---|
| Barang A | 4 | 2 |
| Barang B | 2 | 1 |
| BUKAN_PRODUK | 1 | 0,5 |

**Kenapa dibagi?** Model sering terlalu yakin. `temperature` di atas 1 membuat skor lebih merata, sehingga lebih masuk akal. Bandingkan hasil akhirnya:

| Kelas | Skor bila `temperature` = 1 | Skor bila `temperature` = 2 |
|---|---|---|
| Barang A | 84,4% | 62,9% |
| Barang B | 11,4% | 23,1% |
| BUKAN_PRODUK | 4,2% | 14,0% |

Urutan juaranya tetap sama. Yang berubah hanya seberapa yakin.

#### Langkah 3: dijadikan positif

Setiap angka dijadikan pangkat dari 2,718 (angka tetap dalam matematika).

| Kelas | Dari langkah 2 | 2,718 pangkat angka itu |
|---|---|---|
| Barang A | 2 | 7,39 |
| Barang B | 1 | 2,72 |
| BUKAN_PRODUK | 0,5 | 1,65 |
| **Jumlah** | | **11,76** |

**Kenapa?** Supaya semua angka menjadi positif, termasuk yang tadinya negatif. Angka yang lebih besar juga menjadi jauh lebih menonjol.

#### Langkah 4: dijadikan persen

Tiap angka dibagi jumlah semuanya.

| Kelas | Hitungan | Skor |
|---|---|---|
| Barang A | 7,39 ÷ 11,76 | **62,9%** |
| Barang B | 2,72 ÷ 11,76 | 23,1% |
| BUKAN_PRODUK | 1,65 ÷ 11,76 | 14,0% |
| **Jumlah** | | **100%** |

Langkah 3 dan 4 punya nama: **softmax**.

#### Hasil pemeriksaan 1

```
juara 1 = Barang A (62,9%)        → inilah jawaban 1
juara 2 = Barang B (23,1%)
selisih = 62,9% − 23,1% = 39,8%
```

#### Yang sering disalahpahami tentang skor

| Salah paham | Yang benar |
|---|---|
| Skor 90% berarti 90% pasti benar | Skor hanya menyatakan keyakinan model dibanding kelas lain |
| Benda asing pasti mendapat skor rendah di semua kelas | **Jumlah skor selalu 100%**, jadi benda asing pun tetap dibagi ke kelas yang ada |

Karena itulah skor saja tidak cukup. Perlu pemeriksaan 2 dan 4 syarat.

### 7.2 Pemeriksaan 2: kemiripan

Pemeriksaan ini memakai 1.024 angka ciri dan `reference.json`.

```mermaid
flowchart TD
    A["1.024 angka ciri gambar kasir"] --> B["Skalanya disamakan"]
    B --> C["Dibandingkan dengan<br/>setiap baris data acuan"]
    C --> D["Ambil 3 yang paling mirip"]
    D --> E["Jumlahkan kemiripan per kelas"]
    E --> F["Kelas dengan jumlah terbesar<br/>menjadi jawaban 2"]
```

Semua angka di bawah ini **contoh buatan**, memakai 3 angka ciri saja.

#### Langkah 1: skala disamakan

Angka ciri dibagi dengan "panjangnya", yaitu akar dari jumlah kuadrat semua angka.

```
angka ciri      = 3, 4, 0
panjang         = akar dari (9 + 16 + 0) = 5
sesudah dibagi  = 0,6   0,8   0
```

**Kenapa?** Supaya yang dinilai adalah **polanya**, bukan besar kecil angkanya. Angka di `reference.json` sudah disamakan lebih dulu.

#### Langkah 2: dibandingkan

Angka dikalikan satu per satu, lalu dijumlahkan. Hasilnya disebut **kemiripan**.

| Data acuan | Milik | Hitungan | Kemiripan |
|---|---|---|---|
| 0,6 · 0,8 · 0 | Barang A | (0,6×0,6) + (0,8×0,8) + (0×0) | **1,00** |
| 0,8 · 0,6 · 0 | Barang A | (0,6×0,8) + (0,8×0,6) + (0×0) | **0,96** |
| 0 · 0,6 · 0,8 | Barang B | (0,6×0) + (0,8×0,6) + (0×0,8) | **0,48** |
| 0 · 0 · 1 | Barang B | (0,6×0) + (0,8×0) + (0×1) | **0,00** |

Kemiripan 1 berarti polanya persis sama. Makin kecil, makin berbeda.

#### Langkah 3: ambil 3 paling mirip, lalu jumlahkan

| Kelas | Yang masuk 3 besar | Jumlah |
|---|---|---|
| Barang A | 1,00 + 0,96 | **1,96** |
| Barang B | 0,48 | 0,48 |

```
jawaban 2            = Barang A (jumlah terbesar)
kemiripan tertinggi  = 1,00
```

Cara ini punya nama: **kNN** (mencari tetangga terdekat).

### 7.3 Kenapa perlu dua pemeriksaan

| | Pemeriksaan 1 | Pemeriksaan 2 |
|---|---|---|
| Bahannya | Nilai tiap kelas | 1.024 angka ciri |
| Dibandingkan dengan | Bobot di dalam model | Data acuan dari foto latihan |
| Hasilnya | Skor | Kemiripan |

Kalau kedua jawaban berbeda, hasilnya dianggap meragukan dan tidak dipakai.

---

## Tahap 8: Cek 4 syarat

**Masuk:** jawaban 1, jawaban 2, skor, selisih, kemiripan.
**Keluar:** gambar **lolos** atau **tidak lolos**.

```mermaid
flowchart TD
    A["Hasil dua pemeriksaan"] --> B{"Syarat 1:<br/>jawaban 1 bukan BUKAN_PRODUK?"}
    B -- "Tidak" --> X["Tidak lolos"]
    B -- "Ya" --> C{"Syarat 2:<br/>skor mencapai batas?"}
    C -- "Tidak" --> X
    C -- "Ya" --> D{"Syarat 3:<br/>selisih juara 1 dan 2<br/>mencapai batas?"}
    D -- "Tidak" --> X
    D -- "Ya" --> E{"Syarat 4:<br/>jawaban 2 sama dengan jawaban 1<br/>dan kemiripan mencapai batas?"}
    E -- "Tidak" --> X
    E -- "Ya" --> L["Lolos"]
```

| Syarat | Menjaga dari |
|---|---|
| 1. Jawaban 1 bukan `BUKAN_PRODUK` | Meja kosong atau tangan dianggap barang |
| 2. Skor mencapai batas | Model kurang yakin |
| 3. Selisih mencapai batas | Model ragu antara dua barang yang mirip |
| 4. Kedua jawaban sama dan cukup mirip | Model yakin tetapi salah |

Satu syarat saja gagal, gambar itu tidak lolos.

Selain lolos atau tidak lolos, satu gambar juga bisa dinilai **kosong**: jawaban 1 adalah `BUKAN_PRODUK` dengan skor minimal 60%.

---

## Tahap 9: Harus lolos berturut-turut

**Masuk:** hasil tiap gambar: lolos, tidak lolos, atau kosong.
**Keluar:** kartu muncul, atau tetap mengamati.

**Kenapa tidak langsung muncul kartu?** Satu gambar bisa kebetulan salah, misalnya buram atau barang masih bergerak.

Ada dua hitungan yang disimpan laptop:

| Hitungan | Naik saat | Kembali ke 0 saat |
|---|---|---|
| **Hitungan lolos** | Gambar lolos dengan barang yang sama | Gambar tidak lolos atau kosong |
| **Hitungan kosong** | Gambar kosong | Gambar tidak kosong |

Jumlah yang dibutuhkan:
- Kartu muncul bila hitungan lolos mencapai `stable_frames` (4 sampai 6, ditentukan saat pelatihan).
- Dianggap tidak ada barang bila hitungan kosong mencapai 3.

```mermaid
flowchart TD
    S["SIAP<br/>belum ada barang"] --> A{"Gambar kosong?"}
    A -- "Ya" --> S
    A -- "Tidak" --> M["MENGAMATI<br/>hitungan lolos = 0<br/>hitungan kosong = 0"]
    M --> B["Gambar berikutnya masuk"]
    B --> C{"Gambar kosong?"}
    C -- "Ya" --> D["Hitungan kosong + 1<br/>hitungan lolos = 0"]
    D --> E{"Hitungan kosong<br/>sudah 3?"}
    E -- "Ya" --> S
    E -- "Belum" --> B
    C -- "Tidak" --> F["Hitungan kosong = 0"]
    F --> G{"Lolos 4 syarat?"}
    G -- "Tidak" --> H["Hitungan lolos = 0"]
    H --> B
    G -- "Ya" --> I{"Barang sama dengan<br/>gambar lolos sebelumnya?"}
    I -- "Ya" --> J["Hitungan lolos + 1"]
    I -- "Tidak" --> K["Hitungan lolos = 1"]
    J --> L{"Hitungan lolos sudah<br/>mencapai stable_frames?"}
    K --> L
    L -- "Belum" --> B
    L -- "Ya" --> N["KARTU muncul"]
```

Contoh urutan bila `stable_frames` = 4 **(contoh buatan)**:

| Gambar ke | Hasil | Hitungan lolos | Keterangan |
|---|---|---|---|
| 1 | Tidak kosong | 0 | Status berubah dari SIAP ke MENGAMATI. Gambar ini belum dihitung |
| 2 | Lolos, Barang A | 1 | |
| 3 | Lolos, Barang A | 2 | |
| 4 | Tidak lolos (buram) | 0 | Hitungan kembali ke 0 |
| 5 | Lolos, Barang A | 1 | |
| 6 | Lolos, Barang B | 1 | Barangnya beda, mulai dari 1 lagi |
| 7 | Lolos, Barang A | 1 | Beda lagi, mulai dari 1 lagi |
| 8 | Lolos, Barang A | 2 | |
| 9 | Lolos, Barang A | 3 | |
| 10 | Lolos, Barang A | 4 | **Kartu Barang A muncul** |

---

## Tahap 10: Kartu muncul

**Masuk:** kode barang.
**Keluar:** kartu berisi foto, nama, dan harga.

```mermaid
flowchart TD
    A["Kode barang dari Tahap 9"] --> B["Laptop meminta data ke server"]
    B --> C{"Barang ada dan<br/>Pindai Visual-nya aktif?"}
    C -- "Tidak" --> X["Hasil diabaikan,<br/>tunggu barang diangkat"]
    C -- "Ya" --> D{"Stok masih ada dan<br/>harga sudah diisi?"}
    D -- "Tidak" --> E["Kartu tampil,<br/>tombol Setujui dimatikan"]
    D -- "Ya" --> F["Kartu tampil,<br/>tombol Setujui menyala"]
```

- Kalau hasilnya diabaikan, laptop menampilkan "Barang ini belum bisa dikenali Pindai Visual. Pakai pencarian atau barcode."
- Model hanya menghasilkan **kode barang**. Model tidak tahu nama, harga, atau stok.
- Nama, harga, dan stok diambil dari database, jadi selalu yang terbaru.
- Foto di kartu adalah gambar terakhir yang diproses, yaitu gambar yang memunculkan kartu.
- Selama kartu tampil, gambar baru tidak diproses dan pratinjau berhenti. Kartu tidak hilang sendiri.

---

## Tahap 11: Kasir memilih

### 11.1 Setujui

**Masuk:** kode barang di kartu.
**Keluar:** barang masuk keranjang.

```mermaid
flowchart TD
    A["Kasir menekan Setujui"] --> B["Kedua tombol dimatikan sementara"]
    B --> C["Server memeriksa:<br/>barang umum, harga ada, stok cukup"]
    C --> D{"Semua benar?"}
    D -- "Tidak" --> E["Pesan tampil di kartu,<br/>kartu tetap terbuka"]
    D -- "Ya" --> F["Keranjang ditambah 1 barang"]
    F --> G["Kartu tertutup"]
    G --> H["MENUNGGU_KOSONG:<br/>tunggu barang diangkat"]
    H --> I{"3 gambar kosong<br/>berturut-turut?"}
    I -- "Belum" --> H
    I -- "Ya" --> J["SIAP scan lagi"]
```

| Pertanyaan | Jawaban |
|---|---|
| Kenapa tombol dimatikan sementara? | Supaya ketukan ganda tidak menambah dua barang |
| Apakah stok langsung berkurang? | **Tidak.** Stok berkurang saat pembayaran disimpan |
| Di mana keranjang disimpan? | Di sesi login kasir, di server |
| Kenapa menunggu barang diangkat? | Supaya barang yang sama tidak terbaca dua kali |
| Bagaimana menjual dua barang yang sama? | Angkat, lalu letakkan lagi. Jumlah di keranjang bertambah. Jumlah juga bisa diubah langsung di keranjang |

> Kalau barang lain langsung diletakkan tanpa ada jeda kosong, barang itu belum dibaca. Laptop masih menunggu 3 gambar kosong.

### 11.2 Tolak

**Masuk:** kartu yang salah.
**Keluar:** kartu barang yang benar, dan catatan koreksi untuk pemilik.

```mermaid
flowchart TD
    A["Kasir menekan Tolak"] --> B["Panel: Produk yang benar apa?"]
    B --> C{"Pilihan kasir?"}
    C -- "Pilih salah satu<br/>dari 3 kemungkinan" --> D{"Barang itu aktif<br/>di Pindai Visual?"}
    C -- "Cari nama barang" --> D
    C -- "Lewati, scan ulang" --> E["Koreksi disimpan<br/>tanpa barang yang benar"]
    D -- "Tidak" --> F["Pesan: tambahkan lewat<br/>pencarian atau barcode"]
    F --> B
    D -- "Ya" --> G["Koreksi disimpan<br/>dengan barang yang benar"]
    G --> H["Kartu barang yang benar tampil"]
    H --> I["Kasir menekan Setujui"]
    E --> J["MENUNGGU_KOSONG"]
```

**Dari mana 3 kemungkinan itu?** Dari skor di Tahap 7: kelas dengan skor tertinggi berikutnya, tanpa barang yang ditolak dan tanpa `BUKAN_PRODUK`.

**Apa yang disimpan sebagai koreksi?**

| Yang disimpan | Gunanya |
|---|---|
| Gambar 224×224 | Bisa menjadi foto latihan |
| Tebakan model, skor, dan selisih | Pemilik melihat seberapa salah modelnya |
| 1.024 angka ciri | Bisa ditambahkan ke data acuan |
| Versi model | Memastikan angka ciri cocok dengan modelnya |
| Barang yang benar (bila dipilih) | Label koreksi |

Kalau koreksi gagal disimpan, scan tetap berjalan.

**Apa yang terjadi sesudahnya?** Pemilik meninjau di halaman Review PV. Kalau disetujui:

| Yang berubah | Kapan |
|---|---|
| Gambar masuk foto latihan (paling banyak 30 koreksi per kelas) | Langsung |
| 1.024 angka ciri ditambahkan ke data acuan | Langsung, bila versi model masih sama dan kelas itu belum 60 baris |
| Model | Setelah dilatih ulang dan diaktifkan |

Jadi **model tidak belajar sendiri** saat kasir bekerja.

---

## Lima status VR

Semua tahap tadi diatur oleh lima status:

| Status | Artinya | Teks di layar | Gambar diproses? |
|---|---|---|---|
| `SIAP` | Belum ada barang | Tidak ada produk | Ya |
| `MENGAMATI` | Ada sesuatu, belum yakin | Mengamati… | Ya |
| `KARTU` | Kartu tampil | Produk dikenali | Tidak |
| `PANEL_LABEL` | Panel Tolak tampil | Produk dikenali | Tidak |
| `MENUNGGU_KOSONG` | Menunggu barang diangkat | Angkat produk dari kotak | Ya, hanya untuk mencari gambar kosong |

```mermaid
flowchart TD
    S["SIAP"] -- "gambar tidak kosong" --> M["MENGAMATI"]
    M -- "3 gambar kosong" --> S
    M -- "lolos berturut-turut" --> K["KARTU"]
    K -- "Setujui berhasil" --> W["MENUNGGU_KOSONG"]
    K -- "Tolak" --> P["PANEL_LABEL"]
    P -- "pilih barang yang benar" --> K
    P -- "Lewati" --> W
    W -- "3 gambar kosong" --> S
```

---

## Urutan lengkap

1. Kasir menekan Pindai Visual. Laptop mengunduh 4 berkas dan menyalakan model.
2. Server membuat sesi. QR muncul, HP menyambung dengan akun yang sama.
3. HP memotong dan mengecilkan gambar menjadi 224×224.
4. HP mengirim gambar. Server memeriksa dan menyimpan yang terakhir.
5. Laptop mengambil gambar dari server.
6. Gambar ditulis menjadi 150.528 angka, lalu disesuaikan dengan `mean` dan `std`.
7. Model mengubahnya menjadi 1.024 angka ciri, lalu satu nilai tiap kelas.
8. Nilai tiap kelas diubah menjadi skor. Yang tertinggi menjadi jawaban 1.
9. Angka ciri dibandingkan dengan data acuan. Hasilnya jawaban 2.
10. Kedua jawaban dicek dengan 4 syarat.
11. Lolos berturut-turut sampai cukup, lalu kartu muncul.
12. Laptop meminta nama, harga, dan stok ke server.
13. Kasir menekan Setujui. Barang masuk keranjang.
14. Barang diangkat, 3 gambar kosong berturut-turut, proses kembali ke nomor 3.

---

## Kalau kartu tidak muncul

| Yang terlihat di layar | Artinya |
|---|---|
| Menunggu kamera HP… | Belum ada gambar, atau lebih dari 10 detik tidak ada gambar baru. QR ditampilkan lagi |
| Kamera HP belum bisa tersambung dari alamat ini… | Aplikasi di laptop dibuka lewat `localhost` atau `127.0.0.1`. Buka lewat `https://<IP-LAN>:8443`, atau pakai sambungan USB |
| Tidak ada produk | Gambar dinilai kosong |
| Mengamati… terus-menerus | Gambar belum lolos 4 syarat secara berturut-turut. Misalnya cahaya kurang, kemasan tidak utuh, atau barang tidak dikenal model |
| Angkat produk dari kotak | Belum ada 3 gambar kosong berturut-turut |
| Barang ini belum bisa dikenali Pindai Visual. Pakai pencarian atau barcode. | Barang tidak ada, atau Pindai Visual-nya dimatikan |
| Tab kasir harus tampil di depan. | Tab sedang tersembunyi, proses dijeda |
| Sesi kamera HP berakhir. Buka Pindai Visual lagi untuk menyambungkan ulang. | Sesi habis (10 menit tanpa gambar) atau sudah ditutup |
| Model PV belum tersedia. | Berkas model belum ada di `public/models/` |
| Data Pindai Visual tidak lengkap. Minta pemilik mengaktifkan ulang model di halaman Model PV. | Versi `model_meta.json` dan `reference.json` berbeda, atau daftar kelasnya salah |
| Hasil Pindai Visual mungkin belum tepat. Selalu periksa kartu sebelum menekan Setujui. | Model yang terpasang belum terkalibrasi (`kalibrasi_sah` bernilai false) |

Pencarian manual dan barcode selalu bisa dipakai sebagai gantinya.

---

## Angka tetap dan angka berubah

| Tetap (dari kode) | Berubah |
|---|---|
| Ukuran gambar 224×224 | Jumlah kelas, mengikuti barang yang dilatih |
| 150.528 angka masukan | Jumlah baris data acuan, mengikuti foto latihan dan koreksi |
| 1.024 angka ciri | Sebagian angka di dalam model, berubah tiap pelatihan |
| Potongan 70%, `mean`, `std` | `temperature` |
| Paling banyak 5 gambar per detik | Batas skor |
| Tanya server tiap 0,15 detik | Batas selisih |
| Umur gambar 10 detik, sesi 10 menit | Batas kemiripan |
| 3 data acuan paling mirip | `stable_frames` (4 sampai 6) |
| 3 gambar kosong, skor kosong minimal 60% | Nama, harga, dan stok barang |

---

## Cek pemahaman

Coba jawab tanpa melihat ke atas.

1. Siapa yang mengenali barang: HP, server, atau laptop?
2. Dari mana datangnya angka 150.528?
3. Apa beda angka di dalam model dan angka di `reference.json`?
4. Apakah foto latihan ikut diunduh browser kasir?
5. Untuk apa `mean` dan `std`?
6. Kenapa benda asing tetap bisa mendapat skor tinggi?
7. Apa yang terjadi kalau jawaban 1 dan jawaban 2 berbeda?
8. Kalau butuh 4 gambar berturut-turut dan gambar ketiga gagal, hitungannya menjadi berapa?
9. Kapan stok di database berkurang?
10. Kasir menekan Tolak dan memilih barang yang benar. Apakah model langsung menjadi lebih pintar?

### Jawaban

1. Laptop, tepatnya browser kasir.
2. 224 × 224 titik × 3 warna.
3. Angka di dalam model dipakai untuk menghitung. Angka di `reference.json` dipakai untuk dibandingkan, dan tiap barisnya milik satu foto.
4. Tidak. Yang diunduh hanya angka cirinya.
5. Menyesuaikan angka warna supaya sama dengan bentuk saat model dilatih.
6. Karena jumlah skor semua kelas selalu 100%, jadi benda asing pun tetap dibagi ke kelas yang ada.
7. Syarat 4 gagal, gambar itu tidak lolos.
8. Kembali ke 0.
9. Saat pembayaran disimpan.
10. Tidak. Model baru berubah setelah dilatih ulang dan diaktifkan. Yang bisa bertambah lebih dulu hanya data acuan, setelah pemilik menyetujui.

---

## Letak kode

| Tahap | Berkas |
|---|---|
| 1. Persiapan | [vr.js](../resources/js/vr.js), [visual-recognition.js](../resources/js/scanner/visual-recognition.js) (`muatModel`) |
| 2. HP | [vr-hp.js](../resources/js/vr-hp.js), [camera.js](../resources/js/scanner/camera.js), [image-preprocess.js](../resources/js/scanner/image-preprocess.js) (`ambilFotoJpeg`) |
| 3. Server | [VrScannerController.php](../app/Http/Controllers/VrScannerController.php) (`mulai`, `kirim`, `ambil`, `tutup`) |
| 4. Laptop mengambil gambar | [visual-recognition.js](../resources/js/scanner/visual-recognition.js) (`PemindaiVr`) |
| 5. Gambar menjadi angka | [image-preprocess.js](../resources/js/scanner/image-preprocess.js) (`pikselKeTensor`) |
| 6. Model menghitung | [vr-worker.js](../resources/js/scanner/vr-worker.js) |
| 7. Dua pemeriksaan | [vr-decision.js](../resources/js/scanner/vr-decision.js) (`softmax`, `l2norm`, `Reference`) |
| 8. Empat syarat | [vr-decision.js](../resources/js/scanner/vr-decision.js) (`decide`) |
| 9. Lolos berturut-turut dan status | [vr-state.js](../resources/js/scanner/vr-state.js) (`step`) |
| 10. Kartu | [vr.js](../resources/js/vr.js) (`tampilkanKartu`), [VrScannerController.php](../app/Http/Controllers/VrScannerController.php) (`kartu`) |
| 11. Setujui | [TransaksiController.php](../app/Http/Controllers/TransaksiController.php) (`addToCart`), [PenjualanService.php](../app/Services/PenjualanService.php) (`checkout`) |
| 11. Tolak | [vr.js](../resources/js/vr.js) (`bukaPanelLabel`), [VrFeedbackController.php](../app/Http/Controllers/VrFeedbackController.php), [VrFeedbackService.php](../app/Services/VrFeedbackService.php) |
