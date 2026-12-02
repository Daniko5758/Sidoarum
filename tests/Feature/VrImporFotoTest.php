<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\VrFoto;
use App\Models\VrSesi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VrImporFotoTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'vr-impor-'.uniqid();
        File::makeDirectory($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function jpeg(string $path, int $lebar = 320, int $tinggi = 320): void
    {
        File::ensureDirectoryExists(dirname($path));
        $gambar = imagecreatetruecolor($lebar, $tinggi);
        imagejpeg($gambar, $path, 90);
        imagedestroy($gambar);
    }

    private function barang(string $id, bool $aktif = true): void
    {
        $barang = Barang::create(['id_barang' => $id, 'nama_barang' => "Barang {$id}", 'kategori_barang' => 'Uji', 'jenis' => 'UMUM', 'batas_minimum' => 1]);
        $barang->umum()->create(['harga_beli' => 1, 'harga_jual' => 2, 'margin' => 100, 'stok' => 1]);
        if ($aktif) {
            $barang->vr_aktif = true;
            $barang->save();
        }
    }

    private function peta(string $isi): string
    {
        $path = $this->dir.DIRECTORY_SEPARATOR.'peta.csv';
        file_put_contents($path, $isi);

        return $path;
    }

    private function raw(): string
    {
        return $this->dir.DIRECTORY_SEPARATOR.'raw';
    }

    public function test_impor_membuat_sesi_latih_dengan_peta_kode_dan_idempoten(): void
    {
        $this->barang('BRG-A');
        $raw = $this->raw();
        $this->jpeg("{$raw}/SKU01/s1/0001.jpg");
        $this->jpeg("{$raw}/SKU01/s1/0002.jpg");
        $this->jpeg("{$raw}/SKU01/s2/0001.jpg");
        $this->jpeg("{$raw}/BUKAN_PRODUK/s1/0001.jpg");
        $peta = $this->peta("kode,id_barang\nSKU01,BRG-A\n");

        $this->artisan('vr:impor-foto', ['folder' => $raw, '--peta' => $peta])->assertSuccessful();

        $this->assertSame(4, VrFoto::count());
        $this->assertSame(3, VrSesi::count());
        $sesi = VrSesi::where('kelas', 'BRG-A')->where('catatan', 'impor spike s1')->firstOrFail();
        $this->assertSame('LATIH', $sesi->split);
        $this->assertFalse($sesi->split_terkunci);
        $this->assertSame(2, $sesi->foto()->count());
        $this->assertSame(1, VrFoto::where('kelas', 'BUKAN_PRODUK')->count());
        $foto = VrFoto::where('kelas', 'BRG-A')->first();
        $this->assertStringStartsWith("vr/dataset/BRG-A/{$foto->id_sesi}/", $foto->path);
        Storage::disk('local')->assertExists($foto->path);

        // Impor kedua tidak menambah apa pun
        $this->artisan('vr:impor-foto', ['folder' => $raw, '--peta' => $peta])->assertSuccessful();
        $this->assertSame(4, VrFoto::count());
        $this->assertSame(3, VrSesi::count());
        $this->assertCount(4, Storage::disk('local')->allFiles());
    }

    public function test_foto_bukan_320_ditolak_dan_sesi_hanya_berisi_foto_sah(): void
    {
        $this->barang('BRG-A');
        $raw = $this->raw();
        $this->jpeg("{$raw}/SKU01/s1/0001.jpg");
        $this->jpeg("{$raw}/SKU01/s1/0002.jpg", 224, 224);
        $this->jpeg("{$raw}/SKU01/s2/0001.jpg", 100, 320); // seluruh sesi s2 ditolak
        $peta = $this->peta("kode,id_barang\nSKU01,BRG-A\n");

        $this->artisan('vr:impor-foto', ['folder' => $raw, '--peta' => $peta])->assertSuccessful();

        $this->assertSame(1, VrFoto::count());
        $this->assertSame(1, VrSesi::count());
    }

    public function test_kode_tidak_dipetakan_atau_barang_tidak_aktif_membatalkan_semua(): void
    {
        $this->barang('BRG-A');
        $this->barang('BRG-OFF', aktif: false);
        $raw = $this->raw();
        $this->jpeg("{$raw}/SKU01/s1/0001.jpg");
        $this->jpeg("{$raw}/SKU02/s1/0001.jpg");
        $this->jpeg("{$raw}/SKU03/s1/0001.jpg");

        $this->artisan('vr:impor-foto', ['folder' => $raw, '--peta' => $this->peta("kode,id_barang\nSKU01,BRG-A\nSKU02,BRG-OFF\n")])->assertFailed();

        $this->assertSame(0, VrFoto::count());
        $this->assertSame(0, VrSesi::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_opsi_peta_wajib_dan_folder_harus_ada(): void
    {
        $this->artisan('vr:impor-foto', ['folder' => $this->raw()])->assertFailed();
        File::ensureDirectoryExists($this->raw());
        $this->artisan('vr:impor-foto', ['folder' => $this->raw()])->assertFailed();
    }
}
