<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\BarangDrs;
use App\Models\BarangUmum;
use App\Models\Pengguna;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Scan barcode lewat kamera HP: laptop mengaktifkan kamera, barcode terbaca otomatis, barang langsung masuk keranjang. */
class BarcodeScannerTest extends TestCase
{
    use RefreshDatabase;

    private function pengguna(string $id = 'USR1'): Pengguna
    {
        return Pengguna::create(['id_pengguna' => $id, 'nama' => $id, 'username' => strtolower($id), 'password' => 'password', 'role' => 'KASIR']);
    }

    private function barangUmum(string $id, int $stok, string $barcode): Barang
    {
        $barang = Barang::create(['id_barang' => $id, 'nama_barang' => "Barang {$id}", 'kategori_barang' => 'Sembako', 'jenis' => 'UMUM', 'barcode' => $barcode, 'batas_minimum' => 2]);
        BarangUmum::create(['id_barang' => $id, 'harga_beli' => 10000, 'harga_jual' => 14000, 'margin' => 40, 'stok' => $stok]);

        return $barang;
    }

    /** @return array{phone_path: string, poll_path: string, close_path: string, arm_path: string} */
    private function mulai(Pengguna $pengguna): array
    {
        return $this->actingAs($pengguna)->postJson(route('transaksi.barcode-scanner.start'))->assertOk()->json();
    }

    private function token(array $sesi): string
    {
        return basename($sesi['phone_path']);
    }

    public function test_hp_tidak_bisa_mengirim_barcode_sebelum_laptop_mengaktifkan_kamera(): void
    {
        $pengguna = $this->pengguna();
        $sesi = $this->mulai($pengguna);

        $this->actingAs($pengguna)->postJson($sesi['phone_path'], ['barcode' => '123'])->assertStatus(409);
        $this->actingAs($pengguna)->getJson($sesi['poll_path'])->assertOk()->assertJsonPath('barcode', null);
    }

    public function test_state_hp_melaporkan_aktif_dan_menandai_hp_terhubung(): void
    {
        $pengguna = $this->pengguna();
        $sesi = $this->mulai($pengguna);
        $token = $this->token($sesi);
        $statePath = route('transaksi.barcode-scanner.state', ['token' => $token], false);

        $this->actingAs($pengguna)->getJson($sesi['poll_path'])->assertJsonPath('hp_terhubung', false);
        $this->actingAs($pengguna)->get($sesi['phone_path'])
            ->assertOk()
            ->assertSee('data-phone-scanner-toggle', false)
            ->assertSee('Aktifkan kamera');
        $this->actingAs($pengguna)->getJson($statePath)->assertOk()->assertJsonPath('aktif', false);
        $this->actingAs($pengguna)->getJson($sesi['poll_path'])->assertJsonPath('hp_terhubung', true);

        $this->actingAs($pengguna)->postJson($sesi['arm_path'], ['aktif' => 1])->assertOk();
        $this->actingAs($pengguna)->getJson($statePath)->assertJsonPath('aktif', true);
        $this->actingAs($pengguna)->postJson($sesi['arm_path'], ['aktif' => 0])->assertOk();
        $this->actingAs($pengguna)->getJson($statePath)->assertJsonPath('aktif', false);
    }

    public function test_satu_aktivasi_menerima_banyak_barcode_beruntun_sampai_dinonaktifkan_atau_ditutup(): void
    {
        $pengguna = $this->pengguna();
        $sesi = $this->mulai($pengguna);
        $token = $this->token($sesi);

        $this->actingAs($pengguna)->postJson($sesi['arm_path'], ['aktif' => 1])->assertOk();
        $this->actingAs($pengguna)->postJson($sesi['phone_path'], ['barcode' => ' 8991234567890 '])->assertOk();

        // Sesi tetap aktif setelah scan pertama sehingga HP bisa langsung mengirim barcode berikutnya.
        $this->actingAs($pengguna)->getJson(route('transaksi.barcode-scanner.state', ['token' => $token], false))->assertJsonPath('aktif', true);
        $this->actingAs($pengguna)->postJson($sesi['phone_path'], ['barcode' => '777'])->assertOk();

        // Laptop menerima barcode sesuai urutan scan (FIFO), lalu kosong setelah semua diambil.
        $this->actingAs($pengguna)->getJson($sesi['poll_path'])->assertJsonPath('barcode', '8991234567890');
        $this->actingAs($pengguna)->getJson($sesi['poll_path'])->assertJsonPath('barcode', '777');
        $this->actingAs($pengguna)->getJson($sesi['poll_path'])->assertJsonPath('barcode', null);

        // Setelah diambil, sesi masih tetap aktif untuk scan berikutnya (termasuk lintas transaksi).
        $this->actingAs($pengguna)->getJson(route('transaksi.barcode-scanner.state', ['token' => $token], false))->assertJsonPath('aktif', true);
        $this->actingAs($pengguna)->postJson($sesi['phone_path'], ['barcode' => '888'])->assertOk();
        $this->actingAs($pengguna)->getJson($sesi['poll_path'])->assertJsonPath('barcode', '888');

        // Bila dinonaktifkan dari laptop, HP tidak bisa mengirim lagi.
        $this->actingAs($pengguna)->postJson($sesi['arm_path'], ['aktif' => 0])->assertOk();
        $this->actingAs($pengguna)->getJson(route('transaksi.barcode-scanner.state', ['token' => $token], false))->assertJsonPath('aktif', false);
        $this->actingAs($pengguna)->postJson($sesi['phone_path'], ['barcode' => '999'])->assertStatus(409);
    }

    public function test_pengguna_lain_tidak_bisa_memakai_sesi(): void
    {
        $pemilik = $this->pengguna('USR1');
        $lain = $this->pengguna('USR2');
        $sesi = $this->mulai($pemilik);
        $token = $this->token($sesi);

        $this->actingAs($lain)->postJson($sesi['arm_path'], ['aktif' => 1])->assertNotFound();
        $this->actingAs($lain)->getJson(route('transaksi.barcode-scanner.state', ['token' => $token], false))->assertNotFound();
        $this->actingAs($lain)->postJson($sesi['phone_path'], ['barcode' => '1'])->assertNotFound();
        $this->actingAs($lain)->getJson($sesi['poll_path'])->assertNotFound();
    }

    public function test_tutup_sesi_menghapus_status_aktif_dan_hp(): void
    {
        $pengguna = $this->pengguna();
        $sesi = $this->mulai($pengguna);

        $this->actingAs($pengguna)->postJson($sesi['arm_path'], ['aktif' => 1])->assertOk();
        $this->actingAs($pengguna)->deleteJson($sesi['close_path'])->assertOk();
        $this->actingAs($pengguna)->getJson($sesi['poll_path'])->assertNotFound();
    }

    public function test_barcode_langsung_masuk_keranjang(): void
    {
        $pengguna = $this->pengguna();
        $barang = $this->barangUmum('BRG-A', 5, '8991234567890');

        $this->actingAs($pengguna)->postJson(route('transaksi.cart.barcode'), ['barcode' => ' 8991234567890 '])
            ->assertOk()
            ->assertJsonPath('items.0.id', $barang->id_barang)
            ->assertJsonPath('items.0.quantity', 1);

        $this->actingAs($pengguna)->postJson(route('transaksi.cart.barcode'), ['barcode' => '8991234567890'])
            ->assertOk()
            ->assertJsonPath('items.0.quantity', 2);
    }

    public function test_barcode_tidak_dikenal_mengembalikan_pesan_tidak_ditemukan(): void
    {
        $pengguna = $this->pengguna();
        $this->barangUmum('BRG-A', 5, '8991234567890');

        $this->actingAs($pengguna)->postJson(route('transaksi.cart.barcode'), ['barcode' => '000'])
            ->assertNotFound()
            ->assertJsonPath('message', 'Data barang dengan barcode 000 tidak ditemukan.');
        $this->assertSame([], session('cart_transaksi', []));
    }

    public function test_barcode_barang_stok_habis_ditolak_dan_barang_drs_tidak_ditemukan(): void
    {
        $pengguna = $this->pengguna();
        $this->barangUmum('BRG-HABIS', 0, '111');
        Barang::create(['id_barang' => 'BRG-DRS', 'nama_barang' => 'Galon', 'kategori_barang' => 'DRS', 'jenis' => 'DRS', 'barcode' => '222', 'batas_minimum' => 1]);
        BarangDrs::create(['id_barang' => 'BRG-DRS', 'harga_isi' => 20000, 'harga_deposit' => 30000,'stok_segel' => 5, 'stok_kosong' => 0]);

        $this->actingAs($pengguna)->postJson(route('transaksi.cart.barcode'), ['barcode' => '111'])->assertStatus(422);
        $this->actingAs($pengguna)->postJson(route('transaksi.cart.barcode'), ['barcode' => '222'])->assertNotFound();
    }

    public function test_form_tambah_dan_edit_produk_memuat_tombol_dan_modal_scan_barcode_hp(): void
    {
        \App\Models\KategoriBarang::create(['nama_kategori' => 'Sembako']);
        $pemilik = Pengguna::create(['id_pengguna' => 'USR-OWNER', 'nama' => 'Pemilik', 'username' => 'pemilik', 'password' => 'password', 'role' => 'PEMILIK']);
        $barang = $this->barangUmum('BRG-FORM', 5, '8991234567890');

        foreach ([route('barang.create'), route('barang.edit', $barang)] as $url) {
            $this->actingAs($pemilik)->get($url)
                ->assertOk()
                ->assertSee('data-open-barcode-scanner', false)
                ->assertSee('data-barcode-modal', false)
                ->assertSee('data-scanner-start-url="' . route('transaksi.barcode-scanner.start') . '"', false)
                ->assertSee('applyScannedBarcode(result.barcode)', false);
        }
    }
}
