<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pengguna', function (Blueprint $table) {
            $table->string('id_pengguna', 20)->primary();
            $table->string('nama', 100);
            $table->string('username', 50)->unique();
            $table->string('password');
            $table->enum('role', ['PEMILIK', 'KASIR']);
            $table->timestamps();
        });

        Schema::create('pelanggan', function (Blueprint $table) {
            $table->string('id_pelanggan', 20)->primary();
            $table->string('no_hp', 20)->unique();
            $table->string('nama_pelanggan', 100);
            $table->timestamps();
        });

        Schema::create('barang', function (Blueprint $table) {
            $table->string('id_barang', 20)->primary();
            $table->string('nama_barang', 100);
            $table->string('kategori_barang', 50);
            $table->enum('jenis', ['UMUM', 'DRS']);
            $table->unsignedInteger('batas_minimum')->default(0);
            $table->string('barcode', 100)->nullable()->unique();
            $table->boolean('vr_aktif')->default(false);
            $table->timestamps();
        });

        Schema::create('barang_umum', function (Blueprint $table) {
            $table->string('id_barang', 20)->primary();
            $table->decimal('harga_beli', 14, 2);
            $table->decimal('harga_jual', 14, 2);
            $table->decimal('margin', 14, 2);
            $table->unsignedInteger('stok')->default(0);
            $table->foreign('id_barang')->references('id_barang')->on('barang');
        });

        Schema::create('barang_drs', function (Blueprint $table) {
            $table->string('id_barang', 20)->primary();
            $table->decimal('harga_beli', 14, 2)->default(0);
            $table->decimal('harga_isi', 14, 2);
            $table->decimal('harga_deposit', 14, 2);
            $table->unsignedInteger('stok_segel')->default(0);
            $table->unsignedInteger('stok_kosong')->default(0);
            $table->unsignedInteger('stok_kemasan')->default(0);
            $table->foreign('id_barang')->references('id_barang')->on('barang');
        });

        Schema::create('transaksi', function (Blueprint $table) {
            $table->string('id_transaksi', 20)->primary();
            $table->string('id_pengguna', 20);
            $table->string('id_pelanggan', 20)->nullable();
            $table->dateTime('tanggal_transaksi');
            $table->enum('jenis_transaksi', ['PENJUALAN', 'BARANG_MASUK', 'REFUND']);
            $table->decimal('total_bayar', 14, 2);
            $table->timestamps();

            $table->foreign('id_pengguna')->references('id_pengguna')->on('pengguna');
            $table->foreign('id_pelanggan')->references('id_pelanggan')->on('pelanggan')->nullOnDelete();
            $table->index('tanggal_transaksi');
            $table->index('jenis_transaksi');
        });

        Schema::create('detail_transaksi', function (Blueprint $table) {
            $table->string('id_detail_trans', 20)->primary();
            $table->string('id_transaksi', 20);
            $table->string('id_barang', 20);
            $table->enum('jenis_detail', [
                'PENJUALAN_UMUM',
                'DEPOSIT_DRS',
                'TUKAR_DRS',
                'BARANG_MASUK_UMUM',
                'BARANG_MASUK_DRS',
                'REFUND_DRS',
            ]);
            $table->unsignedInteger('kuantitas');
            $table->decimal('subtotal', 14, 2);
            $table->decimal('harga_satuan', 14, 2);
            $table->decimal('harga_beli_satuan', 14, 2)->nullable();
            $table->decimal('nilai_deposit_satuan', 14, 2)->nullable();

            $table->foreign('id_transaksi')->references('id_transaksi')->on('transaksi');
            $table->foreign('id_barang')->references('id_barang')->on('barang');
            $table->index('id_barang');
        });

        Schema::create('aset_deposit_aktif', function (Blueprint $table) {
            $table->string('id_deposit', 20)->primary();
            $table->string('id_pelanggan', 20);
            $table->string('id_barang', 20);
            $table->string('id_detail_trans', 20);
            $table->unsignedInteger('kuantitas_aktif');
            $table->dateTime('tanggal_deposit');
            $table->decimal('nilai_deposit_satuan', 14, 2);

            $table->foreign('id_pelanggan')->references('id_pelanggan')->on('pelanggan');
            $table->foreign('id_barang')->references('id_barang')->on('barang_drs');
            $table->foreign('id_detail_trans')->references('id_detail_trans')->on('detail_transaksi');
            $table->index(['id_pelanggan', 'id_barang']);
        });

        Schema::create('kategori_barang', function (Blueprint $table) {
            $table->id();
            $table->string('nama_kategori', 50)->unique();
            $table->timestamps();
        });

        Schema::create('vr_sesi', function (Blueprint $table) {
            $table->id();
            $table->string('kelas', 20)->index();
            $table->string('sumber', 10)->default('HP');
            $table->string('id_pengguna', 20)->nullable();
            $table->string('split', 10)->nullable();
            $table->boolean('split_terkunci')->default(false);
            $table->string('catatan', 255)->nullable();
            $table->timestamps();

            $table->foreign('id_pengguna')->references('id_pengguna')->on('pengguna')->nullOnDelete();
        });

        Schema::create('vr_foto', function (Blueprint $table) {
            $table->id();
            $table->foreignId('id_sesi')->constrained('vr_sesi')->cascadeOnDelete();
            $table->string('kelas', 20)->index();
            $table->string('path', 255)->unique();
            $table->unsignedSmallInteger('lebar');
            $table->unsignedSmallInteger('tinggi');
            $table->unsignedInteger('ukuran_byte');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('vr_feedback', function (Blueprint $table) {
            $table->id();
            $table->string('path', 255);
            $table->string('id_barang_prediksi', 20)->nullable();
            $table->decimal('skor', 5, 4)->nullable();
            $table->decimal('margin', 5, 4)->nullable();
            $table->string('id_barang_benar', 20)->nullable();
            $table->string('sumber_label', 15)->nullable();
            $table->string('status', 15)->default('MENUNGGU')->index();
            $table->string('id_pengguna', 20)->nullable();
            $table->string('versi_model', 30);
            $table->string('sumber_kamera', 10)->default('HP');
            $table->string('direview_oleh', 20)->nullable();
            $table->timestamp('direview_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->foreign('id_barang_prediksi')->references('id_barang')->on('barang')->nullOnDelete();
            $table->foreign('id_barang_benar')->references('id_barang')->on('barang')->nullOnDelete();
            $table->foreign('id_pengguna')->references('id_pengguna')->on('pengguna')->nullOnDelete();
        });

        Schema::create('vr_model', function (Blueprint $table) {
            $table->id();
            $table->string('versi', 30)->unique();
            $table->string('path', 255);
            $table->string('status', 10)->index();
            $table->decimal('top1_validasi', 5, 4)->nullable();
            $table->decimal('top1_uji', 5, 4)->nullable();
            $table->json('meta')->nullable();
            $table->unsignedTinyInteger('progres')->default(0);
            $table->string('tahap', 30)->nullable();
            $table->text('log_tail')->nullable();
            $table->unsignedInteger('pid')->nullable();
            $table->timestamp('heartbeat_at')->nullable();
            $table->string('dibuat_oleh', 20)->nullable();
            $table->string('diaktifkan_oleh', 20)->nullable();
            $table->timestamp('diaktifkan_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vr_model');
        Schema::dropIfExists('vr_feedback');
        Schema::dropIfExists('vr_foto');
        Schema::dropIfExists('vr_sesi');
        Schema::dropIfExists('kategori_barang');
        Schema::dropIfExists('aset_deposit_aktif');
        Schema::dropIfExists('detail_transaksi');
        Schema::dropIfExists('transaksi');
        Schema::dropIfExists('barang_drs');
        Schema::dropIfExists('barang_umum');
        Schema::dropIfExists('barang');
        Schema::dropIfExists('pelanggan');
        Schema::dropIfExists('pengguna');
    }
};
