<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\Pengguna;
use App\Models\VrFoto;
use App\Models\VrModel;
use App\Models\VrSesi;
use App\Services\VrCekDataService;
use App\Services\VrService;
use App\Support\VrProsesPeluncur;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Pemeriksaan data sebelum latih ulang (Tahap B pemandu): analisis hasil, proses terlepas, dan sesi tambahan. Tanpa Python asli. */
class VrCekDataTest extends TestCase
{
    use RefreshDatabase;

    private string $folderMl;
    private object $peluncur;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->folderMl = sys_get_temp_dir().DIRECTORY_SEPARATOR.'vr-cek-ml-'.uniqid();
        File::makeDirectory($this->folderMl);
        config(['vr.ml_path' => $this->folderMl, 'vr.python' => PHP_BINARY, 'vr.foto_min_per_sku' => 1, 'vr.sesi_min_per_sku' => 1]);
        $this->peluncur = new class extends VrProsesPeluncur {
            public array $cek = [];
            public bool $hidup = true;

            public function luncurkanCek(string $versi): ?int
            {
                $this->cek[] = $versi;

                return 4321;
            }

            public function masihHidup(int $pid): bool
            {
                return $this->hidup;
            }
        };
        $this->app->instance(VrProsesPeluncur::class, $this->peluncur);
        $this->pemilik(); // sesi VR berkunci asing ke pengguna
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folderMl);
        parent::tearDown();
    }

    private function pemilik(): Pengguna
    {
        return Pengguna::find('USR-P') ?? Pengguna::create(['id_pengguna' => 'USR-P', 'nama' => 'Pemilik', 'username' => 'usr-p', 'password' => 'password', 'role' => 'PEMILIK']);
    }

    private function barang(string $id, bool $dataCukup = true): Barang
    {
        $barang = Barang::create(['id_barang' => $id, 'nama_barang' => "Barang {$id}", 'kategori_barang' => 'Uji', 'jenis' => 'UMUM', 'batas_minimum' => 1]);
        $barang->umum()->create(['harga_beli' => 1000, 'harga_jual' => 1500, 'margin' => 50, 'stok' => 5]);
        $barang->vr_aktif = true;
        $barang->save();
        if ($dataCukup) {
            $sesi = VrSesi::create(['kelas' => $id, 'id_pengguna' => 'USR-P', 'split' => 'LATIH']);
            VrFoto::create(['id_sesi' => $sesi->id, 'kelas' => $id, 'path' => "vr/dataset/{$id}/{$sesi->id}/0.jpg", 'lebar' => 320, 'tinggi' => 320, 'ukuran_byte' => 1]);
        }

        return $barang;
    }

    private function laporan(array $ubah = []): array
    {
        return array_replace([
            'kelas' => ['BRG-A', 'BRG-B', 'BUKAN_PRODUK'], 'kalibrasi_sah' => true, 'kebocoran_persen' => 10.0, 'top1_uji' => 0.9,
            'jumlah_foto' => ['LATIH' => 1, 'VALIDASI' => 1, 'UJI' => 1], 'peringatan_data' => [],
            'per_sku' => [
                'BRG-A' => ['n' => 15, 'top1_classifier' => 0.95, 'top1_gabungan' => 0.93],
                'BRG-B' => ['n' => 15, 'top1_classifier' => 0.9, 'top1_gabungan' => 0.4],
                'BUKAN_PRODUK' => ['n' => 50, 'top1_classifier' => 1.0, 'top1_gabungan' => 1.0],
            ],
            'confusion' => [[14, 1, 0], [2, 12, 1], [0, 0, 50]],
            'confusion_gabungan' => [[14, 0, 0, 1], [0, 6, 3, 6], [0, 0, 50, 0]],
        ], $ubah);
    }

    /** Laporan dengan kalibrasi tidak sah; $kode = `alasan_kode` dari ml/calibrate.py. */
    private function laporanGagal(array $kode, array $ubah = []): array
    {
        return $this->laporan(['kalibrasi_sah' => false, 'kalibrasi' => [
            'status' => 'GAGAL', 'alasan_kode' => $kode, 'alasan' => array_map(fn ($k) => "teks {$k}", $kode), 'catatan' => [],
        ]] + $ubah);
    }

    private function nama(): array
    {
        return ['BRG-A' => 'Barang BRG-A', 'BRG-B' => 'Barang BRG-B'];
    }

    private function analisis(array $laporan, ?string $fokus = null): array
    {
        return app(VrCekDataService::class)->analisis($laporan, $fokus, $this->nama(), 'cek-20261117-120000');
    }

    // ---------------------------------------------------------------- analisis

    public function test_barang_di_bawah_batas_diberi_sesi_latih_tambahan_dan_alasannya(): void
    {
        $hasil = $this->analisis($this->laporan());

        $this->assertTrue($hasil['barang']['BRG-A']['lolos']);
        $this->assertFalse($hasil['barang']['BRG-B']['lolos']);
        $this->assertSame(9, $hasil['barang']['BRG-B']['ditolak']);
        $this->assertStringContainsString('Keakuratan tebakan 40% (batas 85%)', $hasil['barang']['BRG-B']['masalah'][0]);
        $this->assertStringContainsString('9 dari 15 foto uji akhir tidak dikenali', implode(' ', $hasil['barang']['BRG-B']['masalah']));
        $this->assertFalse($hasil['lolos_semua']);
        $this->assertTrue($hasil['bisa_dilatih']);
        $this->assertCount(1, $hasil['tindakan']);
        $this->assertSame(['t1', 'BRG-B', 'LATIH', 10], [$hasil['tindakan'][0]['id'], $hasil['tindakan'][0]['kelas'], $hasil['tindakan'][0]['split'], $hasil['tindakan'][0]['foto']]);
        $this->assertSame('Foto tambahan dengan kondisi baru', $hasil['tindakan'][0]['judul']);
    }

    public function test_barang_yang_sering_tertukar_diminta_foto_pembeda(): void
    {
        $hasil = $this->analisis($this->laporan(['confusion_gabungan' => [[14, 0, 0, 1], [8, 3, 0, 4], [0, 0, 50, 0]]]));

        $this->assertSame(['BRG-A' => 8], $hasil['barang']['BRG-B']['tertukar']);
        $this->assertStringContainsString('Sering tertukar dengan Barang BRG-A (8 foto)', implode(' ', $hasil['barang']['BRG-B']['masalah']));
        $this->assertSame('Foto pembeda dari Barang BRG-A', $hasil['tindakan'][0]['judul']);
    }

    public function test_semua_barang_lolos_tanpa_tindakan(): void
    {
        $hasil = $this->analisis($this->laporan(['per_sku' => [
            'BRG-A' => ['n' => 15, 'top1_classifier' => 0.95, 'top1_gabungan' => 0.93],
            'BRG-B' => ['n' => 15, 'top1_classifier' => 0.9, 'top1_gabungan' => 0.87],
            'BUKAN_PRODUK' => ['n' => 50, 'top1_classifier' => 1.0, 'top1_gabungan' => 1.0],
        ]]), 'BRG-B');

        $this->assertTrue($hasil['lolos_semua']);
        $this->assertTrue($hasil['lolos_fokus']);
        $this->assertSame([], $hasil['tindakan']);
        $this->assertSame([], $hasil['masalah_global']);
    }

    public function test_validasi_tanpa_kesalahan_meminta_validasi_sulit_dan_memakai_top1_classifier(): void
    {
        $hasil = $this->analisis($this->laporanGagal(['validasi_tanpa_kesalahan']), 'BRG-A');

        $this->assertFalse($hasil['bisa_dilatih']);
        $this->assertFalse($hasil['lolos_semua']);
        $this->assertSame('classifier', $hasil['barang']['BRG-B']['metrik']);
        $this->assertTrue($hasil['barang']['BRG-B']['lolos']); // 0,9 dari classifier, bukan 0,4 dari ambang yang belum terkalibrasi
        $this->assertCount(2, $hasil['masalah_global']);
        $this->assertStringContainsString('belum boleh diaktifkan', $hasil['masalah_global'][0]);
        $this->assertStringContainsString('Foto pengecekan terlalu mudah', $hasil['masalah_global'][1]);
        $this->assertSame([['BRG-A', 'VALIDASI', 15]], array_map(fn ($t) => [$t['kelas'], $t['split'], $t['foto']], $hasil['tindakan']));
    }

    public function test_validasi_tanpa_kesalahan_tanpa_fokus_meminta_validasi_untuk_dua_barang_terlemah(): void
    {
        $hasil = $this->analisis($this->laporanGagal(['validasi_tanpa_kesalahan']));

        $this->assertSame(['BRG-A', 'BRG-B'], array_column(array_filter($hasil['tindakan'], fn ($t) => $t['split'] === 'VALIDASI'), 'kelas'));
    }

    public function test_temperature_mentok_meminta_validasi_sulit(): void
    {
        $hasil = $this->analisis($this->laporanGagal(['temperature_mentok']), 'BRG-A');

        $this->assertStringContainsString('hampir tanpa kesalahan', $hasil['masalah_global'][1]);
        $this->assertSame(['VALIDASI'], array_column($hasil['tindakan'], 'split'));
    }

    public function test_validasi_tanpa_produk_asing_meminta_sesi_asing_bukan_sesi_validasi_barang(): void
    {
        $hasil = $this->analisis($this->laporanGagal(['tanpa_asing']), 'BRG-A');

        $this->assertFalse($hasil['bisa_dilatih']);
        $this->assertCount(2, $hasil['masalah_global']);
        $this->assertStringContainsString('belum memuat benda lain', $hasil['masalah_global'][1]);
        $this->assertStringContainsString('tujuan Pengecekan', $hasil['masalah_global'][1]);
        $this->assertSame([], array_filter($hasil['tindakan'], fn ($t) => $t['split'] === 'VALIDASI'));
    }

    public function test_tanpa_kombinasi_meminta_foto_latih_bukan_sesi_validasi(): void
    {
        $hasil = $this->analisis($this->laporanGagal(['tanpa_kombinasi'], ['per_sku' => [
            'BRG-A' => ['n' => 15, 'top1_classifier' => 0.95, 'top1_gabungan' => 0.93],
            'BRG-B' => ['n' => 15, 'top1_classifier' => 0.6, 'top1_gabungan' => 0.4],
            'BUKAN_PRODUK' => ['n' => 50, 'top1_classifier' => 1.0, 'top1_gabungan' => 1.0],
        ]]));

        $this->assertStringContainsString('belum cukup membedakan', $hasil['masalah_global'][1]);
        $this->assertSame([['BRG-B', 'LATIH']], array_map(fn ($t) => [$t['kelas'], $t['split']], $hasil['tindakan']));
    }

    public function test_beberapa_penyebab_kalibrasi_digabung_dan_validasi_diminta_sekali(): void
    {
        $hasil = $this->analisis($this->laporanGagal(['tanpa_asing', 'temperature_mentok', 'validasi_tanpa_kesalahan']), 'BRG-A');

        $this->assertCount(4, $hasil['masalah_global']);
        $this->assertSame([['BRG-A', 'VALIDASI']], array_map(fn ($t) => [$t['kelas'], $t['split']], $hasil['tindakan']));
    }

    public function test_kalibrasi_tidak_sah_tanpa_kode_memberi_pesan_umum_tanpa_menyuruh_memotret(): void
    {
        $hasil = $this->analisis($this->laporan(['kalibrasi_sah' => false]), 'BRG-A');

        $this->assertFalse($hasil['bisa_dilatih']);
        $this->assertCount(1, $hasil['masalah_global']);
        $this->assertStringContainsString('belum boleh diaktifkan', $hasil['masalah_global'][0]);
        $this->assertSame([], $hasil['tindakan']);

        $denganTeks = $this->analisis($this->laporan(['kalibrasi_sah' => false, 'kalibrasi' => ['alasan_kode' => ['kode_baru'], 'alasan' => ['sebab lain']]]));
        $this->assertStringNotContainsString('sebab lain', $denganTeks['masalah_global'][0]);
        $this->assertSame([], $denganTeks['tindakan']);
    }

    public function test_kebocoran_tinggi_meminta_sesi_uji_baru_untuk_barang_fokus(): void
    {
        $hasil = $this->analisis($this->laporan(['kebocoran_persen' => 42.0]), 'BRG-A');

        $this->assertFalse($hasil['lolos_semua']);
        $this->assertStringContainsString('Foto uji akhir terlalu mirip dengan foto latihan', $hasil['masalah_global'][0]);
        $uji = array_values(array_filter($hasil['tindakan'], fn ($t) => $t['split'] === 'UJI'));
        $this->assertSame(['BRG-A', 15], [$uji[0]['kelas'], $uji[0]['foto']]);
    }

    public function test_tindakan_per_barang_diurutkan_latih_validasi_uji_dan_id_unik(): void
    {
        $hasil = $this->analisis($this->laporanGagal(['validasi_tanpa_kesalahan'], ['kebocoran_persen' => 50.0, 'per_sku' => [
            'BRG-A' => ['n' => 15, 'top1_classifier' => 0.5, 'top1_gabungan' => 0.9],
            'BRG-B' => ['n' => 15, 'top1_classifier' => 0.9, 'top1_gabungan' => 0.9],
            'BUKAN_PRODUK' => ['n' => 50, 'top1_classifier' => 1.0, 'top1_gabungan' => 1.0],
        ]]), 'BRG-A');

        $this->assertSame(['LATIH', 'VALIDASI', 'UJI'], array_column($hasil['tindakan'], 'split'));
        $this->assertSame(['t1', 't2', 't3'], array_column($hasil['tindakan'], 'id'));
    }

    // ------------------------------------------------------------ endpoint

    public function test_hanya_pemilik_boleh_memeriksa_data(): void
    {
        $kasir = Pengguna::create(['id_pengguna' => 'USR-K', 'nama' => 'K', 'username' => 'usr-k', 'password' => 'password', 'role' => 'KASIR']);

        $this->postJson(route('vr.cek-data.mulai'))->assertUnauthorized();
        $this->actingAs($kasir)->postJson(route('vr.cek-data.mulai'))->assertForbidden();
        $this->actingAs($kasir)->getJson(route('vr.cek-data.status'))->assertForbidden();
    }

    public function test_mulai_menulis_manifest_tanpa_mengunci_uji_dan_meluncurkan_proses(): void
    {
        $this->barang('BRG-A');
        $sesi = VrSesi::where('kelas', 'BRG-A')->first();
        $sesi->update(['split' => 'UJI']);

        $this->actingAs($this->pemilik())->postJson(route('vr.cek-data.mulai'), ['kelas' => 'BRG-A'])
            ->assertStatus(202)->assertJsonPath('status', 'BERJALAN')->assertJsonPath('fokus', 'BRG-A');

        $versi = $this->peluncur->cek[0];
        $this->assertMatchesRegularExpression('/^cek-\d{8}-\d{6}$/', $versi);
        Storage::disk('local')->assertExists("vr/export/{$versi}/manifest.csv");
        $this->assertFalse((bool) $sesi->fresh()->split_terkunci, 'pemeriksaan tidak boleh mengunci sesi UJI');
        $this->assertSame(0, VrModel::count(), 'pemeriksaan tidak membuat baris model');
        $this->actingAs($this->pemilik())->getJson(route('vr.cek-data.status'))->assertOk()->assertJsonPath('status', 'BERJALAN');
    }

    public function test_dua_pemeriksaan_dan_latih_ulang_tidak_boleh_berjalan_bersamaan(): void
    {
        $this->barang('BRG-A');
        $this->actingAs($this->pemilik())->postJson(route('vr.cek-data.mulai'))->assertStatus(202);

        $this->actingAs($this->pemilik())->postJson(route('vr.cek-data.mulai'))->assertStatus(409);
        $this->actingAs($this->pemilik())->postJson(route('vr.retrain'))->assertStatus(409);
        $this->assertSame(1, count($this->peluncur->cek));
    }

    public function test_mulai_ditolak_bila_python_belum_diisi_atau_data_barang_kurang(): void
    {
        $this->barang('BRG-A');
        $this->barang('BRG-KURANG', dataCukup: false);

        config(['vr.python' => '']);
        $this->actingAs($this->pemilik())->postJson(route('vr.cek-data.mulai'))->assertStatus(422);

        config(['vr.python' => PHP_BINARY]);
        $this->actingAs($this->pemilik())->postJson(route('vr.cek-data.mulai'), ['kelas' => 'BRG-KURANG'])->assertStatus(422);
        $this->actingAs($this->pemilik())->postJson(route('vr.cek-data.mulai'), ['kelas' => 'BUKAN_PRODUK'])->assertStatus(422);
        $this->assertSame([], $this->peluncur->cek);
    }

    public function test_proses_terputus_ditandai_gagal(): void
    {
        $this->barang('BRG-A');
        $this->actingAs($this->pemilik())->postJson(route('vr.cek-data.mulai'))->assertStatus(202);
        $status = json_decode(Storage::disk('local')->get(VrCekDataService::JALUR_STATUS), true);
        $status['heartbeat_at'] = now()->subMinutes(10)->toIso8601String();
        Storage::disk('local')->put(VrCekDataService::JALUR_STATUS, json_encode($status));
        $this->peluncur->hidup = false;

        $this->actingAs($this->pemilik())->getJson(route('vr.cek-data.status'))->assertOk()
            ->assertJsonPath('status', 'GAGAL')->assertJsonPath('pesan', 'Proses pemeriksaan terputus.');
    }

    // ------------------------------------------------------------ jalankan

    private function pasangPipelineTiruan(array $skenario): void
    {
        File::put($this->folderMl.'/skenario.json', json_encode($skenario));
        File::put($this->folderMl.'/run_pipeline.py', <<<'PHP'
<?php
$o = getopt('', ['versi:', 'manifest:', 'cek']);
$s = json_decode(file_get_contents(__DIR__.'/skenario.json'), true);
$dir = __DIR__.'/output/'.$o['versi'];
mkdir($dir, 0777, true);
mkdir(__DIR__.'/data/'.$o['versi'], 0777, true);
file_put_contents($dir.'/progress.json', json_encode([
    'tahap' => 'selesai', 'progres' => 100, 'status' => $s['status'], 'log_tail' => $s['log'], 'updated_at' => gmdate('c'),
]));
if (isset($s['laporan'])) {
    file_put_contents($dir.'/laporan_evaluasi.json', json_encode($s['laporan']));
}
file_put_contents(__DIR__.'/argumen.json', json_encode(['cek' => array_key_exists('cek', $o), 'manifest_ada' => is_file($o['manifest'])]));
exit($s['kode']);
PHP);
    }

    private function mulaiDanJalankan(array $skenario, ?string $fokus = null): array
    {
        $this->barang('BRG-A');
        $this->barang('BRG-B');
        $this->pasangPipelineTiruan($skenario);
        $this->actingAs($this->pemilik())->postJson(route('vr.cek-data.mulai'), $fokus ? ['kelas' => $fokus] : [])->assertStatus(202);
        $versi = $this->peluncur->cek[0];
        $layanan = app(VrCekDataService::class);
        $layanan->jedaMikrodetik = 1000;

        return [$versi, $layanan->jalankan($versi)];
    }

    public function test_jalankan_membaca_laporan_menyimpan_hasil_dan_membersihkan_keluaran_sementara(): void
    {
        [$versi, $kode] = $this->mulaiDanJalankan(['status' => 'SELESAI', 'kode' => 0, 'log' => ['ok'], 'laporan' => $this->laporan()], 'BRG-B');

        $this->assertSame(0, $kode);
        $argumen = json_decode(File::get($this->folderMl.'/argumen.json'), true);
        $this->assertTrue($argumen['cek'], 'pipeline dipanggil dengan --cek');
        $this->assertTrue($argumen['manifest_ada']);
        $this->assertDirectoryDoesNotExist($this->folderMl.'/output/'.$versi);
        $this->assertDirectoryDoesNotExist($this->folderMl.'/data/'.$versi);
        Storage::disk('local')->assertMissing("vr/export/{$versi}/manifest.csv");

        $respons = $this->actingAs($this->pemilik())->getJson(route('vr.cek-data.status'))->assertOk()
            ->assertJsonPath('status', 'SELESAI')->assertJsonPath('hasil.versi', $versi)->assertJsonPath('hasil.fokus', 'BRG-B')
            ->assertJsonPath('hasil.barang.BRG-B.lolos', false)->assertJsonPath('hasil.tindakan.0.kelas', 'BRG-B');
        $this->assertSame('Barang BRG-B', $respons->json('hasil.barang.BRG-B.nama'));
    }

    public function test_kalibrasi_gagal_dengan_laporan_tetap_menghasilkan_hasil(): void
    {
        [, $kode] = $this->mulaiDanJalankan(['status' => 'GAGAL', 'kode' => 3, 'log' => ['kalibrasi'], 'laporan' => $this->laporanGagal(['validasi_tanpa_kesalahan'])]);

        $this->assertSame(0, $kode);
        $this->actingAs($this->pemilik())->getJson(route('vr.cek-data.status'))
            ->assertJsonPath('status', 'SELESAI')->assertJsonPath('hasil.bisa_dilatih', false)->assertJsonPath('hasil.tindakan.0.split', 'VALIDASI');
    }

    public function test_pipeline_gagal_tanpa_laporan_menjadi_status_gagal_dengan_pesan(): void
    {
        [$versi, $kode] = $this->mulaiDanJalankan(['status' => 'GAGAL', 'kode' => 2, 'log' => ['GALAT DATA: Tidak ada foto split UJI']]);

        $this->assertSame(1, $kode);
        $this->assertDirectoryDoesNotExist($this->folderMl.'/output/'.$versi);
        $this->actingAs($this->pemilik())->getJson(route('vr.cek-data.status'))
            ->assertJsonPath('status', 'GAGAL')->assertJsonPath('hasil', null)
            ->assertJsonPath('pesan', 'GALAT DATA: Tidak ada foto split UJI');
    }

    // ------------------------------------------------- pemandu: sesi tambahan

    private function simpanHasil(array $tindakan, string $versi = 'cek-20261117-120000'): void
    {
        Storage::disk('local')->put(VrService::JALUR_HASIL_CEK, json_encode(['versi' => $versi, 'waktu' => now()->toIso8601String(), 'tindakan' => $tindakan, 'lolos_semua' => false, 'bisa_dilatih' => true]));
    }

    private function isiFoto(int $idSesi, string $kelas, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            VrFoto::create(['id_sesi' => $idSesi, 'kelas' => $kelas, 'path' => "vr/x/{$idSesi}-{$i}.jpg", 'lebar' => 320, 'tinggi' => 320, 'ukuran_byte' => 1]);
        }
    }

    public function test_barang_cukup_dengan_tindakan_masuk_pilihan_dan_dipandu_lewat_sesi_tambahan(): void
    {
        $this->barang('BRG-A');
        $this->barang('BRG-B');
        $kondisi = [['Cahaya', 'Baru']];
        $this->simpanHasil([
            ['id' => 't1', 'kelas' => 'BRG-B', 'nama' => 'Barang BRG-B', 'split' => 'LATIH', 'foto' => 10, 'judul' => 'Foto tambahan', 'kondisi' => $kondisi],
            ['id' => 't2', 'kelas' => 'BRG-B', 'nama' => 'Barang BRG-B', 'split' => 'VALIDASI', 'foto' => 15, 'judul' => 'Validasi sulit', 'kondisi' => $kondisi],
        ]);

        $daftar = array_column(app(VrService::class)->daftarPemandu(), null, 'id');
        $this->assertArrayNotHasKey('BRG-A', $daftar);
        $this->assertSame([false, 2], [$daftar['BRG-B']['tetap'], $daftar['BRG-B']['tambahan']]);

        $r = $this->actingAs($this->pemilik())->postJson(route('vr.pemandu.langkah'), ['kelas' => 'BRG-B'])->assertOk()
            ->assertJsonPath('jenis', 'tambahan')->assertJsonPath('selesai', false)
            ->assertJsonPath('langkah.nomor', 1)->assertJsonPath('langkah.total', 2)->assertJsonPath('langkah.split', 'LATIH')->assertJsonPath('langkah.target', 10)
            ->assertJsonPath('langkah.berikutnya.split', 'VALIDASI')->assertJsonPath('langkah.berikutnya.target', 15);
        $sesi = VrSesi::findOrFail($r->json('sesi.id'));
        $this->assertSame(['LATIH', 'Tambahan cek-20261117-120000 t1: Foto tambahan'], [$sesi->split, $sesi->catatan]);

        // target tercapai -> sesi berikutnya (VALIDASI) dibuat otomatis
        $this->isiFoto($sesi->id, 'BRG-B', 10);
        $this->actingAs($this->pemilik())->postJson(route('vr.pemandu.langkah'), ['kelas' => 'BRG-B'])->assertOk()
            ->assertJsonPath('jenis', 'tambahan')->assertJsonPath('langkah.nomor', 2)->assertJsonPath('langkah.split', 'VALIDASI')->assertJsonPath('langkah.target', 15)->assertJsonPath('langkah.berikutnya', null);
        $sesi2 = VrSesi::where('catatan', 'like', '%t2:%')->firstOrFail();
        $this->isiFoto($sesi2->id, 'BRG-B', 15);

        // semua tambahan selesai -> selesai (JS lalu memeriksa data lagi); sesi enam langkah tetap TIDAK dibuat untuk barang ini
        $this->actingAs($this->pemilik())->postJson(route('vr.pemandu.langkah'), ['kelas' => 'BRG-B'])->assertOk()
            ->assertJsonPath('selesai', true)->assertJsonPath('jenis', 'selesai')->assertJsonPath('pemeriksaan.ok', true);
        $this->assertSame(0, VrSesi::where('catatan', 'like', 'Pemandu langkah%')->count());
        $this->assertArrayNotHasKey('BRG-B', array_column(app(VrService::class)->daftarPemandu(), null, 'id'));
    }

    public function test_selesai_menyebut_barang_lain_yang_masih_punya_sesi_tambahan(): void
    {
        $this->barang('BRG-A');
        $this->barang('BRG-B');
        $kondisi = [['Cahaya', 'Baru']];
        $this->simpanHasil([
            ['id' => 't1', 'kelas' => 'BRG-A', 'nama' => 'Barang BRG-A', 'split' => 'LATIH', 'foto' => 1, 'judul' => 'A', 'kondisi' => $kondisi],
            ['id' => 't2', 'kelas' => 'BRG-B', 'nama' => 'Barang BRG-B', 'split' => 'LATIH', 'foto' => 1, 'judul' => 'B', 'kondisi' => $kondisi],
        ]);
        $r = $this->actingAs($this->pemilik())->postJson(route('vr.pemandu.langkah'), ['kelas' => 'BRG-A'])->assertOk();
        $this->isiFoto($r->json('sesi.id'), 'BRG-A', 1);

        $this->actingAs($this->pemilik())->postJson(route('vr.pemandu.langkah'), ['kelas' => 'BRG-A'])->assertOk()
            ->assertJsonPath('selesai', true)->assertJsonPath('tindakan_lain.0.kelas', 'BRG-B')->assertJsonPath('tindakan_lain.0.sesi', 1);
    }

    public function test_hasil_pemeriksaan_lama_tidak_tercampur_dengan_yang_baru(): void
    {
        $this->barang('BRG-B');
        $kondisi = [['Cahaya', 'Baru']];
        $this->simpanHasil([['id' => 't1', 'kelas' => 'BRG-B', 'nama' => 'B', 'split' => 'LATIH', 'foto' => 1, 'judul' => 'Lama', 'kondisi' => $kondisi]], 'cek-20261117-100000');
        $r = $this->actingAs($this->pemilik())->postJson(route('vr.pemandu.langkah'), ['kelas' => 'BRG-B'])->assertOk();
        $this->isiFoto($r->json('sesi.id'), 'BRG-B', 1);

        // pemeriksaan baru memakai id t1 lagi; sesi dari pemeriksaan lama tidak boleh dianggap selesai
        $this->simpanHasil([['id' => 't1', 'kelas' => 'BRG-B', 'nama' => 'B', 'split' => 'LATIH', 'foto' => 1, 'judul' => 'Baru', 'kondisi' => $kondisi]], 'cek-20261117-110000');
        $this->actingAs($this->pemilik())->postJson(route('vr.pemandu.langkah'), ['kelas' => 'BRG-B'])->assertOk()
            ->assertJsonPath('selesai', false)->assertJsonPath('langkah.judul', 'Baru')->assertJsonPath('sesi.jumlah_foto', 0);
        $this->assertSame(2, VrSesi::where('kelas', 'BRG-B')->where('catatan', 'like', 'Tambahan %')->count());
    }

    public function test_tiga_barang_berurutan_memakai_sesi_dan_split_sendiri_dan_barang_berikutnya_ditawarkan_sejak_sesi_terakhir(): void
    {
        foreach (['BRG-A', 'BRG-B', 'BRG-C'] as $id) {
            $this->barang($id);
        }
        $kondisi = [['Cahaya', 'Baru']];
        $this->simpanHasil([
            ['id' => 't1', 'kelas' => 'BRG-A', 'nama' => 'Barang BRG-A', 'split' => 'LATIH', 'foto' => 2, 'judul' => 'A latih', 'kondisi' => $kondisi],
            ['id' => 't2', 'kelas' => 'BRG-A', 'nama' => 'Barang BRG-A', 'split' => 'VALIDASI', 'foto' => 3, 'judul' => 'A validasi', 'kondisi' => $kondisi],
            ['id' => 't3', 'kelas' => 'BRG-B', 'nama' => 'Barang BRG-B', 'split' => 'LATIH', 'foto' => 2, 'judul' => 'B latih', 'kondisi' => $kondisi],
            ['id' => 't4', 'kelas' => 'BRG-B', 'nama' => 'Barang BRG-B', 'split' => 'VALIDASI', 'foto' => 3, 'judul' => 'B validasi', 'kondisi' => $kondisi],
            ['id' => 't5', 'kelas' => 'BRG-C', 'nama' => 'Barang BRG-C', 'split' => 'LATIH', 'foto' => 2, 'judul' => 'C latih', 'kondisi' => $kondisi],
        ]);
        $minta = fn (string $kelas) => $this->actingAs($this->pemilik())->postJson(route('vr.pemandu.langkah'), ['kelas' => $kelas])->assertOk();

        // [barang, split, foto, jumlah barang lain yang masih menunggu saat langkah ini dibuka]
        $urutan = [['BRG-A', 'LATIH', 2, 2], ['BRG-A', 'VALIDASI', 3, 2], ['BRG-B', 'LATIH', 2, 1], ['BRG-B', 'VALIDASI', 3, 1], ['BRG-C', 'LATIH', 2, 0]];
        $sesiIds = [];
        $r = $minta('BRG-A');
        foreach ($urutan as [$kelas, $split, $foto, $menunggu]) {
            if ($r->json('selesai')) {
                $r = $minta($kelas);
            }
            $this->assertSame([$kelas, $split], [$r->json('kelas'), $r->json('langkah.split')]);
            $sesi = VrSesi::findOrFail($r->json('sesi.id'));
            $this->assertSame([$kelas, $split], [$sesi->kelas, $sesi->split], 'sesi harus milik barang dan split langkahnya');
            $this->assertNotContains($sesi->id, $sesiIds, 'dua langkah tidak boleh berbagi sesi');
            $sesiIds[] = $sesi->id;
            // setiap langkah memberi tahu barang lain yang masih menunggu (dipakai modal "Sesi selesai")
            $this->assertCount($menunggu, $r->json('tindakan_lain'));
            $this->isiFoto($sesi->id, $kelas, $foto);
            $r = $minta($kelas);
        }

        $this->assertTrue($r->json('selesai'));
        $this->assertSame([], $r->json('tindakan_lain'));
        $this->assertSame(5, count(array_unique($sesiIds)));
        $this->assertSame(5, VrSesi::where('catatan', 'like', 'Tambahan cek-20261117-120000 %')->count());
    }

    public function test_sesi_tambahan_kosong_dari_pemeriksaan_lama_dibersihkan_tetapi_yang_berfoto_atau_terkunci_tetap(): void
    {
        $this->barang('BRG-A');
        $dibuat = fn (string $catatan, bool $kunci = false): VrSesi => VrSesi::create(['kelas' => 'BRG-A', 'sumber' => 'HP', 'id_pengguna' => $this->pemilik()->id_pengguna, 'split' => 'LATIH', 'split_terkunci' => $kunci, 'catatan' => $catatan]);
        $kosongLama = $dibuat('Tambahan cek-20261117-100000 t1: lama');
        $berfoto = $dibuat('Tambahan cek-20261117-100000 t2: berfoto');
        $this->isiFoto($berfoto->id, 'BRG-A', 1);
        $terkunci = $dibuat('Tambahan cek-20261117-100000 t3: terkunci', true);
        $kosongBaru = $dibuat('Tambahan cek-20261117-110000 t1: baru');
        $manual = $dibuat('catatan manual');

        $this->assertSame(1, app(VrService::class)->bersihkanSesiTambahanKosong('cek-20261117-110000'));

        $this->assertNull(VrSesi::find($kosongLama->id));
        foreach ([$berfoto, $terkunci, $kosongBaru, $manual] as $sesi) {
            $this->assertNotNull(VrSesi::find($sesi->id));
        }
    }
}
