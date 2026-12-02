<?php

namespace Tests\Feature;

use App\Models\Pengguna;
use App\Models\VrModel;
use App\Services\VrModelService;
use App\Services\VrService;
use App\Support\VrProsesPeluncur;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Uji asap sisi backend Fase 7 (proses dan manifest ditiru; tidak ada Python asli). Tes lengkap ditulis terpisah. */
class VrModelServiceSmokeTest extends TestCase
{
    use RefreshDatabase;

    private string $folderModel;
    private string $folderMl;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->folderModel = sys_get_temp_dir().DIRECTORY_SEPARATOR.'vr-model-publik-'.uniqid();
        $this->folderMl = sys_get_temp_dir().DIRECTORY_SEPARATOR.'vr-ml-uji-'.uniqid();
        File::makeDirectory($this->folderModel);
        File::makeDirectory($this->folderMl);
        config(['vr.models_path' => $this->folderModel, 'vr.ml_path' => $this->folderMl, 'vr.python' => PHP_BINARY]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folderModel);
        File::deleteDirectory($this->folderMl);
        parent::tearDown();
    }

    private function pengguna(string $role = 'PEMILIK'): Pengguna
    {
        $id = $role === 'PEMILIK' ? 'USR901' : 'USR902';

        return Pengguna::find($id) ?? Pengguna::create(['id_pengguna' => $id, 'nama' => $role, 'username' => strtolower($id), 'password' => 'password', 'role' => $role]);
    }

    private function tiruanPeluncur(?int $hasil = 1234, bool $hidup = true): void
    {
        $this->app->instance(VrProsesPeluncur::class, new class($hasil, $hidup) extends VrProsesPeluncur {
            public array $dilunc = [];

            public function __construct(private ?int $hasil, private bool $hidup)
            {
            }

            public function luncurkan(int $idModel): ?int
            {
                $this->dilunc[] = $idModel;

                return $this->hasil;
            }

            public function masihHidup(int $pid): bool
            {
                return $this->hidup;
            }
        });
    }

    private function tiruanManifest(bool $gagal = false): void
    {
        $this->mock(VrService::class, function ($m) use ($gagal) {
            $e = $m->shouldReceive('tulisManifest');
            $gagal ? $e->andThrow(ValidationException::withMessages(['kelas' => 'Data kurang.'])) : $e->andReturn(['path' => 'x', 'jumlah' => [], 'kelas' => []]);
            $m->shouldReceive('ringkasan')->andReturn([]);
            $m->shouldReceive('hasilCek')->andReturn(null); // halaman Model VR menampilkan ringkasan pemeriksaan data terakhir
        });
    }

    private function modelArsip(string $versi, string $status, array $meta = []): VrModel
    {
        foreach ([...VrModelService::BERKAS_UTAMA, VrModelService::BERKAS_META] as $nama) {
            Storage::disk('local')->put("vr/models/{$versi}/{$nama}", "isi {$versi} {$nama}");
        }

        return VrModel::create(['versi' => $versi, 'path' => "vr/models/{$versi}", 'status' => $status, 'progres' => 100, 'top1_uji' => 0.9, 'meta' => $meta]);
    }

    public function test_kasir_ditolak_dan_pemilik_melihat_status(): void
    {
        $this->actingAs($this->pengguna('KASIR'))->getJson(route('vr.model.status'))->assertForbidden();
        $this->actingAs($this->pengguna('KASIR'))->postJson(route('vr.retrain'))->assertForbidden();

        $this->actingAs($this->pengguna())->getJson(route('vr.model.status'))
            ->assertOk()->assertJsonStructure(['model_berjalan', 'model_aktif', 'models'])->assertJson(['models' => []]);
    }

    public function test_halaman_model_memuat_variabel_kontrak(): void
    {
        $this->tiruanPeluncur();
        $this->tiruanManifest();

        $this->actingAs($this->pengguna('KASIR'))->get(route('vr.model.index'))->assertForbidden();
        $this->actingAs($this->pengguna())->get(route('vr.model.index'))->assertOk()
            ->assertViewHasAll(['status', 'python_siap', 'ringkasan_data', 'bisa_retrain']);
    }

    public function test_retrain_mulai_lalu_ditolak_409_dan_manifest_gagal_422(): void
    {
        $this->tiruanPeluncur();
        $this->tiruanManifest();
        $pemilik = $this->pengguna();

        $this->actingAs($pemilik)->postJson(route('vr.retrain'))->assertStatus(202)->assertJsonPath('status.model_berjalan.progres', 0);
        $this->assertSame(1, VrModel::where('status', 'BERJALAN')->count());
        $this->actingAs($pemilik)->postJson(route('vr.retrain'))->assertStatus(409);
    }

    public function test_manifest_gagal_menghapus_baris_dan_membalas_422(): void
    {
        $this->tiruanPeluncur();
        $this->tiruanManifest(true);

        $this->actingAs($this->pengguna())->postJson(route('vr.retrain'))->assertStatus(422)->assertJsonPath('message', 'Data kurang.');
        $this->assertSame(0, VrModel::count());
    }

    public function test_luncur_gagal_menandai_gagal(): void
    {
        $this->tiruanPeluncur(null);
        $this->tiruanManifest();

        $this->actingAs($this->pengguna())->postJson(route('vr.retrain'))->assertStatus(500);
        $this->assertSame('GAGAL', VrModel::first()->status);
        $this->assertSame('Gagal memulai proses', VrModel::first()->log_tail);
    }

    public function test_proses_terputus_ditandai_gagal(): void
    {
        $this->tiruanPeluncur(1, false);
        VrModel::create(['versi' => 'v-lama', 'path' => 'x', 'status' => 'BERJALAN', 'heartbeat_at' => now()->subMinutes(6)]);
        VrModel::create(['versi' => 'v-mati', 'path' => 'x', 'status' => 'BERJALAN', 'heartbeat_at' => now(), 'pid' => 999]);

        $this->actingAs($this->pengguna())->getJson(route('vr.model.status'))->assertOk()->assertJsonPath('model_berjalan', null);
        $this->assertSame(2, VrModel::where('status', 'GAGAL')->where('log_tail', 'Proses terputus')->count());
    }

    public function test_aktifkan_menyalin_file_dan_kembalikan_dari_arsip(): void
    {
        $pemilik = $this->pengguna();
        $lama = $this->modelArsip('v-lama', 'AKTIF', ['salah_terima_produk_asing' => 0.01]);
        $baru = $this->modelArsip('v-baru', 'KANDIDAT', ['salah_terima_produk_asing' => 0.05]);
        $gagal = VrModel::create(['versi' => 'v-gagal', 'path' => 'x', 'status' => 'GAGAL']);

        $this->actingAs($pemilik)->postJson(route('vr.model.aktifkan', $gagal->id))->assertStatus(422);
        $this->actingAs($pemilik)->postJson(route('vr.model.kembalikan', $baru->id))->assertStatus(422);

        $this->actingAs($pemilik)->postJson(route('vr.model.aktifkan', $baru->id))->assertOk()->assertJson(['ok' => true]);
        $this->assertSame('ARSIP', $lama->refresh()->status);
        $this->assertSame('AKTIF', $baru->refresh()->status);
        $this->assertSame('isi v-baru model_meta.json', file_get_contents($this->folderModel.'/model_meta.json'));
        $this->assertSame('isi v-baru reference.json', file_get_contents($this->folderModel.'/reference.json'));
        $this->assertSame([], glob($this->folderModel.'/*.tmp-*'));

        $this->actingAs($pemilik)->postJson(route('vr.model.kembalikan', $lama->id))->assertOk();
        $this->assertSame('AKTIF', $lama->refresh()->status);
        $this->assertSame('ARSIP', $baru->refresh()->status);
        $this->assertSame('isi v-lama product_classifier.onnx', file_get_contents($this->folderModel.'/product_classifier.onnx'));
    }

    public function test_aktivasi_gagal_salin_membatalkan_transaksi(): void
    {
        $lama = $this->modelArsip('v-lama', 'AKTIF');
        $baru = $this->modelArsip('v-baru', 'KANDIDAT');
        Storage::disk('local')->delete('vr/models/v-baru/reference.json');

        $this->actingAs($this->pengguna())->postJson(route('vr.model.aktifkan', $baru->id))->assertStatus(500);
        $this->assertSame('AKTIF', $lama->refresh()->status);
        $this->assertSame('KANDIDAT', $baru->refresh()->status);
        $this->assertFalse(file_exists($this->folderModel.'/model_meta.json'));
    }

    public function test_perbandingan_menandai_lebih_buruk(): void
    {
        $this->modelArsip('v-lama', 'AKTIF', ['salah_terima_produk_asing' => 0.01]);
        $baru = $this->modelArsip('v-baru', 'KANDIDAT', ['salah_terima_produk_asing' => 0.05]);
        $baru->update(['top1_uji' => 0.95]);

        $hasil = $this->actingAs($this->pengguna())->getJson(route('vr.model.status'))->assertOk()->json();
        $kand = collect($hasil['models'])->firstWhere('versi', 'v-baru');
        $this->assertTrue($kand['perbandingan']['lebih_buruk']);
        $this->assertSame(0.05, $kand['perbandingan']['selisih_top1_uji']);
        $this->assertTrue($kand['dapat_diaktifkan']);
        $this->assertSame('v-lama', $hasil['model_aktif']['versi']);
    }

    public function test_jalankan_dengan_pipeline_tiruan_menjadi_kandidat(): void
    {
        config(['vr.python' => PHP_BINARY]);
        // "Python" tiruan = PHP itu sendiri menjalankan skrip bernama run_pipeline.py
        File::put($this->folderMl.'/run_pipeline.py', <<<'PHP'
<?php
$o = getopt('', ['versi:', 'manifest:']);
$dir = __DIR__.'/output/'.$o['versi'];
mkdir($dir, 0777, true);
file_put_contents($dir.'/progress.json', json_encode(['tahap' => 'selesai', 'progres' => 100, 'status' => 'SELESAI', 'log_tail' => ['ok'], 'updated_at' => '2026-11-15T10:00:00+00:00']));
foreach (['product_classifier.onnx', 'classes.json', 'reference.json', 'model_meta.json'] as $n) file_put_contents("$dir/$n", $n);
file_put_contents($dir.'/laporan_evaluasi.json', json_encode(['versi' => $o['versi'], 'top1_validasi' => 0.94, 'top1_uji' => 0.91, 'salah_terima_produk_asing' => 0.02, 'salah_tolak' => 0.1, 'kalibrasi_sah' => true, 'sah_untuk_gerbang' => true, 'bocor' => 'dibuang']));
exit(0);
PHP);
        $model = VrModel::create(['versi' => 'v-tiruan', 'path' => 'vr/models/v-tiruan', 'status' => 'BERJALAN', 'heartbeat_at' => now()]);
        Storage::disk('local')->put('vr/export/v-tiruan/manifest.csv', "path\n");

        $layanan = $this->app->make(VrModelService::class);
        $layanan->jedaMikrodetik = 10_000;
        $this->assertSame(0, $layanan->jalankan($model));

        $model->refresh();
        $this->assertSame('KANDIDAT', $model->status);
        $this->assertEquals(0.91, (float) $model->top1_uji);
        $this->assertArrayNotHasKey('bocor', $model->meta);
        $this->assertTrue($model->meta['sah_untuk_gerbang']);
        $this->assertTrue(Storage::disk('local')->exists('vr/models/v-tiruan/reference.json'));
    }

    public function test_jalankan_tanpa_python_menjadi_gagal(): void
    {
        config(['vr.python' => null]);
        $model = VrModel::create(['versi' => 'v-x', 'path' => 'x', 'status' => 'BERJALAN', 'heartbeat_at' => now()]);

        $this->assertSame(1, $this->app->make(VrModelService::class)->jalankan($model));
        $this->assertSame('GAGAL', $model->refresh()->status);
        $this->assertStringContainsString('Program pelatihan belum terpasang', $model->log_tail);
    }
}
