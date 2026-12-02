<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\Pengguna;
use App\Models\VrFoto;
use App\Models\VrModel;
use App\Models\VrSesi;
use App\Services\VrModelService;
use App\Support\VrProsesPeluncur;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Pengujian independen Fase 7 (spec VR bagian 6.2, 12, 14.1, 15, 17 Fase 7): hak akses, kunci satu proses,
 * retrain, command vr:retrain-jalankan, aktivasi, kembalikan, kontrak status JSON, model GAGAL, halaman.
 * Proses Python dan peluncur ditiru; tidak ada Python asli, tidak ada tulisan ke public/models/ asli.
 */
class VrModelTest extends TestCase
{
    use RefreshDatabase;

    private string $folderModel;
    private string $folderMl;
    private object $peluncur;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->folderModel = sys_get_temp_dir().DIRECTORY_SEPARATOR.'vrt-publik-'.uniqid();
        $this->folderMl = sys_get_temp_dir().DIRECTORY_SEPARATOR.'vrt-ml-'.uniqid();
        File::makeDirectory($this->folderModel);
        File::makeDirectory($this->folderMl);
        config(['vr.models_path' => $this->folderModel, 'vr.ml_path' => $this->folderMl, 'vr.python' => PHP_BINARY]);
        $this->pasangPeluncur();
        // Percepat polling progres di command tanpa mengubah kode aplikasi.
        $this->app->resolving(VrModelService::class, function (VrModelService $s): void {
            $s->jedaMikrodetik = 10_000;
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        if (in_array('vrujitest', stream_get_wrappers(), true)) {
            stream_wrapper_unregister('vrujitest');
        }
        File::deleteDirectory($this->folderModel);
        File::deleteDirectory($this->folderMl);
        parent::tearDown();
    }

    // ------------------------------------------------------------ pembantu

    private function pemilik(): Pengguna
    {
        return Pengguna::find('USR951') ?? Pengguna::create(['id_pengguna' => 'USR951', 'nama' => 'Pemilik', 'username' => 'usr951', 'password' => 'password', 'role' => 'PEMILIK']);
    }

    private function kasir(): Pengguna
    {
        return Pengguna::find('USR952') ?? Pengguna::create(['id_pengguna' => 'USR952', 'nama' => 'Kasir', 'username' => 'usr952', 'password' => 'password', 'role' => 'KASIR']);
    }

    /** Peluncur tiruan: mencatat id yang diluncurkan; $hasil null = gagal meluncurkan; $hidup = jawaban masihHidup(). */
    private function pasangPeluncur(?int $hasil = 4321, bool $hidup = true): object
    {
        $this->peluncur = new class($hasil, $hidup) extends VrProsesPeluncur {
            public array $dilunc = [];
            public array $dicek = [];

            public function __construct(private ?int $hasil, public bool $hidup)
            {
            }

            public function luncurkan(int $idModel): ?int
            {
                $this->dilunc[] = $idModel;

                return $this->hasil;
            }

            public function masihHidup(int $pid): bool
            {
                $this->dicek[] = $pid;

                return $this->hidup;
            }
        };
        $this->app->instance(VrProsesPeluncur::class, $this->peluncur);

        return $this->peluncur;
    }

    /** Data cukup untuk satu barang VR aktif (ambang foto/sesi diturunkan jadi 1). */
    private function siapkanData(string $id = 'BRG-A', bool $aktif = true): void
    {
        config(['vr.foto_min_per_sku' => 1, 'vr.sesi_min_per_sku' => 1]);
        $barang = Barang::create(['id_barang' => $id, 'nama_barang' => "Barang {$id}", 'kategori_barang' => 'Uji', 'jenis' => 'UMUM', 'batas_minimum' => 1]);
        $barang->umum()->create(['harga_beli' => 1, 'harga_jual' => 2, 'margin' => 100, 'stok' => 1]);
        $barang->vr_aktif = $aktif;
        $barang->save();
        $sesi = VrSesi::create(['kelas' => $id]);
        VrFoto::create(['id_sesi' => $sesi->id, 'kelas' => $id, 'path' => "vr/dataset/{$id}/{$sesi->id}/0.jpg", 'lebar' => 320, 'tinggi' => 320, 'ukuran_byte' => 1]);
    }

    private function berkasModel(): array
    {
        return ['product_classifier.onnx', 'classes.json', 'reference.json', 'model_meta.json'];
    }

    /** Buat baris vr_model beserta empat berkas arsip di vr/models/{versi}/ (isi = "{versi}:{nama}"). */
    private function arsip(string $versi, string $status, array $meta = [], ?float $top1Uji = 0.9, bool $denganBerkas = true): VrModel
    {
        if ($denganBerkas) {
            foreach ($this->berkasModel() as $nama) {
                Storage::disk('local')->put("vr/models/{$versi}/{$nama}", "{$versi}:{$nama}");
            }
        }

        return VrModel::create([
            'versi' => $versi, 'path' => "vr/models/{$versi}", 'status' => $status, 'progres' => 100,
            'top1_uji' => $top1Uji, 'meta' => $meta, 'heartbeat_at' => now(),
        ]);
    }

    /** Isi folder public/models sementara dengan "model lama" bertanda. */
    private function isiPublikLama(): void
    {
        foreach ($this->berkasModel() as $nama) {
            file_put_contents($this->folderModel.DIRECTORY_SEPARATOR.$nama, "lama:{$nama}");
        }
    }

    private function fotoPublik(): array
    {
        $hasil = [];
        foreach (glob($this->folderModel.DIRECTORY_SEPARATOR.'*') as $f) {
            $hasil[basename($f)] = file_get_contents($f);
        }
        ksort($hasil);

        return $hasil;
    }

    /** Skrip "pipeline" tiruan: PHP dijalankan sebagai "python" dan membaca skenario.json. */
    private function pasangPipelineTiruan(array $skenario): void
    {
        config(['vr.python' => PHP_BINARY]);
        File::put($this->folderMl.'/skenario.json', json_encode($skenario));
        File::put($this->folderMl.'/run_pipeline.py', <<<'PHP'
<?php
$o = getopt('', ['versi:', 'manifest:']);
$s = json_decode(file_get_contents(__DIR__.'/skenario.json'), true);
if (!empty($s['tanpa_progress'])) { fwrite(STDERR, "boom-dari-stderr\n"); exit($s['kode'] ?? 1); }
$dir = __DIR__.'/output/'.$o['versi'];
mkdir($dir, 0777, true);
file_put_contents($dir.'/progress.json', json_encode([
    'tahap' => 'ekspor_onnx', 'progres' => 100, 'status' => $s['status'], 'log_tail' => $s['log'], 'updated_at' => gmdate('c'),
]));
if ($s['berkas'] ?? true) {
    foreach (['product_classifier.onnx', 'classes.json', 'reference.json', 'model_meta.json'] as $n) {
        file_put_contents("$dir/$n", $o['versi'].':'.$n);
    }
    mkdir("$dir/sub", 0777, true);
    file_put_contents("$dir/sub/x.txt", 'bersarang');
}
if ($s['laporan'] ?? true) {
    file_put_contents("$dir/laporan_evaluasi.json", json_encode(array_merge(['versi' => $o['versi']], $s['laporan_isi'] ?? [])));
}
file_put_contents("$dir/argumen.json", json_encode($o));
exit($s['kode']);
PHP);
    }

    private function laporanBagus(): array
    {
        return [
            'top1_validasi' => 0.94, 'top1_uji' => 0.91, 'top1_uji_classifier' => 0.9, 'top1_uji_knn' => 0.92,
            'salah_terima_produk_asing' => 0.02, 'salah_tolak' => 0.1, 'kalibrasi_sah' => true, 'sah_untuk_gerbang' => true,
            'jumlah_foto' => 123, 'per_sku' => ['BRG-A' => 0.9], 'bocor_tak_diringkas' => 'dibuang',
        ];
    }

    /** Mulai retrain lewat endpoint (peluncur tiruan) sehingga manifest ada; kembalikan baris BERJALAN. */
    private function mulaiRetrain(): VrModel
    {
        $this->siapkanData();
        $this->actingAs($this->pemilik())->postJson(route('vr.retrain'))->assertStatus(202);

        return VrModel::where('status', 'BERJALAN')->firstOrFail();
    }

    // ------------------------------------------------------- 1. hak akses

    public function test_kasir_ditolak_di_semua_route_model_dan_retrain(): void
    {
        $kasir = $this->kasir();
        $this->actingAs($kasir)->get(route('vr.model.index'))->assertForbidden();
        $this->actingAs($kasir)->postJson(route('vr.retrain'))->assertForbidden();
        $this->actingAs($kasir)->getJson(route('vr.model.status'))->assertForbidden();
        $this->actingAs($kasir)->postJson(route('vr.model.aktifkan', 1))->assertForbidden();
        $this->actingAs($kasir)->postJson(route('vr.model.kembalikan', 1))->assertForbidden();
        $this->assertSame(0, VrModel::count());
    }

    public function test_tamu_diarahkan_ke_login_di_semua_route_model_dan_retrain(): void
    {
        $this->get(route('vr.model.index'))->assertRedirect(route('login'));
        $this->post(route('vr.retrain'))->assertRedirect(route('login'));
        $this->get(route('vr.model.status'))->assertRedirect(route('login'));
        $this->post(route('vr.model.aktifkan', 1))->assertRedirect(route('login'));
        $this->post(route('vr.model.kembalikan', 1))->assertRedirect(route('login'));
        $this->getJson(route('vr.model.status'))->assertUnauthorized();
        $this->assertSame(0, VrModel::count());
    }

    public function test_kasir_tidak_bisa_mengaktifkan_walau_model_ada(): void
    {
        $kand = $this->arsip('v-kand', 'KANDIDAT');
        $this->actingAs($this->kasir())->postJson(route('vr.model.aktifkan', $kand->id))->assertForbidden();
        $this->assertSame('KANDIDAT', $kand->refresh()->status);
        $this->assertSame([], $this->fotoPublik());
    }

    public function test_pemilik_diterima_di_semua_route(): void
    {
        $pemilik = $this->pemilik();
        $this->actingAs($pemilik)->get(route('vr.model.index'))->assertOk();
        $this->actingAs($pemilik)->getJson(route('vr.model.status'))->assertOk();
        // Lolos middleware (bukan 403): data kosong -> 422; id tak ada -> 404.
        $this->actingAs($pemilik)->postJson(route('vr.retrain'))->assertStatus(422);
        $this->actingAs($pemilik)->postJson(route('vr.model.aktifkan', 999))->assertNotFound();
        $this->actingAs($pemilik)->postJson(route('vr.model.kembalikan', 999))->assertNotFound();
    }

    // ---------------------------------------------------- 2. kunci proses

    public function test_retrain_kedua_saat_ada_berjalan_dengan_heartbeat_baru_ditolak_409(): void
    {
        $this->siapkanData();
        $lama = VrModel::create(['versi' => 'v-jalan', 'path' => 'x', 'status' => 'BERJALAN', 'heartbeat_at' => now()->subMinute()]);

        $this->actingAs($this->pemilik())->postJson(route('vr.retrain'))->assertStatus(409)->assertJsonStructure(['message']);

        $this->assertSame(1, VrModel::count());
        $this->assertSame('BERJALAN', $lama->refresh()->status);
        $this->assertSame([], $this->peluncur->dilunc);
        $this->assertSame([], Storage::disk('local')->allFiles('vr/export'));
    }

    public function test_berjalan_basi_tanpa_pid_ditandai_terputus_lalu_retrain_baru_boleh(): void
    {
        $this->siapkanData();
        $lama = VrModel::create(['versi' => 'v-basi', 'path' => 'x', 'status' => 'BERJALAN', 'heartbeat_at' => now()->subMinutes(6)]);

        $this->actingAs($this->pemilik())->postJson(route('vr.retrain'))->assertStatus(202);

        $lama->refresh();
        $this->assertSame('GAGAL', $lama->status);
        $this->assertSame('Proses terputus', $lama->log_tail);
        $this->assertNull($lama->pid);
        $this->assertSame(1, VrModel::where('status', 'BERJALAN')->count());
        $this->assertCount(1, $this->peluncur->dilunc);
    }

    public function test_berjalan_dengan_pid_mati_ditandai_terputus_walau_heartbeat_baru(): void
    {
        $this->pasangPeluncur(1, false);
        $m = VrModel::create(['versi' => 'v-mati', 'path' => 'x', 'status' => 'BERJALAN', 'heartbeat_at' => now(), 'pid' => 777]);

        $this->actingAs($this->pemilik())->getJson(route('vr.model.status'))->assertOk()->assertJsonPath('model_berjalan', null);

        $this->assertSame('GAGAL', $m->refresh()->status);
        $this->assertSame('Proses terputus', $m->log_tail);
        $this->assertContains(777, $this->peluncur->dicek);
    }

    public function test_berjalan_basi_dengan_pid_mati_ditandai_terputus_lalu_retrain_boleh(): void
    {
        $this->siapkanData();
        $this->pasangPeluncur(1, false);
        $m = VrModel::create(['versi' => 'v-mati2', 'path' => 'x', 'status' => 'BERJALAN', 'heartbeat_at' => now()->subMinutes(30), 'pid' => 777]);

        $this->actingAs($this->pemilik())->postJson(route('vr.retrain'))->assertStatus(202);
        $this->assertSame('GAGAL', $m->refresh()->status);
    }

    public function test_berjalan_basi_tetapi_pid_hidup_tidak_ditandai_terputus(): void
    {
        $this->pasangPeluncur(1, true);
        $m = VrModel::create(['versi' => 'v-lama-hidup', 'path' => 'x', 'status' => 'BERJALAN', 'heartbeat_at' => now()->subMinutes(20), 'pid' => 888]);

        $hasil = $this->actingAs($this->pemilik())->getJson(route('vr.model.status'))->assertOk()->json();

        $this->assertSame('BERJALAN', $m->refresh()->status);
        $this->assertNotNull($hasil['model_berjalan']);
        $this->assertSame('v-lama-hidup', $hasil['model_berjalan']['versi']);
        $this->assertContains(888, $this->peluncur->dicek);
    }

    /**
     * Spec 12 butir 1 dan 6.2: "hanya satu AKTIF dan paling banyak satu BERJALAN"; retrain ditolak bila sudah ada proses.
     * Proses Python yang masih hidup (pid hidup) tetapi heartbeat basi (satu tahap lama tanpa progress.json baru) tidak
     * dianggap terputus; retrain kedua seharusnya tetap ditolak 409, bukan meluncurkan proses kedua.
     */
    public function test_retrain_kedua_ditolak_saat_proses_lama_masih_hidup_walau_heartbeat_basi(): void
    {
        $this->siapkanData();
        $this->pasangPeluncur(1, true);
        VrModel::create(['versi' => 'v-lama-hidup', 'path' => 'x', 'status' => 'BERJALAN', 'heartbeat_at' => now()->subMinutes(20), 'pid' => 888]);

        $this->actingAs($this->pemilik())->postJson(route('vr.retrain'))->assertStatus(409);

        $this->assertSame(1, VrModel::where('status', 'BERJALAN')->count(), 'Paling banyak satu BERJALAN (spec 6.2).');
        $this->assertSame([], $this->peluncur->dilunc);
    }

    // -------------------------------------------------------- 3. retrain

    public function test_retrain_data_kurang_422_tanpa_baris_tertinggal(): void
    {
        // Konfigurasi bawaan (60 foto/4 sesi): satu foto tidak cukup.
        $barang = Barang::create(['id_barang' => 'BRG-A', 'nama_barang' => 'A', 'kategori_barang' => 'Uji', 'jenis' => 'UMUM', 'batas_minimum' => 1]);
        $barang->umum()->create(['harga_beli' => 1, 'harga_jual' => 2, 'margin' => 100, 'stok' => 1]);
        $barang->vr_aktif = true;
        $barang->save();

        $this->actingAs($this->pemilik())->postJson(route('vr.retrain'))
            ->assertStatus(422)->assertJsonStructure(['message']);

        $this->assertSame(0, VrModel::count());
        $this->assertSame([], $this->peluncur->dilunc);
        $this->assertSame([], Storage::disk('local')->allFiles('vr/export'));
    }

    public function test_retrain_sukses_membuat_baris_berjalan_manifest_dan_memanggil_peluncur(): void
    {
        Carbon::setTestNow('2026-11-15 10:30:00');
        $this->siapkanData();
        $pemilik = $this->pemilik();

        $this->actingAs($pemilik)->postJson(route('vr.retrain'))
            ->assertStatus(202)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('status.model_berjalan.versi', '20261115-1030')
            ->assertJsonPath('status.model_berjalan.progres', 0);

        $m = VrModel::firstOrFail();
        $this->assertSame('20261115-1030', $m->versi);
        $this->assertSame('vr/models/20261115-1030', $m->path);
        $this->assertSame('BERJALAN', $m->status);
        $this->assertSame($pemilik->id_pengguna, $m->dibuat_oleh);
        $this->assertNotNull($m->heartbeat_at);
        $this->assertSame([$m->id], $this->peluncur->dilunc);

        $disk = Storage::disk('local');
        $this->assertTrue($disk->exists('vr/export/20261115-1030/manifest.csv'));
        $isi = $disk->get('vr/export/20261115-1030/manifest.csv');
        $this->assertStringContainsString('path', explode("\n", $isi)[0]);
        $this->assertStringContainsString('BRG-A', $isi);
    }

    public function test_retrain_mengabaikan_barang_vr_nonaktif_di_manifest(): void
    {
        Carbon::setTestNow('2026-11-15 10:31:00');
        $this->siapkanData('BRG-A');
        $this->siapkanData('BRG-B', false);

        $this->actingAs($this->pemilik())->postJson(route('vr.retrain'))->assertStatus(202);

        $isi = Storage::disk('local')->get('vr/export/20261115-1031/manifest.csv');
        $this->assertStringContainsString('BRG-A', $isi);
        $this->assertStringNotContainsString('BRG-B', $isi);
    }

    public function test_peluncur_gagal_menandai_baris_gagal(): void
    {
        $this->siapkanData();
        $this->pasangPeluncur(null);

        $this->actingAs($this->pemilik())->postJson(route('vr.retrain'))->assertStatus(500);

        $m = VrModel::firstOrFail();
        $this->assertSame('GAGAL', $m->status);
        $this->assertNotSame('', trim((string) $m->log_tail));
        $this->assertSame(0, VrModel::where('status', 'BERJALAN')->count());
    }

    public function test_versi_kembar_dalam_satu_menit_ditolak_409(): void
    {
        Carbon::setTestNow('2026-11-15 10:30:10');
        $this->siapkanData();
        VrModel::create(['versi' => '20261115-1030', 'path' => 'x', 'status' => 'GAGAL']);

        $this->actingAs($this->pemilik())->postJson(route('vr.retrain'))->assertStatus(409)->assertJsonStructure(['message']);

        $this->assertSame(1, VrModel::count());
        $this->assertSame([], $this->peluncur->dilunc);
    }

    public function test_retrain_setelah_selesai_di_menit_berikutnya_boleh(): void
    {
        Carbon::setTestNow('2026-11-15 10:30:10');
        $this->siapkanData();
        VrModel::create(['versi' => '20261115-1030', 'path' => 'x', 'status' => 'KANDIDAT', 'heartbeat_at' => now()]);
        Carbon::setTestNow('2026-11-15 10:31:10');

        $this->actingAs($this->pemilik())->postJson(route('vr.retrain'))->assertStatus(202);
        $this->assertSame(2, VrModel::count());
    }

    // ------------------------------------------ 4. command vr:retrain-jalankan

    public function test_command_pipeline_sukses_menjadi_kandidat(): void
    {
        $this->pasangPipelineTiruan(['status' => 'SELESAI', 'kode' => 0, 'log' => ['ok'], 'laporan_isi' => $this->laporanBagus()]);
        $m = $this->mulaiRetrain();

        $this->artisan('vr:retrain-jalankan', ['id' => $m->id])->assertExitCode(0);

        $m->refresh();
        $this->assertSame('KANDIDAT', $m->status);
        $this->assertSame(100, (int) $m->progres);
        $this->assertNull($m->pid);
        $this->assertEquals(0.94, (float) $m->top1_validasi);
        $this->assertEquals(0.91, (float) $m->top1_uji);
        $this->assertEquals(0.02, $m->meta['salah_terima_produk_asing']);
        $this->assertEquals(0.1, $m->meta['salah_tolak']);
        $this->assertTrue($m->meta['kalibrasi_sah']);
        $this->assertTrue($m->meta['sah_untuk_gerbang']);
        $this->assertSame(['BRG-A' => 0.9], $m->meta['per_sku']);
        $this->assertArrayNotHasKey('bocor_tak_diringkas', $m->meta);

        $disk = Storage::disk('local');
        foreach ($this->berkasModel() as $nama) {
            $this->assertTrue($disk->exists("vr/models/{$m->versi}/{$nama}"), "{$nama} harus ada di arsip");
            $this->assertSame("{$m->versi}:{$nama}", $disk->get("vr/models/{$m->versi}/{$nama}"));
        }
        $this->assertTrue($disk->exists("vr/models/{$m->versi}/laporan_evaluasi.json"));
        $this->assertSame('bersarang', $disk->get("vr/models/{$m->versi}/sub/x.txt"));

        // Perintah tetap: argumen --versi dan --manifest benar.
        $argumen = json_decode(File::get($this->folderMl."/output/{$m->versi}/argumen.json"), true);
        $this->assertSame($m->versi, $argumen['versi']);
        $this->assertSame($disk->path("vr/export/{$m->versi}/manifest.csv"), $argumen['manifest']);

        // KANDIDAT tidak otomatis aktif dan tidak menyentuh public/models.
        $this->assertSame([], $this->fotoPublik());
        $this->assertSame(0, VrModel::where('status', 'AKTIF')->count());
    }

    public function test_command_pipeline_gagal_kalibrasi_kode_3_menjadi_gagal_dan_aktif_tidak_berubah(): void
    {
        $aktif = $this->arsip('v-aktif', 'AKTIF');
        $this->isiPublikLama();
        $sebelum = $this->fotoPublik();
        $this->pasangPipelineTiruan(['status' => 'GAGAL', 'kode' => 3, 'log' => ['kalibrasi', 'Model TIDAK boleh diaktifkan: kalibrasi tidak sah'], 'laporan_isi' => $this->laporanBagus()]);
        $m = $this->mulaiRetrain();

        $this->artisan('vr:retrain-jalankan', ['id' => $m->id])->assertExitCode(1);

        $m->refresh();
        $this->assertSame('GAGAL', $m->status);
        $this->assertStringContainsString('kalibrasi tidak sah', (string) $m->log_tail);
        $this->assertNull($m->pid);
        $this->assertSame('AKTIF', $aktif->refresh()->status);
        $this->assertSame(1, VrModel::where('status', 'AKTIF')->count());
        $this->assertSame($sebelum, $this->fotoPublik());
        // Model GAGAL tidak bisa diaktifkan.
        $this->actingAs($this->pemilik())->postJson(route('vr.model.aktifkan', $m->id))->assertStatus(422);
        $this->assertSame($sebelum, $this->fotoPublik());
    }

    public function test_command_proses_crash_tanpa_progress_menjadi_gagal_dengan_kode_keluar(): void
    {
        $this->pasangPipelineTiruan(['tanpa_progress' => true, 'kode' => 7]);
        $m = $this->mulaiRetrain();

        $this->artisan('vr:retrain-jalankan', ['id' => $m->id])->assertExitCode(1);

        $m->refresh();
        $this->assertSame('GAGAL', $m->status);
        $this->assertStringContainsString('kode 7', (string) $m->log_tail, 'Kode keluar proses harus tampil di log_tail');
        $this->assertStringContainsString('boom-dari-stderr', (string) $m->log_tail);
    }

    public function test_command_kode_nol_tanpa_laporan_menjadi_gagal(): void
    {
        $this->pasangPipelineTiruan(['status' => 'SELESAI', 'kode' => 0, 'log' => ['ok'], 'laporan' => false]);
        $m = $this->mulaiRetrain();

        $this->artisan('vr:retrain-jalankan', ['id' => $m->id])->assertExitCode(1);

        $this->assertSame('GAGAL', $m->refresh()->status);
    }

    public function test_command_kode_nol_tetapi_progress_gagal_tetap_gagal(): void
    {
        $this->pasangPipelineTiruan(['status' => 'GAGAL', 'kode' => 0, 'log' => ['gagal-semu'], 'laporan_isi' => $this->laporanBagus()]);
        $m = $this->mulaiRetrain();

        $this->artisan('vr:retrain-jalankan', ['id' => $m->id])->assertExitCode(1);

        $this->assertSame('GAGAL', $m->refresh()->status);
    }

    public function test_command_vr_python_kosong_menjadi_gagal_dengan_pesan_jelas(): void
    {
        $m = $this->mulaiRetrain();
        config(['vr.python' => '']); // VR_PYTHON dikosongkan setelah retrain dimulai

        $this->artisan('vr:retrain-jalankan', ['id' => $m->id])->assertExitCode(1);

        $m->refresh();
        $this->assertSame('GAGAL', $m->status);
        $this->assertStringContainsString('Program pelatihan belum terpasang', (string) $m->log_tail);
    }

    public function test_command_vr_python_menunjuk_berkas_tak_ada_menjadi_gagal(): void
    {
        $m = $this->mulaiRetrain();
        config(['vr.python' => $this->folderMl.'/tidak-ada.exe']);

        $this->artisan('vr:retrain-jalankan', ['id' => $m->id])->assertExitCode(1);

        $this->assertSame('GAGAL', $m->refresh()->status);
        $this->assertStringContainsString('Program pelatihan belum terpasang', (string) $m->log_tail);
    }

    public function test_command_menolak_id_tak_ada_dan_model_bukan_berjalan(): void
    {
        $this->artisan('vr:retrain-jalankan', ['id' => 999])->assertExitCode(1);

        $k = $this->arsip('v-k', 'KANDIDAT');
        $this->artisan('vr:retrain-jalankan', ['id' => $k->id])->assertExitCode(1);
        $this->assertSame('KANDIDAT', $k->refresh()->status);
    }

    // ---------------------------------------------------------- 5. aktivasi

    public function test_aktifkan_kandidat_menjadikan_aktif_dan_arsipkan_lama_dan_menyalin_empat_berkas(): void
    {
        $pemilik = $this->pemilik();
        $lama = $this->arsip('v-lama', 'AKTIF');
        $baru = $this->arsip('v-baru', 'KANDIDAT');
        $this->isiPublikLama();

        $this->actingAs($pemilik)->postJson(route('vr.model.aktifkan', $baru->id))->assertOk()->assertJson(['ok' => true]);

        $this->assertSame('ARSIP', $lama->refresh()->status);
        $baru->refresh();
        $this->assertSame('AKTIF', $baru->status);
        $this->assertSame($pemilik->id_pengguna, $baru->diaktifkan_oleh);
        $this->assertNotNull($baru->diaktifkan_at);
        $this->assertSame(1, VrModel::where('status', 'AKTIF')->count());

        $this->assertSame([
            'classes.json' => 'v-baru:classes.json',
            'model_meta.json' => 'v-baru:model_meta.json',
            'product_classifier.onnx' => 'v-baru:product_classifier.onnx',
            'reference.json' => 'v-baru:reference.json',
        ], $this->fotoPublik());
        $this->assertSame([], glob($this->folderModel.'/*.tmp*'));
    }

    public function test_aktifkan_pertama_kali_tanpa_model_aktif_dan_folder_publik_belum_ada(): void
    {
        File::deleteDirectory($this->folderModel);
        $baru = $this->arsip('v-pertama', 'KANDIDAT');

        $this->actingAs($this->pemilik())->postJson(route('vr.model.aktifkan', $baru->id))->assertOk();

        $this->assertSame('AKTIF', $baru->refresh()->status);
        $this->assertSame('v-pertama:model_meta.json', file_get_contents($this->folderModel.'/model_meta.json'));
    }

    public function test_model_meta_json_ditulis_paling_akhir(): void
    {
        // Folder publik lewat stream wrapper sehingga urutan rename terekam (mtime tidak andal untuk ini).
        $urutan = $this->pasangWrapper();
        $baru = $this->arsip('v-baru', 'KANDIDAT');
        $this->arsip('v-lama', 'AKTIF');

        $this->actingAs($this->pemilik())->postJson(route('vr.model.aktifkan', $baru->id))->assertOk();

        $namaAkhir = array_map(fn (string $p): string => basename(str_replace('\\', '/', $p)), $urutan->rename);
        $this->assertCount(4, $namaAkhir);
        $this->assertSame('model_meta.json', end($namaAkhir), 'model_meta.json harus di-rename paling akhir: '.implode(',', $namaAkhir));
        $this->assertEqualsCanonicalizing($this->berkasModel(), $namaAkhir);
        // Tujuan rename adalah nama final, sumbernya nama sementara (bukan tulis langsung ke nama final).
        foreach ($urutan->renameDari as $dari) {
            $this->assertStringContainsString('.tmp', $dari);
        }
        // Tidak ada penulisan langsung ke nama final model_meta.json sebelum rename.
        $this->assertNotContains('model_meta.json', $urutan->tulisLangsung);
    }

    #[DataProvider('statusBukanKandidat')]
    public function test_aktifkan_status_selain_kandidat_ditolak_422_tanpa_perubahan(string $status): void
    {
        $aktif = $status === 'AKTIF' ? null : $this->arsip('v-aktif', 'AKTIF');
        $this->isiPublikLama();
        $sebelum = $this->fotoPublik();
        $target = $this->arsip('v-target', $status);

        $this->actingAs($this->pemilik())->postJson(route('vr.model.aktifkan', $target->id))
            ->assertStatus(422)->assertJsonStructure(['message']);

        $this->assertSame($status, $target->refresh()->status);
        if ($aktif) {
            $this->assertSame('AKTIF', $aktif->refresh()->status);
        }
        $this->assertSame($sebelum, $this->fotoPublik());
        $this->assertNull($target->diaktifkan_at);
    }

    public static function statusBukanKandidat(): array
    {
        return ['GAGAL' => ['GAGAL'], 'BERJALAN' => ['BERJALAN'], 'AKTIF' => ['AKTIF'], 'ARSIP' => ['ARSIP']];
    }

    public function test_aktifkan_gagal_karena_berkas_arsip_hilang_tidak_mengubah_apa_pun(): void
    {
        $lama = $this->arsip('v-lama', 'AKTIF');
        $baru = $this->arsip('v-baru', 'KANDIDAT');
        $this->isiPublikLama();
        $sebelum = $this->fotoPublik();
        Storage::disk('local')->delete('vr/models/v-baru/classes.json');

        $this->actingAs($this->pemilik())->postJson(route('vr.model.aktifkan', $baru->id))
            ->assertStatus(500)->assertJsonStructure(['message']);

        $this->assertSame('AKTIF', $lama->refresh()->status);
        $this->assertSame('KANDIDAT', $baru->refresh()->status);
        $this->assertSame($sebelum, $this->fotoPublik());
        $this->assertSame([], glob($this->folderModel.'/*.tmp*'));
    }

    public function test_aktifkan_gagal_di_tengah_pemasangan_membatalkan_status_dan_membersihkan_sementara(): void
    {
        $urutan = $this->pasangWrapper();
        $urutan->gagalRename = ['reference.json'];
        $lama = $this->arsip('v-lama', 'AKTIF');
        $baru = $this->arsip('v-baru', 'KANDIDAT');
        $this->isiPublikLama();

        $this->actingAs($this->pemilik())->postJson(route('vr.model.aktifkan', $baru->id))->assertStatus(500);

        $this->assertSame('AKTIF', $lama->refresh()->status);
        $this->assertSame('KANDIDAT', $baru->refresh()->status);
        $this->assertSame(1, VrModel::where('status', 'AKTIF')->count());
        $this->assertSame([], glob($this->folderModel.'/*.tmp*'), 'Berkas sementara harus dibersihkan');
        // model_meta.json (penanda versi bagi kasir) belum disentuh karena ditulis paling akhir.
        $this->assertSame('lama:model_meta.json', file_get_contents($this->folderModel.'/model_meta.json'));
    }

    public function test_aktifkan_dua_kali_cepat_kedua_ditolak(): void
    {
        $baru = $this->arsip('v-baru', 'KANDIDAT');
        $pemilik = $this->pemilik();

        $this->actingAs($pemilik)->postJson(route('vr.model.aktifkan', $baru->id))->assertOk();
        $this->actingAs($pemilik)->postJson(route('vr.model.aktifkan', $baru->id))->assertStatus(422);
        $this->assertSame(1, VrModel::where('status', 'AKTIF')->count());
    }

    // ----------------------------------------------------------- 6. kembalikan

    public function test_kembalikan_arsip_menjadi_aktif_dan_menyalin_berkas(): void
    {
        $pemilik = $this->pemilik();
        $arsip = $this->arsip('v-arsip', 'ARSIP');
        $aktif = $this->arsip('v-aktif', 'AKTIF');
        $this->isiPublikLama();

        $this->actingAs($pemilik)->postJson(route('vr.model.kembalikan', $arsip->id))->assertOk()->assertJson(['ok' => true]);

        $this->assertSame('AKTIF', $arsip->refresh()->status);
        $this->assertSame('ARSIP', $aktif->refresh()->status);
        $this->assertSame($pemilik->id_pengguna, $arsip->diaktifkan_oleh);
        $this->assertNotNull($arsip->diaktifkan_at);
        $this->assertSame(1, VrModel::where('status', 'AKTIF')->count());
        foreach ($this->berkasModel() as $nama) {
            $this->assertSame("v-arsip:{$nama}", file_get_contents($this->folderModel.DIRECTORY_SEPARATOR.$nama));
        }
    }

    public function test_kembalikan_memasang_model_meta_paling_akhir(): void
    {
        $urutan = $this->pasangWrapper();
        $arsip = $this->arsip('v-arsip', 'ARSIP');

        $this->actingAs($this->pemilik())->postJson(route('vr.model.kembalikan', $arsip->id))->assertOk();

        $namaAkhir = array_map(fn (string $p): string => basename(str_replace('\\', '/', $p)), $urutan->rename);
        $this->assertSame('model_meta.json', end($namaAkhir));
        $this->assertCount(4, $namaAkhir);
    }

    #[DataProvider('statusBukanArsip')]
    public function test_kembalikan_selain_arsip_ditolak_422(string $status): void
    {
        $aktif = $status === 'AKTIF' ? null : $this->arsip('v-aktif', 'AKTIF');
        $this->isiPublikLama();
        $sebelum = $this->fotoPublik();
        $target = $this->arsip('v-target', $status);

        $this->actingAs($this->pemilik())->postJson(route('vr.model.kembalikan', $target->id))
            ->assertStatus(422)->assertJsonStructure(['message']);

        $this->assertSame($status, $target->refresh()->status);
        if ($aktif) {
            $this->assertSame('AKTIF', $aktif->refresh()->status);
        }
        $this->assertSame($sebelum, $this->fotoPublik());
    }

    public static function statusBukanArsip(): array
    {
        return ['KANDIDAT' => ['KANDIDAT'], 'GAGAL' => ['GAGAL'], 'BERJALAN' => ['BERJALAN'], 'AKTIF' => ['AKTIF']];
    }

    public function test_kembalikan_gagal_berkas_hilang_tidak_mengubah_model_aktif(): void
    {
        $aktif = $this->arsip('v-aktif', 'AKTIF');
        $arsip = $this->arsip('v-arsip', 'ARSIP');
        $this->isiPublikLama();
        $sebelum = $this->fotoPublik();
        Storage::disk('local')->delete('vr/models/v-arsip/product_classifier.onnx');

        $this->actingAs($this->pemilik())->postJson(route('vr.model.kembalikan', $arsip->id))->assertStatus(500);

        $this->assertSame('AKTIF', $aktif->refresh()->status);
        $this->assertSame('ARSIP', $arsip->refresh()->status);
        $this->assertSame($sebelum, $this->fotoPublik());
    }

    // ------------------------------------------------------- 7. status JSON

    public function test_status_kosong_model_aktif_null(): void
    {
        $this->actingAs($this->pemilik())->getJson(route('vr.model.status'))->assertOk()
            ->assertExactJson(['model_berjalan' => null, 'model_aktif' => null, 'models' => []]);
    }

    public function test_status_bentuk_kontrak_model_berjalan_dan_models(): void
    {
        $this->arsip('v-aktif', 'AKTIF', ['salah_terima_produk_asing' => 0.01, 'salah_tolak' => 0.1, 'kalibrasi_sah' => true, 'sah_untuk_gerbang' => true], 0.9);
        VrModel::create(['versi' => 'v-jalan', 'path' => 'x', 'status' => 'BERJALAN', 'progres' => 40, 'tahap' => 'training', 'log_tail' => "a\nb", 'heartbeat_at' => now()]);

        $json = $this->actingAs($this->pemilik())->getJson(route('vr.model.status'))->assertOk()->json();

        foreach (['id', 'versi', 'progres', 'tahap', 'log_tail', 'heartbeat_at'] as $k) {
            $this->assertArrayHasKey($k, $json['model_berjalan']);
        }
        $this->assertSame('v-jalan', $json['model_berjalan']['versi']);
        $this->assertSame(40, $json['model_berjalan']['progres']);
        $this->assertSame('training', $json['model_berjalan']['tahap']);
        $this->assertSame("a\nb", $json['model_berjalan']['log_tail']);

        $this->assertSame('v-aktif', $json['model_aktif']['versi']);
        $this->assertCount(2, $json['models']);
        foreach ($json['models'] as $m) {
            foreach (['id', 'versi', 'status', 'progres', 'tahap', 'log_tail', 'top1_validasi', 'top1_uji', 'dapat_diaktifkan', 'dapat_dikembalikan', 'perbandingan'] as $k) {
                $this->assertArrayHasKey($k, $m, "kunci {$k} wajib ada di models[]");
            }
        }
        $aktif = collect($json['models'])->firstWhere('versi', 'v-aktif');
        $this->assertSame('AKTIF', $aktif['status']);
        $this->assertEquals(0.9, $aktif['top1_uji']);
        $this->assertFalse($aktif['dapat_diaktifkan']);
        $this->assertFalse($aktif['dapat_dikembalikan']);
        $this->assertNull($aktif['perbandingan']);
    }

    public function test_status_perbandingan_hanya_untuk_kandidat_dan_lebih_buruk_benar(): void
    {
        $this->arsip('v-aktif', 'AKTIF', ['salah_terima_produk_asing' => 0.01], 0.90);
        $this->arsip('v-arsip', 'ARSIP', [], 0.5);
        $this->arsip('v-gagal', 'GAGAL', [], 0.5);
        $this->arsip('v-top1-turun', 'KANDIDAT', ['salah_terima_produk_asing' => 0.0], 0.85);
        $this->arsip('v-asing-naik', 'KANDIDAT', ['salah_terima_produk_asing' => 0.02], 0.95);
        $this->arsip('v-lebih-baik', 'KANDIDAT', ['salah_terima_produk_asing' => 0.005], 0.95);
        $this->arsip('v-sama', 'KANDIDAT', ['salah_terima_produk_asing' => 0.01], 0.90);

        $json = $this->actingAs($this->pemilik())->getJson(route('vr.model.status'))->assertOk()->json();
        $per = fn (string $v) => collect($json['models'])->firstWhere('versi', $v);

        foreach (['v-aktif', 'v-arsip', 'v-gagal'] as $v) {
            $this->assertNull($per($v)['perbandingan'], "{$v} bukan KANDIDAT: perbandingan harus null");
        }
        $this->assertTrue($per('v-top1-turun')['perbandingan']['lebih_buruk'], 'top1_uji lebih rendah => lebih buruk');
        $this->assertTrue($per('v-asing-naik')['perbandingan']['lebih_buruk'], 'salah terima asing lebih tinggi => lebih buruk');
        $this->assertFalse($per('v-lebih-baik')['perbandingan']['lebih_buruk']);
        $this->assertFalse($per('v-sama')['perbandingan']['lebih_buruk']);
        $this->assertEquals(0.05, $per('v-lebih-baik')['perbandingan']['selisih_top1_uji']);
        $this->assertEquals(-0.05, $per('v-top1-turun')['perbandingan']['selisih_top1_uji']);
        $this->assertSame('v-aktif', $per('v-sama')['perbandingan']['aktif']['versi']);
        $this->assertSame('v-sama', $per('v-sama')['perbandingan']['kandidat']['versi']);
        foreach (['v-top1-turun', 'v-asing-naik', 'v-lebih-baik', 'v-sama'] as $v) {
            $this->assertTrue($per($v)['dapat_diaktifkan']);
        }
        $this->assertTrue($per('v-arsip')['dapat_dikembalikan']);
        $this->assertFalse($per('v-arsip')['dapat_diaktifkan']);
        $this->assertFalse($per('v-gagal')['dapat_diaktifkan']);
        $this->assertFalse($per('v-gagal')['dapat_dikembalikan']);
    }

    public function test_status_kandidat_tanpa_model_aktif_tidak_lebih_buruk(): void
    {
        $this->arsip('v-kand', 'KANDIDAT', ['salah_terima_produk_asing' => 0.5], 0.1);

        $json = $this->actingAs($this->pemilik())->getJson(route('vr.model.status'))->assertOk()->json();

        $this->assertNull($json['model_aktif']);
        $this->assertFalse($json['models'][0]['perbandingan']['lebih_buruk']);
        $this->assertNull($json['models'][0]['perbandingan']['aktif']);
    }

    public function test_status_menyinkronkan_progres_dari_progress_json(): void
    {
        $m = VrModel::create(['versi' => 'v-sinkron', 'path' => 'x', 'status' => 'BERJALAN', 'progres' => 0, 'tahap' => 'ekspor_dataset', 'heartbeat_at' => now()]);
        File::makeDirectory($this->folderMl.'/output/v-sinkron', 0777, true);
        File::put($this->folderMl.'/output/v-sinkron/progress.json', json_encode([
            'tahap' => 'training', 'progres' => 42, 'status' => 'BERJALAN', 'log_tail' => ['epoch 3', 'epoch 4'], 'updated_at' => '2026-11-15T10:00:00+00:00',
        ]));

        $json = $this->actingAs($this->pemilik())->getJson(route('vr.model.status'))->assertOk()->json();

        $this->assertSame(42, $json['model_berjalan']['progres']);
        $this->assertSame('training', $json['model_berjalan']['tahap']);
        $this->assertStringContainsString('epoch 4', $json['model_berjalan']['log_tail']);
        $this->assertSame(42, (int) $m->refresh()->progres);
    }

    // ------------------------------------------------ 8. model GAGAL / aktif

    public function test_model_gagal_tidak_mengubah_isi_public_models_dan_model_aktif(): void
    {
        $aktif = $this->arsip('v-aktif', 'AKTIF');
        $this->isiPublikLama();
        $sebelum = $this->fotoPublik();

        // Jalur retrain yang gagal (peluncur tak bisa jalan) dan jalur terputus.
        $this->siapkanData();
        $this->pasangPeluncur(null);
        $this->actingAs($this->pemilik())->postJson(route('vr.retrain'))->assertStatus(500);
        VrModel::create(['versi' => 'v-putus', 'path' => 'x', 'status' => 'BERJALAN', 'heartbeat_at' => now()->subMinutes(9)]);
        $this->actingAs($this->pemilik())->getJson(route('vr.model.status'))->assertOk();

        $this->assertSame(2, VrModel::where('status', 'GAGAL')->count());
        $this->assertSame('AKTIF', $aktif->refresh()->status);
        $this->assertSame(1, VrModel::where('status', 'AKTIF')->count());
        $this->assertSame($sebelum, $this->fotoPublik());
    }

    // ------------------------------------------------------------ 9. halaman

    public function test_halaman_model_terbuka_200_dan_memuat_teks_model_vr(): void
    {
        $this->actingAs($this->pemilik())->get(route('vr.model.index'))
            ->assertOk()->assertSee('Model PV')->assertSee(route('vr.retrain'), false);
    }

    public function test_halaman_model_terbuka_dengan_banyak_status_model(): void
    {
        $this->arsip('v-aktif', 'AKTIF', ['salah_terima_produk_asing' => 0.01]);
        $this->arsip('v-kand', 'KANDIDAT', ['salah_terima_produk_asing' => 0.05], 0.8);
        $this->arsip('v-arsip', 'ARSIP');
        VrModel::create(['versi' => 'v-gagal', 'path' => 'x', 'status' => 'GAGAL', 'log_tail' => 'galat']);

        $this->actingAs($this->pemilik())->get(route('vr.model.index'))->assertOk()->assertSee('Model PV');
    }

    public function test_halaman_model_menandai_python_siap_sesuai_config(): void
    {
        config(['vr.python' => '']);
        $this->actingAs($this->pemilik())->get(route('vr.model.index'))->assertOk()->assertViewHas('python_siap', false);

        config(['vr.python' => PHP_BINARY]);
        $this->actingAs($this->pemilik())->get(route('vr.model.index'))->assertOk()->assertViewHas('python_siap', true);
    }

    public function test_halaman_menonaktifkan_retrain_saat_ada_proses_berjalan(): void
    {
        VrModel::create(['versi' => 'v-jalan', 'path' => 'x', 'status' => 'BERJALAN', 'heartbeat_at' => now()]);

        $this->actingAs($this->pemilik())->get(route('vr.model.index'))->assertOk()->assertViewHas('bisa_retrain', false);
    }

    // ------------------------------------------- putaran 2: perubahan ulasan

    /** Tulis progress.json di folder keluaran pipeline tiruan. */
    private function tulisProgress(string $versi, string $status): void
    {
        File::makeDirectory($this->folderMl."/output/{$versi}", 0777, true, true);
        File::put($this->folderMl."/output/{$versi}/progress.json", json_encode([
            'tahap' => 'ekspor_onnx', 'progres' => 90, 'status' => $status, 'log_tail' => ['x'], 'updated_at' => '2026-11-15T10:00:00+00:00',
        ]));
    }

    public function test_mulai_menolak_422_bila_vr_python_kosong_tanpa_manifest_baris_atau_kunci_uji(): void
    {
        config(['vr.foto_min_per_sku' => 1, 'vr.sesi_min_per_sku' => 1]);
        $this->siapkanData();
        // Tiga sesi berfoto supaya ekspor biasa akan menetapkan dan mengunci sesi UJI.
        foreach ([1, 2] as $i) {
            $s = VrSesi::create(['kelas' => 'BRG-A']);
            VrFoto::create(['id_sesi' => $s->id, 'kelas' => 'BRG-A', 'path' => "vr/dataset/BRG-A/{$s->id}/{$i}.jpg", 'lebar' => 320, 'tinggi' => 320, 'ukuran_byte' => 1]);
        }

        foreach (['', $this->folderMl.'/tidak-ada.exe'] as $python) {
            config(['vr.python' => $python]);
            $this->actingAs($this->pemilik())->postJson(route('vr.retrain'))
                ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains((string) $m, 'Program pelatihan belum terpasang'));

            $this->assertSame(0, VrModel::count());
            $this->assertSame([], Storage::disk('local')->allFiles('vr/export'), 'manifest tidak boleh ditulis');
            $this->assertSame(0, VrSesi::where('split_terkunci', true)->count(), 'sesi UJI tidak boleh terkunci');
            $this->assertSame(0, VrSesi::whereNotNull('split')->count());
            $this->assertSame([], $this->peluncur->dilunc);
        }
    }

    public function test_mulai_dengan_vr_python_siap_tetap_berjalan_dan_mengunci_uji(): void
    {
        config(['vr.foto_min_per_sku' => 1, 'vr.sesi_min_per_sku' => 1]);
        $this->siapkanData();
        foreach ([1, 2] as $i) {
            $s = VrSesi::create(['kelas' => 'BRG-A']);
            VrFoto::create(['id_sesi' => $s->id, 'kelas' => 'BRG-A', 'path' => "vr/dataset/BRG-A/{$s->id}/{$i}.jpg", 'lebar' => 320, 'tinggi' => 320, 'ukuran_byte' => 1]);
        }

        $this->actingAs($this->pemilik())->postJson(route('vr.retrain'))->assertStatus(202);

        $this->assertSame(1, VrSesi::where('split_terkunci', true)->count());
    }

    public function test_pid_mati_tetapi_progress_selesai_atau_gagal_dengan_heartbeat_baru_tidak_ditandai_terputus(): void
    {
        $this->pasangPeluncur(1, false);
        foreach (['SELESAI', 'GAGAL'] as $st) {
            $m = VrModel::create(['versi' => "v-{$st}", 'path' => 'x', 'status' => 'BERJALAN', 'heartbeat_at' => now(), 'pid' => 555]);
            $this->tulisProgress($m->versi, $st);

            $json = $this->actingAs($this->pemilik())->getJson(route('vr.model.status'))->assertOk()->json();

            $this->assertSame('BERJALAN', $m->refresh()->status, "progress {$st} + pid mati + heartbeat baru: runner sedang menetapkan hasil");
            $this->assertSame($m->versi, $json['model_berjalan']['versi']);
            $m->delete();
        }
    }

    public function test_pid_mati_dan_progress_berjalan_ditandai_terputus(): void
    {
        $this->pasangPeluncur(1, false);
        $m = VrModel::create(['versi' => 'v-run', 'path' => 'x', 'status' => 'BERJALAN', 'heartbeat_at' => now(), 'pid' => 555]);
        $this->tulisProgress('v-run', 'BERJALAN');

        $this->actingAs($this->pemilik())->getJson(route('vr.model.status'))->assertOk()->assertJsonPath('model_berjalan', null);

        $this->assertSame('GAGAL', $m->refresh()->status);
        $this->assertSame('Proses terputus', $m->log_tail);
    }

    public function test_pid_mati_tanpa_progress_json_ditandai_terputus(): void
    {
        $this->pasangPeluncur(1, false);
        $m = VrModel::create(['versi' => 'v-nop', 'path' => 'x', 'status' => 'BERJALAN', 'heartbeat_at' => now(), 'pid' => 555]);

        $this->actingAs($this->pemilik())->getJson(route('vr.model.status'))->assertOk();

        $this->assertSame('GAGAL', $m->refresh()->status);
    }

    public function test_pid_mati_progress_selesai_tetapi_heartbeat_basi_ditandai_terputus(): void
    {
        $this->pasangPeluncur(1, false);
        $m = VrModel::create(['versi' => 'v-basi', 'path' => 'x', 'status' => 'BERJALAN', 'heartbeat_at' => now()->subMinutes(6), 'pid' => 555]);
        $this->tulisProgress('v-basi', 'SELESAI');

        $this->actingAs($this->pemilik())->getJson(route('vr.model.status'))->assertOk()->assertJsonPath('model_berjalan', null);

        $this->assertSame('GAGAL', $m->refresh()->status);
        $this->assertSame('Proses terputus', $m->log_tail);
    }

    /** Berkas lama (isi biner) dipulihkan persis bila rename berkas ke-2/3/4 gagal. */
    #[DataProvider('renameGagalKe')]
    public function test_rollback_memulihkan_berkas_lama_persis_saat_rename_gagal(string $gagal): void
    {
        $urutan = $this->pasangWrapper();
        $urutan->gagalRename = [$gagal];
        $lama = $this->arsip('v-lama', 'AKTIF');
        $baru = $this->arsip('v-baru', 'KANDIDAT');
        $asli = [];
        foreach ($this->berkasModel() as $i => $nama) {
            $asli[$nama] = random_bytes(64).chr($i)."\0\xFF".$nama;
            file_put_contents($this->folderModel.DIRECTORY_SEPARATOR.$nama, $asli[$nama]);
        }

        $this->actingAs($this->pemilik())->postJson(route('vr.model.aktifkan', $baru->id))->assertStatus(500)->assertJsonStructure(['message']);

        foreach ($asli as $nama => $isi) {
            $this->assertSame($isi, file_get_contents($this->folderModel.DIRECTORY_SEPARATOR.$nama), "{$nama} harus pulih persis (gagal di {$gagal})");
        }
        $this->assertSame([], glob($this->folderModel.'/*.bak-*'), 'tidak boleh ada .bak tertinggal');
        $this->assertSame([], glob($this->folderModel.'/*.tmp-*'), 'tidak boleh ada .tmp tertinggal');
        $this->assertCount(4, glob($this->folderModel.'/*'));
        $this->assertSame('AKTIF', $lama->refresh()->status);
        $this->assertSame('KANDIDAT', $baru->refresh()->status);
        $this->assertSame(1, VrModel::where('status', 'AKTIF')->count());
        $this->assertNull($baru->diaktifkan_at);
    }

    public static function renameGagalKe(): array
    {
        return ['ke-2 classes.json' => ['classes.json'], 'ke-3 reference.json' => ['reference.json'], 'ke-4 model_meta.json' => ['model_meta.json']];
    }

    #[DataProvider('renameGagalKe')]
    public function test_rollback_tanpa_berkas_lama_menghapus_berkas_yang_sempat_terpasang(string $gagal): void
    {
        $urutan = $this->pasangWrapper();
        $urutan->gagalRename = [$gagal];
        $baru = $this->arsip('v-baru', 'KANDIDAT');

        $this->actingAs($this->pemilik())->postJson(route('vr.model.aktifkan', $baru->id))->assertStatus(500);

        $this->assertSame([], glob($this->folderModel.'/*'), 'folder harus kosong lagi (gagal di '.$gagal.'): '.implode(',', array_map('basename', glob($this->folderModel.'/*'))));
        $this->assertSame('KANDIDAT', $baru->refresh()->status);
        $this->assertSame(0, VrModel::where('status', 'AKTIF')->count());
    }

    public function test_rollback_sebagian_berkas_lama_ada_yang_ada_dipulihkan_yang_tidak_ada_dihapus(): void
    {
        $urutan = $this->pasangWrapper();
        $urutan->gagalRename = ['model_meta.json'];
        $baru = $this->arsip('v-baru', 'KANDIDAT');
        file_put_contents($this->folderModel.'/product_classifier.onnx', 'onnx-lama');
        file_put_contents($this->folderModel.'/reference.json', 'ref-lama');

        $this->actingAs($this->pemilik())->postJson(route('vr.model.aktifkan', $baru->id))->assertStatus(500);

        $this->assertSame(['product_classifier.onnx' => 'onnx-lama', 'reference.json' => 'ref-lama'], $this->fotoPublik());
    }

    public function test_kembalikan_gagal_rename_juga_memulihkan_berkas_lama(): void
    {
        $urutan = $this->pasangWrapper();
        $urutan->gagalRename = ['reference.json'];
        $aktif = $this->arsip('v-aktif', 'AKTIF');
        $arsip = $this->arsip('v-arsip', 'ARSIP');
        $this->isiPublikLama();
        $sebelum = $this->fotoPublik();

        $this->actingAs($this->pemilik())->postJson(route('vr.model.kembalikan', $arsip->id))->assertStatus(500);

        $this->assertSame($sebelum, $this->fotoPublik());
        $this->assertSame('AKTIF', $aktif->refresh()->status);
        $this->assertSame('ARSIP', $arsip->refresh()->status);
    }

    public function test_aktivasi_sukses_dengan_berkas_lama_tidak_meninggalkan_bak_atau_tmp(): void
    {
        $this->arsip('v-lama', 'AKTIF');
        $baru = $this->arsip('v-baru', 'KANDIDAT');
        $this->isiPublikLama();

        $this->actingAs($this->pemilik())->postJson(route('vr.model.aktifkan', $baru->id))->assertOk();

        $this->assertSame([], glob($this->folderModel.'/*.bak-*'));
        $this->assertSame([], glob($this->folderModel.'/*.tmp-*'));
        $this->assertCount(4, glob($this->folderModel.'/*'));
    }

    public function test_status_rincian_berisi_kelas_per_sku_dan_confusion_bila_meta_punya_per_sku(): void
    {
        $perSku = ['BRG-A' => ['top1' => 0.9, 'n' => 10], 'BRG-B' => ['top1' => 0.8, 'n' => 5]];
        $conf = [[9, 1], [1, 4]];
        $this->arsip('v-aktif', 'AKTIF', ['kelas' => ['BRG-A', 'BRG-B'], 'per_sku' => $perSku, 'confusion_gabungan' => $conf]);
        $this->arsip('v-tanpa', 'KANDIDAT', ['salah_terima_produk_asing' => 0.01]);
        VrModel::create(['versi' => 'v-gagal', 'path' => 'x', 'status' => 'GAGAL']);

        $json = $this->actingAs($this->pemilik())->getJson(route('vr.model.status'))->assertOk()->json();

        $aktif = collect($json['models'])->firstWhere('versi', 'v-aktif');
        $this->assertSame(['BRG-A', 'BRG-B'], $aktif['rincian']['kelas']);
        $this->assertEquals($perSku, $aktif['rincian']['per_sku']);
        $this->assertSame($conf, $aktif['rincian']['confusion']);
        $this->assertSame($conf, $json['model_aktif']['rincian']['confusion']);

        foreach (['v-tanpa', 'v-gagal'] as $v) {
            $m = collect($json['models'])->firstWhere('versi', $v);
            $this->assertArrayHasKey('rincian', $m);
            $this->assertNull($m['rincian'], "{$v}: tanpa per_sku, rincian harus null");
        }
    }

    public function test_status_rincian_per_sku_tanpa_kelas_dan_confusion_memberi_larik_kosong(): void
    {
        $this->arsip('v-a', 'KANDIDAT', ['per_sku' => ['BRG-A' => 0.9]]);

        $m = $this->actingAs($this->pemilik())->getJson(route('vr.model.status'))->assertOk()->json('models.0');

        $this->assertSame([], $m['rincian']['kelas']);
        $this->assertSame([], $m['rincian']['confusion']);
        $this->assertNotNull($m['rincian']['per_sku']);
    }

    public function test_rincian_dari_command_pipeline_tersimpan_di_meta_dan_status(): void
    {
        $lap = $this->laporanBagus() + ['kelas' => ['BRG-A', 'BUKAN_PRODUK'], 'confusion_gabungan' => [[1, 0], [0, 1]]];
        $this->pasangPipelineTiruan(['status' => 'SELESAI', 'kode' => 0, 'log' => ['ok'], 'laporan_isi' => $lap]);
        $m = $this->mulaiRetrain();
        $this->artisan('vr:retrain-jalankan', ['id' => $m->id])->assertExitCode(0);

        $r = collect($this->actingAs($this->pemilik())->getJson(route('vr.model.status'))->json('models'))->firstWhere('versi', $m->versi)['rincian'];

        $this->assertSame(['BRG-A', 'BUKAN_PRODUK'], $r['kelas']);
        $this->assertSame([[1, 0], [0, 1]], $r['confusion']);
        $this->assertEquals(['BRG-A' => 0.9], $r['per_sku']);
    }

    // --------------------------------------------------- stream wrapper uji

    /** Arahkan folder model publik ke stream wrapper yang merekam urutan rename/tulis; berkas nyata tetap di folderModel. */
    private function pasangWrapper(): object
    {
        VrUjiWrapper::$akar = $this->folderModel;
        VrUjiWrapper::$rename = [];
        VrUjiWrapper::$renameDari = [];
        VrUjiWrapper::$tulisLangsung = [];
        VrUjiWrapper::$gagalRename = [];
        if (! in_array('vrujitest', stream_get_wrappers(), true)) {
            stream_wrapper_register('vrujitest', VrUjiWrapper::class);
        }
        config(['vr.models_path' => 'vrujitest://models']);

        return new class {
            public function __get(string $n)
            {
                return VrUjiWrapper::${$n};
            }

            public function __set(string $n, $v): void
            {
                VrUjiWrapper::${$n} = $v;
            }
        };
    }
}

/** Stream wrapper `vrujitest://models/...` yang memetakan ke folder nyata dan mencatat operasi tulis. */
class VrUjiWrapper
{
    public static string $akar = '';
    public static array $rename = [];
    public static array $renameDari = [];
    public static array $tulisLangsung = [];
    public static array $gagalRename = [];

    /** @var resource|null */
    public $context;
    private $h = null;

    private static function nyata(string $url): string
    {
        $rest = substr($url, strlen('vrujitest://models'));
        $rest = str_replace('\\', '/', $rest);

        return rtrim(self::$akar, '/\\').($rest === '' ? '' : '/'.ltrim($rest, '/'));
    }

    private static function nama(string $url): string
    {
        return basename(str_replace('\\', '/', $url));
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $this->h = @fopen(self::nyata($path), $mode);
        if ($this->h !== false && str_contains($mode, 'w') && ! str_contains(self::nama($path), '.tmp')) {
            self::$tulisLangsung[] = self::nama($path);
        }

        return $this->h !== false;
    }

    public function stream_read(int $n): string|false
    {
        return fread($this->h, $n);
    }

    public function stream_write(string $d): int
    {
        return (int) fwrite($this->h, $d);
    }

    public function stream_eof(): bool
    {
        return feof($this->h);
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_close(): void
    {
        if (is_resource($this->h)) {
            fclose($this->h);
        }
    }

    public function stream_stat(): array|false
    {
        return fstat($this->h);
    }

    public function url_stat(string $path, int $flags): array|false
    {
        $r = @stat(self::nyata($path));

        return $r ?: false;
    }

    public function mkdir(string $path, int $mode, int $options): bool
    {
        return @mkdir(self::nyata($path), $mode, (bool) ($options & STREAM_MKDIR_RECURSIVE));
    }

    public function unlink(string $path): bool
    {
        return @unlink(self::nyata($path));
    }

    public function rename(string $dari, string $ke): bool
    {
        if (in_array(self::nama($ke), self::$gagalRename, true)) {
            return false;
        }
        self::$rename[] = self::nama($ke);
        self::$renameDari[] = self::nama($dari);

        return rename(self::nyata($dari), self::nyata($ke));
    }
}
