# POS Sidoarum Mart

Aplikasi kasir (*point of sale*) berbasis web untuk Toko Sembako Sidoarum. Aplikasi ini mencatat penjualan barang umum dan transaksi Deposit-Refund System (DRS) untuk barang berkemasan isi ulang seperti galon air dan tabung gas. Kasir bisa menambahkan barang ke keranjang lewat pencarian, scan barcode, atau Pindai Visual (pengenalan barang dari kamera HP).

## Fitur

- **Point of Sale:** cari barang, scan barcode, atau Pindai Visual, lalu simpan pembayaran dan cetak struk.
- **Transaksi DRS:** deposit, tukar kemasan, dan refund. Stok segel, stok kosong, dan stok kemasan dihitung otomatis.
- **Produk dan kategori:** data barang umum dan barang DRS, harga, stok, dan barcode.
- **Restock:** pencatatan barang masuk, termasuk lewat scan barcode.
- **Pelanggan dan pengguna:** data pelanggan DRS dan akun dengan peran PEMILIK atau KASIR.
- **Dashboard dan laporan:** Laporan Penjualan, Analisis Barang, dan Laporan DRS per periode.
- **Pindai Visual (PV):** model MobileNetV3-Small dijalankan di browser laptop dengan ONNX Runtime Web. Pemilik bisa mengambil foto training, meninjau koreksi kasir, dan melatih ulang model dari halaman Foto Training PV, Review PV, dan Model PV.

Peran **PEMILIK** bisa membuka semua halaman. Peran **KASIR** memakai Dashboard, Point of Sale, Transaksi DRS, Restock, dan Pelanggan, serta bisa melihat daftar produk.

## Teknologi

| Bagian | Teknologi |
|---|---|
| Server | PHP 8.2, Laravel 12 |
| Database | MySQL (diuji dengan MySQL dari XAMPP) |
| Tampilan | Blade, Vite 6, Tailwind CSS 4 |
| Scan barcode | `@zxing/browser` |
| Pindai Visual di browser | `onnxruntime-web` |
| Pelatihan model | Python, PyTorch, ONNX (folder `ml/`) |

## Kebutuhan

- PHP 8.2 atau lebih baru dan Composer
- Node.js dan npm
- MySQL
- Untuk kamera HP lewat Wi-Fi: [mkcert](https://github.com/FiloSottile/mkcert)
- Untuk kamera HP lewat kabel USB: `adb` dari Android SDK Platform-Tools
- Untuk melatih ulang model (opsional): Python 3

## Instalasi

1. Pasang dependensi PHP dan JavaScript:

   ```bash
   composer install
   npm install
   ```

2. Salin berkas pengaturan dan buat kunci aplikasi:

   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

   Di Windows (Command Prompt), pakai `copy .env.example .env`.

3. Buka `.env`, lalu ubah bagian database dan penyimpanan sementara seperti di bawah. Hapus tanda `#` di depan baris `DB_`.

   ```env
   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=pos_sidoarum
   DB_USERNAME=root
   DB_PASSWORD=

   SESSION_DRIVER=file
   CACHE_STORE=file
   ```

4. Buat database kosong bernama `pos_sidoarum` di MySQL, lalu isi tabel dan data contoh:

   ```bash
   php artisan migrate --seed
   ```

5. Bangun aset tampilan:

   ```bash
   npm run build -- --configLoader native
   ```

6. Jalankan server:

   ```bash
   php artisan serve --host=127.0.0.1 --port=8000
   ```

   Buka `http://127.0.0.1:8000`.

### Akun bawaan

| Username | Peran |
|---|---|
| `pemilik` | PEMILIK |
| `kasir` | KASIR |

Kata sandi bawaan keduanya adalah `password`. Untuk memakai kata sandi lain, isi `SEED_OWNER_PASSWORD` dan `SEED_CASHIER_PASSWORD` di `.env` sebelum menjalankan `php artisan migrate --seed`. Ganti kata sandi bawaan sebelum aplikasi dipakai di toko.

## Memakai kamera HP

Scan barcode dan Pindai Visual memakai kamera HP. Laptop tidak memakai kamera. HP harus login dengan akun yang sama dengan laptop.

### Lewat Wi-Fi (HTTPS)

Syarat: laptop dan HP di Wi-Fi yang sama, `mkcert` terpasang, dan port 8443 diizinkan di firewall.

```powershell
.\scripts\Start-LanBarcodeScanner.ps1
```

Skrip ini membuat sertifikat untuk IP laptop, membangun aset, menjalankan Laravel di port 8000, dan menjalankan proxy HTTPS di port 8443. Alamat untuk HP dan lokasi `rootCA.pem` ditampilkan di jendela skrip. Pasang `rootCA.pem` sebagai sertifikat CA di HP (cukup sekali).

Di laptop, buka `https://<IP-LAPTOP>:8443`, jangan `localhost`. Buka Point of Sale, tekan tombol scan barcode atau Pindai Visual, lalu pindai QR yang muncul dengan HP.

### Lewat kabel USB

Syarat: Debugging USB aktif di HP dan HP terdeteksi oleh `adb devices`.

```powershell
powershell -ExecutionPolicy Bypass -File scripts\Start-UsbScanner.ps1 -AdbPath <lokasi adb.exe>
```

Skrip ini menjalankan `adb reverse tcp:8000 tcp:8000`, membangun aset, lalu menjalankan Laravel di port 8000. Tambahkan `-SkipBuild` bila aset sudah dibangun. Di laptop, buka `http://127.0.0.1:8000`. Di HP, ketik tautan yang tampil di layar laptop.

## Pindai Visual

Model aktif ada di folder `public/models/` (`product_classifier.onnx`, `reference.json`, `classes.json`, dan `model_meta.json`). Model ini dilatih untuk lima barang dengan kode berikut:

| Kode | Barang |
|---|---|
| BRG006 | Indomie Mi Goreng |
| BRG013 | Snowman Boardmarker |
| BRG019 | Indomie Goreng Jumbo |
| BRG023 | Lem Kertas Stick |
| BRG024 | Baterai ABC AAA |

Data contoh dari seeder hanya berisi barang BRG001 sampai BRG005. Jadi di instalasi baru, Pindai Visual baru bisa menampilkan kartu barang setelah barang dengan kode di atas ada di database dan Pindai Visual-nya aktif. Cara lainnya, latih ulang model dengan foto barang sendiri.

Cara kerja Pindai Visual di kasir dijelaskan di [Docs/MODUL_VR_KASIR.md](Docs/MODUL_VR_KASIR.md).

### Melatih ulang model (opsional)

1. Buat virtualenv Python di `ml/.venv`, lalu pasang paket:

   ```powershell
   python -m venv ml\.venv
   ml\.venv\Scripts\python.exe -m pip install torch==2.15.0 torchvision==0.29.2 --index-url https://download.pytorch.org/whl/cpu
   ml\.venv\Scripts\python.exe -m pip install -r ml\requirements.txt
   ```

2. Isi `VR_PYTHON` di `.env` dengan lokasi `ml\.venv\Scripts\python.exe`. Pakai tanda kutip bila lokasinya mengandung spasi.
3. Login sebagai PEMILIK. Ambil foto barang lewat halaman **Foto Training PV**. Setiap barang butuh paling sedikit 60 foto dalam 4 sesi.
4. Buka halaman **Model PV**, tekan **Latih ulang**, lalu aktifkan model yang berstatus Kandidat. Model lama disimpan sebagai cadangan.

Proses latih ulang memakai CPU laptop dan berjalan beberapa menit. Cadangkan database sebelum melatih ulang.

## Menjalankan tes

Bangun aset dulu (langkah 5 instalasi), karena tes halaman membutuhkan hasil build. Tes PHP memakai SQLite di memori, jadi database MySQL tidak tersentuh.

```bash
php artisan test
npm run test:js
```

Tes Python untuk folder `ml/` (butuh virtualenv di atas):

```powershell
cd ml
.venv\Scripts\python.exe -m unittest discover -s tests
```

## Struktur folder

| Folder | Isi |
|---|---|
| `app/` | Controller, model, dan service Laravel |
| `resources/views/` | Halaman Blade |
| `resources/js/`, `resources/css/` | Skrip dan gaya tampilan, termasuk pemindai barcode dan Pindai Visual |
| `routes/` | Daftar rute |
| `database/` | Migrasi dan seeder |
| `ml/` | Skrip pelatihan, evaluasi, dan ekspor model Pindai Visual |
| `public/models/` | Model Pindai Visual yang aktif |
| `scripts/` | Skrip untuk menyambungkan kamera HP lewat Wi-Fi atau USB |
| `tests/` | Tes PHP (PHPUnit) dan JavaScript (Vitest) |
| `Docs/design/` | Logo, ikon, dan token warna |
