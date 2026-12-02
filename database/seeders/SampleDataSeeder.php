<?php

namespace Database\Seeders;

use App\Models\AsetDepositAktif;
use App\Models\Barang;
use App\Models\BarangDrs;
use App\Models\BarangUmum;
use App\Models\DetailTransaksi;
use App\Models\KategoriBarang;
use App\Models\Pelanggan;
use App\Models\Pengguna;
use App\Models\Transaksi;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SampleDataSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $this->seedCategories();
            $this->seedCustomers();
            $this->seedProducts();
            $this->seedTransactions();
        });
    }

    /** Kategori yang dipakai barang contoh; form barang hanya menerima kategori yang ada di tabel ini. */
    private function seedCategories(): void
    {
        foreach (['Beras', 'Minyak', 'Gula', 'Makanan Instan', 'Minuman', 'Gas / Air Galon'] as $nama) {
            KategoriBarang::firstOrCreate(['nama_kategori' => $nama]);
        }
    }

    private function seedCustomers(): void
    {
        $customers = [
            ['id_pelanggan' => 'CUS001', 'no_hp' => '081234567890', 'nama_pelanggan' => 'Budi Santoso'],
            ['id_pelanggan' => 'CUS002', 'no_hp' => '081298765432', 'nama_pelanggan' => 'Siti Aminah'],
            ['id_pelanggan' => 'CUS003', 'no_hp' => '082112223333', 'nama_pelanggan' => 'Andi Wijaya'],
        ];

        foreach ($customers as $customer) {
            Pelanggan::updateOrCreate(
                ['id_pelanggan' => $customer['id_pelanggan']],
                $customer,
            );
        }
    }

    private function seedProducts(): void
    {
        $generalProducts = [
            ['id_barang' => 'BRG001', 'nama_barang' => 'Beras Ramos 5 Kg', 'kategori_barang' => 'Beras', 'batas_minimum' => 5, 'barcode' => '8991001000011', 'harga_beli' => 70000, 'harga_jual' => 78000, 'margin' => 11.43, 'stok' => 24],
            ['id_barang' => 'BRG002', 'nama_barang' => 'Minyak Goreng 1 L', 'kategori_barang' => 'Minyak', 'batas_minimum' => 6, 'barcode' => '8991001000028', 'harga_beli' => 16000, 'harga_jual' => 18500, 'margin' => 15.63, 'stok' => 18],
            ['id_barang' => 'BRG003', 'nama_barang' => 'Gula Pasir 1 Kg', 'kategori_barang' => 'Gula', 'batas_minimum' => 5, 'barcode' => '8991001000035', 'harga_beli' => 15000, 'harga_jual' => 17500, 'margin' => 16.67, 'stok' => 14],
            ['id_barang' => 'BRG004', 'nama_barang' => 'Indomie Goreng', 'kategori_barang' => 'Makanan Instan', 'batas_minimum' => 12, 'barcode' => '8991001000042', 'harga_beli' => 2500, 'harga_jual' => 3000, 'margin' => 20, 'stok' => 48],
            ['id_barang' => 'BRG005', 'nama_barang' => 'Teh Celup 25 Kantong', 'kategori_barang' => 'Minuman', 'batas_minimum' => 5, 'barcode' => '8991001000059', 'harga_beli' => 8000, 'harga_jual' => 10000, 'margin' => 25, 'stok' => 0],
        ];

        foreach ($generalProducts as $product) {
            Barang::updateOrCreate(
                ['id_barang' => $product['id_barang']],
                [
                    'nama_barang' => $product['nama_barang'],
                    'kategori_barang' => $product['kategori_barang'],
                    'jenis' => 'UMUM',
                    'batas_minimum' => $product['batas_minimum'],
                    'barcode' => $product['barcode'],
                ],
            );

            BarangUmum::updateOrCreate(
                ['id_barang' => $product['id_barang']],
                [
                    'harga_beli' => $product['harga_beli'],
                    'harga_jual' => $product['harga_jual'],
                    'margin' => $product['margin'],
                    'stok' => $product['stok'],
                ],
            );
        }

        $drsProducts = [
            ['id_barang' => 'DRS001', 'nama_barang' => 'Aqua Galon 19 L', 'kategori_barang' => 'Gas / Air Galon', 'batas_minimum' => 3, 'barcode' => '8992002000018', 'harga_beli' => 15000, 'harga_isi' => 18000, 'harga_deposit' => 50000, 'stok_segel' => 10, 'stok_kosong' => 6],
            ['id_barang' => 'DRS002', 'nama_barang' => 'LPG 3 Kg', 'kategori_barang' => 'Gas / Air Galon', 'batas_minimum' => 2, 'barcode' => '8992002000025', 'harga_beli' => 19000, 'harga_isi' => 23000, 'harga_deposit' => 150000, 'stok_segel' => 5, 'stok_kosong' => 3],
        ];

        foreach ($drsProducts as $product) {
            Barang::updateOrCreate(
                ['id_barang' => $product['id_barang']],
                [
                    'nama_barang' => $product['nama_barang'],
                    'kategori_barang' => $product['kategori_barang'],
                    'jenis' => 'DRS',
                    'batas_minimum' => $product['batas_minimum'],
                    'barcode' => $product['barcode'],
                ],
            );

            BarangDrs::updateOrCreate(
                ['id_barang' => $product['id_barang']],
                [
                    'harga_beli' => $product['harga_beli'],
                    'harga_isi' => $product['harga_isi'],
                    'harga_deposit' => $product['harga_deposit'],
                    'stok_segel' => $product['stok_segel'],
                    'stok_kosong' => $product['stok_kosong'],
                ],
            );
        }
    }

    private function seedTransactions(): void
    {
        $cashier = Pengguna::where('username', 'kasir')->firstOrFail();
        $owner = Pengguna::where('username', 'pemilik')->firstOrFail();
        $customer = Pelanggan::where('id_pelanggan', 'CUS001')->firstOrFail();

        $this->upsertTransaction(
            ['id_transaksi' => 'TRX001'],
            [
                'id_pengguna' => $cashier->id_pengguna,
                'id_pelanggan' => null,
                'tanggal_transaksi' => Carbon::parse('2026-09-18 09:15:00'),
                'jenis_transaksi' => 'PENJUALAN',
                'total_bayar' => 174500,
            ],
            [
                ['id_detail_trans' => 'DTL001', 'id_barang' => 'BRG001', 'jenis_detail' => 'PENJUALAN_UMUM', 'kuantitas' => 2, 'subtotal' => 156000, 'harga_satuan' => 78000, 'harga_beli_satuan' => 70000, 'nilai_deposit_satuan' => null],
                ['id_detail_trans' => 'DTL002', 'id_barang' => 'BRG002', 'jenis_detail' => 'PENJUALAN_UMUM', 'kuantitas' => 1, 'subtotal' => 18500, 'harga_satuan' => 18500, 'harga_beli_satuan' => 16000, 'nilai_deposit_satuan' => null],
            ],
        );

        $depositDetail = $this->upsertTransaction(
            ['id_transaksi' => 'TRX002'],
            [
                'id_pengguna' => $cashier->id_pengguna,
                'id_pelanggan' => $customer->id_pelanggan,
                'tanggal_transaksi' => Carbon::parse('2026-09-18 10:40:00'),
                'jenis_transaksi' => 'PENJUALAN',
                'total_bayar' => 68000,
            ],
            [
                ['id_detail_trans' => 'DTL003', 'id_barang' => 'DRS001', 'jenis_detail' => 'DEPOSIT_DRS', 'kuantitas' => 1, 'subtotal' => 68000, 'harga_satuan' => 18000, 'harga_beli_satuan' => 15000, 'nilai_deposit_satuan' => 50000],
            ],
        );

        AsetDepositAktif::updateOrCreate(
            ['id_deposit' => 'DEP001'],
            [
                'id_pelanggan' => $customer->id_pelanggan,
                'id_barang' => 'DRS001',
                'id_detail_trans' => $depositDetail->id_detail_trans,
                'kuantitas_aktif' => 1,
                'tanggal_deposit' => Carbon::parse('2026-09-18 10:40:00'),
                'nilai_deposit_satuan' => 50000,
            ],
        );

        $this->upsertTransaction(
            ['id_transaksi' => 'TRX003'],
            [
                'id_pengguna' => $cashier->id_pengguna,
                'id_pelanggan' => null,
                'tanggal_transaksi' => Carbon::parse('2026-09-19 13:20:00'),
                'jenis_transaksi' => 'PENJUALAN',
                'total_bayar' => 23000,
            ],
            [
                ['id_detail_trans' => 'DTL004', 'id_barang' => 'DRS002', 'jenis_detail' => 'TUKAR_DRS', 'kuantitas' => 1, 'subtotal' => 23000, 'harga_satuan' => 23000, 'harga_beli_satuan' => 19000, 'nilai_deposit_satuan' => null],
            ],
        );

        $this->upsertTransaction(
            ['id_transaksi' => 'TRX004'],
            [
                'id_pengguna' => $owner->id_pengguna,
                'id_pelanggan' => null,
                'tanggal_transaksi' => Carbon::parse('2026-09-20 08:00:00'),
                'jenis_transaksi' => 'BARANG_MASUK',
                'total_bayar' => 150000,
            ],
            [
                ['id_detail_trans' => 'DTL005', 'id_barang' => 'BRG003', 'jenis_detail' => 'BARANG_MASUK_UMUM', 'kuantitas' => 10, 'subtotal' => 150000, 'harga_satuan' => 15000, 'nilai_deposit_satuan' => null],
            ],
        );
    }

    private function upsertTransaction(array $key, array $values, array $details): DetailTransaksi
    {
        $transaction = Transaksi::updateOrCreate($key, $values);

        foreach ($details as $detail) {
            DetailTransaksi::updateOrCreate(
                ['id_detail_trans' => $detail['id_detail_trans']],
                ['id_transaksi' => $transaction->id_transaksi] + $detail,
            );
        }

        return DetailTransaksi::where('id_transaksi', $transaction->id_transaksi)->latest('id_detail_trans')->firstOrFail();
    }
}
