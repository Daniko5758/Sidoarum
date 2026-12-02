<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\BarangDrs;
use App\Models\BarangUmum;
use App\Models\Pengguna;
use App\Models\Transaksi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_today_follows_shop_time_not_utc_and_chart_uses_shop_hours(): void
    {
        $user = $this->createUser();
        // 18:30 UTC tanggal 10 Maret = 01:30 WIB tanggal 11 Maret.
        $this->travelTo(Carbon::parse('2026-03-10 18:30:00', 'UTC'));

        $this->createTransaction($user, 'TRXKEMARIN', $this->wib('2026-03-10 23:59:00'), 'PENJUALAN', 5000);
        $this->createTransaction($user, 'TRXTENGAH', $this->wib('2026-03-11 00:00:00'), 'PENJUALAN', 1000);
        $this->createTransaction($user, 'TRXPAGI01', $this->wib('2026-03-11 01:15:00'), 'PENJUALAN', 2000);
        $this->createTransaction($user, 'TRXSIANG1', $this->wib('2026-03-11 10:15:00'), 'PENJUALAN', 4000);
        $this->createTransaction($user, 'TRXNAIK01', $this->wib('2026-03-11 23:59:59'), 'PENJUALAN', 8000);
        $this->createTransaction($user, 'TRXBESOK1', $this->wib('2026-03-12 00:00:00'), 'PENJUALAN', 16000);
        $this->createTransaction($user, 'TRXMASUK1', $this->wib('2026-03-11 09:00:00'), 'BARANG_MASUK', 0);
        $this->createTransaction($user, 'TRXREFUND', $this->wib('2026-03-11 09:30:00'), 'REFUND', 3000);

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('jumlahTransaksi', 4)
            ->assertViewHas('totalPenjualan', 15000)
            ->assertViewHas('grafikPenjualan', function ($grafik) {
                $perLabel = $grafik->pluck('total', 'label');

                return $grafik->count() === 12
                    && $perLabel['00'] == 3000    // 00:00 dan 01:15 WIB
                    && $perLabel['10'] == 4000    // 10:15 WIB
                    && $perLabel['22'] == 8000    // 23:59:59 WIB
                    && $perLabel['02'] == 0
                    && $perLabel['04'] == 0;      // jam UTC transaksi 10:15 WIB (03:15) tidak boleh dipakai
            });
    }

    public function test_dashboard_is_empty_when_only_yesterday_in_shop_time_has_sales(): void
    {
        $user = $this->createUser();
        // 22:00 UTC = 05:00 WIB hari berikutnya; transaksi 14:00 WIB kemarin (07:00 UTC, tanggal UTC sama dengan "hari ini" UTC).
        $this->travelTo(Carbon::parse('2026-03-10 22:00:00', 'UTC'));
        $this->createTransaction($user, 'TRXKEMARIN', $this->wib('2026-03-10 14:00:00'), 'PENJUALAN', 5000);

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('jumlahTransaksi', 0)
            ->assertViewHas('totalPenjualan', 0);
    }

    public function test_aplikasi_memakai_zona_waktu_wib(): void
    {
        $this->assertSame('Asia/Jakarta', config('app.timezone'));

        // 18:30 UTC = 01:30 WIB hari berikutnya; waktu yang ditulis service lewat now() adalah jam dinding WIB.
        $this->travelTo(Carbon::parse('2026-03-10 18:30:00', 'UTC'));
        $this->assertSame('2026-03-11 01:30:00', now()->format('Y-m-d H:i:s'));
    }

    public function test_minimum_stock_list_uses_stok_for_umum_and_stok_segel_for_drs(): void
    {
        $user = $this->createUser();
        $umum = Barang::create(['id_barang' => 'BRG-U1', 'nama_barang' => 'Beras', 'kategori_barang' => 'Sembako', 'jenis' => 'UMUM', 'batas_minimum' => 5]);
        BarangUmum::create(['id_barang' => $umum->id_barang, 'harga_beli' => 9000, 'harga_jual' => 12000, 'margin' => 33.33, 'stok' => 5]);
        $aman = Barang::create(['id_barang' => 'BRG-U2', 'nama_barang' => 'Gula', 'kategori_barang' => 'Sembako', 'jenis' => 'UMUM', 'batas_minimum' => 5]);
        BarangUmum::create(['id_barang' => $aman->id_barang, 'harga_beli' => 9000, 'harga_jual' => 12000, 'margin' => 33.33, 'stok' => 6]);
        $drs = Barang::create(['id_barang' => 'BRG-D1', 'nama_barang' => 'Galon', 'kategori_barang' => 'DRS', 'jenis' => 'DRS', 'batas_minimum' => 2]);
        BarangDrs::create(['id_barang' => $drs->id_barang, 'harga_isi' => 18000, 'harga_deposit' => 5000, 'stok_segel' => 2, 'stok_kosong' => 50]);

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('stokMinimum', fn ($daftar) => $daftar->pluck('id_barang')->sort()->values()->all() === ['BRG-D1', 'BRG-U1']);
    }

    public function test_dashboard_counts_umum_and_drs_filling_sales_without_deposit_or_refund(): void
    {
        $user = $this->createUser();
        $umum = Barang::create(['id_barang' => 'BRG-DU1', 'nama_barang' => 'Beras', 'kategori_barang' => 'Sembako', 'jenis' => 'UMUM', 'batas_minimum' => 2]);
        BarangUmum::create(['id_barang' => $umum->id_barang, 'harga_beli' => 10000, 'harga_jual' => 15000, 'margin' => 50, 'stok' => 10]);
        $drs = Barang::create(['id_barang' => 'BRG-DD1', 'nama_barang' => 'Galon', 'kategori_barang' => 'DRS', 'jenis' => 'DRS', 'batas_minimum' => 2]);
        BarangDrs::create(['id_barang' => $drs->id_barang, 'harga_beli' => 15000, 'harga_isi' => 18000, 'harga_deposit' => 50000, 'stok_segel' => 10, 'stok_kosong' => 2]);

        // Penjualan umum: 2 x 15.000 = 30.000
        $this->actingAs($user)->post(route('transaksi.cart.add'), ['id_barang' => $umum->id_barang, 'jumlah' => 2]);
        $this->actingAs($user)->post(route('transaksi.checkout'), ['jumlah_bayar' => 30000]);
        // Deposit DRS: 1 x (18.000 isi + 50.000 deposit) -> dashboard hanya menghitung penjualan isi 18.000
        $this->actingAs($user)->post(route('drs.deposit'), ['id_barang' => $drs->id_barang, 'jumlah' => 1, 'nama_pelanggan' => 'Budi', 'no_hp' => '081234567891']);
        // Tukar DRS: 2 x 18.000 isi = 36.000
        $this->actingAs($user)->post(route('drs.tukar'), ['id_barang' => $drs->id_barang, 'jumlah' => 2, 'kemasan_layak' => 1]);
        // Refund DRS: 1 x 50.000 deposit -> tidak dihitung di penjualan dashboard
        $pelanggan = \App\Models\Pelanggan::where('no_hp', '081234567891')->firstOrFail();
        $this->actingAs($user)->post(route('drs.refund'), ['id_pelanggan' => $pelanggan->id_pelanggan, 'id_barang' => $drs->id_barang, 'jumlah' => 1, 'kemasan_layak' => 1]);

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('jumlahTransaksi', 3)
            ->assertViewHas('totalPenjualan', 84000.0);
    }

    /** Waktu dinding toko (WIB) dalam zona penyimpanan data, seperti yang ditulis service lewat now(). */
    private function wib(string $waktu): Carbon
    {
        return Carbon::parse($waktu, 'Asia/Jakarta')->setTimezone(config('app.timezone'));
    }

    private function createUser(): Pengguna
    {
        return Pengguna::create(['id_pengguna' => 'USR-' . uniqid(), 'nama' => 'Pemilik Toko', 'username' => 'pemilik-' . uniqid(), 'password' => 'password', 'role' => 'PEMILIK']);
    }

    private function createTransaction(Pengguna $user, string $id, Carbon $tanggal, string $jenis, float $total): void
    {
        Transaksi::create(['id_transaksi' => $id, 'id_pengguna' => $user->id_pengguna, 'tanggal_transaksi' => $tanggal, 'jenis_transaksi' => $jenis, 'total_bayar' => $total]);
    }
}
