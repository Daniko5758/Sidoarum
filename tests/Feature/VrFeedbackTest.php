<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\Pengguna;
use App\Models\VrFeedback;
use App\Models\VrFoto;
use App\Models\VrSesi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Umpan balik ✗ dan review PEMILIK (spec VR bagian 11). */
class VrFeedbackTest extends TestCase
{
    use RefreshDatabase;

    private string $folderModel;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->folderModel = sys_get_temp_dir().DIRECTORY_SEPARATOR.'vr-model-uji-'.uniqid();
        File::makeDirectory($this->folderModel);
        config(['vr.models_path' => $this->folderModel, 'vr.embedding_dim' => 4]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folderModel);
        parent::tearDown();
    }

    private function pengguna(string $role, string $id): Pengguna
    {
        return Pengguna::find($id) ?? Pengguna::create(['id_pengguna' => $id, 'nama' => $role, 'username' => strtolower($id), 'password' => 'password', 'role' => $role]);
    }

    private function barang(string $id, bool $aktif = true): Barang
    {
        if ($lama = Barang::find($id)) {
            return $lama;
        }
        $barang = Barang::create(['id_barang' => $id, 'nama_barang' => "Barang {$id}", 'kategori_barang' => 'Uji', 'jenis' => 'UMUM', 'batas_minimum' => 1]);
        $barang->umum()->create(['harga_beli' => 1000, 'harga_jual' => 1500, 'margin' => 50, 'stok' => 5]);
        $barang->vr_aktif = $aktif; // penugasan eksplisit; vr_aktif bukan $fillable
        $barang->save();

        return $barang;
    }

    private function crop(int $ukuran = 224): UploadedFile
    {
        return UploadedFile::fake()->image('crop.jpg', $ukuran, $ukuran);
    }

    private function kirim(Pengguna $pengguna, array $data = [], ?UploadedFile $file = null)
    {
        return $this->actingAs($pengguna)->post(route('vr.feedback.store'), array_merge([
            'file' => $file ?? $this->crop(),
            'id_barang_prediksi' => 'BRG-A',
            'skor' => 0.91,
            'margin' => 0.4,
            'versi_model' => 'v1',
        ], $data), ['Accept' => 'application/json']);
    }

    private function feedback(string $status = 'MENUNGGU', ?string $benar = 'BRG-B', string $versi = 'v1', ?array $embedding = null): VrFeedback
    {
        $this->barang('BRG-A');
        if ($benar) {
            $this->barang($benar);
        }
        $this->pengguna('KASIR', 'USR-K'); // kunci asing id_barang_prediksi, id_barang_benar, id_pengguna
        $nama = uniqid('fb');
        Storage::disk('local')->put("vr/feedback/{$nama}.jpg", 'jpegpalsu');
        if ($embedding !== null) {
            Storage::disk('local')->put("vr/feedback/{$nama}.json", json_encode($embedding));
        }

        return VrFeedback::create([
            'path' => "vr/feedback/{$nama}.jpg", 'id_barang_prediksi' => 'BRG-A', 'skor' => 0.9, 'margin' => 0.3, 'id_barang_benar' => $benar,
            'sumber_label' => $benar ? 'KANDIDAT' : null, 'status' => $status, 'id_pengguna' => 'USR-K', 'versi_model' => $versi, 'created_at' => now(),
        ]);
    }

    private function tulisModel(string $versi = 'v1', array $labels = ['BRG-B']): void
    {
        file_put_contents($this->folderModel.'/model_meta.json', json_encode(['version' => $versi, 'empty_class' => 'BUKAN_PRODUK']));
        file_put_contents($this->folderModel.'/reference.json', json_encode([
            'model_version' => $versi,
            'classes' => ['BRG-A', 'BRG-B', 'BUKAN_PRODUK'],
            'vectors' => array_map(fn () => [1, 0, 0, 0], $labels),
            'labels' => $labels,
        ]));
    }

    public function test_kasir_dan_pemilik_menyimpan_umpan_balik_dengan_label_atau_dilewati(): void
    {
        $this->barang('BRG-A');
        $this->barang('BRG-B');
        $kasir = $this->pengguna('KASIR', 'USR-K');

        $r = $this->kirim($kasir, ['id_barang_benar' => 'BRG-B', 'sumber_label' => 'CARI', 'embedding' => json_encode([1, 2, 3, 4])])->assertCreated();
        $f = VrFeedback::findOrFail($r->json('id'));
        $this->assertSame('MENUNGGU', $f->status);
        $this->assertSame('BRG-B', $f->id_barang_benar);
        $this->assertSame('CARI', $f->sumber_label);
        $this->assertSame('USR-K', $f->id_pengguna);
        $this->assertSame('HP', $f->sumber_kamera);
        Storage::disk('local')->assertExists($f->path);
        Storage::disk('local')->assertExists(str_replace('.jpg', '.json', $f->path));

        $lewati = VrFeedback::findOrFail($this->kirim($this->pengguna('PEMILIK', 'USR-P'), ['sumber_label' => 'KANDIDAT'])->assertCreated()->json('id'));
        $this->assertNull($lewati->id_barang_benar);
        $this->assertNull($lewati->sumber_label); // tanpa label, sumber label tidak disimpan
    }

    public function test_umpan_balik_tidak_valid_ditolak(): void
    {
        $this->barang('BRG-A');
        $this->barang('BRG-OFF', false);
        $kasir = $this->pengguna('KASIR', 'USR-K');

        $this->kirim($kasir, [], $this->crop(320))->assertStatus(422);
        $this->kirim($kasir, ['id_barang_benar' => 'BRG-OFF'])->assertStatus(422); // VR tidak aktif
        $this->kirim($kasir, ['id_barang_benar' => 'TIDAKADA'])->assertStatus(422);
        $this->kirim($kasir, ['versi_model' => ''])->assertStatus(422);
        $this->kirim($kasir, ['skor' => 2])->assertStatus(422);
        $this->kirim($kasir, ['embedding' => json_encode([1, 2])])->assertStatus(422); // dimensi salah
        $this->kirim($kasir, ['embedding' => 'bukan json'])->assertStatus(422);
        $this->assertSame(0, VrFeedback::count());
    }

    public function test_tamu_ditolak_menyimpan_umpan_balik(): void
    {
        $this->postJson(route('vr.feedback.store'))->assertUnauthorized();
    }

    public function test_hanya_pemilik_yang_bisa_review(): void
    {
        $kasir = $this->pengguna('KASIR', 'USR-K');
        $f = $this->feedback();

        $this->actingAs($kasir)->get(route('vr.review.index'))->assertForbidden();
        $this->actingAs($kasir)->get(route('vr.feedback.gambar', $f->id))->assertForbidden();
        $this->actingAs($kasir)->post(route('vr.review.aksi', $f->id), ['aksi' => 'buang'])->assertForbidden();
        $this->assertSame('MENUNGGU', $f->fresh()->status);
    }

    public function test_menu_review_hanya_untuk_pemilik(): void
    {
        $this->actingAs($this->pengguna('PEMILIK', 'USR-P'))->get(route('barang.index'))->assertSee('Review PV');
        $this->actingAs($this->pengguna('KASIR', 'USR-K'))->get(route('barang.index'))->assertDontSee('Review PV');
    }

    public function test_halaman_review_menampilkan_foto_menunggu(): void
    {
        $this->barang('BRG-A');
        $this->barang('BRG-B');
        $f = $this->feedback();
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');

        $this->actingAs($pemilik)->get(route('vr.review.index'))
            ->assertOk()->assertSee('Review PV: foto koreksi dari kasir')->assertSee('Barang BRG-B')->assertSee(route('vr.feedback.gambar', $f->id), false);
        $this->actingAs($pemilik)->get(route('vr.feedback.gambar', $f->id))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_setujui_memindahkan_foto_ke_dataset_sebagai_sesi_feedback_split_latih(): void
    {
        $this->barang('BRG-A');
        $this->barang('BRG-B');
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $f = $this->feedback();
        $pathLama = $f->path;

        $this->actingAs($pemilik)->post(route('vr.review.aksi', $f->id), ['aksi' => 'setujui'])->assertRedirect()->assertSessionHas('status');

        $f->refresh();
        $this->assertSame('TERVERIFIKASI', $f->status);
        $this->assertSame('USR-P', $f->direview_oleh);
        Storage::disk('local')->assertMissing($pathLama);
        Storage::disk('local')->assertExists($f->path);
        $sesi = VrSesi::where('kelas', 'BRG-B')->where('sumber', 'feedback')->firstOrFail();
        $this->assertSame('feedback-'.now('Asia/Jakarta')->format('Ymd'), $sesi->catatan);
        $this->assertSame('LATIH', $sesi->split); // koreksi tidak boleh bocor ke UJI
        $this->assertFalse($sesi->split_terkunci);
        $this->assertSame(1, VrFoto::where('id_sesi', $sesi->id)->where('path', $f->path)->count());
    }

    public function test_dua_foto_di_hari_yang_sama_memakai_satu_sesi(): void
    {
        $this->barang('BRG-B');
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        foreach ([$this->feedback(), $this->feedback()] as $f) {
            $this->actingAs($pemilik)->post(route('vr.review.aksi', $f->id), ['aksi' => 'setujui']);
        }

        $this->assertSame(1, VrSesi::where('sumber', 'feedback')->count());
        $this->assertSame(2, VrFoto::count());
    }

    public function test_setujui_tanpa_label_usulan_ditolak_dan_koreksi_memakai_label_pemilik(): void
    {
        $this->barang('BRG-B');
        $this->barang('BRG-C');
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $f = $this->feedback('MENUNGGU', null);

        $this->actingAs($pemilik)->post(route('vr.review.aksi', $f->id), ['aksi' => 'setujui'])->assertSessionHas('error');
        $this->assertSame('MENUNGGU', $f->fresh()->status);

        $this->actingAs($pemilik)->post(route('vr.review.aksi', $f->id), ['aksi' => 'koreksi'])->assertSessionHas('error'); // label wajib
        $this->actingAs($pemilik)->post(route('vr.review.aksi', $f->id), ['aksi' => 'koreksi', 'id_barang_benar' => 'BRG-C'])->assertSessionHas('status');
        $this->assertSame('BRG-C', $f->fresh()->id_barang_benar);
        $this->assertSame('TERVERIFIKASI', $f->fresh()->status);
    }

    public function test_koreksi_boleh_ke_bukan_produk_tetapi_tidak_ke_barang_nonaktif(): void
    {
        $this->barang('BRG-OFF', false);
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $a = $this->feedback('MENUNGGU', null);
        $b = $this->feedback('MENUNGGU', null);

        $this->actingAs($pemilik)->post(route('vr.review.aksi', $a->id), ['aksi' => 'koreksi', 'id_barang_benar' => 'BRG-OFF'])->assertSessionHas('error');
        $this->actingAs($pemilik)->post(route('vr.review.aksi', $b->id), ['aksi' => 'koreksi', 'id_barang_benar' => 'BUKAN_PRODUK'])->assertSessionHas('status');
        $this->assertSame('BUKAN_PRODUK', VrSesi::where('sumber', 'feedback')->firstOrFail()->kelas);
        $this->assertNull($b->fresh()->id_barang_benar); // kunci asing ke barang: BUKAN_PRODUK hanya tercatat di sesi dan foto
        $this->assertSame('TERVERIFIKASI', $b->fresh()->status);
    }

    public function test_batas_foto_koreksi_per_kelas(): void
    {
        config(['vr.feedback_maks_per_kelas' => 1]);
        $this->barang('BRG-B');
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $a = $this->feedback();
        $b = $this->feedback();

        $this->actingAs($pemilik)->post(route('vr.review.aksi', $a->id), ['aksi' => 'setujui'])->assertSessionHas('status');
        $this->actingAs($pemilik)->post(route('vr.review.aksi', $b->id), ['aksi' => 'setujui'])->assertSessionHas('error');
        $this->assertSame('MENUNGGU', $b->fresh()->status);
        Storage::disk('local')->assertExists($b->path); // berkas utuh
    }

    public function test_buang_menghapus_berkas_dan_tidak_masuk_dataset(): void
    {
        $this->barang('BRG-B');
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $f = $this->feedback('MENUNGGU', 'BRG-B', 'v1', [1, 2, 3, 4]);

        $this->actingAs($pemilik)->post(route('vr.review.aksi', $f->id), ['aksi' => 'buang'])->assertSessionHas('status');

        $this->assertSame('DITOLAK', $f->fresh()->status);
        Storage::disk('local')->assertMissing($f->path);
        Storage::disk('local')->assertMissing(str_replace('.jpg', '.json', $f->path));
        $this->assertSame(0, VrFoto::count());
    }

    public function test_foto_yang_sudah_direview_tidak_bisa_direview_lagi(): void
    {
        $this->barang('BRG-B');
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $f = $this->feedback('TERVERIFIKASI');

        $this->actingAs($pemilik)->post(route('vr.review.aksi', $f->id), ['aksi' => 'buang'])->assertSessionHas('error');
        $this->actingAs($pemilik)->post(route('vr.review.aksi', $f->id), ['aksi' => 'setujui'])->assertSessionHas('error');
        $this->assertSame('TERVERIFIKASI', $f->fresh()->status);
    }

    public function test_menunggu_kedaluwarsa_dihapus_saat_halaman_review_dibuka_dan_lewat_command(): void
    {
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $lama = $this->feedback();
        $lama->update(['created_at' => now()->subDays(config('vr.feedback_ttl_hari') + 1)]);
        $baru = $this->feedback();
        $terverifikasiLama = $this->feedback('TERVERIFIKASI');
        $terverifikasiLama->update(['created_at' => now()->subDays(365)]);

        $this->actingAs($pemilik)->get(route('vr.review.index'))->assertOk();

        $this->assertNull(VrFeedback::find($lama->id));
        Storage::disk('local')->assertMissing($lama->path);
        $this->assertNotNull(VrFeedback::find($baru->id));
        $this->assertNotNull(VrFeedback::find($terverifikasiLama->id)); // hanya MENUNGGU yang dibersihkan

        $lain = $this->feedback();
        $lain->update(['created_at' => now()->subDays(config('vr.feedback_ttl_hari') + 5)]);
        $this->artisan('vr:bersihkan-feedback')->assertSuccessful();
        $this->assertNull(VrFeedback::find($lain->id));
    }

    public function test_vektor_knn_ditambahkan_bila_versi_model_sama(): void
    {
        $this->barang('BRG-B');
        $this->tulisModel('v1', ['BRG-B']);
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $f = $this->feedback('MENUNGGU', 'BRG-B', 'v1', [3, 0, 4, 0]);

        $this->actingAs($pemilik)->post(route('vr.review.aksi', $f->id), ['aksi' => 'setujui'])->assertSessionHas('status', 'Foto disimpan dan langsung membantu sistem mengenali barang ini.');

        $ref = json_decode(file_get_contents($this->folderModel.'/reference.json'), true);
        $this->assertCount(2, $ref['vectors']);
        $this->assertSame(['BRG-B', 'BRG-B'], $ref['labels']);
        $this->assertEqualsWithDelta([0.6, 0.0, 0.8, 0.0], $ref['vectors'][1], 1e-9); // L2 dan 6 desimal
        $this->assertSame(1, json_decode(file_get_contents($this->folderModel.'/model_meta.json'), true)['reference_rev']);
        Storage::disk('local')->assertMissing(str_replace('.jpg', '.json', $f->path));
    }

    public function test_vektor_knn_tidak_ditambahkan_bila_versi_berbeda_atau_kelas_penuh_tetapi_foto_tetap_masuk_dataset(): void
    {
        $this->barang('BRG-B');
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');

        $this->tulisModel('v2', ['BRG-B']); // model berjalan v2, foto dari v1
        $beda = $this->feedback('MENUNGGU', 'BRG-B', 'v1', [1, 1, 1, 1]);
        $this->actingAs($pemilik)->post(route('vr.review.aksi', $beda->id), ['aksi' => 'setujui'])->assertSessionHas('status', 'Foto disimpan untuk latihan berikutnya.');
        $this->assertSame('TERVERIFIKASI', $beda->fresh()->status);
        $this->assertCount(1, json_decode(file_get_contents($this->folderModel.'/reference.json'), true)['vectors']);

        config(['vr.referensi_maks_per_kelas' => 1]); // kelas sudah berisi 1 vektor
        $this->tulisModel('v1', ['BRG-B']);
        $penuh = $this->feedback('MENUNGGU', 'BRG-B', 'v1', [1, 1, 1, 1]);
        $this->actingAs($pemilik)->post(route('vr.review.aksi', $penuh->id), ['aksi' => 'setujui'])->assertSessionHas('status', 'Foto disimpan untuk latihan berikutnya.');
        $this->assertCount(1, json_decode(file_get_contents($this->folderModel.'/reference.json'), true)['vectors']);
        $this->assertSame('TERVERIFIKASI', $penuh->fresh()->status);
    }

    public function test_tanpa_embedding_atau_tanpa_model_foto_tetap_masuk_dataset(): void
    {
        $this->barang('BRG-B');
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $f = $this->feedback('MENUNGGU', 'BRG-B', 'v1', null);

        $this->actingAs($pemilik)->post(route('vr.review.aksi', $f->id), ['aksi' => 'setujui'])->assertSessionHas('status', 'Foto disimpan untuk latihan berikutnya.');
        $this->assertSame('TERVERIFIKASI', $f->fresh()->status);
    }

    public function test_manifest_membawa_foto_koreksi_sebagai_latih_dan_tidak_pernah_uji(): void
    {
        $this->barang('BRG-B');
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        foreach (range(1, 3) as $i) {
            $sesi = VrSesi::create(['kelas' => 'BRG-B', 'sumber' => 'HP', 'id_pengguna' => 'USR-P', 'split' => null]);
            VrFoto::create(['id_sesi' => $sesi->id, 'kelas' => 'BRG-B', 'path' => "vr/dataset/BRG-B/{$sesi->id}/x{$i}.jpg", 'lebar' => 320, 'tinggi' => 320, 'ukuran_byte' => 1, 'created_at' => now()]);
        }
        $f = $this->feedback();
        $this->actingAs($pemilik)->post(route('vr.review.aksi', $f->id), ['aksi' => 'setujui']);

        $hasil = app(\App\Services\VrService::class)->tulisManifest('uji-feedback', true, false);

        $baris = array_map('str_getcsv', explode("\n", trim(Storage::disk('local')->get($hasil['path']))));
        $fotoFeedback = collect($baris)->first(fn ($b) => ($b[0] ?? '') === $f->fresh()->path);
        $this->assertNotNull($fotoFeedback);
        $this->assertSame('LATIH', $fotoFeedback[3]);
    }
}
