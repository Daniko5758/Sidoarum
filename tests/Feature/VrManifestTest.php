<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\VrFoto;
use App\Models\VrSesi;
use App\Services\VrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class VrManifestTest extends TestCase
{
    use RefreshDatabase;

    private int $urutan = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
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

    /** Buat sesi dengan $n foto; waktu sesi naik tiap panggilan supaya urutan created_at pasti. */
    private function sesi(string $kelas, int $n = 2, ?string $split = null, ?string $catatan = null, bool $kunci = false): VrSesi
    {
        $sesi = VrSesi::create(['kelas' => $kelas, 'split' => $split, 'catatan' => $catatan, 'split_terkunci' => $kunci]);
        $sesi->forceFill(['created_at' => Carbon::parse('2026-11-01 08:00')->addMinutes(++$this->urutan)])->save();
        for ($i = 0; $i < $n; $i++) {
            VrFoto::create(['id_sesi' => $sesi->id, 'kelas' => $kelas, 'path' => "vr/dataset/{$kelas}/{$sesi->id}/{$i}.jpg", 'lebar' => 320, 'tinggi' => 320, 'ukuran_byte' => 1]);
        }

        return $sesi;
    }

    private function baris(string $versi): array
    {
        $isi = Storage::disk('local')->get("vr/export/{$versi}/manifest.csv");
        $baris = array_map('str_getcsv', array_filter(explode("\n", $isi)));
        $kepala = array_shift($baris);

        return array_map(fn (array $b): array => array_combine($kepala, $b), $baris);
    }

    public function test_aturan_split_bawaan_sesi_terakhir_uji_sebelumnya_validasi_sisanya_latih(): void
    {
        $this->barang('BRG-A');
        $s1 = $this->sesi('BRG-A', 2);
        $s2 = $this->sesi('BRG-A', 2);
        $s3 = $this->sesi('BRG-A', 2);
        $s4 = $this->sesi('BRG-A', 2);

        $hasil = app(VrService::class)->tulisManifest('v1', abaikanKecukupan: true);

        $this->assertSame('vr/export/v1/manifest.csv', $hasil['path']);
        $split = collect($this->baris('v1'))->groupBy('sesi')->map(fn ($g) => $g->first()['split'])->all();
        $this->assertEquals([$s1->id => 'LATIH', $s2->id => 'LATIH', $s3->id => 'VALIDASI', $s4->id => 'UJI'], $split);
        // Sesi UJI dikunci
        $this->assertTrue($s4->fresh()->split_terkunci);
        $this->assertSame('UJI', $s4->fresh()->split);
        $this->assertFalse($s3->fresh()->split_terkunci);
    }

    public function test_kurang_dari_tiga_sesi_semua_latih(): void
    {
        $this->barang('BRG-A');
        $this->sesi('BRG-A', 2);
        $this->sesi('BRG-A', 2);

        app(VrService::class)->tulisManifest('v1', abaikanKecukupan: true);

        $this->assertSame(['LATIH'], array_values(array_unique(array_column($this->baris('v1'), 'split'))));
    }

    public function test_sesi_uji_terkunci_tetap_dan_sesi_baru_tidak_menjadi_uji_lagi(): void
    {
        $this->barang('BRG-A');
        $this->sesi('BRG-A', 2, 'LATIH');
        $uji = $this->sesi('BRG-A', 2, 'UJI', kunci: true);
        $this->sesi('BRG-A', 2, 'VALIDASI');
        $baru = $this->sesi('BRG-A', 2);

        app(VrService::class)->tulisManifest('v1', abaikanKecukupan: true);

        $per = collect($this->baris('v1'))->groupBy('sesi')->map(fn ($g) => $g->first()['split']);
        $this->assertSame('UJI', $per[$uji->id]);
        $this->assertSame('LATIH', $per[$baru->id]);
        $this->assertSame(1, $per->filter(fn ($s) => $s === 'UJI')->count());
    }

    public function test_sesi_impor_spike_dengan_split_latih_tidak_pernah_menjadi_uji(): void
    {
        $this->barang('BRG-A');
        foreach (['s1', 's2', 's3', 's4'] as $nama) {
            $this->sesi('BRG-A', 2, 'LATIH', "impor spike {$nama}");
        }

        app(VrService::class)->tulisManifest('v1', abaikanKecukupan: true);

        $this->assertSame(['LATIH'], array_values(array_unique(array_column($this->baris('v1'), 'split'))));
    }

    public function test_produk_asing_wajib_split_eksplisit_dan_ditulis_dengan_jenisnya(): void
    {
        $this->barang('BRG-A');
        $this->sesi('BRG-A', 2);
        $this->sesi('BUKAN_PRODUK', 2, 'UJI', 'asing: sabun merek X', kunci: true);
        $this->sesi('BUKAN_PRODUK', 1, 'LATIH');

        app(VrService::class)->tulisManifest('v1', abaikanKecukupan: true);

        $asing = collect($this->baris('v1'))->where('asing', '1');
        $this->assertCount(2, $asing);
        $this->assertSame(['sabun merek X'], $asing->pluck('jenis')->unique()->values()->all());
        $this->assertSame(['UJI'], $asing->pluck('split')->unique()->values()->all());
        $this->assertSame(['0'], collect($this->baris('v1'))->where('kelas', 'BRG-A')->pluck('asing')->unique()->values()->all());

        $this->sesi('BUKAN_PRODUK', 1, null, 'asing: sabun merek Y');
        $this->expectException(ValidationException::class);
        app(VrService::class)->tulisManifest('v2', abaikanKecukupan: true);
    }

    public function test_tanpa_kunci_tidak_mengubah_database(): void
    {
        $this->barang('BRG-A');
        foreach (range(1, 3) as $_) {
            $this->sesi('BRG-A', 1);
        }

        app(VrService::class)->tulisManifest('v1', abaikanKecukupan: true, kunciUji: false);

        $this->assertSame(0, VrSesi::where('split_terkunci', true)->count());
        $this->assertSame(3, VrSesi::whereNull('split')->count());
        $this->assertContains('UJI', array_column($this->baris('v1'), 'split')); // manifest tetap memuat UJI bawaan
    }

    public function test_kelas_dengan_data_kurang_tidak_diikutkan_kecuali_diabaikan(): void
    {
        config(['vr.foto_min_per_sku' => 4, 'vr.sesi_min_per_sku' => 2]);
        $this->barang('BRG-A');
        $this->barang('BRG-B');
        $this->barang('BRG-OFF', aktif: false);
        $this->sesi('BRG-A', 2);
        $this->sesi('BRG-A', 2);
        $this->sesi('BRG-B', 1);
        $this->sesi('BRG-OFF', 5);
        $this->sesi('BUKAN_PRODUK', 1);

        $hasil = app(VrService::class)->tulisManifest('v1');

        $this->assertSame(['BRG-A', 'BUKAN_PRODUK'], $hasil['kelas']);
        $this->assertSame(['BRG-A', 'BUKAN_PRODUK'], collect($this->baris('v1'))->pluck('kelas')->unique()->sort()->values()->all());
    }

    public function test_gagal_bila_tidak_ada_barang_dengan_data_cukup_dan_versi_tidak_valid(): void
    {
        $this->barang('BRG-A');
        $this->sesi('BRG-A', 1);
        try {
            app(VrService::class)->tulisManifest('v1');
            $this->fail('Seharusnya gagal.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('kelas', $e->errors());
        }
        $this->expectException(ValidationException::class);
        app(VrService::class)->tulisManifest('../salah', abaikanKecukupan: true);
    }

    public function test_command_vr_manifest(): void
    {
        $this->barang('BRG-A');
        $this->sesi('BRG-A', 2);

        $this->artisan('vr:manifest', ['versi' => 'cmd1', '--abaikan-kecukupan' => true])->assertSuccessful();
        Storage::disk('local')->assertExists('vr/export/cmd1/manifest.csv');

        $this->artisan('vr:manifest', ['versi' => 'cmd2'])->assertFailed(); // data kurang (target 60 foto)
    }
}
