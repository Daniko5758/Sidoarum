<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\Pengguna;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** Relay frame kamera HP untuk mode VR (spec VR 14.2). */
class VrScannerTest extends TestCase
{
    use RefreshDatabase;

    private function pengguna(string $role, string $id): Pengguna
    {
        return Pengguna::create(['id_pengguna' => $id, 'nama' => $role, 'username' => strtolower($id), 'password' => 'password', 'role' => $role]);
    }

    private function jpeg(int $lebar = 224, int $tinggi = 224): string
    {
        $gambar = imagecreatetruecolor($lebar, $tinggi);
        imagefilledrectangle($gambar, 0, 0, $lebar, $tinggi, imagecolorallocate($gambar, 200, 40, 40));
        ob_start();
        imagejpeg($gambar, null, 90);

        return (string) ob_get_clean();
    }

    /** @return array{phone_path: string, poll_path: string, close_path: string} */
    private function mulai(Pengguna $pengguna): array
    {
        return $this->actingAs($pengguna)->postJson(route('transaksi.vr-scanner.start'))->assertOk()->json();
    }

    private function token(array $sesi): string
    {
        return basename($sesi['phone_path']);
    }

    private function kirim(Pengguna $pengguna, string $token, string $badan)
    {
        return $this->actingAs($pengguna)->call(
            'POST',
            route('transaksi.vr-scanner.send', ['token' => $token]),
            [], [], [],
            ['CONTENT_TYPE' => 'image/jpeg', 'HTTP_ACCEPT' => 'application/json'],
            $badan,
        );
    }

    public function test_tamu_diarahkan_ke_login(): void
    {
        $this->postJson(route('transaksi.vr-scanner.start'))->assertUnauthorized();
    }

    public function test_mulai_membuat_sesi_milik_pengguna(): void
    {
        $kasir = $this->pengguna('KASIR', 'USR-K');
        $sesi = $this->mulai($kasir);

        $token = $this->token($sesi);
        $this->assertSame(64, strlen($token));
        $this->assertStringContainsString("/transaksi/vr-scanner/sessions/{$token}/frame", $sesi['poll_path']);
        $state = Cache::get("transaksi:vr-scanner:{$token}");
        $this->assertSame('USR-K', (string) $state['owner_id']);
        $this->assertSame(0, $state['seq']);
        $this->assertNull($state['frame']);
    }

    public function test_kirim_lalu_ambil_frame_dan_204_bila_tidak_ada_yang_baru(): void
    {
        $kasir = $this->pengguna('KASIR', 'USR-K');
        $sesi = $this->mulai($kasir);
        $token = $this->token($sesi);

        $this->actingAs($kasir)->get($sesi['poll_path'].'?after=0')->assertNoContent();

        $badan = $this->jpeg();
        $this->kirim($kasir, $token, $badan)->assertOk()->assertJson(['seq' => 1]);

        $this->actingAs($kasir)->getJson($sesi['poll_path'].'?after=0')
            ->assertOk()->assertJson(['seq' => 1, 'image' => base64_encode($badan)]);
        $this->actingAs($kasir)->get($sesi['poll_path'].'?after=1')->assertNoContent();

        $this->kirim($kasir, $token, $badan)->assertOk()->assertJson(['seq' => 2]);
        $this->actingAs($kasir)->getJson($sesi['poll_path'].'?after=1')->assertOk()->assertJson(['seq' => 2]);
    }

    public function test_frame_kedaluwarsa_tidak_dikirim_ke_laptop(): void
    {
        $kasir = $this->pengguna('KASIR', 'USR-K');
        $sesi = $this->mulai($kasir);
        $this->kirim($kasir, $this->token($sesi), $this->jpeg())->assertOk();

        $this->travel(config('vr.frame_ttl_detik') + 1)->seconds();

        $this->actingAs($kasir)->get($sesi['poll_path'].'?after=0')->assertNoContent();
    }

    public function test_pengguna_lain_tidak_bisa_memakai_sesi(): void
    {
        $kasir = $this->pengguna('KASIR', 'USR-K');
        $lain = $this->pengguna('PEMILIK', 'USR-P');
        $sesi = $this->mulai($kasir);
        $token = $this->token($sesi);
        $this->kirim($kasir, $token, $this->jpeg())->assertOk();

        $this->kirim($lain, $token, $this->jpeg())->assertNotFound();
        $this->actingAs($lain)->get($sesi['poll_path'].'?after=0')->assertNotFound();
        $this->actingAs($lain)->get($sesi['phone_path'])->assertNotFound();
        $this->actingAs($lain)->deleteJson($sesi['close_path'])->assertNotFound();
        $this->assertNotNull(Cache::get("transaksi:vr-scanner:{$token}"));
    }

    public function test_frame_tidak_valid_ditolak(): void
    {
        $kasir = $this->pengguna('KASIR', 'USR-K');
        $token = $this->token($this->mulai($kasir));

        $this->kirim($kasir, $token, '')->assertStatus(422);
        $this->kirim($kasir, $token, 'bukan jpeg')->assertStatus(422);
        $this->kirim($kasir, $token, $this->jpeg(320, 320))->assertStatus(422);
        $this->kirim($kasir, $token, $this->jpeg(224, 100))->assertStatus(422);
        $this->kirim($kasir, $token, "\xFF\xD8\xFF".str_repeat('x', (int) config('vr.frame_maks_kb') * 1024))->assertStatus(422);

        $this->assertSame(0, Cache::get("transaksi:vr-scanner:{$token}")['seq']);
    }

    public function test_parameter_after_harus_bilangan_bulat_tidak_negatif(): void
    {
        $kasir = $this->pengguna('KASIR', 'USR-K');
        $sesi = $this->mulai($kasir);

        $this->actingAs($kasir)->getJson($sesi['poll_path'].'?after=-1')->assertStatus(422);
        $this->actingAs($kasir)->getJson($sesi['poll_path'].'?after=abc')->assertStatus(422);
    }

    public function test_tutup_menghapus_sesi_dan_hp_mendapat_404(): void
    {
        $kasir = $this->pengguna('KASIR', 'USR-K');
        $sesi = $this->mulai($kasir);
        $token = $this->token($sesi);

        $this->actingAs($kasir)->deleteJson($sesi['close_path'])->assertOk();

        $this->assertNull(Cache::get("transaksi:vr-scanner:{$token}"));
        $this->kirim($kasir, $token, $this->jpeg())->assertNotFound();
        $this->actingAs($kasir)->get($sesi['poll_path'].'?after=0')->assertNotFound();
    }

    public function test_halaman_hp_tampil_untuk_pemilik_sesi(): void
    {
        $kasir = $this->pengguna('KASIR', 'USR-K');
        $sesi = $this->mulai($kasir);

        $this->actingAs($kasir)->get($sesi['phone_path'])->assertOk()->assertSee('Kamera Pindai Visual dari HP');
        $this->actingAs($kasir)->get('/transaksi/vr-scanner/tokentidakada')->assertNotFound();
    }

    public function test_tombol_scan_visual_tampil_untuk_pemilik_dan_kasir(): void
    {
        $this->actingAs($this->pengguna('PEMILIK', 'USR-P'))->get(route('transaksi.create'))->assertSee('data-open-vr', false)->assertSee('Pindai Visual');
        $this->actingAs($this->pengguna('KASIR', 'USR-K'))->get(route('transaksi.create'))->assertSee('data-open-vr', false)->assertSee('Pindai Visual');
    }

    private function barang(string $id, string $jenis = 'UMUM', bool $aktif = true, bool $denganHarga = true): Barang
    {
        $barang = Barang::create(['id_barang' => $id, 'nama_barang' => "Barang {$id}", 'kategori_barang' => 'Uji', 'jenis' => $jenis, 'batas_minimum' => 1]);
        if ($jenis === 'UMUM' && $denganHarga) {
            $barang->umum()->create(['harga_beli' => 1000, 'harga_jual' => 1500, 'margin' => 50, 'stok' => 7]);
        }
        $barang->vr_aktif = $aktif; // penugasan eksplisit; vr_aktif bukan $fillable
        $barang->save();

        return $barang;
    }

    public function test_kartu_barang_dibuka_kasir_dengan_bentuk_seperti_pencarian(): void
    {
        $this->barang('BRG1');
        $this->barang('BRG10');
        $kasir = $this->pengguna('KASIR', 'USR-K');

        $this->actingAs($kasir)->getJson(route('vr.barang.kartu', 'BRG1'))
            ->assertOk()
            ->assertExactJson(['id' => 'BRG1', 'name' => 'Barang BRG1', 'price' => 1500, 'stock' => 7, 'vr_aktif' => true]);
        $this->actingAs($kasir)->getJson(route('vr.barang.kartu', 'BRG10'))->assertOk()->assertJson(['id' => 'BRG10']);
    }

    public function test_kartu_melaporkan_vr_nonaktif_dan_barang_tanpa_harga(): void
    {
        $this->barang('BRG-OFF', 'UMUM', false);
        $this->barang('BRG-TANPA', 'UMUM', true, false);
        $kasir = $this->pengguna('KASIR', 'USR-K');

        $this->actingAs($kasir)->getJson(route('vr.barang.kartu', 'BRG-OFF'))->assertOk()->assertJson(['vr_aktif' => false]);
        $this->actingAs($kasir)->getJson(route('vr.barang.kartu', 'BRG-TANPA'))->assertOk()->assertJson(['price' => null, 'stock' => 0]);
    }

    public function test_kartu_ditolak_untuk_drs_barang_tidak_ada_dan_tamu(): void
    {
        $this->barang('DRS-1', 'DRS');
        $kasir = $this->pengguna('KASIR', 'USR-K');

        $this->getJson(route('vr.barang.kartu', 'DRS-1'))->assertUnauthorized(); // tamu, sebelum actingAs
        $this->actingAs($kasir)->getJson(route('vr.barang.kartu', 'DRS-1'))->assertNotFound();
        $this->actingAs($kasir)->getJson(route('vr.barang.kartu', 'TIDAKADA'))->assertNotFound();
    }
}
