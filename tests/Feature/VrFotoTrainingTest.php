<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\Pengguna;
use App\Models\VrFoto;
use App\Models\VrSesi;
use App\Services\VrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VrFotoTrainingTest extends TestCase
{
    use RefreshDatabase;

    private function pengguna(string $role, string $id): Pengguna
    {
        return Pengguna::create(['id_pengguna' => $id, 'nama' => $role, 'username' => strtolower($id), 'password' => 'password', 'role' => $role]);
    }

    private function barang(string $id, bool $aktif = true, string $jenis = 'UMUM'): Barang
    {
        $barang = Barang::create(['id_barang' => $id, 'nama_barang' => "Barang {$id}", 'kategori_barang' => 'Uji', 'jenis' => $jenis, 'batas_minimum' => 1]);
        if ($jenis === 'UMUM') {
            $barang->umum()->create(['harga_beli' => 1000, 'harga_jual' => 1500, 'margin' => 50, 'stok' => 5]);
        }
        if ($aktif) {
            $barang->vr_aktif = true; // penugasan eksplisit; vr_aktif bukan $fillable
            $barang->save();
        }

        return $barang;
    }

    private function foto(int $lebar = 320, int $tinggi = 320, string $nama = 'foto.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($nama, $lebar, $tinggi);
    }

    public function test_hanya_pemilik_yang_bisa_membuka_halaman_dan_endpoint(): void
    {
        Storage::fake('local');
        $kasir = $this->pengguna('KASIR', 'USR-K');
        $barang = $this->barang('BRG-A');
        $sesi = VrSesi::create(['kelas' => $barang->id_barang, 'id_pengguna' => $kasir->id_pengguna]);
        $foto = VrFoto::create(['id_sesi' => $sesi->id, 'kelas' => $barang->id_barang, 'path' => 'vr/x.jpg', 'lebar' => 320, 'tinggi' => 320, 'ukuran_byte' => 1]);

        $this->get(route('vr.foto-training.index'))->assertRedirect(route('login'));
        $this->actingAs($kasir)->get(route('vr.foto-training.index'))->assertForbidden();
        $this->actingAs($kasir)->postJson(route('vr.foto-training.sesi'), ['kelas' => 'BRG-A'])->assertForbidden();
        $this->actingAs($kasir)->postJson(route('vr.foto-training.foto'), ['id_sesi' => $sesi->id, 'file' => $this->foto()])->assertForbidden();
        $this->actingAs($kasir)->deleteJson(route('vr.foto-training.hapus', $foto->id))->assertForbidden();
        $this->actingAs($kasir)->patchJson(route('vr.foto-training.sesi.ubah', $sesi->id), ['split' => 'UJI'])->assertForbidden();
        $this->actingAs($kasir)->get(route('vr.foto.gambar', $foto->id))->assertForbidden();
        $this->actingAs($kasir)->patchJson(route('barang.vr', $barang), ['vr_aktif' => false])->assertForbidden();
    }

    public function test_menu_foto_training_hanya_untuk_pemilik(): void
    {
        $this->actingAs($this->pengguna('PEMILIK', 'USR-P'))->get(route('barang.index'))->assertSee('Foto Training PV');
        $this->actingAs($this->pengguna('KASIR', 'USR-K'))->get(route('barang.index'))->assertDontSee('Foto Training PV');
    }

    public function test_pemilik_membuat_sesi_untuk_barang_aktif_dan_bukan_produk(): void
    {
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $this->barang('BRG-A');
        $this->barang('BRG-OFF', aktif: false);
        $this->barang('DRS-A', aktif: false, jenis: 'DRS');

        $this->actingAs($pemilik)->postJson(route('vr.foto-training.sesi'), ['kelas' => 'BRG-A', 'catatan' => 'siang'])
            ->assertCreated()->assertJsonPath('kelas', 'BRG-A');
        $this->actingAs($pemilik)->postJson(route('vr.foto-training.sesi'), ['kelas' => 'BUKAN_PRODUK'])->assertCreated();
        $this->actingAs($pemilik)->postJson(route('vr.foto-training.sesi'), ['kelas' => 'BRG-OFF'])->assertUnprocessable();
        $this->actingAs($pemilik)->postJson(route('vr.foto-training.sesi'), ['kelas' => 'DRS-A'])->assertUnprocessable();
        $this->actingAs($pemilik)->postJson(route('vr.foto-training.sesi'), ['kelas' => 'TIDAK-ADA'])->assertUnprocessable();

        $this->assertSame(2, VrSesi::count());
        $this->assertSame('USR-P', VrSesi::first()->id_pengguna);
    }

    public function test_unggah_foto_320_tersimpan_di_folder_privat_per_kelas_dan_sesi(): void
    {
        Storage::fake('local');
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $this->barang('BRG-A');
        $sesi = VrSesi::create(['kelas' => 'BRG-A', 'id_pengguna' => 'USR-P']);

        $respons = $this->actingAs($pemilik)->postJson(route('vr.foto-training.foto'), ['id_sesi' => $sesi->id, 'file' => $this->foto()]);

        $respons->assertCreated()->assertJsonPath('jumlah_foto_sesi', 1)->assertJsonPath('ringkasan.kelas', 'BRG-A')->assertJsonPath('ringkasan.foto', 1);
        $foto = VrFoto::firstOrFail();
        $this->assertStringStartsWith("vr/dataset/BRG-A/{$sesi->id}/", $foto->path);
        $this->assertStringEndsWith('.jpg', $foto->path);
        Storage::disk('local')->assertExists($foto->path);
        $this->assertSame([320, 320], [$foto->lebar, $foto->tinggi]);
        $this->assertSame('BRG-A', $foto->kelas);
        // Tidak ada berkas di folder publik
        $this->assertSame([], glob(public_path('vr/*')) ?: []);
    }

    public function test_unggah_menolak_ukuran_tipe_dan_sesi_yang_salah(): void
    {
        Storage::fake('local');
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $this->pengguna('PEMILIK', 'USR-P2');
        $this->barang('BRG-A');
        $sesi = VrSesi::create(['kelas' => 'BRG-A', 'id_pengguna' => 'USR-P']);
        $sesiOrangLain = VrSesi::create(['kelas' => 'BRG-A', 'id_pengguna' => 'USR-P2']);
        $sesiNonaktif = VrSesi::create(['kelas' => 'BRG-OFF', 'id_pengguna' => 'USR-P']);

        $this->actingAs($pemilik)->postJson(route('vr.foto-training.foto'), ['id_sesi' => $sesi->id, 'file' => $this->foto(224, 224)])->assertUnprocessable();
        $this->actingAs($pemilik)->postJson(route('vr.foto-training.foto'), ['id_sesi' => $sesi->id, 'file' => $this->foto(320, 321)])->assertUnprocessable();
        $this->actingAs($pemilik)->postJson(route('vr.foto-training.foto'), ['id_sesi' => $sesi->id, 'file' => UploadedFile::fake()->image('a.png', 320, 320)])->assertUnprocessable();
        $this->actingAs($pemilik)->postJson(route('vr.foto-training.foto'), ['id_sesi' => $sesi->id, 'file' => UploadedFile::fake()->create('a.jpg', 10, 'image/jpeg')])->assertUnprocessable();
        $this->actingAs($pemilik)->postJson(route('vr.foto-training.foto'), ['id_sesi' => $sesiOrangLain->id, 'file' => $this->foto()])->assertUnprocessable();
        $this->actingAs($pemilik)->postJson(route('vr.foto-training.foto'), ['id_sesi' => $sesiNonaktif->id, 'file' => $this->foto()])->assertUnprocessable();
        $this->actingAs($pemilik)->postJson(route('vr.foto-training.foto'), ['id_sesi' => 9999, 'file' => $this->foto()])->assertUnprocessable();
        $this->actingAs($pemilik)->postJson(route('vr.foto-training.foto'), ['id_sesi' => $sesi->id])->assertUnprocessable();
        // terlalu besar (> 500 KB)
        $this->actingAs($pemilik)->postJson(route('vr.foto-training.foto'), ['id_sesi' => $sesi->id, 'file' => UploadedFile::fake()->image('b.jpg', 320, 320)->size(600)])->assertUnprocessable();

        $this->assertSame(0, VrFoto::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_hapus_foto_menghapus_baris_dan_berkas(): void
    {
        Storage::fake('local');
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $this->barang('BRG-A');
        $sesi = VrSesi::create(['kelas' => 'BRG-A', 'id_pengguna' => 'USR-P']);
        $this->actingAs($pemilik)->postJson(route('vr.foto-training.foto'), ['id_sesi' => $sesi->id, 'file' => $this->foto()])->assertCreated();
        $foto = VrFoto::firstOrFail();

        $this->actingAs($pemilik)->deleteJson(route('vr.foto-training.hapus', $foto->id))
            ->assertOk()->assertJsonPath('jumlah_foto_sesi', 0)->assertJsonPath('ringkasan.foto', 0);

        $this->assertSame(0, VrFoto::count());
        Storage::disk('local')->assertMissing($foto->path);
    }

    public function test_gambar_hanya_lewat_route_berautentikasi(): void
    {
        Storage::fake('local');
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $this->barang('BRG-A');
        $sesi = VrSesi::create(['kelas' => 'BRG-A', 'id_pengguna' => 'USR-P']);
        $this->actingAs($pemilik)->postJson(route('vr.foto-training.foto'), ['id_sesi' => $sesi->id, 'file' => $this->foto()])->assertCreated();
        $foto = VrFoto::firstOrFail();

        $this->actingAs($pemilik)->get(route('vr.foto.gambar', $foto->id))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        auth()->logout();
        $this->get(route('vr.foto.gambar', $foto->id))->assertRedirect(route('login'));
        $this->actingAs($pemilik)->get(route('vr.foto.gambar', 99999))->assertNotFound();
    }

    public function test_ubah_split_sesi_dan_sesi_terkunci_ditolak(): void
    {
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $this->barang('BRG-A');
        $bebas = VrSesi::create(['kelas' => 'BRG-A', 'id_pengguna' => 'USR-P']);
        $kunci = VrSesi::create(['kelas' => 'BRG-A', 'id_pengguna' => 'USR-P', 'split' => 'UJI', 'split_terkunci' => true]);

        $this->actingAs($pemilik)->patchJson(route('vr.foto-training.sesi.ubah', $bebas->id), ['split' => 'VALIDASI', 'catatan' => 'sore'])
            ->assertOk()->assertJsonPath('split', 'VALIDASI');
        $this->actingAs($pemilik)->patchJson(route('vr.foto-training.sesi.ubah', $bebas->id), ['split' => 'BEBAS'])->assertUnprocessable();
        $this->actingAs($pemilik)->patchJson(route('vr.foto-training.sesi.ubah', $kunci->id), ['split' => 'LATIH'])->assertUnprocessable();

        $this->assertSame('UJI', $kunci->fresh()->split);
    }

    public function test_sesi_impor_spike_tidak_boleh_menjadi_validasi_atau_uji(): void
    {
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $this->barang('BRG-A');
        $spike = VrSesi::create(['kelas' => 'BRG-A', 'split' => 'LATIH', 'catatan' => 'impor spike s4']);

        $this->actingAs($pemilik)->patchJson(route('vr.foto-training.sesi.ubah', $spike->id), ['split' => 'UJI'])->assertUnprocessable();
        $this->actingAs($pemilik)->patchJson(route('vr.foto-training.sesi.ubah', $spike->id), ['split' => 'VALIDASI'])->assertUnprocessable();
        $this->actingAs($pemilik)->patchJson(route('vr.foto-training.sesi.ubah', $spike->id), ['split' => 'LATIH'])->assertOk();
        $this->assertSame('LATIH', $spike->fresh()->split);
    }

    public function test_ringkasan_dan_status_data(): void
    {
        config(['vr.foto_min_per_sku' => 3, 'vr.sesi_min_per_sku' => 2]);
        $this->barang('BRG-A');
        $this->barang('BRG-B');
        $this->barang('BRG-OFF', aktif: false);
        $a1 = VrSesi::create(['kelas' => 'BRG-A']);
        $a2 = VrSesi::create(['kelas' => 'BRG-A']);
        VrSesi::create(['kelas' => 'BRG-A']); // sesi kosong tidak dihitung
        foreach ([[$a1, 2], [$a2, 1]] as [$sesi, $n]) {
            for ($i = 0; $i < $n; $i++) {
                VrFoto::create(['id_sesi' => $sesi->id, 'kelas' => 'BRG-A', 'path' => "p/{$sesi->id}-{$i}", 'lebar' => 320, 'tinggi' => 320, 'ukuran_byte' => 1]);
            }
        }
        $b1 = VrSesi::create(['kelas' => 'BRG-B']);
        VrFoto::create(['id_sesi' => $b1->id, 'kelas' => 'BRG-B', 'path' => 'p/b', 'lebar' => 320, 'tinggi' => 320, 'ukuran_byte' => 1]);

        $ringkasan = collect(app(VrService::class)->ringkasan())->keyBy('kelas');

        $this->assertSame(['foto' => 3, 'sesi' => 2, 'status' => 'SIAP_DILATIH'], collect($ringkasan['BRG-A'])->only(['foto', 'sesi', 'status'])->all());
        $this->assertSame('DATA_KURANG', $ringkasan['BRG-B']['status']);
        $this->assertArrayNotHasKey('BRG-OFF', $ringkasan->all());
        $this->assertSame('DATA_KURANG', $ringkasan['BUKAN_PRODUK']['status']);
        $this->assertSame('TIDAK_AKTIF', app(VrService::class)->status(false, 99, 9));
    }

    public function test_daftar_foto_dipaginasi_paling_banyak_40(): void
    {
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $this->barang('BRG-A');
        $sesi = VrSesi::create(['kelas' => 'BRG-A', 'id_pengguna' => 'USR-P']);
        for ($i = 0; $i < 45; $i++) {
            VrFoto::create(['id_sesi' => $sesi->id, 'kelas' => 'BRG-A', 'path' => "p/{$i}", 'lebar' => 320, 'tinggi' => 320, 'ukuran_byte' => 1]);
        }

        $halaman1 = $this->actingAs($pemilik)->get(route('vr.foto-training.index', ['kelas' => 'BRG-A', 'sesi' => $sesi->id]))->assertOk();
        $this->assertSame(40, substr_count($halaman1->getContent(), 'data-foto-id="'));
        $this->assertStringContainsString('loading="lazy"', $halaman1->getContent());
        $halaman2 = $this->actingAs($pemilik)->get(route('vr.foto-training.index', ['kelas' => 'BRG-A', 'sesi' => $sesi->id, 'page' => 2]))->assertOk();
        $this->assertSame(5, substr_count($halaman2->getContent(), 'data-foto-id="'));
    }
}
