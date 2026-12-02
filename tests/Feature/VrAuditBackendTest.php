<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\Pengguna;
use App\Models\VrFeedback;
use App\Models\VrFoto;
use App\Models\VrSesi;
use App\Services\VrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Perbaikan audit backend VR: sesi terkunci, aturan split manifest, produk asing, validasi umpan balik. */
class VrAuditBackendTest extends TestCase
{
    use RefreshDatabase;

    private int $urutan = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['vr.embedding_dim' => 4]);
    }

    private function pengguna(string $role = 'PEMILIK', string $id = 'USR-P'): Pengguna
    {
        return Pengguna::find($id) ?? Pengguna::create(['id_pengguna' => $id, 'nama' => $role, 'username' => strtolower($id), 'password' => 'password', 'role' => $role]);
    }

    private function barang(string $id = 'BRG-A'): Barang
    {
        $barang = Barang::create(['id_barang' => $id, 'nama_barang' => "Barang {$id}", 'kategori_barang' => 'Uji', 'jenis' => 'UMUM', 'batas_minimum' => 1]);
        $barang->umum()->create(['harga_beli' => 1000, 'harga_jual' => 1500, 'margin' => 50, 'stok' => 5]);
        $barang->vr_aktif = true;
        $barang->save();

        return $barang;
    }

    /** Sesi dengan $n baris foto (tanpa berkas; cukup untuk manifest). Waktu sesi naik tiap panggilan. */
    private function sesi(string $kelas, int $n = 1, array $atribut = []): VrSesi
    {
        $sesi = VrSesi::create(array_merge(['kelas' => $kelas], $atribut));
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

    private function foto320(): UploadedFile
    {
        return UploadedFile::fake()->image('foto.jpg', 320, 320);
    }

    // ------------------------------------------------------------ sesi UJI terkunci

    public function test_foto_di_sesi_terkunci_tidak_bisa_dihapus_dan_sesi_terkunci_tidak_menerima_foto_baru(): void
    {
        $pemilik = $this->pengguna();
        $this->barang();
        $kunci = VrSesi::create(['kelas' => 'BRG-A', 'id_pengguna' => 'USR-P', 'split' => 'UJI', 'split_terkunci' => true]);
        $bebas = VrSesi::create(['kelas' => 'BRG-A', 'id_pengguna' => 'USR-P']);
        $path = "vr/dataset/BRG-A/{$kunci->id}/a.jpg";
        Storage::disk('local')->put($path, 'x');
        $fotoKunci = VrFoto::create(['id_sesi' => $kunci->id, 'kelas' => 'BRG-A', 'path' => $path, 'lebar' => 320, 'tinggi' => 320, 'ukuran_byte' => 1]);

        $this->actingAs($pemilik)->deleteJson(route('vr.foto-training.hapus', $fotoKunci->id))
            ->assertUnprocessable()->assertJsonValidationErrors('foto');
        $this->assertNotNull(VrFoto::find($fotoKunci->id));
        Storage::disk('local')->assertExists($path);

        $this->actingAs($pemilik)->postJson(route('vr.foto-training.foto'), ['id_sesi' => $kunci->id, 'file' => $this->foto320()])
            ->assertUnprocessable()->assertJsonValidationErrors('id_sesi');
        $this->assertSame(1, VrFoto::count());
        $this->assertCount(1, Storage::disk('local')->allFiles());

        // Sesi yang tidak terkunci tetap bisa menerima dan menghapus foto.
        $id = $this->actingAs($pemilik)->postJson(route('vr.foto-training.foto'), ['id_sesi' => $bebas->id, 'file' => $this->foto320()])->assertCreated()->json('id');
        $this->actingAs($pemilik)->deleteJson(route('vr.foto-training.hapus', $id))->assertOk();
    }

    public function test_manifest_mengunci_sesi_uji_pilihan_pemilik_termasuk_produk_asing(): void
    {
        $this->barang();
        $latih = $this->sesi('BRG-A', 1, ['split' => 'LATIH']);
        $uji = $this->sesi('BRG-A', 1, ['split' => 'UJI']);
        $asingUji = $this->sesi('BUKAN_PRODUK', 1, ['split' => 'UJI', 'catatan' => 'asing: sabun merek X']);
        $asingLatih = $this->sesi('BUKAN_PRODUK', 1, ['split' => 'LATIH', 'catatan' => 'asing: sabun merek Y']);

        app(VrService::class)->tulisManifest('v0', abaikanKecukupan: true, kunciUji: false);
        $this->assertSame(0, VrSesi::where('split_terkunci', true)->count()); // uji teknis tidak mengubah database

        app(VrService::class)->tulisManifest('v1', abaikanKecukupan: true);

        $this->assertTrue($uji->fresh()->split_terkunci);
        $this->assertTrue($asingUji->fresh()->split_terkunci);
        $this->assertFalse($latih->fresh()->split_terkunci);
        $this->assertFalse($asingLatih->fresh()->split_terkunci);
        $this->assertSame('UJI', $uji->fresh()->split);
    }

    // ------------------------------------------------------------ umpan balik di manifest dan split

    public function test_manifest_menandai_sumber_feedback_dan_sesi_feedback_selalu_latih(): void
    {
        $this->barang();
        $a = $this->sesi('BRG-A', 1);
        $b = $this->sesi('BRG-A', 1);
        $fbNull = $this->sesi('BRG-A', 1, ['sumber' => 'feedback', 'catatan' => 'feedback-20261110']);
        $fbUji = $this->sesi('BRG-A', 1, ['sumber' => 'feedback', 'catatan' => 'feedback-20261111', 'split' => 'UJI']);

        app(VrService::class)->tulisManifest('v1', abaikanKecukupan: true);

        $per = collect($this->baris('v1'))->keyBy('sesi');
        // Dua sesi biasa + sesi umpan balik: belum 3 sesi biasa, jadi semuanya LATIH (sesi umpan balik tidak ikut dihitung).
        $this->assertSame('LATIH', $per[$a->id]['split']);
        $this->assertSame('LATIH', $per[$b->id]['split']);
        $this->assertSame('LATIH', $per[$fbNull->id]['split']);
        $this->assertSame('LATIH', $per[$fbUji->id]['split']);
        $this->assertSame('dataset', $per[$a->id]['sumber']);
        $this->assertSame('feedback', $per[$fbNull->id]['sumber']);
        $this->assertSame('feedback', $per[$fbUji->id]['sumber']);
        $this->assertFalse($fbUji->fresh()->split_terkunci);
    }

    public function test_sesi_feedback_dan_impor_tidak_bisa_diubah_ke_validasi_uji_atau_otomatis(): void
    {
        $pemilik = $this->pengguna();
        $this->barang();
        $fb = VrSesi::create(['kelas' => 'BRG-A', 'sumber' => 'feedback', 'catatan' => 'feedback-20261115', 'split' => 'LATIH']);
        $impor = VrSesi::create(['kelas' => 'BRG-A', 'split' => 'LATIH', 'catatan' => 'impor spike s1']);

        foreach (['UJI', 'VALIDASI', ''] as $split) {
            $this->actingAs($pemilik)->patchJson(route('vr.foto-training.sesi.ubah', $fb->id), ['split' => $split])->assertUnprocessable();
            $this->actingAs($pemilik)->patchJson(route('vr.foto-training.sesi.ubah', $impor->id), ['split' => $split])->assertUnprocessable();
        }
        $this->assertSame('LATIH', $fb->fresh()->split);
        $this->assertSame('LATIH', $impor->fresh()->split);

        $this->actingAs($pemilik)->patchJson(route('vr.foto-training.sesi.ubah', $fb->id), ['split' => 'LATIH', 'catatan' => 'catatan baru'])->assertOk();
        $this->assertSame('catatan baru', $fb->fresh()->catatan);
        // Hanya mengubah catatan tidak menyentuh aturan split.
        $this->actingAs($pemilik)->patchJson(route('vr.foto-training.sesi.ubah', $impor->id), ['catatan' => 'impor spike s1'])->assertOk();
    }

    // ------------------------------------------------------------ produk asing

    public function test_sesi_asing_harus_bukan_produk_bernama_dan_satu_jenis_satu_split(): void
    {
        $pemilik = $this->pengguna();
        $this->barang();

        $this->actingAs($pemilik)->postJson(route('vr.foto-training.sesi'), ['kelas' => 'BRG-A', 'catatan' => 'asing: sabun'])
            ->assertUnprocessable()->assertJsonValidationErrors('catatan');
        $this->actingAs($pemilik)->postJson(route('vr.foto-training.sesi'), ['kelas' => 'BUKAN_PRODUK', 'catatan' => 'asing:'])
            ->assertUnprocessable()->assertJsonValidationErrors('catatan');

        $x1 = $this->actingAs($pemilik)->postJson(route('vr.foto-training.sesi'), ['kelas' => 'BUKAN_PRODUK', 'catatan' => 'asing: sabun X', 'split' => 'UJI'])->assertCreated()->json('id');
        $this->actingAs($pemilik)->postJson(route('vr.foto-training.sesi'), ['kelas' => 'BUKAN_PRODUK', 'catatan' => 'asing: sabun X', 'split' => 'LATIH'])
            ->assertUnprocessable()->assertJsonValidationErrors('split');
        $this->actingAs($pemilik)->postJson(route('vr.foto-training.sesi'), ['kelas' => 'BUKAN_PRODUK', 'catatan' => 'asing: sabun X', 'split' => 'UJI'])->assertCreated();
        $y = $this->actingAs($pemilik)->postJson(route('vr.foto-training.sesi'), ['kelas' => 'BUKAN_PRODUK', 'catatan' => 'asing: sabun Y', 'split' => 'LATIH'])->assertCreated()->json('id');

        // Memindahkan satu sesi jenis X ke split lain, atau menamai ulang sesi Y menjadi X, melanggar aturan yang sama.
        $this->actingAs($pemilik)->patchJson(route('vr.foto-training.sesi.ubah', $x1), ['split' => 'LATIH'])->assertUnprocessable()->assertJsonValidationErrors('split');
        $this->actingAs($pemilik)->patchJson(route('vr.foto-training.sesi.ubah', $y), ['catatan' => 'asing: sabun X'])->assertUnprocessable()->assertJsonValidationErrors('split');
        $this->assertSame('UJI', VrSesi::find($x1)->split);
        $this->assertSame('asing: sabun Y', VrSesi::find($y)->catatan);
        $this->actingAs($pemilik)->patchJson(route('vr.foto-training.sesi.ubah', $y), ['split' => 'VALIDASI'])->assertOk();
    }

    public function test_manifest_menolak_data_asing_yang_melanggar_aturan_sebelum_retrain_berjalan(): void
    {
        $this->barang();
        $this->sesi('BRG-A', 1, ['split' => 'LATIH']);
        $this->sesi('BUKAN_PRODUK', 1, ['split' => 'UJI', 'catatan' => 'asing: sabun X']);
        $this->sesi('BUKAN_PRODUK', 1, ['split' => 'LATIH', 'catatan' => 'asing: sabun X']); // data lama yang bentrok

        try {
            app(VrService::class)->tulisManifest('v1', abaikanKecukupan: true);
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('split', $e->errors());
            $this->assertStringContainsString('sabun X', $e->errors()['split'][0]);
        }
        Storage::disk('local')->assertMissing('vr/export/v1/manifest.csv');
        $this->assertSame(0, VrSesi::where('split_terkunci', true)->count());

        VrSesi::where('catatan', 'asing: sabun X')->where('split', 'LATIH')->delete();
        $this->sesi('BRG-A', 1, ['split' => 'LATIH', 'catatan' => 'asing: barang salah kelas']);
        try {
            app(VrService::class)->tulisManifest('v2', abaikanKecukupan: true);
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('catatan', $e->errors());
        }
    }

    public function test_retrain_ditolak_422_bila_data_asing_bentrok_dan_tidak_meninggalkan_baris_berjalan(): void
    {
        config(['vr.python' => PHP_BINARY, 'vr.foto_min_per_sku' => 1, 'vr.sesi_min_per_sku' => 1]);
        $peluncur = new class extends \App\Support\VrProsesPeluncur {
            public int $dipanggil = 0;

            public function luncurkan(int $idModel): ?int
            {
                $this->dipanggil++;

                return 1;
            }
        };
        $this->app->instance(\App\Support\VrProsesPeluncur::class, $peluncur);
        $this->barang();
        $this->sesi('BRG-A', 1, ['split' => 'LATIH']);
        $this->sesi('BUKAN_PRODUK', 1, ['split' => 'UJI', 'catatan' => 'asing: sabun X']);
        $this->sesi('BUKAN_PRODUK', 1, ['split' => 'VALIDASI', 'catatan' => 'asing: sabun X']);

        $this->actingAs($this->pengguna())->postJson(route('vr.retrain'))
            ->assertUnprocessable()->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'sabun X'));

        $this->assertSame(0, \App\Models\VrModel::count());
        $this->assertSame(0, $peluncur->dipanggil);
        $this->assertSame(0, VrSesi::where('split_terkunci', true)->count());
    }

    // ------------------------------------------------------------ umpan balik dari kasir

    private function kirimFeedback(Pengguna $pengguna, array $data = [])
    {
        return $this->actingAs($pengguna)->post(route('vr.feedback.store'), array_merge([
            'file' => UploadedFile::fake()->image('crop.jpg', 224, 224),
            'id_barang_prediksi' => 'BRG-A',
            'skor' => 0.9,
            'margin' => 0.4,
            'versi_model' => 'v1',
        ], $data), ['Accept' => 'application/json']);
    }

    public function test_embedding_umpan_balik_harus_larik_angka(): void
    {
        $this->barang();
        $kasir = $this->pengguna('KASIR', 'USR-K');

        foreach ([
            '{"a":1,"b":2,"c":3,"d":4}', // asosiatif: akan merusak reference.json
            '[1,"2",3,4]',
            '[1,[2],3,4]',
            '[1,null,3,4]',
            '[1,2,3]',
            '5',
        ] as $embedding) {
            $this->kirimFeedback($kasir, ['embedding' => $embedding])->assertUnprocessable();
        }
        $this->assertSame(0, VrFeedback::count());
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->kirimFeedback($kasir, ['embedding' => '[0.5,1,2,-3]'])->assertCreated();
        $this->assertSame(1, VrFeedback::count());
    }

    public function test_label_bukan_produk_dari_kasir_ditolak_bukan_galat_server(): void
    {
        $this->barang();
        $kasir = $this->pengguna('KASIR', 'USR-K');

        $this->kirimFeedback($kasir, ['id_barang_benar' => 'BUKAN_PRODUK', 'sumber_label' => 'CARI'])
            ->assertUnprocessable()->assertJsonValidationErrors('id_barang_benar');
        $this->assertSame(0, VrFeedback::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    // ------------------------------------------------------------ halaman foto training

    public function test_halaman_foto_training_tahan_parameter_larik(): void
    {
        $pemilik = $this->pengguna();
        $this->barang();

        $this->actingAs($pemilik)->get(route('vr.foto-training.index', ['kelas' => ['x'], 'sesi' => ['1'], 'page' => ['2']]))->assertOk();
    }
}
