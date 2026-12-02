<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\BarangDrs;
use App\Models\BarangUmum;
use App\Models\Pengguna;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransactionTest extends TestCase
{
    use RefreshDatabase;

    public function test_checkout_reduces_stock_and_records_detail_atomically(): void
    {
        $user = $this->createUser();
        $barang = $this->createUmum('BRG-UMUM', 5);

        $this->actingAs($user)->post(route('transaksi.cart.add'), ['id_barang' => $barang->id_barang, 'jumlah' => 2])->assertRedirect();
        $this->actingAs($user)->post(route('transaksi.checkout'), ['jumlah_bayar' => 30000])->assertRedirect(route('transaksi.create'));

        $this->assertDatabaseHas('barang_umum', ['id_barang' => $barang->id_barang, 'stok' => 3]);
        $this->assertDatabaseHas('transaksi', ['id_pengguna' => $user->id_pengguna, 'jenis_transaksi' => 'PENJUALAN', 'total_bayar' => 28000]);
        $this->assertDatabaseHas('detail_transaksi', ['id_barang' => $barang->id_barang, 'jenis_detail' => 'PENJUALAN_UMUM', 'kuantitas' => 2]);
    }

    public function test_checkout_rejects_insufficient_stock_without_changing_stock(): void
    {
        $user = $this->createUser();
        $barang = $this->createUmum('BRG-STOK', 1);

        $this->actingAs($user)->post(route('transaksi.cart.add'), ['id_barang' => $barang->id_barang, 'jumlah' => 2]);
        $response = $this->actingAs($user)->from(route('transaksi.create'))->post(route('transaksi.checkout'), ['jumlah_bayar' => 30000]);

        $response->assertRedirect(route('transaksi.create'))->assertSessionHasErrors('checkout');
        $this->assertDatabaseHas('barang_umum', ['id_barang' => $barang->id_barang, 'stok' => 1]);
        $this->assertDatabaseCount('transaksi', 0);
    }

    public function test_cart_rejects_quantity_above_current_stock(): void
    {
        $user = $this->createUser();
        $barang = $this->createUmum('BRG-MAX', 2);

        $response = $this->actingAs($user)->from(route('transaksi.create'))->post(route('transaksi.cart.add'), ['id_barang' => $barang->id_barang, 'jumlah' => 3]);

        $response->assertRedirect(route('transaksi.create'))->assertSessionHasErrors('jumlah');
        $this->assertFalse(session()->has('cart_transaksi'));
    }

    public function test_json_pos_flow_searches_updates_cart_and_returns_receipt_url(): void
    {
        $user = $this->createUser();
        $barang = $this->createUmum('BRG-AJAX', 5);

        $this->actingAs($user)->getJson(route('transaksi.search', ['q' => 'Beras']))
            ->assertOk()
            ->assertJsonPath('products.0.id', $barang->id_barang);

        $this->actingAs($user)->postJson(route('transaksi.cart.add'), ['id_barang' => $barang->id_barang, 'jumlah' => 2])
            ->assertOk()
            ->assertJsonPath('items.0.quantity', 2)
            ->assertJsonPath('total', 28000);

        $this->actingAs($user)->patchJson(route('transaksi.cart.update', $barang->id_barang), ['jumlah' => 3])
            ->assertOk()
            ->assertJsonPath('items.0.quantity', 3)
            ->assertJsonPath('total', 42000);

        $checkout = $this->actingAs($user)->postJson(route('transaksi.checkout'), ['jumlah_bayar' => 50000])
            ->assertOk()
            ->assertJsonPath('total', 42000)
            ->assertJsonPath('kembalian', 8000);

        $this->get($checkout->json('receipt_url'))
            ->assertOk()
            ->assertSee('Beras')
            ->assertSee('Kasir')
            ->assertSee('Rp 42.000');
    }

    public function test_pos_search_can_find_product_by_barcode(): void
    {
        $user = $this->createUser();
        $barang = $this->createUmum('BRG-BARCODE', 5);
        $barang->update(['barcode' => '8991234567890']);

        $this->actingAs($user)->getJson(route('transaksi.search', ['q' => '8991234567890']))
            ->assertOk()
            ->assertJsonPath('products.0.id', $barang->id_barang);
    }

    public function test_checkout_json_rejects_payment_below_cart_total(): void
    {
        $user = $this->createUser();
        $barang = $this->createUmum('BRG-BAYAR', 5);

        $this->actingAs($user)->postJson(route('transaksi.cart.add'), ['id_barang' => $barang->id_barang, 'jumlah' => 1])->assertOk();

        $this->actingAs($user)->postJson(route('transaksi.checkout'), ['jumlah_bayar' => 1000])
            ->assertStatus(422)
            ->assertJsonValidationErrors('jumlah_bayar');

        $this->assertDatabaseCount('transaksi', 0);
    }

    public function test_restock_updates_umum_and_drs_stock(): void
    {
        $user = $this->createUser();
        $umum = $this->createUmum('BRG-RESTOCK', 2);
        $drs = Barang::create(['id_barang' => 'BRG-DRS', 'nama_barang' => 'Galon', 'kategori_barang' => 'DRS', 'jenis' => 'DRS', 'batas_minimum' => 2]);
        BarangDrs::create(['id_barang' => $drs->id_barang, 'harga_beli' => 15000, 'harga_isi' => 18000, 'harga_deposit' => 5000, 'stok_segel' => 1, 'stok_kosong' => 3]);

        // 1. Restock barang umum: stok 2 -> 5
        $this->actingAs($user)->post(route('restock.store'), ['id_barang' => $umum->id_barang, 'jumlah' => 3])->assertRedirect();

        // 2. Restock DRS isi ulang melebihi stok kosong (4 > 3) ditolak
        $this->actingAs($user)->from(route('restock.create'))->post(route('restock.store'), ['id_barang' => $drs->id_barang, 'jumlah' => 4, 'kondisi_drs' => 'isi_ulang'])
            ->assertRedirect(route('restock.create'))
            ->assertSessionHasErrors('jumlah');

        // 3. Restock DRS isi ulang 2 unit: segel 1 -> 3, kosong 3 -> 1, kemasan tetap 4
        $this->actingAs($user)->post(route('restock.store'), ['id_barang' => $drs->id_barang, 'jumlah' => 2, 'kondisi_drs' => 'isi_ulang'])->assertRedirect();
        $this->assertDatabaseHas('barang_drs', ['id_barang' => $drs->id_barang, 'stok_segel' => 3, 'stok_kosong' => 1, 'stok_kemasan' => 4]);

        // 4. Restock DRS kemasan baru 4 unit: segel 3 -> 7, kosong tetap 1, kemasan 4 -> 8
        $this->actingAs($user)->post(route('restock.store'), ['id_barang' => $drs->id_barang, 'jumlah' => 4, 'kondisi_drs' => 'kemasan'])->assertRedirect();

        $this->assertDatabaseHas('barang_umum', ['id_barang' => $umum->id_barang, 'stok' => 5]);
        $this->assertDatabaseHas('barang_drs', ['id_barang' => $drs->id_barang, 'stok_segel' => 7, 'stok_kosong' => 1, 'stok_kemasan' => 8]);
        $this->assertDatabaseCount('transaksi', 3);
    }

    public function test_cart_follows_current_price_and_checkout_charges_the_same_total(): void
    {
        $user = $this->createUser();
        $barang = $this->createUmum('BRG-HARGA', 10);

        $this->actingAs($user)->postJson(route('transaksi.cart.add'), ['id_barang' => $barang->id_barang, 'jumlah' => 2])
            ->assertOk()->assertJsonPath('total', 28000);

        // Pemilik menaikkan harga saat keranjang kasir masih terbuka.
        BarangUmum::where('id_barang', $barang->id_barang)->update(['harga_jual' => 15000]);

        // Halaman kasir menampilkan harga terbaru, bukan harga lama di session.
        $this->actingAs($user)->get(route('transaksi.create'))->assertOk()->assertSee('data-total="30000"', false);

        // Ubah jumlah juga memakai harga terbaru, sama dengan yang ditagih saat checkout.
        $this->actingAs($user)->patchJson(route('transaksi.cart.update', $barang->id_barang), ['jumlah' => 3])
            ->assertOk()->assertJsonPath('items.0.price', 15000)->assertJsonPath('total', 45000);

        $this->actingAs($user)->postJson(route('transaksi.checkout'), ['jumlah_bayar' => 45000])
            ->assertOk()->assertJsonPath('total', 45000)->assertJsonPath('kembalian', 0);
        $this->assertDatabaseHas('detail_transaksi', ['id_barang' => $barang->id_barang, 'kuantitas' => 3, 'harga_satuan' => 15000, 'subtotal' => 45000]);
    }

    public function test_payment_short_after_price_rise_is_rejected_and_returns_the_new_total(): void
    {
        $user = $this->createUser();
        $barang = $this->createUmum('BRG-NAIK', 10);
        $this->actingAs($user)->postJson(route('transaksi.cart.add'), ['id_barang' => $barang->id_barang, 'jumlah' => 2])->assertOk();

        BarangUmum::where('id_barang', $barang->id_barang)->update(['harga_jual' => 15000]);

        // Kasir menagih 28.000 sesuai layar lama; server memakai harga terbaru (30.000) dan mengirim total baru.
        $this->actingAs($user)->postJson(route('transaksi.checkout'), ['jumlah_bayar' => 28000])
            ->assertStatus(422)
            ->assertJsonValidationErrors('jumlah_bayar')
            ->assertJsonPath('cart.total', 30000);

        $this->assertDatabaseCount('transaksi', 0);
        $this->assertDatabaseHas('barang_umum', ['id_barang' => $barang->id_barang, 'stok' => 10]);
    }

    public function test_checkout_rejects_absurd_payment_amount_without_saving_a_transaction(): void
    {
        $user = $this->createUser();
        $barang = $this->createUmum('BRG-BESAR', 5);
        $this->actingAs($user)->postJson(route('transaksi.cart.add'), ['id_barang' => $barang->id_barang, 'jumlah' => 1])->assertOk();

        foreach (['1e400', str_repeat('9', 400), '1000000000000'] as $nominal) {
            $this->actingAs($user)->postJson(route('transaksi.checkout'), ['jumlah_bayar' => $nominal])
                ->assertStatus(422)
                ->assertJsonValidationErrors('jumlah_bayar');
        }

        $this->assertDatabaseCount('transaksi', 0);
        $this->assertDatabaseHas('barang_umum', ['id_barang' => $barang->id_barang, 'stok' => 5]);
    }

    public function test_failed_checkout_json_returns_fresh_cart_so_the_screen_can_resync(): void
    {
        $user = $this->createUser();
        $barang = $this->createUmum('BRG-SINKRON', 5);
        $this->actingAs($user)->postJson(route('transaksi.cart.add'), ['id_barang' => $barang->id_barang, 'jumlah' => 4])->assertOk();

        // Kasir lain menjual hampir semua stok.
        BarangUmum::where('id_barang', $barang->id_barang)->update(['stok' => 1]);

        $this->actingAs($user)->postJson(route('transaksi.checkout'), ['jumlah_bayar' => 100000])
            ->assertStatus(422)
            ->assertJsonValidationErrors('checkout')
            ->assertJsonPath('cart.items.0.quantity', 4)
            ->assertJsonPath('cart.items.0.stock', 1);

        $this->assertDatabaseCount('transaksi', 0);
        $this->assertDatabaseHas('barang_umum', ['id_barang' => $barang->id_barang, 'stok' => 1]);
    }

    public function test_checkout_names_the_item_that_is_no_longer_available(): void
    {
        $user = $this->createUser();
        $barang = $this->createUmum('BRG-HILANG', 5);
        $this->actingAs($user)->postJson(route('transaksi.cart.add'), ['id_barang' => $barang->id_barang, 'jumlah' => 1])->assertOk();

        BarangUmum::where('id_barang', $barang->id_barang)->delete();
        Barang::where('id_barang', $barang->id_barang)->delete();

        // Halaman kasir tetap terbuka walau barang di keranjang sudah dihapus.
        $this->actingAs($user)->get(route('transaksi.create'))->assertOk();

        $response = $this->actingAs($user)->postJson(route('transaksi.checkout'), ['jumlah_bayar' => 50000])->assertStatus(422);
        $this->assertStringContainsString('Beras', $response->json('errors.checkout.0'));
        $response->assertJsonPath('cart.items.0.id', 'BRG-HILANG');
        $this->assertDatabaseCount('transaksi', 0);
    }

    public function test_adding_an_item_that_is_not_sold_as_general_stock_returns_a_friendly_422(): void
    {
        $user = $this->createUser();
        $drs = Barang::create(['id_barang' => 'BRG-GALON', 'nama_barang' => 'Galon', 'kategori_barang' => 'DRS', 'jenis' => 'DRS', 'batas_minimum' => 2]);
        BarangDrs::create(['id_barang' => $drs->id_barang, 'harga_isi' => 18000, 'harga_deposit' => 5000, 'stok_segel' => 3, 'stok_kosong' => 0]);

        $this->actingAs($user)->postJson(route('transaksi.cart.add'), ['id_barang' => $drs->id_barang, 'jumlah' => 1])
            ->assertStatus(422)
            ->assertJsonValidationErrors('id_barang');
        $this->assertFalse(session()->has('cart_transaksi'));
    }

    private function createUser(): Pengguna
    {
        return Pengguna::create(['id_pengguna' => 'USR-' . uniqid(), 'nama' => 'Kasir', 'username' => 'kasir-' . uniqid(), 'password' => 'password', 'role' => 'KASIR']);
    }

    private function createUmum(string $id, int $stok): Barang
    {
        $barang = Barang::create(['id_barang' => $id, 'nama_barang' => 'Beras', 'kategori_barang' => 'Sembako', 'jenis' => 'UMUM', 'batas_minimum' => 2]);
        BarangUmum::create(['id_barang' => $id, 'harga_beli' => 10000, 'harga_jual' => 14000, 'margin' => 40, 'stok' => $stok]);
        return $barang;
    }
}
