<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\Pengguna;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MasterDataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['Sembako', 'Air Minum'] as $nama) {
            \App\Models\KategoriBarang::create(['nama_kategori' => $nama]);
        }
    }

    public function test_product_list_filters_type_and_shows_separate_drs_prices_and_stocks(): void
    {
        $owner = Pengguna::create([
            'id_pengguna' => 'USR-LIST-OWNER',
            'nama' => 'Pemilik',
            'username' => 'owner-product-list',
            'password' => 'password',
            'role' => 'PEMILIK',
        ]);

        $umum = Barang::create([
            'id_barang' => 'BRG-UMUM',
            'nama_barang' => 'Gula Pasir',
            'kategori_barang' => 'Sembako',
            'jenis' => 'UMUM',
            'batas_minimum' => 2,
        ]);
        $umum->umum()->create(['harga_beli' => 12000, 'harga_jual' => 15000, 'margin' => 25, 'stok' => 18]);

        $drs = Barang::create([
            'id_barang' => 'BRG-DRS',
            'nama_barang' => 'Galon Air',
            'kategori_barang' => 'Air Minum',
            'jenis' => 'DRS',
            'batas_minimum' => 2,
        ]);
        $drs->drs()->create(['harga_isi' => 18000, 'harga_deposit' => 50000, 'stok_segel' => 10, 'stok_kosong' => 6]);

        $this->actingAs($owner)->get(route('barang.index'))
            ->assertOk()
            ->assertSeeText('Gula Pasir')
            ->assertDontSeeText('Galon Air')
            ->assertSeeText('Harga Jual');

        $this->actingAs($owner)->get(route('barang.index', ['jenis' => 'DRS']))
            ->assertOk()
            ->assertSeeText('Galon Air')
            ->assertDontSeeText('Gula Pasir')
            ->assertSeeText('Harga Jual Isi')
            ->assertSeeText('Harga Deposit')
            ->assertSeeText('Stok Segel')
            ->assertSeeText('Stok Kosong')
            ->assertSeeText('Stok Kemasan')
            ->assertSeeText('Rp 18.000')
            ->assertSeeText('Rp 50.000')
            ->assertSee('<td class="num">10</td>', false)
            ->assertSee('<td class="num">6</td>', false)
            ->assertSee('<td class="num">16</td>', false)
            ->assertSee('10 segel \u00b7 6 kosong \u00b7 16 kemasan', false)
            ->assertDontSeeText('Harga Beli Isi');

        $this->actingAs($owner)->get(route('barang.index', ['jenis' => 'DRS', 'kategori' => 'Sembako']))
            ->assertOk()
            ->assertDontSeeText('Galon Air')
            ->assertDontSeeText('Gula Pasir')
            ->assertSeeText('Belum ada produk DRS');
    }

    public function test_owner_can_create_and_update_an_umum_product(): void
    {
        $owner = Pengguna::create([
            'id_pengguna' => 'USR-OWNER',
            'nama' => 'Pemilik',
            'username' => 'owner-master-data',
            'password' => 'password',
            'role' => 'PEMILIK',
        ]);

        $this->actingAs($owner)->post(route('barang.store'), [
            'id_barang' => 'ID-MANUAL-TIDAK-DIPAKAI',
            'nama_barang' => 'Gula Pasir',
            'kategori_barang' => 'Sembako',
            'jenis' => 'UMUM',
            'batas_minimum' => 5,
            'harga_beli' => 12000,
            'margin' => 16.67,
            'harga_jual' => 14000,
            'stok' => 20,
        ])->assertRedirect(route('barang.index'));

        $barang = \App\Models\Barang::with('umum')->findOrFail('BRG001');
        $this->assertDatabaseMissing('barang', ['id_barang' => 'ID-MANUAL-TIDAK-DIPAKAI']);
        $this->assertSame('14000.00', $barang->umum->harga_jual);
        $this->assertSame('16.67', $barang->umum->margin);

        $this->actingAs($owner)->put(route('barang.update', $barang), [
            'id_barang' => 'ID-LAIN-TIDAK-DIPAKAI',
            'nama_barang' => 'Gula Pasir Premium',
            'kategori_barang' => 'Sembako',
            'jenis' => 'UMUM',
            'batas_minimum' => 8,
            'harga_beli' => 13000,
            'margin' => 15.38,
            'harga_jual' => 15000,
            'stok' => 18,
        ])->assertRedirect(route('barang.index'));

        $this->assertDatabaseHas('barang', ['id_barang' => 'BRG001', 'nama_barang' => 'Gula Pasir Premium']);
        $this->assertDatabaseHas('barang_umum', ['id_barang' => 'BRG001', 'margin' => 15.38]);
        $this->assertDatabaseMissing('barang', ['id_barang' => 'ID-LAIN-TIDAK-DIPAKAI']);
    }

    public function test_restock_barcode_lookup_returns_product_or_not_registered_message(): void
    {
        $user = Pengguna::create([
            'id_pengguna' => 'USR-RESTOCK-SCAN',
            'nama' => 'Kasir',
            'username' => 'kasir-restock-scan',
            'password' => 'password',
            'role' => 'KASIR',
        ]);
        Barang::create([
            'id_barang' => 'BRG-SCAN',
            'nama_barang' => 'Minyak Goreng',
            'kategori_barang' => 'Sembako',
            'jenis' => 'UMUM',
            'batas_minimum' => 2,
            'barcode' => '8990000000001',
        ]);

        $this->actingAs($user)->getJson(route('restock.barcode', ['barcode' => '8990000000001']))
            ->assertOk()
            ->assertJsonPath('id_barang', 'BRG-SCAN')
            ->assertJsonPath('nama_barang', 'Minyak Goreng');

        $this->actingAs($user)->getJson(route('restock.barcode', ['barcode' => '8999999999999']))
            ->assertNotFound()
            ->assertJsonPath('message', 'Data barang belum terdaftar.');
    }
}
