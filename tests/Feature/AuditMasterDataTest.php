<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\BarangDrs;
use App\Models\BarangUmum;
use App\Models\Pengguna;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Tes hasil audit bug: login, pengguna, barang, dan restock.
 */
class AuditMasterDataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['Sembako', 'Air', 'X'] as $nama) {
            \App\Models\KategoriBarang::create(['nama_kategori' => $nama]);
        }
    }

    public function test_barang_ditolak_bila_kategori_tidak_ada_di_tabel_kategori(): void
    {
        $pemilik = $this->pemilik();

        $this->actingAs($pemilik)->from(route('barang.create'))->post(route('barang.store'), $this->dataUmum(['kategori_barang' => 'TidakAda']))
            ->assertRedirect(route('barang.create'))->assertSessionHasErrors('kategori_barang');
        $this->assertDatabaseMissing('barang', ['kategori_barang' => 'TidakAda']);
    }

    public function test_nomor_hp_pelanggan_harus_berupa_angka(): void
    {
        $kasir = $this->kasir();

        foreach (['abcdef', '123', '0812 3456 7890', '08123456789012345678'] as $hp) {
            $this->actingAs($kasir)->from(route('pelanggan.index'))->post(route('pelanggan.store'), ['nama_pelanggan' => 'Uji', 'no_hp' => $hp])->assertSessionHasErrors('no_hp');
        }
        $this->actingAs($kasir)->post(route('pelanggan.store'), ['nama_pelanggan' => 'Uji', 'no_hp' => '+6281234567890'])->assertSessionDoesntHaveErrors();
        $this->assertDatabaseHas('pelanggan', ['no_hp' => '+6281234567890']);
    }

    private function pemilik(string $id = 'USR001', string $username = 'pemilik'): Pengguna
    {
        return Pengguna::create([
            'id_pengguna' => $id,
            'nama' => 'Pemilik Toko',
            'username' => $username,
            'password' => Hash::make('password-rahasia'),
            'role' => 'PEMILIK',
        ]);
    }

    private function kasir(string $id = 'USR002', string $username = 'kasir'): Pengguna
    {
        return Pengguna::create([
            'id_pengguna' => $id,
            'nama' => 'Kasir Toko',
            'username' => $username,
            'password' => Hash::make('password-rahasia'),
            'role' => 'KASIR',
        ]);
    }

    private function barangUmum(string $id = 'BRG001', int $stok = 10): Barang
    {
        $barang = Barang::create(['id_barang' => $id, 'nama_barang' => 'Gula', 'kategori_barang' => 'Sembako', 'jenis' => 'UMUM', 'batas_minimum' => 2]);
        BarangUmum::create(['id_barang' => $id, 'harga_beli' => 10000, 'harga_jual' => 12000, 'margin' => 20, 'stok' => $stok]);

        return $barang;
    }

    private function dataUmum(array $ganti = []): array
    {
        return array_merge([
            'nama_barang' => 'Gula',
            'kategori_barang' => 'Sembako',
            'jenis' => 'UMUM',
            'batas_minimum' => 2,
            'harga_beli' => 10000,
            'margin' => 20,
            'harga_jual' => 12000,
            'stok' => 10,
        ], $ganti);
    }

    // ---------- Login ----------

    public function test_halaman_login_tanpa_ingat_saya_dan_login_tetap_berhasil(): void
    {
        $this->pemilik();

        $this->get(route('login'))->assertOk()->assertDontSee('Ingat saya');

        $this->post(route('login.store'), [
            'username' => 'pemilik',
            'password' => 'password-rahasia',
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs(Pengguna::first());
    }

    // ---------- Peran: ubah/hapus barang, kategori, dan hapus pelanggan hanya PEMILIK ----------

    public function test_kasir_tidak_bisa_menambah_mengubah_atau_menghapus_barang(): void
    {
        $this->pemilik();
        $kasir = $this->kasir();
        $barang = $this->barangUmum('BRG001', 10);

        $this->actingAs($kasir)->get(route('barang.create'))->assertForbidden();
        $this->actingAs($kasir)->post(route('barang.store'), $this->dataUmum())->assertForbidden();
        $this->actingAs($kasir)->get(route('barang.edit', $barang))->assertForbidden();
        $this->actingAs($kasir)->put(route('barang.update', $barang), $this->dataUmum(['harga_jual' => 99000, 'stok' => 999]))->assertForbidden();
        $this->actingAs($kasir)->delete(route('barang.destroy', $barang))->assertForbidden();

        $this->assertDatabaseHas('barang_umum', ['id_barang' => 'BRG001', 'harga_jual' => 12000, 'stok' => 10]);
        $this->assertDatabaseHas('barang', ['id_barang' => 'BRG001']);
        $this->assertDatabaseCount('barang', 1);
    }

    public function test_kasir_tidak_bisa_mengelola_kategori(): void
    {
        $this->pemilik();
        $kasir = $this->kasir();

        $this->actingAs($kasir)->get(route('barang.kategori.index'))->assertForbidden();
        $this->actingAs($kasir)->post(route('barang.kategori.store'), ['nama_kategori' => 'Baru'])->assertForbidden();
        $this->assertDatabaseMissing('kategori_barang', ['nama_kategori' => 'Baru']);
    }

    public function test_kasir_boleh_melihat_daftar_produk_tanpa_tombol_ubah(): void
    {
        $this->pemilik();
        $kasir = $this->kasir();
        $this->barangUmum('BRG001', 10);

        $this->actingAs($kasir)->get(route('barang.index'))
            ->assertOk()
            ->assertSee('Gula')
            ->assertDontSee('Tambah produk')
            ->assertDontSee('Kelola kategori')
            ->assertDontSee('Hapus Gula');

        $this->actingAs($this->pemilik('USR003', 'pemilik-lain'))->get(route('barang.index'))
            ->assertOk()
            ->assertSee('Tambah produk')
            ->assertSee('Kelola kategori')
            ->assertSee('Hapus Gula');
    }

    public function test_pemilik_masih_bisa_mengubah_barang_dan_mengelola_kategori(): void
    {
        $pemilik = $this->pemilik();
        $barang = $this->barangUmum('BRG001', 10);

        $this->actingAs($pemilik)->get(route('barang.create'))->assertOk();
        $this->actingAs($pemilik)->get(route('barang.kategori.index'))->assertOk();
        $this->actingAs($pemilik)->put(route('barang.update', $barang), $this->dataUmum(['harga_jual' => 13000, 'stok' => 12]))
            ->assertRedirect(route('barang.index'));

        $this->assertDatabaseHas('barang_umum', ['id_barang' => 'BRG001', 'harga_jual' => 13000, 'stok' => 12]);
    }

    public function test_kasir_boleh_mencatat_dan_mengubah_pelanggan_tetapi_tidak_menghapus(): void
    {
        $this->pemilik();
        $kasir = $this->kasir();

        $this->actingAs($kasir)->post(route('pelanggan.store'), ['nama_pelanggan' => 'Bu Sari', 'no_hp' => '081234567890'])->assertRedirect();
        $pelanggan = \App\Models\Pelanggan::where('no_hp', '081234567890')->firstOrFail();

        $this->actingAs($kasir)->put(route('pelanggan.update', $pelanggan), ['nama_pelanggan' => 'Bu Sari Baru', 'no_hp' => '081234567890'])->assertRedirect();
        $this->assertDatabaseHas('pelanggan', ['id_pelanggan' => $pelanggan->id_pelanggan, 'nama_pelanggan' => 'Bu Sari Baru']);

        $this->actingAs($kasir)->delete(route('pelanggan.destroy', $pelanggan))->assertForbidden();
        $this->assertDatabaseHas('pelanggan', ['id_pelanggan' => $pelanggan->id_pelanggan]);

        $this->actingAs($this->pemilik('USR003', 'pemilik-lain'))->delete(route('pelanggan.destroy', $pelanggan))->assertRedirect();
        $this->assertDatabaseMissing('pelanggan', ['id_pelanggan' => $pelanggan->id_pelanggan]);
    }

    public function test_login_dibatasi_setelah_terlalu_banyak_percobaan_gagal(): void
    {
        $this->pemilik();

        for ($i = 0; $i < 5; $i++) {
            $this->from(route('login'))->post(route('login.store'), ['username' => 'pemilik', 'password' => 'salah'])
                ->assertSessionHasErrors('username');
        }

        // Percobaan ke-6 ditolak walau password benar.
        $this->from(route('login'))->post(route('login.store'), ['username' => 'pemilik', 'password' => 'password-rahasia'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('username');
        $this->assertGuest();
    }

    public function test_login_berhasil_menghapus_hitungan_gagal(): void
    {
        $this->pemilik();

        for ($i = 0; $i < 4; $i++) {
            $this->post(route('login.store'), ['username' => 'pemilik', 'password' => 'salah']);
        }
        $this->post(route('login.store'), ['username' => 'pemilik', 'password' => 'password-rahasia'])
            ->assertRedirect(route('dashboard'));
        $this->post(route('logout'));

        for ($i = 0; $i < 4; $i++) {
            $this->post(route('login.store'), ['username' => 'pemilik', 'password' => 'salah']);
        }
        $this->post(route('login.store'), ['username' => 'pemilik', 'password' => 'password-rahasia'])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticated();
    }

    // ---------- Pengguna ----------

    public function test_pemilik_terakhir_tidak_bisa_menurunkan_perannya_sendiri(): void
    {
        $pemilik = $this->pemilik();

        $this->actingAs($pemilik)->from(route('pengguna.edit', $pemilik))->put(route('pengguna.update', $pemilik), [
            'nama' => 'Pemilik Toko',
            'username' => 'pemilik',
            'role' => 'KASIR',
        ])->assertRedirect(route('pengguna.edit', $pemilik))->assertSessionHas('error');

        $this->assertSame('PEMILIK', $pemilik->fresh()->role);
    }

    public function test_pemilik_boleh_menurunkan_pemilik_lain_bila_masih_ada_pemilik(): void
    {
        $pemilik = $this->pemilik();
        $lain = $this->pemilik('USR003', 'pemilik2');

        $this->actingAs($pemilik)->put(route('pengguna.update', $lain), [
            'nama' => 'Pemilik Dua',
            'username' => 'pemilik2',
            'role' => 'KASIR',
        ])->assertRedirect(route('pengguna.index'));

        $this->assertSame('KASIR', $lain->fresh()->role);
        $this->assertSame('PEMILIK', $pemilik->fresh()->role);
    }

    public function test_ubah_pengguna_tanpa_password_mempertahankan_password_lama(): void
    {
        $pemilik = $this->pemilik();
        $kasir = $this->kasir();
        $hashLama = $kasir->password;

        $this->actingAs($pemilik)->put(route('pengguna.update', $kasir), [
            'nama' => 'Kasir Baru',
            'username' => 'kasir',
            'password' => '',
            'role' => 'KASIR',
        ])->assertRedirect(route('pengguna.index'));

        $this->assertSame($hashLama, $kasir->fresh()->password);
        $this->assertSame('Kasir Baru', $kasir->fresh()->nama);
    }

    // ---------- Barang ----------

    public function test_ubah_barang_boleh_memakai_barcode_sendiri_tetapi_tidak_barcode_barang_lain(): void
    {
        $pemilik = $this->pemilik();
        $a = $this->barangUmum('BRG001');
        $a->update(['barcode' => '111']);
        $b = $this->barangUmum('BRG002');
        $b->update(['barcode' => '222']);

        $this->actingAs($pemilik)->put(route('barang.update', $a), $this->dataUmum(['barcode' => '111']))
            ->assertRedirect(route('barang.index'));

        $this->actingAs($pemilik)->from(route('barang.edit', $a))->put(route('barang.update', $a), $this->dataUmum(['barcode' => '222']))
            ->assertSessionHasErrors('barcode');
    }

    public function test_jenis_drs_dengan_deposit_tidak_bisa_diubah_ke_umum(): void
    {
        $pemilik = $this->pemilik();
        $drs = Barang::create(['id_barang' => 'BRG-DRS', 'nama_barang' => 'Galon', 'kategori_barang' => 'Air', 'jenis' => 'DRS', 'batas_minimum' => 2]);
        BarangDrs::create(['id_barang' => 'BRG-DRS', 'harga_isi' => 18000, 'harga_deposit' => 5000, 'stok_segel' => 5, 'stok_kosong' => 0]);
        $this->actingAs($pemilik)->post(route('drs.deposit'), ['id_barang' => 'BRG-DRS', 'jumlah' => 1, 'nama_pelanggan' => 'Budi', 'no_hp' => '08123456789'])->assertRedirect();

        $this->actingAs($pemilik)->from(route('barang.edit', $drs))->put(route('barang.update', $drs), $this->dataUmum(['nama_barang' => 'Galon', 'kategori_barang' => 'Air']))
            ->assertRedirect(route('barang.edit', $drs))
            ->assertSessionHasErrors('jenis');

        $this->assertSame('DRS', $drs->fresh()->jenis);
        $this->assertDatabaseHas('barang_drs', ['id_barang' => 'BRG-DRS', 'stok_segel' => 4]);
        $this->assertDatabaseMissing('barang_umum', ['id_barang' => 'BRG-DRS']);
    }

    public function test_jenis_barang_tanpa_riwayat_boleh_diubah_dan_baris_lama_dihapus(): void
    {
        $pemilik = $this->pemilik();
        $barang = $this->barangUmum('BRG001', 7);

        $this->actingAs($pemilik)->put(route('barang.update', $barang), [
            'nama_barang' => 'Gula',
            'kategori_barang' => 'Sembako',
            'jenis' => 'DRS',
            'batas_minimum' => 2,
            'harga_beli_isi' => 15000,
            'harga_isi' => 18000,
            'harga_deposit' => 5000,
            'stok_segel' => 3,
            'stok_kosong' => 1,
        ])->assertRedirect(route('barang.index'));

        $this->assertSame('DRS', $barang->fresh()->jenis);
        $this->assertDatabaseMissing('barang_umum', ['id_barang' => 'BRG001']);
        $this->assertDatabaseHas('barang_drs', ['id_barang' => 'BRG001', 'harga_beli' => 15000, 'stok_segel' => 3, 'stok_kosong' => 1, 'stok_kemasan' => 4]);
    }

    public function test_jenis_barang_yang_sudah_punya_riwayat_transaksi_tidak_bisa_diubah(): void
    {
        $pemilik = $this->pemilik();
        $barang = $this->barangUmum('BRG001', 7);
        $this->actingAs($pemilik)->post(route('restock.store'), ['id_barang' => 'BRG001', 'jumlah' => 3])->assertRedirect();

        $this->actingAs($pemilik)->from(route('barang.edit', $barang))->put(route('barang.update', $barang), [
            'nama_barang' => 'Gula',
            'kategori_barang' => 'Sembako',
            'jenis' => 'DRS',
            'batas_minimum' => 2,
            'harga_beli_isi' => 15000,
            'harga_isi' => 18000,
            'harga_deposit' => 5000,
            'stok_segel' => 3,
            'stok_kosong' => 1,
        ])->assertSessionHasErrors('jenis');

        $this->assertSame('UMUM', $barang->fresh()->jenis);
        $this->assertDatabaseHas('barang_umum', ['id_barang' => 'BRG001', 'stok' => 10]);
    }

    public function test_ubah_barang_umum_dengan_riwayat_tanpa_ganti_jenis_tetap_berhasil(): void
    {
        $pemilik = $this->pemilik();
        $barang = $this->barangUmum('BRG001', 7);
        $this->actingAs($pemilik)->post(route('restock.store'), ['id_barang' => 'BRG001', 'jumlah' => 3])->assertRedirect();

        $this->actingAs($pemilik)->put(route('barang.update', $barang), $this->dataUmum(['nama_barang' => 'Gula Premium', 'stok' => 10]))
            ->assertRedirect(route('barang.index'));

        $this->assertSame('Gula Premium', $barang->fresh()->nama_barang);
    }

    public function test_margin_dihitung_server_dari_harga_beli_dan_jual(): void
    {
        $pemilik = $this->pemilik();

        $this->actingAs($pemilik)->post(route('barang.store'), $this->dataUmum(['harga_beli' => 3333, 'harga_jual' => 3566, 'margin' => 999]))
            ->assertRedirect(route('barang.index'));

        $this->assertDatabaseHas('barang_umum', ['harga_jual' => 3566, 'margin' => 6.99]);
    }

    public function test_angka_terlalu_besar_ditolak_validasi_bukan_error_database(): void
    {
        $pemilik = $this->pemilik();
        $barang = $this->barangUmum('BRG001');

        $this->actingAs($pemilik)->from(route('barang.create'))->post(route('barang.store'), $this->dataUmum(['stok' => 99999999999]))
            ->assertSessionHasErrors('stok');
        $this->actingAs($pemilik)->from(route('barang.create'))->post(route('barang.store'), $this->dataUmum(['harga_jual' => '9999999999999999']))
            ->assertSessionHasErrors('harga_jual');
        $this->actingAs($pemilik)->from(route('barang.create'))->post(route('barang.store'), $this->dataUmum(['batas_minimum' => 99999999999]))
            ->assertSessionHasErrors('batas_minimum');
        $this->actingAs($pemilik)->from(route('restock.create'))->post(route('restock.store'), ['id_barang' => $barang->id_barang, 'jumlah' => 99999999999])
            ->assertSessionHasErrors('jumlah');
        $this->assertDatabaseHas('barang_umum', ['id_barang' => 'BRG001', 'stok' => 10]);
    }

    public function test_pesan_konfirmasi_hapus_tidak_di_escape_dua_kali(): void
    {
        $pemilik = $this->pemilik();
        $barang = $this->barangUmum('BRG001');
        $barang->update(['nama_barang' => 'Kacang & Kopi']);

        $html = $this->actingAs($pemilik)->get(route('barang.index'))->assertOk()->getContent();

        $this->assertStringContainsString('Kacang &amp; Kopi', $html);
        $this->assertStringNotContainsString('Kacang &amp;amp; Kopi', $html);
    }

    public function test_pesan_konfirmasi_hapus_pengguna_pelanggan_dan_kategori_tidak_di_escape_dua_kali(): void
    {
        $pemilik = $this->pemilik();
        $pemilik->update(['nama' => 'Toko A & B']);
        \App\Models\Pelanggan::create(['id_pelanggan' => 'CUS001', 'no_hp' => '0811', 'nama_pelanggan' => 'Budi & Ani']);
        \App\Models\KategoriBarang::create(['nama_kategori' => 'Susu & Keju']);

        foreach ([
            [route('pengguna.index'), 'Toko A &amp; B'],
            [route('pelanggan.index'), 'Budi &amp; Ani'],
            [route('barang.kategori.index'), 'Susu &amp; Keju'],
        ] as [$url, $teks]) {
            $html = $this->actingAs($pemilik)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString($teks, $html);
            $this->assertStringNotContainsString(str_replace('&amp;', '&amp;amp;', $teks), $html);
        }
    }

    public function test_halaman_form_barang_dan_restock_tampil_dan_harga_jual_otomatis_dibulatkan(): void
    {
        $pemilik = $this->pemilik();
        $barang = $this->barangUmum('BRG001');

        $this->actingAs($pemilik)->get(route('barang.create'))->assertOk()
            ->assertSee('Math.round(hargaBeli + (hargaBeli * margin / 100))', false);
        $this->actingAs($pemilik)->get(route('barang.edit', $barang))->assertOk()->assertSee('value="Gula"', false);
        $this->actingAs($pemilik)->get(route('restock.create'))->assertOk()->assertSee('data-restock-form', false);
        $this->actingAs($pemilik)->get(route('barang.kategori.index'))->assertOk();
    }

    // ---------- Restock ----------

    public function test_restock_drs_wajib_memilih_kondisi_dan_tidak_menambah_stok_bila_kosong(): void
    {
        $kasir = $this->kasir();
        Barang::create(['id_barang' => 'BRG-DRS', 'nama_barang' => 'Galon', 'kategori_barang' => 'Air', 'jenis' => 'DRS', 'batas_minimum' => 2]);
        BarangDrs::create(['id_barang' => 'BRG-DRS', 'harga_isi' => 18000, 'harga_deposit' => 5000, 'stok_segel' => 5, 'stok_kosong' => 0]);

        $this->actingAs($kasir)->from(route('restock.create'))->post(route('restock.store'), ['id_barang' => 'BRG-DRS', 'jumlah' => 3])
            ->assertSessionHasErrors('kondisi_drs');

        $this->assertDatabaseHas('barang_drs', ['id_barang' => 'BRG-DRS', 'stok_segel' => 5, 'stok_kosong' => 0]);
        $this->assertDatabaseCount('transaksi', 0);
    }

    public function test_restock_menolak_jumlah_nol_dan_negatif(): void
    {
        $kasir = $this->kasir();
        $barang = $this->barangUmum('BRG001');

        foreach ([0, -5] as $jumlah) {
            $this->actingAs($kasir)->from(route('restock.create'))->post(route('restock.store'), ['id_barang' => $barang->id_barang, 'jumlah' => $jumlah])
                ->assertSessionHasErrors('jumlah');
        }
        $this->assertDatabaseHas('barang_umum', ['id_barang' => 'BRG001', 'stok' => 10]);
    }

    // ---------- ID otomatis ----------

    public function test_id_otomatis_mengabaikan_id_bukan_angka_dan_melewati_id_terbesar(): void
    {
        $pemilik = $this->pemilik('USR-OWNER', 'owner');
        Barang::create(['id_barang' => 'BRG-UMUM', 'nama_barang' => 'A', 'kategori_barang' => 'X', 'jenis' => 'UMUM', 'batas_minimum' => 0]);
        Barang::create(['id_barang' => 'BRG009', 'nama_barang' => 'B', 'kategori_barang' => 'X', 'jenis' => 'UMUM', 'batas_minimum' => 0]);
        Barang::create(['id_barang' => 'BRG1000', 'nama_barang' => 'C', 'kategori_barang' => 'X', 'jenis' => 'UMUM', 'batas_minimum' => 0]);

        $this->actingAs($pemilik)->post(route('barang.store'), $this->dataUmum())->assertRedirect(route('barang.index'));

        $this->assertDatabaseHas('barang', ['id_barang' => 'BRG1001', 'nama_barang' => 'Gula']);
    }
}
