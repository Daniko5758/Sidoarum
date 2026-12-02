<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route(auth()->check() ? 'dashboard' : 'login');
});

Route::middleware('guest')->group(function () {
    Route::get('/login', [App\Http\Controllers\AuthController::class, 'create'])->name('login');
    Route::post('/login', [App\Http\Controllers\AuthController::class, 'store'])->name('login.store');
});

Route::middleware('auth')->group(function () {
    Route::get('/dashboard', [App\Http\Controllers\DashboardController::class, 'index'])->name('dashboard');

    Route::post('/logout', [App\Http\Controllers\AuthController::class, 'destroy'])->name('logout');

    // Barang: semua peran boleh melihat daftar; tambah, ubah (harga, stok), hapus, dan kelola kategori hanya PEMILIK (grup role:PEMILIK di bawah).
    Route::get('barang', [App\Http\Controllers\BarangController::class, 'index'])->name('barang.index');
    // Pelanggan: kasir boleh mencatat dan mengubah; hapus hanya PEMILIK.
    Route::resource('pelanggan', App\Http\Controllers\PelangganController::class)->except(['show', 'create', 'destroy']);
    Route::get('/transaksi', [App\Http\Controllers\TransaksiController::class, 'create'])->name('transaksi.create');
    Route::get('/transaksi/search', [App\Http\Controllers\TransaksiController::class, 'search'])->name('transaksi.search');
    Route::post('/transaksi/barcode-scanner/sessions', [App\Http\Controllers\TransaksiController::class, 'startBarcodeScanner'])->name('transaksi.barcode-scanner.start');
    Route::get('/transaksi/barcode-scanner/sessions/{token}/result', [App\Http\Controllers\TransaksiController::class, 'pollBarcodeScanner'])->whereAlphaNumeric('token')->name('transaksi.barcode-scanner.poll');
    Route::delete('/transaksi/barcode-scanner/sessions/{token}', [App\Http\Controllers\TransaksiController::class, 'closeBarcodeScanner'])->whereAlphaNumeric('token')->name('transaksi.barcode-scanner.close');
    Route::post('/transaksi/barcode-scanner/sessions/{token}/arm', [App\Http\Controllers\TransaksiController::class, 'armBarcodeScanner'])->whereAlphaNumeric('token')->name('transaksi.barcode-scanner.arm');
    Route::get('/transaksi/barcode-scanner/{token}/state', [App\Http\Controllers\TransaksiController::class, 'stateBarcodeScanner'])->whereAlphaNumeric('token')->name('transaksi.barcode-scanner.state');
    Route::get('/transaksi/barcode-scanner/{token}', [App\Http\Controllers\TransaksiController::class, 'barcodeScanner'])->whereAlphaNumeric('token')->name('transaksi.barcode-scanner.phone');
    Route::post('/transaksi/barcode-scanner/{token}', [App\Http\Controllers\TransaksiController::class, 'receiveBarcodeScannerResult'])->whereAlphaNumeric('token')->name('transaksi.barcode-scanner.receive');
    // Relay frame kamera HP untuk mode VR (spec VR 14.1-14.2). Tanpa throttle. Route sessions/... sebelum {token}.
    Route::post('/transaksi/vr-scanner/sessions', [App\Http\Controllers\VrScannerController::class, 'mulai'])->name('transaksi.vr-scanner.start');
    Route::get('/transaksi/vr-scanner/sessions/{token}/frame', [App\Http\Controllers\VrScannerController::class, 'ambil'])->whereAlphaNumeric('token')->name('transaksi.vr-scanner.poll');
    Route::delete('/transaksi/vr-scanner/sessions/{token}', [App\Http\Controllers\VrScannerController::class, 'tutup'])->whereAlphaNumeric('token')->name('transaksi.vr-scanner.close');
    Route::get('/transaksi/vr-scanner/{token}', [App\Http\Controllers\VrScannerController::class, 'halamanHp'])->whereAlphaNumeric('token')->name('transaksi.vr-scanner.phone');
    Route::post('/transaksi/vr-scanner/{token}/frame', [App\Http\Controllers\VrScannerController::class, 'kirim'])->whereAlphaNumeric('token')->name('transaksi.vr-scanner.send');
    Route::get('/vr/barang/{id}', [App\Http\Controllers\VrScannerController::class, 'kartu'])->where('id', '[A-Za-z0-9_-]+')->name('vr.barang.kartu');
    Route::post('/transaksi/cart', [App\Http\Controllers\TransaksiController::class, 'addToCart'])->name('transaksi.cart.add');
    Route::post('/transaksi/cart/barcode', [App\Http\Controllers\TransaksiController::class, 'addByBarcode'])->name('transaksi.cart.barcode');
    Route::patch('/transaksi/cart/{idBarang}', [App\Http\Controllers\TransaksiController::class, 'updateCart'])->name('transaksi.cart.update');
    Route::delete('/transaksi/cart/{idBarang}', [App\Http\Controllers\TransaksiController::class, 'removeFromCart'])->name('transaksi.cart.remove');
    Route::post('/transaksi/checkout', [App\Http\Controllers\TransaksiController::class, 'checkout'])->name('transaksi.checkout');
    Route::get('/transaksi/receipt/{idTransaksi}', [App\Http\Controllers\TransaksiController::class, 'receipt'])->name('transaksi.receipt');
    Route::get('/restock', [App\Http\Controllers\RestockController::class, 'create'])->name('restock.create');
    Route::get('/restock/barcode', [App\Http\Controllers\RestockController::class, 'findByBarcode'])->name('restock.barcode');
    Route::post('/restock', [App\Http\Controllers\RestockController::class, 'store'])->name('restock.store');
    Route::get('/drs', [App\Http\Controllers\DrsController::class, 'index'])->name('drs.index');
    Route::get('/drs/pelanggan/search', [App\Http\Controllers\DrsController::class, 'searchCustomers'])->name('drs.customer.search');
    Route::get('/drs/pelanggan/{pelanggan}/aset', [App\Http\Controllers\DrsController::class, 'customerAssets'])->name('drs.customer.assets');
    Route::post('/drs/deposit', [App\Http\Controllers\DrsController::class, 'deposit'])->name('drs.deposit');
    Route::post('/drs/tukar', [App\Http\Controllers\DrsController::class, 'tukar'])->name('drs.tukar');
    Route::post('/drs/refund/quote', [App\Http\Controllers\DrsController::class, 'quoteRefund'])->name('drs.refund.quote');
    Route::post('/drs/refund', [App\Http\Controllers\DrsController::class, 'refund'])->name('drs.refund');
    Route::get('/drs/receipt/{idTransaksi}', [App\Http\Controllers\DrsController::class, 'receipt'])->name('drs.receipt');
    // Laporan (penjualan, analisis, DRS) hanya PEMILIK: lihat grup role:PEMILIK di bawah. Jangan menaruh rute laporan di grup auth biasa.
    Route::get('/drs',[App\Http\Controllers\DrsController::class, 'index'])->name('drs.index');
    Route::post('/drs/deposit', [App\Http\Controllers\DrsController::class, 'deposit'])->name('drs.deposit');
    Route::post('/drs/tukar', [App\Http\Controllers\DrsController::class, 'tukar'])->name('drs.tukar');
    Route::post('/drs/refund', [App\Http\Controllers\DrsController::class, 'refund'])->name('drs.refund');
    Route::middleware('role:PEMILIK')->group(function () {
        Route::get('/laporan/penjualan', [App\Http\Controllers\LaporanController::class, 'penjualan'])->name('laporan.penjualan');
        Route::get('/laporan/penjualan/analisis', [App\Http\Controllers\LaporanController::class, 'analisis'])->name('laporan.analisis');
        Route::get('/laporan/drs', [App\Http\Controllers\LaporanController::class, 'drs'])->name('laporan.drs');
        Route::get('barang/kategori', [App\Http\Controllers\KategoriBarangController::class, 'index'])->name('barang.kategori.index');
        Route::post('barang/kategori', [App\Http\Controllers\KategoriBarangController::class, 'store'])->name('barang.kategori.store');
        Route::get('barang/kategori/{kategori}/edit', [App\Http\Controllers\KategoriBarangController::class, 'edit'])->name('barang.kategori.edit');
        Route::put('barang/kategori/{kategori}', [App\Http\Controllers\KategoriBarangController::class, 'update'])->name('barang.kategori.update');
        Route::delete('barang/kategori/{kategori}', [App\Http\Controllers\KategoriBarangController::class, 'destroy'])->name('barang.kategori.destroy');
        Route::resource('barang', App\Http\Controllers\BarangController::class)->except(['index', 'show']);
        Route::delete('pelanggan/{pelanggan}', [App\Http\Controllers\PelangganController::class, 'destroy'])->name('pelanggan.destroy');
        Route::resource('pengguna', App\Http\Controllers\PenggunaController::class)->except(['show', 'create']);

        // Visual Recognition: foto training dan penanda vr_aktif (spec VR bagian 14)
        Route::get('/vr/foto-training', [App\Http\Controllers\VrController::class, 'fotoTraining'])->name('vr.foto-training.index');
        Route::post('/vr/pemandu/langkah', [App\Http\Controllers\VrController::class, 'langkahPemandu'])->name('vr.pemandu.langkah');
        Route::post('/vr/cek-data', [App\Http\Controllers\VrCekDataController::class, 'mulai'])->name('vr.cek-data.mulai');
        Route::get('/vr/cek-data/status', [App\Http\Controllers\VrCekDataController::class, 'status'])->name('vr.cek-data.status');
        Route::post('/vr/foto-training/sesi', [App\Http\Controllers\VrController::class, 'buatSesi'])->name('vr.foto-training.sesi');
        Route::post('/vr/foto-training/foto', [App\Http\Controllers\VrController::class, 'unggahFoto'])->name('vr.foto-training.foto');
        Route::delete('/vr/foto-training/foto/{id}', [App\Http\Controllers\VrController::class, 'hapusFoto'])->whereNumber('id')->name('vr.foto-training.hapus');
        Route::patch('/vr/foto-training/sesi/{id}', [App\Http\Controllers\VrController::class, 'ubahSesi'])->whereNumber('id')->name('vr.foto-training.sesi.ubah');
        Route::get('/vr/foto/{id}/gambar', [App\Http\Controllers\VrController::class, 'gambar'])->whereNumber('id')->name('vr.foto.gambar');
        Route::patch('/barang/{barang}/vr', [App\Http\Controllers\VrController::class, 'ubahVrAktif'])->name('barang.vr');

        // Review umpan balik ✗ (spec VR bagian 11 dan 14.1)
        Route::get('/vr/review', [App\Http\Controllers\VrFeedbackController::class, 'review'])->name('vr.review.index');
        Route::get('/vr/feedback/{id}/gambar', [App\Http\Controllers\VrFeedbackController::class, 'gambar'])->whereNumber('id')->name('vr.feedback.gambar');
        Route::post('/vr/review/{id}', [App\Http\Controllers\VrFeedbackController::class, 'aksi'])->whereNumber('id')->name('vr.review.aksi');

        // Retrain dan aktivasi model (spec VR bagian 12 dan 14.1)
        Route::get('/vr/model', [App\Http\Controllers\VrModelController::class, 'index'])->name('vr.model.index');
        Route::post('/vr/retrain', [App\Http\Controllers\VrModelController::class, 'retrain'])->name('vr.retrain');
        Route::get('/vr/model/status', [App\Http\Controllers\VrModelController::class, 'status'])->name('vr.model.status');
        Route::post('/vr/model/{id}/aktifkan', [App\Http\Controllers\VrModelController::class, 'aktifkan'])->whereNumber('id')->name('vr.model.aktifkan');
        Route::post('/vr/model/{id}/kembalikan', [App\Http\Controllers\VrModelController::class, 'kembalikan'])->whereNumber('id')->name('vr.model.kembalikan');
    });
    Route::post('/vr/feedback', [App\Http\Controllers\VrFeedbackController::class, 'simpan'])->name('vr.feedback.store');
});
