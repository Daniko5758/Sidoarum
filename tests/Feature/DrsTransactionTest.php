<?php

namespace Tests\Feature;

use App\Models\AsetDepositAktif;
use App\Models\Barang;
use App\Models\BarangDrs;
use App\Models\Pelanggan;
use App\Models\Pengguna;
use App\Models\Transaksi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DrsTransactionTest extends TestCase
{
    use RefreshDatabase;

    public function test_drs_receipts_render_for_deposit_and_refund(): void
    {
        $user = $this->createUser();
        $barang = $this->createDrs();

        $this->actingAs($user)->post(route('drs.deposit'), [
            'id_barang' => $barang->id_barang,
            'jumlah' => 1,
            'nama_pelanggan' => 'Budi',
            'no_hp' => '08123456789',
        ])->assertRedirect();

        $deposit = Transaksi::whereHas('detail', fn ($query) => $query->where('jenis_detail', 'DEPOSIT_DRS'))->firstOrFail();
        $this->actingAs($user)->get(route('drs.receipt', $deposit->id_transaksi))
            ->assertOk()
            ->assertSeeText('Struk Deposit DRS')
            ->assertSeeText('Rp 18.000 / item')
            ->assertSeeText('+ deposit Rp 5.000 / item')
            ->assertSeeText('Rp 23.000');

        $pelanggan = Pelanggan::where('no_hp', '08123456789')->firstOrFail();
        $this->actingAs($user)->post(route('drs.refund'), [
            'id_pelanggan' => $pelanggan->id_pelanggan,
            'id_barang' => $barang->id_barang,
            'jumlah' => 1,
            'kemasan_layak' => 1,
        ])->assertRedirect();

        $refund = Transaksi::where('jenis_transaksi', 'REFUND')->firstOrFail();
        $this->actingAs($user)->get(route('drs.receipt', $refund->id_transaksi))
            ->assertOk()
            ->assertSeeText('Struk Refund Deposit')
            ->assertSeeText('Nilai deposit historis');
    }

    public function test_deposit_records_active_asset_and_refund_uses_historical_value(): void
    {
        $user = $this->createUser();
        $barang = $this->createDrs();

        $this->actingAs($user)->post(route('drs.deposit'), ['id_barang' => $barang->id_barang, 'jumlah' => 2, 'nama_pelanggan' => 'Budi', 'no_hp' => '08123456789'])->assertRedirect();
        $pelanggan = Pelanggan::where('no_hp', '08123456789')->firstOrFail();
        $barang->drs->update(['harga_deposit' => 7000]);

        $this->actingAs($user)->post(route('drs.refund'), ['id_pelanggan' => $pelanggan->id_pelanggan, 'id_barang' => $barang->id_barang, 'jumlah' => 1, 'kemasan_layak' => 1])->assertRedirect();

        $this->assertDatabaseHas('barang_drs', ['id_barang' => $barang->id_barang, 'stok_segel' => 3, 'stok_kosong' => 1, 'stok_kemasan' => 4]);
        $this->assertDatabaseHas('aset_deposit_aktif', ['id_pelanggan' => $pelanggan->id_pelanggan, 'id_barang' => $barang->id_barang, 'kuantitas_aktif' => 1, 'nilai_deposit_satuan' => 5000]);
        $this->assertDatabaseHas('transaksi', ['jenis_transaksi' => 'REFUND', 'total_bayar' => 5000]);
    }

    public function test_tukar_requires_layak_package_and_moves_sealed_stock_to_empty_stock(): void
    {
        $user = $this->createUser();
        $barang = $this->createDrs();

        $response = $this->actingAs($user)->from(route('drs.index'))->post(route('drs.tukar'), ['id_barang' => $barang->id_barang, 'jumlah' => 1]);
        $response->assertRedirect(route('drs.index'))->assertSessionHasErrors('kemasan_layak');
        $this->assertDatabaseHas('barang_drs', ['id_barang' => $barang->id_barang, 'stok_segel' => 5, 'stok_kosong' => 0, 'stok_kemasan' => 5]);

        $this->actingAs($user)->post(route('drs.tukar'), ['id_barang' => $barang->id_barang, 'jumlah' => 2, 'kemasan_layak' => 1])->assertRedirect();
        $this->assertDatabaseHas('barang_drs', ['id_barang' => $barang->id_barang, 'stok_segel' => 3, 'stok_kosong' => 2, 'stok_kemasan' => 5]);
    }

    public function test_refund_can_process_multiple_active_assets_and_returns_historical_quote(): void
    {
        $user = $this->createUser();
        $galon = $this->createDrs();
        $lpg = Barang::create(['id_barang' => 'BRG-LPG', 'nama_barang' => 'LPG 3 Kg', 'kategori_barang' => 'DRS', 'jenis' => 'DRS', 'batas_minimum' => 2]);
        BarangDrs::create(['id_barang' => $lpg->id_barang, 'harga_isi' => 23000, 'harga_deposit' => 7000, 'stok_segel' => 5, 'stok_kosong' => 0]);

        $this->actingAs($user)->post(route('drs.deposit'), ['id_barang' => $galon->id_barang, 'jumlah' => 2, 'nama_pelanggan' => 'Budi', 'no_hp' => '08123456789'])->assertRedirect();
        $pelanggan = Pelanggan::where('no_hp', '08123456789')->firstOrFail();
        $this->actingAs($user)->post(route('drs.deposit'), ['id_barang' => $lpg->id_barang, 'jumlah' => 2, 'id_pelanggan' => $pelanggan->id_pelanggan])->assertRedirect();

        $items = [
            ['id_barang' => $galon->id_barang, 'jumlah' => 1],
            ['id_barang' => $lpg->id_barang, 'jumlah' => 1],
        ];
        $this->actingAs($user)->postJson(route('drs.refund.quote'), ['id_pelanggan' => $pelanggan->id_pelanggan, 'refund_items' => $items])
            ->assertOk()
            ->assertJsonPath('total', 12000);

        $response = $this->actingAs($user)->post(route('drs.refund'), ['id_pelanggan' => $pelanggan->id_pelanggan, 'refund_items' => $items, 'kemasan_layak' => 1]);
        $response->assertRedirect(route('drs.index'))->assertSessionHas('drs_success');
        $this->assertDatabaseHas('barang_drs', ['id_barang' => $galon->id_barang, 'stok_kosong' => 1]);
        $this->assertDatabaseHas('barang_drs', ['id_barang' => $lpg->id_barang, 'stok_kosong' => 1]);
        $this->assertDatabaseHas('aset_deposit_aktif', ['id_pelanggan' => $pelanggan->id_pelanggan, 'id_barang' => $galon->id_barang, 'kuantitas_aktif' => 1]);
        $this->assertDatabaseHas('aset_deposit_aktif', ['id_pelanggan' => $pelanggan->id_pelanggan, 'id_barang' => $lpg->id_barang, 'kuantitas_aktif' => 1]);
        $this->assertDatabaseCount('detail_transaksi', 4);
    }

    public function test_refund_uses_oldest_asset_first_and_breaks_date_ties_by_id(): void
    {
        $user = $this->createUser();
        $barang = $this->createDrs();

        $this->actingAs($user)->post(route('drs.deposit'), ['id_barang' => $barang->id_barang, 'jumlah' => 1, 'nama_pelanggan' => 'Budi', 'no_hp' => '08123456789'])->assertRedirect();
        $barang->drs->update(['harga_deposit' => 7000]);
        $pelanggan = Pelanggan::where('no_hp', '08123456789')->firstOrFail();
        $this->actingAs($user)->post(route('drs.deposit'), ['id_barang' => $barang->id_barang, 'jumlah' => 1, 'id_pelanggan' => $pelanggan->id_pelanggan])->assertRedirect();

        // Dua deposit di detik yang sama: urutan harus tetap pasti (id_deposit), bukan urutan simpan acak.
        $aset = AsetDepositAktif::orderBy('nilai_deposit_satuan')->get();
        $this->assertCount(2, $aset);
        DB::table('aset_deposit_aktif')->update(['tanggal_deposit' => '2026-11-01 10:00:00']);
        DB::table('aset_deposit_aktif')->where('id_deposit', $aset[0]->id_deposit)->update(['id_deposit' => 'AST-Z']);
        DB::table('aset_deposit_aktif')->where('id_deposit', $aset[1]->id_deposit)->update(['id_deposit' => 'AST-A']);

        $this->actingAs($user)->post(route('drs.refund'), ['id_pelanggan' => $pelanggan->id_pelanggan, 'id_barang' => $barang->id_barang, 'jumlah' => 1, 'kemasan_layak' => 1])->assertRedirect();

        $this->assertDatabaseHas('transaksi', ['jenis_transaksi' => 'REFUND', 'total_bayar' => 7000]);
        $this->assertDatabaseHas('aset_deposit_aktif', ['id_deposit' => 'AST-A', 'kuantitas_aktif' => 0]);
        $this->assertDatabaseHas('aset_deposit_aktif', ['id_deposit' => 'AST-Z', 'kuantitas_aktif' => 1]);
    }

    public function test_refund_locks_sealed_stock_row_before_asset_rows_like_deposit_does(): void
    {
        $user = $this->createUser();
        $barang = $this->createDrs();
        $this->actingAs($user)->post(route('drs.deposit'), ['id_barang' => $barang->id_barang, 'jumlah' => 2, 'nama_pelanggan' => 'Budi', 'no_hp' => '08123456789'])->assertRedirect();
        $pelanggan = Pelanggan::where('no_hp', '08123456789')->firstOrFail();

        $urutan = [];
        DB::listen(function ($query) use (&$urutan): void {
            if (str_contains($query->sql, 'from "barang_drs"')) $urutan[] = 'barang_drs';
            if (str_contains($query->sql, 'from "aset_deposit_aktif"')) $urutan[] = 'aset';
        });
        $this->actingAs($user)->post(route('drs.refund'), ['id_pelanggan' => $pelanggan->id_pelanggan, 'id_barang' => $barang->id_barang, 'jumlah' => 1, 'kemasan_layak' => 1])->assertRedirect();

        // Deposit mengunci barang_drs lebih dulu; refund harus memakai urutan yang sama agar tidak saling buntu (deadlock).
        $this->assertNotEmpty($urutan);
        $this->assertSame('barang_drs', $urutan[0]);
    }

    public function test_refund_detail_subtotals_are_rounded_and_match_total(): void
    {
        $user = $this->createUser();
        $barang = $this->createDrs();
        $barang->drs->update(['harga_deposit' => 0.10]);
        $this->actingAs($user)->post(route('drs.deposit'), ['id_barang' => $barang->id_barang, 'jumlah' => 3, 'nama_pelanggan' => 'Budi', 'no_hp' => '08123456789'])->assertRedirect();
        $pelanggan = Pelanggan::where('no_hp', '08123456789')->firstOrFail();

        $this->actingAs($user)->post(route('drs.refund'), ['id_pelanggan' => $pelanggan->id_pelanggan, 'id_barang' => $barang->id_barang, 'jumlah' => 3, 'kemasan_layak' => 1])->assertRedirect();

        $detail = DB::table('detail_transaksi')->where('jenis_detail', 'REFUND_DRS')->first();
        $this->assertSame(0.3, (float) $detail->subtotal);
        $this->assertSame(0.3, (float) DB::table('transaksi')->where('jenis_transaksi', 'REFUND')->value('total_bayar'));
    }

    public function test_refund_cannot_use_other_customers_assets_or_exceed_active_quantity(): void
    {
        $user = $this->createUser();
        $barang = $this->createDrs();
        $this->actingAs($user)->post(route('drs.deposit'), ['id_barang' => $barang->id_barang, 'jumlah' => 2, 'nama_pelanggan' => 'Budi', 'no_hp' => '08123456789'])->assertRedirect();
        $budi = Pelanggan::where('no_hp', '08123456789')->firstOrFail();
        $sari = Pelanggan::create(['nama_pelanggan' => 'Sari', 'no_hp' => '08999999999']);

        $this->actingAs($user)->from(route('drs.index'))->post(route('drs.refund'), ['id_pelanggan' => $sari->id_pelanggan, 'id_barang' => $barang->id_barang, 'jumlah' => 1, 'kemasan_layak' => 1])
            ->assertRedirect(route('drs.index'))->assertSessionHasErrors('refund_items');
        $this->actingAs($user)->from(route('drs.index'))->post(route('drs.refund'), ['id_pelanggan' => $budi->id_pelanggan, 'id_barang' => $barang->id_barang, 'jumlah' => 3, 'kemasan_layak' => 1])
            ->assertRedirect(route('drs.index'))->assertSessionHasErrors('refund_items');

        $this->assertDatabaseHas('aset_deposit_aktif', ['id_pelanggan' => $budi->id_pelanggan, 'kuantitas_aktif' => 2]);
        $this->assertDatabaseHas('barang_drs', ['id_barang' => $barang->id_barang, 'stok_segel' => 3, 'stok_kosong' => 0]);
        $this->assertDatabaseMissing('transaksi', ['jenis_transaksi' => 'REFUND']);

        // Setelah habis direfund, refund kedua ditolak.
        $this->actingAs($user)->post(route('drs.refund'), ['id_pelanggan' => $budi->id_pelanggan, 'id_barang' => $barang->id_barang, 'jumlah' => 2, 'kemasan_layak' => 1])->assertRedirect();
        $this->actingAs($user)->from(route('drs.index'))->post(route('drs.refund'), ['id_pelanggan' => $budi->id_pelanggan, 'id_barang' => $barang->id_barang, 'jumlah' => 1, 'kemasan_layak' => 1])
            ->assertSessionHasErrors('refund_items');
        $this->assertDatabaseHas('barang_drs', ['id_barang' => $barang->id_barang, 'stok_kosong' => 2]);
    }

    public function test_deposit_and_tukar_reject_bad_quantity_missing_customer_and_insufficient_stock(): void
    {
        $user = $this->createUser();
        $barang = $this->createDrs();
        $pelanggan = Pelanggan::create(['nama_pelanggan' => 'Budi', 'no_hp' => '08123456789']);

        foreach ([0, -1, '1.5', 'abc', ''] as $jumlah) {
            $this->actingAs($user)->post(route('drs.deposit'), ['id_barang' => $barang->id_barang, 'jumlah' => $jumlah, 'id_pelanggan' => $pelanggan->id_pelanggan])->assertSessionHasErrors('jumlah');
            $this->actingAs($user)->post(route('drs.tukar'), ['id_barang' => $barang->id_barang, 'jumlah' => $jumlah, 'kemasan_layak' => 1])->assertSessionHasErrors('jumlah');
        }
        // Deposit wajib teridentifikasi pelanggannya.
        $this->actingAs($user)->post(route('drs.deposit'), ['id_barang' => $barang->id_barang, 'jumlah' => 1])->assertSessionHasErrors(['nama_pelanggan', 'no_hp']);
        // Stok segel tidak boleh negatif.
        $this->actingAs($user)->post(route('drs.deposit'), ['id_barang' => $barang->id_barang, 'jumlah' => 6, 'id_pelanggan' => $pelanggan->id_pelanggan])->assertSessionHasErrors('jumlah');
        $this->actingAs($user)->post(route('drs.tukar'), ['id_barang' => $barang->id_barang, 'jumlah' => 6, 'kemasan_layak' => 1])->assertSessionHasErrors('jumlah');

        $this->assertDatabaseHas('barang_drs', ['id_barang' => $barang->id_barang, 'stok_segel' => 5, 'stok_kosong' => 0]);
        $this->assertDatabaseCount('transaksi', 0);
        $this->assertDatabaseCount('aset_deposit_aktif', 0);
    }

    public function test_drs_endpoints_reject_array_ids_instead_of_failing_with_server_error(): void
    {
        $user = $this->createUser();
        $barang = $this->createDrs();
        $pelanggan = Pelanggan::create(['nama_pelanggan' => 'Budi', 'no_hp' => '08123456789']);

        $this->actingAs($user)->postJson(route('drs.refund.quote'), ['id_pelanggan' => [$pelanggan->id_pelanggan], 'refund_items' => [['id_barang' => $barang->id_barang, 'jumlah' => 1]]])
            ->assertStatus(422)->assertJsonValidationErrors('id_pelanggan');
        $this->actingAs($user)->postJson(route('drs.refund.quote'), ['id_pelanggan' => $pelanggan->id_pelanggan, 'refund_items' => [['id_barang' => [$barang->id_barang], 'jumlah' => 1]]])
            ->assertStatus(422)->assertJsonValidationErrors('refund_items.0.id_barang');
        $this->actingAs($user)->postJson(route('drs.deposit'), ['id_barang' => [$barang->id_barang], 'jumlah' => 1, 'id_pelanggan' => $pelanggan->id_pelanggan])
            ->assertStatus(422)->assertJsonValidationErrors('id_barang');
        $this->actingAs($user)->postJson(route('drs.tukar'), ['id_barang' => [$barang->id_barang], 'jumlah' => 1, 'kemasan_layak' => 1])
            ->assertStatus(422)->assertJsonValidationErrors('id_barang');
    }

    public function test_tukar_receipt_shows_only_filling_price_without_deposit_line(): void
    {
        $user = $this->createUser();
        $barang = $this->createDrs();
        $this->actingAs($user)->post(route('drs.tukar'), ['id_barang' => $barang->id_barang, 'jumlah' => 2, 'kemasan_layak' => 1])->assertRedirect();

        $tukar = Transaksi::whereHas('detail', fn ($query) => $query->where('jenis_detail', 'TUKAR_DRS'))->firstOrFail();
        $this->actingAs($user)->get(route('drs.receipt', $tukar->id_transaksi))
            ->assertOk()
            ->assertSeeText('Struk Tukar Kemasan')
            ->assertSeeText('Rp 36.000')
            ->assertDontSeeText('+ deposit');
    }

    public function test_deposit_form_restores_customer_label_and_product_after_server_rejection(): void
    {
        $user = $this->createUser();
        $barang = $this->createDrs();
        $pelanggan = Pelanggan::create(['nama_pelanggan' => 'Budi', 'no_hp' => '08123456789']);

        $this->actingAs($user)->from(route('drs.index'))->post(route('drs.deposit'), ['jenis_transaksi_drs' => 'deposit', 'id_barang' => $barang->id_barang, 'jumlah' => 99, 'id_pelanggan' => $pelanggan->id_pelanggan])
            ->assertRedirect(route('drs.index'))->assertSessionHasErrors('jumlah');

        // id pelanggan tersembunyi harus ikut dengan label yang terlihat; kalau tidak, pelanggan baru yang diketik kasir diam-diam diabaikan server.
        $html = $this->get(route('drs.index'))->assertOk()
            ->assertSee('data-customer-id="deposit" value="' . $pelanggan->id_pelanggan . '"', false)
            ->assertSee('data-customer-label="deposit">Budi · 08123456789<', false)
            ->assertSee('data-customer-id="refund" value=""', false)
            ->assertSee('selected data-stok-segel="5"', false)
            ->getContent();
        // Seperti setelah memilih pelanggan terdaftar: kolom pelanggan baru disembunyikan dan dinonaktifkan.
        $this->assertMatchesRegularExpression('/data-deposit-new-customer\s+hidden/', $html);
        $this->assertMatchesRegularExpression('/id="deposit_nama"[^>]*\sdisabled/', $html);
        $this->assertMatchesRegularExpression('/id="deposit_hp"[^>]*\sdisabled/', $html);
    }

    public function test_refund_form_restores_customer_label_after_server_rejection(): void
    {
        $user = $this->createUser();
        $barang = $this->createDrs();
        $pelanggan = Pelanggan::create(['nama_pelanggan' => 'Budi', 'no_hp' => '08123456789']);

        $this->actingAs($user)->from(route('drs.index'))->post(route('drs.refund'), ['jenis_transaksi_drs' => 'refund', 'id_pelanggan' => $pelanggan->id_pelanggan, 'id_barang' => $barang->id_barang, 'jumlah' => 1, 'kemasan_layak' => 1])
            ->assertRedirect(route('drs.index'))->assertSessionHasErrors('refund_items');

        $this->get(route('drs.index'))->assertOk()
            ->assertSee('data-customer-id="refund" value="' . $pelanggan->id_pelanggan . '"', false)
            ->assertSee('data-customer-label="refund">Budi · 08123456789<', false)
            ->assertSee('data-customer-id="deposit" value=""', false);
    }

    public function test_drs_index_without_previous_input_shows_empty_customer_selection(): void
    {
        $user = $this->createUser();
        $this->createDrs();

        $this->actingAs($user)->get(route('drs.index'))->assertOk()
            ->assertSee('data-customer-label="deposit">Belum dipilih<', false)
            ->assertSee('data-customer-label="refund">Belum dipilih<', false)
            ->assertSeeText('Pelanggan berdeposit')
            ->assertSeeText('Nilai deposit aktif')
            ->assertDontSee('<span>Stok segel</span>', false)
            ->assertDontSee('<span>Kemasan kosong</span>', false);
    }

    private function createUser(): Pengguna
    {
        return Pengguna::create(['id_pengguna' => 'USR-' . uniqid(), 'nama' => 'Kasir', 'username' => 'kasir-' . uniqid(), 'password' => 'password', 'role' => 'KASIR']);
    }

    private function createDrs(): Barang
    {
        $barang = Barang::create(['id_barang' => 'BRG-DRS', 'nama_barang' => 'Galon', 'kategori_barang' => 'DRS', 'jenis' => 'DRS', 'batas_minimum' => 2]);
        BarangDrs::create(['id_barang' => $barang->id_barang, 'harga_isi' => 18000, 'harga_deposit' => 5000, 'stok_segel' => 5, 'stok_kosong' => 0]);
        return $barang->load('drs');
    }
}
