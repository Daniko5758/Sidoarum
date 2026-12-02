<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\BarangDrs;
use App\Models\BarangUmum;
use App\Models\DetailTransaksi;
use App\Models\Pelanggan;
use App\Models\Pengguna;
use App\Models\Transaksi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_sales_report_filters_by_period_and_uses_detail_snapshot(): void
    {
        $user = $this->createUser();
        $barang = Barang::create(['id_barang' => 'BRG-RPT', 'nama_barang' => 'Beras', 'kategori_barang' => 'Sembako', 'jenis' => 'UMUM', 'batas_minimum' => 1]);
        BarangUmum::create(['id_barang' => $barang->id_barang, 'harga_beli' => 9000, 'harga_jual' => 12000, 'margin' => 33.33, 'stok' => 10]);
        $this->createTransaction($user, 'TRXJAN001', Carbon::parse('2026-01-10 10:00'), 'PENJUALAN', 'PENJUALAN_UMUM', $barang, 2, 12000, 24000);
        $this->createTransaction($user, 'TRXFEB001', Carbon::parse('2026-02-10 10:00'), 'PENJUALAN', 'PENJUALAN_UMUM', $barang, 1, 13000, 13000);

        $response = $this->actingAs($user)->get(route('laporan.penjualan', ['mulai' => '2026-01-01', 'sampai' => '2026-01-31']));
        $response->assertOk()
            ->assertViewHas('transaksiCount', 1)
            ->assertViewHas('total', 24000)
            ->assertViewHas('transactions', fn ($transactions) => $transactions->count() === 1 && $transactions->first()->id_transaksi === 'TRXJAN001')
            ->assertViewHas('transactions', fn ($transactions) => $transactions->first()->detail->first()->harga_satuan == 12000);
    }

    public function test_drs_report_includes_deposit_tukar_and_refund_details(): void
    {
        $user = $this->createUser();
        $barang = Barang::create(['id_barang' => 'BRG-DRSR', 'nama_barang' => 'Galon', 'kategori_barang' => 'DRS', 'jenis' => 'DRS', 'batas_minimum' => 1]);
        BarangDrs::create(['id_barang' => $barang->id_barang, 'harga_isi' => 18000, 'harga_deposit' => 5000, 'stok_segel' => 3, 'stok_kosong' => 1]);
        $pelanggan = Pelanggan::create(['id_pelanggan' => 'PEL-RPT', 'nama_pelanggan' => 'Budi', 'no_hp' => '08120000001']);
        $this->createTransaction($user, 'TRXDRS001', Carbon::parse('2026-01-10 10:00'), 'PENJUALAN', 'DEPOSIT_DRS', $barang, 1, 18000, 23000, $pelanggan);
        $this->createTransaction($user, 'TRXDRS002', Carbon::parse('2026-01-11 10:00'), 'REFUND', 'REFUND_DRS', $barang, 1, 5000, 5000, $pelanggan);

        $response = $this->actingAs($user)->get(route('laporan.drs', ['mulai' => '2026-01-01', 'sampai' => '2026-01-31']));
        $response->assertOk()->assertViewHas('transaksiCount', 2)->assertViewHas('rows', fn ($rows) => $rows->count() === 2);
    }

    public function test_drs_report_nilai_adalah_total_baris_dan_refund_dikurangkan(): void
    {
        $user = $this->createUser();
        $barang = Barang::create(['id_barang' => 'BRG-DRSN', 'nama_barang' => 'Galon', 'kategori_barang' => 'DRS', 'jenis' => 'DRS', 'batas_minimum' => 1]);
        BarangDrs::create(['id_barang' => $barang->id_barang, 'harga_isi' => 18000, 'harga_deposit' => 5000, 'stok_segel' => 9, 'stok_kosong' => 1]);
        $pelanggan = Pelanggan::create(['id_pelanggan' => 'PEL-NIL', 'nama_pelanggan' => 'Budi', 'no_hp' => '08120000002']);
        // Deposit qty 2 = (18.000 + 5.000) x 2; tukar qty 3 = 18.000 x 3; refund qty 2 = 5.000 x 2 (tersimpan positif).
        $this->createTransaction($user, 'TRXNIL001', Carbon::parse('2026-01-10 10:00'), 'PENJUALAN', 'DEPOSIT_DRS', $barang, 2, 18000, 46000, $pelanggan);
        $this->createTransaction($user, 'TRXNIL002', Carbon::parse('2026-01-11 10:00'), 'PENJUALAN', 'TUKAR_DRS', $barang, 3, 18000, 54000);
        $this->createTransaction($user, 'TRXNIL003', Carbon::parse('2026-01-12 10:00'), 'REFUND', 'REFUND_DRS', $barang, 2, 5000, 10000, $pelanggan);

        $respons = $this->actingAs($user)->get(route('laporan.drs', ['mulai' => '2026-01-01', 'sampai' => '2026-01-31']))->assertOk();
        $nilai = collect($respons->viewData('rows'))->pluck('nilai', 'id_transaksi')->map(fn ($n) => (float) $n)->all();

        $this->assertEqualsCanonicalizing(['TRXNIL001' => 46000.0, 'TRXNIL002' => 54000.0, 'TRXNIL003' => -10000.0], $nilai);
        $this->assertSame(46000.0, $nilai['TRXNIL001']);
        $this->assertSame(54000.0, $nilai['TRXNIL002']);
        $this->assertSame(-10000.0, $nilai['TRXNIL003']);
        $this->assertEquals(90000, $respons->viewData('total'));
        $this->assertEquals(array_sum($nilai), $respons->viewData('total'));
        $respons->assertSee('Rp 90.000</strong>', false)->assertSee('−Rp 10.000');
    }

    public function test_drs_report_periode_berisi_refund_saja_menampilkan_total_negatif(): void
    {
        $user = $this->createUser();
        $barang = Barang::create(['id_barang' => 'BRG-DRSM', 'nama_barang' => 'Galon', 'kategori_barang' => 'DRS', 'jenis' => 'DRS', 'batas_minimum' => 1]);
        BarangDrs::create(['id_barang' => $barang->id_barang, 'harga_isi' => 18000, 'harga_deposit' => 5000, 'stok_segel' => 9, 'stok_kosong' => 1]);
        $pelanggan = Pelanggan::create(['id_pelanggan' => 'PEL-MIN', 'nama_pelanggan' => 'Budi', 'no_hp' => '08120000003']);
        $this->createTransaction($user, 'TRXMIN001', Carbon::parse('2026-01-12 10:00'), 'REFUND', 'REFUND_DRS', $barang, 2, 5000, 10000, $pelanggan);

        $respons = $this->actingAs($user)->get(route('laporan.drs', ['mulai' => '2026-01-01', 'sampai' => '2026-01-31']))->assertOk();

        $this->assertEquals(-10000, $respons->viewData('total'));
        $this->assertEquals(-10000, $respons->viewData('totalDeposit'));
        $this->assertEquals(10000, $respons->viewData('totalRefund'));
        $this->assertEquals(0, $respons->viewData('labaIsi'));
        $respons->assertSee('<strong class="cell-negative">−Rp 10.000</strong>', false)->assertDontSee('Rp -10.000');
    }

    public function test_sales_report_calculates_profit_from_historical_buy_price_snapshot(): void
    {
        $user = $this->createUser();
        $barang = Barang::create(['id_barang' => 'BRG-LABA', 'nama_barang' => 'Minyak', 'kategori_barang' => 'Sembako', 'jenis' => 'UMUM', 'batas_minimum' => 1]);
        BarangUmum::create(['id_barang' => $barang->id_barang, 'harga_beli' => 15000, 'harga_jual' => 18000, 'margin' => 20, 'stok' => 10]);

        $this->actingAs($user)->post(route('transaksi.cart.add'), ['id_barang' => $barang->id_barang, 'jumlah' => 2]);
        $this->actingAs($user)->post(route('transaksi.checkout'), ['jumlah_bayar' => 40000]);

        // Harga beli master naik sesudah transaksi: laba historis tetap memakai snapshot 15.000 (laba = (18.000 - 15.000) x 2 = 6.000).
        $barang->umum->update(['harga_beli' => 17000]);

        $respons = $this->actingAs($user)->get(route('laporan.penjualan', [
            'mulai' => now('Asia/Jakarta')->toDateString(),
            'sampai' => now('Asia/Jakarta')->toDateString(),
        ]))->assertOk();

        $this->assertEquals(36000, $respons->viewData('total'));
        $this->assertEquals(6000, $respons->viewData('laba'));
        $respons->assertSeeText('Laba')->assertSeeText('Rp 6.000');
    }

    public function test_drs_report_separates_penjualan_isi_laba_isi_and_nilai_deposit(): void
    {
        $user = $this->createUser();
        $barang = Barang::create(['id_barang' => 'BRG-DRSL', 'nama_barang' => 'Galon Aqua', 'kategori_barang' => 'DRS', 'jenis' => 'DRS', 'batas_minimum' => 1]);
        BarangDrs::create(['id_barang' => $barang->id_barang, 'harga_beli' => 15000, 'harga_isi' => 18000, 'harga_deposit' => 50000, 'stok_segel' => 10, 'stok_kosong' => 2]);

        // 1. Deposit 2 galon: penjualan isi = 36.000, laba isi = (18.000 - 15.000) x 2 = 6.000, deposit = +100.000
        $this->actingAs($user)->post(route('drs.deposit'), ['id_barang' => $barang->id_barang, 'jumlah' => 2, 'nama_pelanggan' => 'Budi', 'no_hp' => '081234567890'])->assertRedirect();
        // 2. Tukar 3 galon: penjualan isi = 54.000, laba isi = (18.000 - 15.000) x 3 = 9.000, deposit = 0
        $this->actingAs($user)->post(route('drs.tukar'), ['id_barang' => $barang->id_barang, 'jumlah' => 3, 'kemasan_layak' => 1])->assertRedirect();
        // 3. Refund 1 galon: penjualan isi = 0, laba isi = 0 (tidak mengurangi laba!), deposit = -50.000
        $pelanggan = Pelanggan::where('no_hp', '081234567890')->firstOrFail();
        $this->actingAs($user)->post(route('drs.refund'), ['id_pelanggan' => $pelanggan->id_pelanggan, 'id_barang' => $barang->id_barang, 'jumlah' => 1, 'kemasan_layak' => 1])->assertRedirect();

        $hariIni = now('Asia/Jakarta')->toDateString();
        $respons = $this->actingAs($user)->get(route('laporan.drs', ['mulai' => $hariIni, 'sampai' => $hariIni]))->assertOk();

        $this->assertEquals(90000, $respons->viewData('penjualanIsi'));
        $this->assertEquals(15000, $respons->viewData('labaIsi'));
        $this->assertEquals(50000, $respons->viewData('totalDeposit'));
        $this->assertEquals(50000, $respons->viewData('totalRefund'));
        $respons->assertSeeText('Penjualan isi')
            ->assertSeeText('Laba isi')
            ->assertSeeText('Nilai deposit')
            ->assertSeeText('Nilai refund')
            ->assertSeeText('Hari ini')
            ->assertSeeText('7 hari terakhir')
            ->assertSeeText('Bulan ini')
            ->assertDontSee('<span class="report-label">Transaksi</span>', false)
            ->assertDontSee('<span class="report-label">Kemasan diproses</span>', false)
            ->assertSeeText('Rp 15.000')
            ->assertSeeText('Rp 50.000')
            ->assertSeeText('−Rp 50.000');
    }

    public function test_sales_report_period_follows_shop_time_and_includes_the_whole_last_day(): void
    {
        $user = $this->createUser();
        $barang = $this->createBarangUmum();
        $this->createTransaction($user, 'TRXAWAL01', $this->wib('2026-01-01 00:20:00'), 'PENJUALAN', 'PENJUALAN_UMUM', $barang, 1, 1000, 1000);
        $this->createTransaction($user, 'TRXAKHIR1', $this->wib('2026-01-31 23:59:59'), 'PENJUALAN', 'PENJUALAN_UMUM', $barang, 1, 2000, 2000);
        $this->createTransaction($user, 'TRXFEB001', $this->wib('2026-02-01 00:10:00'), 'PENJUALAN', 'PENJUALAN_UMUM', $barang, 1, 4000, 4000);
        $this->createTransaction($user, 'TRXDES001', $this->wib('2025-12-31 23:50:00'), 'PENJUALAN', 'PENJUALAN_UMUM', $barang, 1, 8000, 8000);

        $this->actingAs($user)->get(route('laporan.penjualan', ['mulai' => '2026-01-01', 'sampai' => '2026-01-31']))
            ->assertOk()
            ->assertViewHas('transaksiCount', 2)
            ->assertViewHas('total', 3000)
            ->assertViewHas('transactions', fn ($transactions) => $transactions->pluck('id_transaksi')->sort()->values()->all() === ['TRXAKHIR1', 'TRXAWAL01']);

        $this->actingAs($user)->get(route('laporan.penjualan', ['mulai' => '2026-02-01', 'sampai' => '2026-02-28']))
            ->assertOk()
            ->assertViewHas('transactions', fn ($transactions) => $transactions->pluck('id_transaksi')->all() === ['TRXFEB001']);
    }

    public function test_sales_report_shows_transaction_time_in_shop_time(): void
    {
        $user = $this->createUser();
        $barang = $this->createBarangUmum();
        $this->createTransaction($user, 'TRXJAM001', $this->wib('2026-01-10 17:45:00'), 'PENJUALAN', 'PENJUALAN_UMUM', $barang, 1, 1000, 1000);

        $this->actingAs($user)->get(route('laporan.penjualan', ['mulai' => '2026-01-10', 'sampai' => '2026-01-10']))
            ->assertOk()
            ->assertSee('10/01/2026 17:45');
    }

    public function test_report_default_period_uses_shop_date(): void
    {
        $user = $this->createUser();
        // 18:00 UTC tanggal 31 Maret = 01:00 WIB tanggal 1 April: periode bawaan harus hari toko (April), bukan hari UTC (Maret).
        $this->travelTo(Carbon::parse('2026-03-31 18:00:00', 'UTC'));

        $this->actingAs($user)->get(route('laporan.penjualan'))
            ->assertOk()
            ->assertViewHas('mulai', '2026-04-01')
            ->assertViewHas('sampai', '2026-04-01');
        $this->actingAs($user)->get(route('laporan.drs'))
            ->assertOk()
            ->assertViewHas('mulai', '2026-04-01')
            ->assertViewHas('sampai', '2026-04-01');
    }

    public function test_report_rejects_reversed_or_malformed_period(): void
    {
        $user = $this->createUser();
        $this->travelTo(Carbon::parse('2026-03-15 03:00:00', 'UTC'));

        foreach (['laporan.penjualan', 'laporan.drs'] as $rute) {
            // Tanggal terbalik.
            $this->actingAs($user)->get(route($rute, ['mulai' => '2026-01-10', 'sampai' => '2026-01-05']))->assertSessionHasErrors('sampai');
            // Hanya "sampai" diisi, lebih awal dari awal bulan bawaan (2026-03-01): periode terbalik.
            $this->actingAs($user)->get(route($rute, ['sampai' => '2026-02-10']))->assertSessionHasErrors('sampai');
            // Hanya "mulai" diisi, lebih akhir dari hari ini (2026-03-15).
            $this->actingAs($user)->get(route($rute, ['mulai' => '2026-04-01']))->assertSessionHasErrors('sampai');
            // Format selain Y-m-d tidak boleh sampai ke query.
            $this->actingAs($user)->get(route($rute, ['mulai' => '2026-01-10T10:00']))->assertSessionHasErrors('mulai');
            $this->actingAs($user)->get(route($rute, ['mulai' => '2026-1-5', 'sampai' => '2026-03-01']))->assertSessionHasErrors('mulai');
            $this->actingAs($user)->get(route($rute, ['mulai' => '2026-02-30', 'sampai' => '2026-03-05']))->assertSessionHasErrors('mulai');
        }
    }

    public function test_drs_report_period_and_time_follow_shop_time(): void
    {
        $user = $this->createUser();
        $barang = Barang::create(['id_barang' => 'BRG-DRS2', 'nama_barang' => 'Galon', 'kategori_barang' => 'DRS', 'jenis' => 'DRS', 'batas_minimum' => 1]);
        BarangDrs::create(['id_barang' => $barang->id_barang, 'harga_isi' => 18000, 'harga_deposit' => 5000, 'stok_segel' => 3, 'stok_kosong' => 1]);
        $pelanggan = Pelanggan::create(['id_pelanggan' => 'PEL-RP2', 'nama_pelanggan' => 'Budi', 'no_hp' => '08120000002']);
        $this->createTransaction($user, 'TRXDRSJAN', $this->wib('2026-01-31 23:30:00'), 'PENJUALAN', 'DEPOSIT_DRS', $barang, 1, 18000, 23000, $pelanggan);
        $this->createTransaction($user, 'TRXDRSFEB', $this->wib('2026-02-01 00:30:00'), 'PENJUALAN', 'DEPOSIT_DRS', $barang, 1, 18000, 23000, $pelanggan);

        $this->actingAs($user)->get(route('laporan.drs', ['mulai' => '2026-01-01', 'sampai' => '2026-01-31']))
            ->assertOk()
            ->assertViewHas('transaksiCount', 1)
            ->assertViewHas('rows', fn ($rows) => $rows->count() === 1 && $rows->first()['id_transaksi'] === 'TRXDRSJAN' && $rows->first()['tanggal']->format('d/m/Y H:i') === '31/01/2026 23:30');

        $this->actingAs($user)->get(route('laporan.drs', ['mulai' => '2026-02-01', 'sampai' => '2026-02-01']))
            ->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->count() === 1 && $rows->first()['id_transaksi'] === 'TRXDRSFEB' && $rows->first()['tanggal']->format('H:i') === '00:30');
    }

    public function test_sales_report_period_buttons_are_counted_from_today(): void
    {
        $user = $this->createUser();
        // 03:00 UTC tanggal 15 Maret = 10:00 WIB tanggal 15 Maret.
        $this->travelTo(Carbon::parse('2026-03-15 03:00:00', 'UTC'));

        $tampil = fn (array $query) => $this->actingAs($user)->get(route('laporan.penjualan', $query))->assertOk();
        $aktif = fn ($respons) => collect($respons->viewData('preset'))->where('aktif', true)->pluck('label')->all();

        $respons = $tampil([]);
        $this->assertSame(['Bulan ini'], $aktif($respons));
        $this->assertSame(
            [['Hari ini', '2026-03-15'], ['7 hari terakhir', '2026-03-09'], ['Bulan ini', '2026-03-01']],
            collect($respons->viewData('preset'))->map(fn ($p) => [$p['label'], $p['mulai']])->all(),
        );
        $this->assertSame(['2026-03-15'], collect($respons->viewData('preset'))->pluck('sampai')->unique()->values()->all());
        $respons->assertSee('href="' . e(route('laporan.penjualan', ['mulai' => '2026-03-09', 'sampai' => '2026-03-15'])) . '"', false);
        // Tanggal dimuat otomatis saat diubah: tidak ada tombol kirim biasa (hanya cadangan tanpa JavaScript).
        $respons->assertSee('data-report-filter', false)->assertSee('<noscript><button', false);
        $this->assertStringNotContainsString('with-arrow" type="submit">Tampilkan laporan', $respons->getContent());

        $this->assertSame(['Hari ini'], $aktif($tampil(['mulai' => '2026-03-15', 'sampai' => '2026-03-15'])));
        $this->assertSame(['7 hari terakhir'], $aktif($tampil(['mulai' => '2026-03-09', 'sampai' => '2026-03-15'])));
        $this->assertSame([], $aktif($tampil(['mulai' => '2026-03-02', 'sampai' => '2026-03-15'])));
        $this->assertSame([], $aktif($tampil(['mulai' => '2026-03-09', 'sampai' => '2026-03-14'])));
    }

    public function test_sales_report_period_button_for_seven_days_crosses_month_boundary(): void
    {
        $user = $this->createUser();
        $this->travelTo(Carbon::parse('2026-04-03 03:00:00', 'UTC'));

        $preset = collect($this->actingAs($user)->get(route('laporan.penjualan'))->viewData('preset'));
        $this->assertSame('2026-03-28', $preset->firstWhere('label', '7 hari terakhir')['mulai']);
        $this->assertSame('2026-04-01', $preset->firstWhere('label', 'Bulan ini')['mulai']);
    }

    public function test_item_analysis_groups_fast_medium_slow_and_unsold(): void
    {
        $user = $this->createUser();
        // Terjual 6,5,4,3,2,1 -> 6 barang: 2 Fast, 2 Medium, 2 Slow; satu barang tidak terjual.
        foreach (['A' => 6, 'B' => 5, 'C' => 4, 'D' => 3, 'E' => 2, 'F' => 1, 'G' => 0] as $kode => $qty) {
            $barang = $this->barangUmum("BRG-AN{$kode}", "Barang {$kode}");
            if ($qty > 0) {
                $this->createTransaction($user, "TRXAN{$kode}1", $this->wib('2026-01-10 10:00:00'), 'PENJUALAN', 'PENJUALAN_UMUM', $barang, $qty, 1000, $qty * 1000);
            }
        }
        // Di luar periode dan barang DRS tidak boleh ikut.
        $this->createTransaction($user, 'TRXANLUAR', $this->wib('2026-02-10 10:00:00'), 'PENJUALAN', 'PENJUALAN_UMUM', Barang::find('BRG-ANG'), 9, 1000, 9000);
        $drs = Barang::create(['id_barang' => 'BRG-ANDRS', 'nama_barang' => 'Galon', 'kategori_barang' => 'DRS', 'jenis' => 'DRS', 'batas_minimum' => 1]);
        BarangDrs::create(['id_barang' => $drs->id_barang, 'harga_isi' => 18000, 'harga_deposit' => 5000, 'stok_segel' => 3, 'stok_kosong' => 1]);
        $this->createTransaction($user, 'TRXANDRS1', $this->wib('2026-01-10 11:00:00'), 'PENJUALAN', 'DEPOSIT_DRS', $drs, 5, 18000, 90000);

        $respons = $this->actingAs($user)->get(route('laporan.analisis', ['mulai' => '2026-01-01', 'sampai' => '2026-01-31']))->assertOk();
        $baris = collect($respons->viewData('baris'));

        $this->assertSame(
            ['BRG-ANA' => 'FAST', 'BRG-ANB' => 'FAST', 'BRG-ANC' => 'MEDIUM', 'BRG-AND' => 'MEDIUM', 'BRG-ANE' => 'SLOW', 'BRG-ANF' => 'SLOW', 'BRG-ANG' => 'TIDAK_TERJUAL'],
            $baris->mapWithKeys(fn ($b) => [$b['barang']->id_barang => $b['status']])->all(),
        );
        $this->assertSame(['BRG-ANA', 'BRG-ANB', 'BRG-ANC', 'BRG-AND', 'BRG-ANE', 'BRG-ANF', 'BRG-ANG'], $baris->pluck('barang.id_barang')->all());
        $this->assertSame([1, 2, 3, 4, 5, 6, null], $baris->pluck('peringkat')->all());
        $this->assertSame(6, $baris->first()['terjual']);
        $this->assertEquals(6000, $baris->first()['nilai']);
        $this->assertSame(1, $baris->first()['frekuensi']);
        $this->assertEqualsWithDelta(6 / 21 * 100, $baris->first()['kontribusi'], 0.001);
        $this->assertSame(2, $respons->viewData('jumlahFast'));
        $this->assertSame(2, $respons->viewData('jumlahSlow'));
        $this->assertSame(1, $respons->viewData('jumlahTidakTerjual'));
        $this->assertTrue($respons->viewData('dataCukup'));
    }

    public function test_item_analysis_needs_three_sold_items_for_grouping(): void
    {
        $user = $this->createUser();
        $a = $this->barangUmum('BRG-AN1', 'Barang 1');
        $this->barangUmum('BRG-AN2', 'Barang 2');
        $this->createTransaction($user, 'TRXAN001', $this->wib('2026-01-10 10:00:00'), 'PENJUALAN', 'PENJUALAN_UMUM', $a, 2, 1000, 2000);

        $respons = $this->actingAs($user)->get(route('laporan.analisis', ['mulai' => '2026-01-01', 'sampai' => '2026-01-31']))->assertOk();

        $this->assertFalse($respons->viewData('dataCukup'));
        $this->assertSame(
            ['BRG-AN1' => null, 'BRG-AN2' => 'TIDAK_TERJUAL'],
            collect($respons->viewData('baris'))->mapWithKeys(fn ($b) => [$b['barang']->id_barang => $b['status']])->all(),
        );
        $respons->assertSee('Data belum cukup');
    }

    public function test_item_analysis_counts_transactions_and_validates_period(): void
    {
        $user = $this->createUser();
        $a = $this->barangUmum('BRG-ANX', 'Barang X');
        $this->createTransaction($user, 'TRXANX01', $this->wib('2026-01-10 10:00:00'), 'PENJUALAN', 'PENJUALAN_UMUM', $a, 2, 1000, 2000);
        $this->createTransaction($user, 'TRXANX02', $this->wib('2026-01-31 23:30:00'), 'PENJUALAN', 'PENJUALAN_UMUM', $a, 3, 1000, 3000);
        $this->createTransaction($user, 'TRXANX03', $this->wib('2026-02-01 00:30:00'), 'PENJUALAN', 'PENJUALAN_UMUM', $a, 7, 1000, 7000);

        $baris = collect($this->actingAs($user)->get(route('laporan.analisis', ['mulai' => '2026-01-01', 'sampai' => '2026-01-31']))->assertOk()->viewData('baris'))->first();
        $this->assertSame([5, 5000.0, 2], [$baris['terjual'], (float) $baris['nilai'], $baris['frekuensi']]);

        $this->actingAs($user)->get(route('laporan.analisis', ['mulai' => '2026-01-10', 'sampai' => '2026-01-05']))->assertSessionHasErrors('sampai');
        $this->get(route('laporan.analisis'))->assertOk()->assertViewHas('mulai')->assertViewHas('sampai');
    }

    public function test_kasir_ditolak_di_semua_laporan_dan_menu_laporan_tidak_tampil(): void
    {
        $kasir = $this->createKasir();
        $query = ['mulai' => '2026-01-01', 'sampai' => '2026-01-31'];

        foreach (['laporan.penjualan', 'laporan.analisis', 'laporan.drs'] as $rute) {
            $this->actingAs($kasir)->get(route($rute, $query))->assertForbidden();
            $this->actingAs($kasir)->get(route($rute))->assertForbidden();
        }

        $this->actingAs($kasir)->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Laporan Penjualan')
            ->assertDontSee('Laporan DRS')
            ->assertDontSee('data-nav-group="laporan"', false)
            ->assertDontSee(route('laporan.penjualan'), false)
            ->assertDontSee(route('laporan.drs'), false);
    }

    public function test_pemilik_membuka_laporan_dan_melihat_menu_laporan(): void
    {
        $pemilik = $this->createUser();
        $query = ['mulai' => '2026-01-01', 'sampai' => '2026-01-31'];

        foreach (['laporan.penjualan', 'laporan.analisis', 'laporan.drs'] as $rute) {
            $this->actingAs($pemilik)->get(route($rute, $query))->assertOk();
        }

        $this->actingAs($pemilik)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-nav-group="laporan"', false)
            ->assertSee('Laporan Penjualan')
            ->assertSee('Laporan DRS');
    }

    public function test_kasir_tetap_bisa_membuka_halaman_use_case_miliknya(): void
    {
        $kasir = $this->createKasir();

        foreach (['dashboard', 'barang.index', 'pelanggan.index', 'transaksi.create', 'restock.create', 'drs.index'] as $rute) {
            $this->actingAs($kasir)->get(route($rute))->assertOk();
        }
    }

    private function createKasir(): Pengguna
    {
        return Pengguna::create(['id_pengguna' => 'USR-' . uniqid(), 'nama' => 'Kasir', 'username' => 'kasir-' . uniqid(), 'password' => 'password', 'role' => 'KASIR']);
    }

    private function barangUmum(string $id, string $nama): Barang
    {
        $barang = Barang::create(['id_barang' => $id, 'nama_barang' => $nama, 'kategori_barang' => 'Sembako', 'jenis' => 'UMUM', 'batas_minimum' => 1]);
        BarangUmum::create(['id_barang' => $id, 'harga_beli' => 500, 'harga_jual' => 1000, 'margin' => 100, 'stok' => 10]);

        return $barang;
    }

    /** Waktu dinding toko (WIB) dalam zona penyimpanan data, seperti yang ditulis service lewat now(). */
    private function wib(string $waktu): Carbon
    {
        return Carbon::parse($waktu, 'Asia/Jakarta')->setTimezone(config('app.timezone'));
    }

    private function createBarangUmum(): Barang
    {
        $barang = Barang::create(['id_barang' => 'BRG-UMX', 'nama_barang' => 'Beras', 'kategori_barang' => 'Sembako', 'jenis' => 'UMUM', 'batas_minimum' => 1]);
        BarangUmum::create(['id_barang' => $barang->id_barang, 'harga_beli' => 500, 'harga_jual' => 1000, 'margin' => 100, 'stok' => 10]);

        return $barang;
    }

    private function createUser(): Pengguna
    {
        return Pengguna::create(['id_pengguna' => 'USR-' . uniqid(), 'nama' => 'Pemilik', 'username' => 'pemilik-' . uniqid(), 'password' => 'password', 'role' => 'PEMILIK']);
    }

    private function createTransaction(Pengguna $user, string $id, Carbon $tanggal, string $jenis, string $jenisDetail, Barang $barang, int $quantity, float $harga, float $subtotal, ?Pelanggan $pelanggan = null): void
    {
        $transaksi = Transaksi::create(['id_transaksi' => $id, 'id_pengguna' => $user->id_pengguna, 'id_pelanggan' => $pelanggan?->id_pelanggan, 'tanggal_transaksi' => $tanggal, 'jenis_transaksi' => $jenis, 'total_bayar' => $subtotal]);
        DetailTransaksi::create(['id_detail_trans' => $id . 'D', 'id_transaksi' => $id, 'id_barang' => $barang->id_barang, 'jenis_detail' => $jenisDetail, 'kuantitas' => $quantity, 'subtotal' => $subtotal, 'harga_satuan' => $harga, 'nilai_deposit_satuan' => $jenisDetail === 'DEPOSIT_DRS' || $jenisDetail === 'REFUND_DRS' ? 5000 : null]);
    }
}
