<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\Pengguna;
use App\Models\VrFoto;
use App\Models\VrSesi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VrBarangTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\KategoriBarang::create(['nama_kategori' => 'Uji']);
    }

    private function pengguna(string $role, string $id): Pengguna
    {
        return Pengguna::create(['id_pengguna' => $id, 'nama' => $role, 'username' => strtolower($id), 'password' => 'password', 'role' => $role]);
    }

    private function umum(string $id, bool $aktif = false): Barang
    {
        $barang = Barang::create(['id_barang' => $id, 'nama_barang' => "Barang {$id}", 'kategori_barang' => 'Uji', 'jenis' => 'UMUM', 'batas_minimum' => 1]);
        $barang->umum()->create(['harga_beli' => 1000, 'harga_jual' => 1500, 'margin' => 50, 'stok' => 5]);
        if ($aktif) {
            $barang->vr_aktif = true;
            $barang->save();
        }

        return $barang;
    }

    public function test_vr_aktif_tidak_bisa_diisi_massal(): void
    {
        $this->assertNotContains('vr_aktif', (new Barang())->getFillable());
        $barang = Barang::create(['id_barang' => 'BRG-X', 'nama_barang' => 'X', 'kategori_barang' => 'Uji', 'jenis' => 'UMUM', 'batas_minimum' => 1, 'vr_aktif' => true]);
        $this->assertFalse($barang->fresh()->vr_aktif);
    }

    public function test_form_barang_tidak_mengubah_vr_aktif(): void
    {
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $barang = $this->umum('BRG-A');

        $this->actingAs($pemilik)->put(route('barang.update', $barang), [
            'nama_barang' => 'Barang A', 'kategori_barang' => 'Uji', 'jenis' => 'UMUM', 'batas_minimum' => 1,
            'harga_beli' => 1000, 'harga_jual' => 1500, 'stok' => 5, 'vr_aktif' => 1,
        ])->assertRedirect(route('barang.index'));

        $this->assertFalse($barang->fresh()->vr_aktif);
    }

    public function test_pemilik_mengubah_vr_aktif_lewat_route_khusus(): void
    {
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $barang = $this->umum('BRG-A');

        $this->actingAs($pemilik)->patchJson(route('barang.vr', $barang), ['vr_aktif' => true])->assertOk()->assertJsonPath('vr_aktif', true);
        $this->assertTrue($barang->fresh()->vr_aktif);
        $this->actingAs($pemilik)->patch(route('barang.vr', $barang), ['vr_aktif' => 0])->assertRedirect();
        $this->assertFalse($barang->fresh()->vr_aktif);
        $this->actingAs($pemilik)->patchJson(route('barang.vr', $barang), [])->assertUnprocessable();
    }

    public function test_barang_drs_tidak_boleh_vr_aktif(): void
    {
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $drs = Barang::create(['id_barang' => 'DRS-A', 'nama_barang' => 'Galon', 'kategori_barang' => 'Uji', 'jenis' => 'DRS', 'batas_minimum' => 1]);
        $drs->drs()->create(['harga_isi' => 18000, 'harga_deposit' => 50000, 'stok_segel' => 5, 'stok_kosong' => 1]);

        $this->actingAs($pemilik)->patchJson(route('barang.vr', $drs), ['vr_aktif' => true])->assertUnprocessable();
        $this->assertFalse($drs->fresh()->vr_aktif);
    }

    public function test_jenis_berubah_menjadi_drs_mereset_vr_aktif(): void
    {
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $barang = $this->umum('BRG-A', aktif: true);

        $this->actingAs($pemilik)->put(route('barang.update', $barang), [
            'nama_barang' => 'Barang A', 'kategori_barang' => 'Uji', 'jenis' => 'DRS', 'batas_minimum' => 1,
            'harga_beli_isi' => 15000, 'harga_isi' => 18000, 'harga_deposit' => 50000, 'stok_segel' => 5, 'stok_kosong' => 0,
        ])->assertRedirect(route('barang.index'));

        $barang = $barang->fresh();
        $this->assertSame('DRS', $barang->jenis);
        $this->assertFalse($barang->vr_aktif);
    }

    public function test_hapus_barang_menghapus_data_dan_berkas_vr(): void
    {
        Storage::fake('local');
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $barang = $this->umum('BRG-A', aktif: true);
        $lain = $this->umum('BRG-B', aktif: true);
        $sesi = VrSesi::create(['kelas' => 'BRG-A', 'id_pengguna' => 'USR-P']);
        $sesiLain = VrSesi::create(['kelas' => 'BRG-B', 'id_pengguna' => 'USR-P']);
        $this->actingAs($pemilik)->postJson(route('vr.foto-training.foto'), ['id_sesi' => $sesi->id, 'file' => UploadedFile::fake()->image('a.jpg', 320, 320)])->assertCreated();
        $this->actingAs($pemilik)->postJson(route('vr.foto-training.foto'), ['id_sesi' => $sesiLain->id, 'file' => UploadedFile::fake()->image('b.jpg', 320, 320)])->assertCreated();
        $pathA = VrFoto::where('kelas', 'BRG-A')->value('path');
        $pathB = VrFoto::where('kelas', 'BRG-B')->value('path');

        $this->actingAs($pemilik)->delete(route('barang.destroy', $barang))->assertRedirect(route('barang.index'));

        $this->assertNull(Barang::find('BRG-A'));
        $this->assertSame(0, VrSesi::where('kelas', 'BRG-A')->count());
        $this->assertSame(0, VrFoto::where('kelas', 'BRG-A')->count());
        Storage::disk('local')->assertMissing($pathA);
        // data barang lain tidak ikut terhapus
        $this->assertNotNull(Barang::find('BRG-B'));
        $this->assertSame(1, VrFoto::where('kelas', 'BRG-B')->count());
        Storage::disk('local')->assertExists($pathB);
    }

    public function test_kolom_vr_tampil_di_produk_umum_dan_tombol_hanya_untuk_pemilik(): void
    {
        $this->umum('BRG-A', aktif: true);
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $kasir = $this->pengguna('KASIR', 'USR-K');

        $this->actingAs($pemilik)->get(route('barang.index'))
            ->assertOk()->assertSeeText('PV')->assertSeeText('Foto kurang')->assertSee('Nonaktifkan PV untuk Barang BRG-A', false);
        $this->actingAs($kasir)->get(route('barang.index'))
            ->assertOk()->assertSeeText('Foto kurang')->assertDontSee('Nonaktifkan PV untuk', false);
        $this->actingAs($pemilik)->get(route('barang.index', ['jenis' => 'DRS']))->assertOk()->assertDontSee('vr-status', false);
    }
}
