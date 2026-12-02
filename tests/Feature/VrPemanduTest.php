<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\Pengguna;
use App\Models\VrFoto;
use App\Models\VrSesi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Pemandu pengambilan foto training VR: sesi dan split ditentukan sistem per langkah (6 langkah, 70 foto). */
class VrPemanduTest extends TestCase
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

    private function isiFoto(int $idSesi, string $kelas, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            VrFoto::create(['id_sesi' => $idSesi, 'kelas' => $kelas, 'path' => "vr/x/{$idSesi}-{$i}.jpg", 'lebar' => 320, 'tinggi' => 320, 'ukuran_byte' => 1]);
        }
    }

    private function langkah(Pengguna $pemilik, string $kelas)
    {
        return $this->actingAs($pemilik)->postJson(route('vr.pemandu.langkah'), ['kelas' => $kelas]);
    }

    /** Jalankan pemandu sampai semua langkah selesai; mengembalikan respons terakhir. */
    private function selesaikanSemua(Pengguna $pemilik, string $kelas)
    {
        $respons = $this->langkah($pemilik, $kelas);
        for ($i = 0; $i < 6; $i++) {
            $this->isiFoto($respons->json('sesi.id'), $kelas, $respons->json('langkah.target'));
            $respons = $this->langkah($pemilik, $kelas);
        }

        return $respons;
    }

    public function test_hanya_pemilik_boleh_memakai_pemandu(): void
    {
        $this->barang('BRG-A');

        $this->postJson(route('vr.pemandu.langkah'), ['kelas' => 'BRG-A'])->assertUnauthorized();
        $this->actingAs($this->pengguna('KASIR', 'USR-K'))->postJson(route('vr.pemandu.langkah'), ['kelas' => 'BRG-A'])->assertForbidden();
        $this->assertSame(0, VrSesi::count());
    }

    public function test_langkah_pertama_membuat_sesi_latih_otomatis_dan_dipakai_ulang(): void
    {
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $this->barang('BRG-A');

        $this->langkah($pemilik, 'BRG-A')->assertOk()
            ->assertJsonPath('selesai', false)
            ->assertJsonPath('langkah.nomor', 1)->assertJsonPath('langkah.total', 6)
            ->assertJsonPath('langkah.split', 'LATIH')->assertJsonPath('langkah.target', 10)
            ->assertJsonPath('langkah.berikutnya.split', 'LATIH')->assertJsonPath('langkah.berikutnya.target', 10)
            ->assertJsonPath('sesi.jumlah_foto', 0)->assertJsonPath('nama', 'Barang BRG-A')
            ->assertJsonCount(6, 'progres');
        $sesi = VrSesi::firstOrFail();
        $this->assertSame('LATIH', $sesi->split);
        $this->assertSame('USR-P', $sesi->id_pengguna);
        $this->assertSame('HP', $sesi->sumber);
        $this->assertStringStartsWith('Pemandu langkah 1:', $sesi->catatan);

        // dipanggil lagi sebelum target tercapai: sesi yang sama dipakai, tidak membuat sesi baru
        $this->isiFoto($sesi->id, 'BRG-A', 4);
        $this->langkah($pemilik, 'BRG-A')->assertOk()->assertJsonPath('langkah.nomor', 1)->assertJsonPath('sesi.id', $sesi->id)
            ->assertJsonPath('sesi.jumlah_foto', 4)->assertJsonCount(4, 'sesi.foto');
        $this->assertSame(1, VrSesi::count());
    }

    public function test_langkah_berikutnya_dibuat_setelah_target_tercapai_dengan_split_yang_ditentukan_sistem(): void
    {
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $this->barang('BRG-A');

        $selesai = $this->selesaikanSemua($pemilik, 'BRG-A');

        $this->assertSame(['LATIH', 'LATIH', 'LATIH', 'LATIH', 'VALIDASI', 'UJI'], VrSesi::orderBy('id')->pluck('split')->all());
        $this->assertSame([10, 10, 10, 10, 15, 15], VrSesi::orderBy('id')->withCount('foto')->get()->pluck('foto_count')->all());
        $selesai->assertJsonPath('selesai', true)->assertJsonPath('pemeriksaan.ok', true)->assertJsonPath('langkah', null)
            ->assertJsonPath('ringkasan.status', 'SIAP_DILATIH')->assertJsonPath('ringkasan.foto', 70)->assertJsonPath('ringkasan.sesi', 6);
        // tidak ada sesi tambahan bila dipanggil lagi
        $this->langkah($pemilik, 'BRG-A')->assertJsonPath('selesai', true);
        $this->assertSame(6, VrSesi::count());
    }

    public function test_foto_dihapus_membuat_langkah_itu_kembali_aktif_dan_kekurangan_dilaporkan(): void
    {
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $this->barang('BRG-A');
        $this->selesaikanSemua($pemilik, 'BRG-A');

        $sesi3 = VrSesi::orderBy('id')->get()[2];
        VrFoto::where('id_sesi', $sesi3->id)->limit(3)->delete();

        $this->langkah($pemilik, 'BRG-A')->assertOk()
            ->assertJsonPath('selesai', false)
            ->assertJsonPath('langkah.nomor', 3)->assertJsonPath('langkah.split', 'LATIH')
            ->assertJsonPath('sesi.id', $sesi3->id)->assertJsonPath('sesi.jumlah_foto', 7)
            ->assertJsonPath('kekurangan.0.nomor', 3)->assertJsonPath('kekurangan.0.kurang', 3)->assertJsonPath('kekurangan.0.split', 'LATIH');
        $this->assertSame(6, VrSesi::count());
    }

    public function test_sesi_terkunci_dianggap_selesai_karena_tidak_bisa_diubah_lagi(): void
    {
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $this->barang('BRG-A');
        $this->selesaikanSemua($pemilik, 'BRG-A');
        $uji = VrSesi::where('split', 'UJI')->firstOrFail();
        VrFoto::where('id_sesi', $uji->id)->limit(5)->delete();
        $this->langkah($pemilik, 'BRG-A')->assertJsonPath('selesai', false)->assertJsonPath('langkah.nomor', 6);

        $uji->split_terkunci = true;
        $uji->save();
        $this->langkah($pemilik, 'BRG-A')->assertJsonPath('selesai', true);
    }

    public function test_barang_yang_tidak_boleh_dipandu_ditolak(): void
    {
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $this->barang('BRG-OFF', aktif: false);
        $this->barang('DRS-A', aktif: false, jenis: 'DRS');

        $this->langkah($pemilik, 'BUKAN_PRODUK')->assertUnprocessable()->assertJsonValidationErrors('kelas');
        $this->langkah($pemilik, 'BRG-OFF')->assertUnprocessable()->assertJsonValidationErrors('kelas');
        $this->langkah($pemilik, 'DRS-A')->assertUnprocessable();
        $this->langkah($pemilik, 'TIDAK-ADA')->assertUnprocessable();
        $this->actingAs($pemilik)->postJson(route('vr.pemandu.langkah'), [])->assertUnprocessable();
        $this->assertSame(0, VrSesi::count());
    }

    public function test_sesi_langkah_milik_pengguna_lain_tidak_dipakai_diam_diam(): void
    {
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $lain = $this->pengguna('PEMILIK', 'USR-P2');
        $this->barang('BRG-A');
        $this->langkah($lain, 'BRG-A')->assertOk();

        $this->langkah($pemilik, 'BRG-A')->assertUnprocessable()->assertJsonValidationErrors('kelas');
        $this->assertSame(1, VrSesi::count());
    }

    public function test_sesi_manual_tanpa_split_dan_sesi_umpan_balik_tidak_dihitung_sebagai_langkah(): void
    {
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $this->barang('BRG-A');
        $manual = VrSesi::create(['kelas' => 'BRG-A', 'id_pengguna' => 'USR-P']);
        $this->isiFoto($manual->id, 'BRG-A', 12);
        $umpanBalik = VrSesi::create(['kelas' => 'BRG-A', 'id_pengguna' => 'USR-P', 'sumber' => 'feedback', 'split' => 'LATIH']);
        $this->isiFoto($umpanBalik->id, 'BRG-A', 12);

        $this->langkah($pemilik, 'BRG-A')->assertOk()->assertJsonPath('langkah.nomor', 1)->assertJsonPath('sesi.jumlah_foto', 0);
        $this->assertNotSame($manual->id, VrSesi::latest('id')->first()->id);
    }

    public function test_sesi_impor_atau_mode_lanjutan_dengan_split_tidak_dianggap_langkah_dan_tidak_menghalangi_pemandu(): void
    {
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $this->barang('BRG-A');
        $this->pengguna('PEMILIK', 'USR-LAIN');
        // hasil impor Spike (tanpa pemilik), sesi Mode lanjutan pengguna lain, dan sesi UJI manual: semuanya berstatus HP + split eksplisit
        $impor = VrSesi::create(['kelas' => 'BRG-A', 'sumber' => 'HP', 'id_pengguna' => null, 'split' => 'LATIH', 'catatan' => 'impor spike s1']);
        $lain = VrSesi::create(['kelas' => 'BRG-A', 'sumber' => 'HP', 'id_pengguna' => 'USR-LAIN', 'split' => 'LATIH']);
        $ujiManual = VrSesi::create(['kelas' => 'BRG-A', 'sumber' => 'HP', 'id_pengguna' => 'USR-P', 'split' => 'UJI', 'split_terkunci' => true]);
        foreach ([$impor, $lain, $ujiManual] as $s) {
            $this->isiFoto($s->id, 'BRG-A', 12);
        }

        $r = $this->langkah($pemilik, 'BRG-A')->assertOk()->assertJsonPath('langkah.nomor', 1)->assertJsonPath('sesi.jumlah_foto', 0);
        $this->assertNotContains($r->json('sesi.id'), [$impor->id, $lain->id, $ujiManual->id]);

        $selesai = $this->selesaikanSemua($pemilik, 'BRG-A');
        $selesai->assertJsonPath('selesai', true);
        // langkah 6 (UJI) memakai sesinya sendiri, bukan sesi UJI terkunci buatan tangan
        $this->assertSame(1, VrSesi::where('kelas', 'BRG-A')->where('catatan', 'like', 'Pemandu langkah 6:%')->count());
    }

    public function test_split_sesi_langkah_diubah_lewat_mode_lanjutan_membuat_langkah_itu_diulang_dengan_split_yang_benar(): void
    {
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $this->barang('BRG-A');
        $r = $this->langkah($pemilik, 'BRG-A');
        $sesi = VrSesi::findOrFail($r->json('sesi.id'));
        $this->isiFoto($sesi->id, 'BRG-A', 10);
        $sesi->split = 'UJI'; // diubah pemilik di Mode lanjutan
        $sesi->save();

        $baru = $this->langkah($pemilik, 'BRG-A')->assertOk()->assertJsonPath('langkah.nomor', 1)->assertJsonPath('langkah.split', 'LATIH')->assertJsonPath('sesi.jumlah_foto', 0);
        $this->assertNotSame($sesi->id, $baru->json('sesi.id'));
        $this->assertSame('LATIH', VrSesi::findOrFail($baru->json('sesi.id'))->split);
    }

    public function test_halaman_awal_hanya_ringkasan_dan_tombol_daftarkan_vr(): void
    {
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $this->barang('BRG-A');
        $this->barang('BRG-OFF', aktif: false);
        $lengkap = $this->barang('BRG-OK');
        $this->selesaikanSemua($pemilik, $lengkap->id_barang);

        $halaman = $this->actingAs($pemilik)->get(route('vr.foto-training.index'))->assertOk()
            ->assertSee('Ringkasan per barang')->assertSee('data-pemandu-buka', false)->assertSee('Daftarkan PV')
            ->assertSee('data-ambil-panel hidden', false)->assertSee('data-pemandu-barang', false)
            ->assertSee('Barang BRG-OFF · PV belum aktif')
            ->assertDontSee('data-vr-sesi-baru', false)->assertDontSee('data-vr-split', false);
        // barang dengan data cukup tidak ditawarkan di pilihan pemandu (tetap ada di ringkasan)
        $this->assertStringContainsString('data-nama="Barang BRG-A"', $halaman->getContent());
        $this->assertStringNotContainsString('data-nama="Barang BRG-OK"', $halaman->getContent());
        $this->assertStringContainsString('data-ringkasan-kelas="BRG-OK"', $halaman->getContent());
    }

    public function test_barang_yang_sedang_dipandu_tetap_ditawarkan_walau_foto_sudah_melewati_minimum(): void
    {
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $this->barang('BRG-A');
        $respons = $this->langkah($pemilik, 'BRG-A');
        // sampai langkah 5 selesai (55 foto) lalu 6 foto di langkah 6: total 61 foto dan 6 sesi, tetapi UJI belum 15 foto
        for ($i = 0; $i < 5; $i++) {
            $this->isiFoto($respons->json('sesi.id'), 'BRG-A', $respons->json('langkah.target'));
            $respons = $this->langkah($pemilik, 'BRG-A');
        }
        $this->isiFoto($respons->json('sesi.id'), 'BRG-A', 6);

        $halaman = $this->actingAs($pemilik)->get(route('vr.foto-training.index'))->assertOk();
        $this->assertStringContainsString('data-nama="Barang BRG-A"', $halaman->getContent());
        $this->assertStringContainsString('langkah 5 dari 6 selesai', $halaman->getContent());
    }

    public function test_panel_terbuka_dengan_parameter_pemandu_dan_mode_lanjutan_memakai_form_manual(): void
    {
        $pemilik = $this->pengguna('PEMILIK', 'USR-P');
        $this->barang('BRG-A');

        // Ringkasan per barang hanya tampil bila panel Ambil foto tidak tampil.
        $this->actingAs($pemilik)->get(route('vr.foto-training.index'))->assertOk()
            ->assertSee('data-ambil-panel hidden', false)->assertDontSee('data-ringkasan-panel hidden', false);
        $this->actingAs($pemilik)->get(route('vr.foto-training.index', ['pemandu' => 1]))->assertOk()
            ->assertDontSee('data-ambil-panel hidden', false)->assertSee('data-ringkasan-panel hidden', false)
            ->assertSee('data-pemandu-barang', false)->assertSee('Kembali ke ringkasan');
        $this->actingAs($pemilik)->get(route('vr.foto-training.index', ['kelas' => 'BRG-A']))->assertOk()
            ->assertSee('mode lanjutan', false)->assertSee('data-vr-sesi-baru', false)->assertDontSee('data-pemandu-barang', false)
            ->assertSee('data-ringkasan-panel hidden', false)->assertSee('Kembali ke ringkasan');
    }
}
