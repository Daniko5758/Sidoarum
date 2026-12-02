<?php

namespace App\Services;

use App\Models\Barang;
use App\Models\Pengguna;
use App\Models\VrFoto;
use App\Models\VrSesi;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Dataset foto training VR (spec VR bagian 6, 8, 14.3).
 * Semua file lewat Storage::disk('local') (storage/app/private), tidak pernah di public/.
 */
class VrService
{
    public const DISK = 'local';
    public const SPLIT = ['LATIH', 'VALIDASI', 'UJI'];
    /** Syarat minimal kelas BUKAN_PRODUK (spec 8.4). */
    public const BUKAN_PRODUK_MIN_FOTO = 48;

    public const LABEL_STATUS = [
        'TIDAK_AKTIF' => 'Belum aktif',
        'DATA_KURANG' => 'Foto kurang',
        'SIAP_DILATIH' => 'Siap dilatih',
        'ADA_DI_MODEL' => 'Sudah dikenali',
    ];

    public const LABEL_SPLIT = [
        'LATIH' => 'Latihan',
        'VALIDASI' => 'Pengecekan',
        'UJI' => 'Uji akhir',
    ];

    public static function labelStatus(string $status): string
    {
        return self::LABEL_STATUS[$status] ?? str_replace('_', ' ', $status);
    }

    public static function labelSplit(?string $split): string
    {
        return $split !== null ? (self::LABEL_SPLIT[$split] ?? $split) : '';
    }

    public function kelasBukanProduk(): string
    {
        return (string) config('vr.kelas_bukan_produk');
    }

    /** Barang yang boleh difoto: UMUM dan vr_aktif. */
    public function barangAktif(): Collection
    {
        return Barang::where('jenis', 'UMUM')->where('vr_aktif', true)->orderBy('nama_barang')->get();
    }

    /** Kelas sah: BUKAN_PRODUK atau barang UMUM dengan vr_aktif = true. */
    public function kelasValid(string $kelas): bool
    {
        if ($kelas === $this->kelasBukanProduk()) {
            return true;
        }

        return Barang::where('id_barang', $kelas)->where('jenis', 'UMUM')->where('vr_aktif', true)->exists();
    }

    public function buatSesi(Pengguna $pengguna, string $kelas, ?string $catatan = null, ?string $split = null): VrSesi
    {
        if (! $this->kelasValid($kelas)) {
            throw ValidationException::withMessages(['kelas' => 'Barang tidak ada, bukan barang umum, atau Pindai Visual belum diaktifkan untuk barang ini.']);
        }
        $this->periksaAsing($kelas, $catatan ?: null, $split ?: null);

        return VrSesi::create([
            'kelas' => $kelas,
            'sumber' => 'HP',
            'id_pengguna' => $pengguna->id_pengguna,
            'split' => $split ?: null,
            'split_terkunci' => false,
            'catatan' => $catatan ?: null,
        ]);
    }

    /** Simpan satu foto 320x320 ke sesi milik pengguna. Validasi ukuran dilakukan di sini (bukan hanya di controller). */
    public function simpanFoto(Pengguna $pengguna, VrSesi $sesi, UploadedFile $file): VrFoto
    {
        if ($sesi->id_pengguna !== $pengguna->id_pengguna) {
            throw ValidationException::withMessages(['id_sesi' => 'Sesi ini bukan milik Anda.']);
        }
        if (! $this->kelasValid($sesi->kelas)) {
            throw ValidationException::withMessages(['id_sesi' => 'Barang ini belum aktif di Pindai Visual.']);
        }
        if ($sesi->split_terkunci) { // data uji tetap: sesi UJI terkunci tidak boleh bertambah foto (spec 8.3)
            throw ValidationException::withMessages(['id_sesi' => 'Sesi ini terkunci karena dipakai untuk uji akhir, jadi tidak bisa diubah. Buat sesi baru.']);
        }

        $ukuran = (int) config('vr.foto_ukuran');
        $isi = (string) file_get_contents($file->getRealPath());
        if (strlen($isi) > (int) config('vr.foto_maks_kb') * 1024) {
            throw ValidationException::withMessages(['file' => 'Foto tidak valid. Ambil ulang lewat tombol Ambil foto.']);
        }
        $info = @getimagesizefromstring($isi);
        if ($info === false || ($info[2] ?? null) !== IMAGETYPE_JPEG) {
            throw ValidationException::withMessages(['file' => 'Foto tidak valid. Ambil ulang lewat tombol Ambil foto.']);
        }
        if ($info[0] !== $ukuran || $info[1] !== $ukuran) {
            throw ValidationException::withMessages(['file' => 'Foto tidak valid. Ambil ulang lewat tombol Ambil foto.']);
        }

        return $this->simpanBerkas($sesi, $isi, $info[0], $info[1]);
    }

    /**
     * Tulis berkas dan baris vr_foto. Dipakai juga oleh command impor.
     * Bila baris gagal disimpan, berkas dihapus lagi.
     */
    public function simpanBerkas(VrSesi $sesi, string $isiJpeg, int $lebar, int $tinggi): VrFoto
    {
        $path = "vr/dataset/{$sesi->kelas}/{$sesi->id}/".Str::uuid().'.jpg';
        if (! Storage::disk(self::DISK)->put($path, $isiJpeg)) {
            throw ValidationException::withMessages(['file' => 'Foto gagal disimpan. Periksa ruang penyimpanan laptop.']);
        }

        try {
            return VrFoto::create([
                'id_sesi' => $sesi->id,
                'kelas' => $sesi->kelas,
                'path' => $path,
                'lebar' => $lebar,
                'tinggi' => $tinggi,
                'ukuran_byte' => strlen($isiJpeg),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Storage::disk(self::DISK)->delete($path);
            throw $e;
        }
    }

    public function hapusFoto(VrFoto $foto): void
    {
        // Foto di sesi UJI terkunci tidak boleh hilang: pipeline Python menolak retrain bila data uji terkunci berkurang.
        if (VrSesi::where('id', $foto->id_sesi)->where('split_terkunci', true)->exists()) {
            throw ValidationException::withMessages(['foto' => 'Foto ini ada di sesi uji akhir yang terkunci dan tidak dapat dihapus.']);
        }
        $path = $foto->path;
        $foto->delete();
        Storage::disk(self::DISK)->delete($path);
    }

    /**
     * Hapus semua data VR sebuah barang di dalam transaksi pemanggil; kembalikan daftar path
     * supaya file dihapus SESUDAH commit (hapusBerkas).
     */
    public function hapusDataBarang(string $idBarang): array
    {
        $paths = VrFoto::where('kelas', $idBarang)->pluck('path')->all();
        VrSesi::where('kelas', $idBarang)->delete(); // vr_foto ikut terhapus (cascade)
        VrFoto::where('kelas', $idBarang)->delete(); // jaga-jaga bila cascade tidak berlaku

        return $paths;
    }

    public function hapusBerkas(array $paths): void
    {
        if ($paths !== []) {
            Storage::disk(self::DISK)->delete($paths);
        }
    }

    public function ubahSesi(VrSesi $sesi, array $data): VrSesi
    {
        if ($sesi->split_terkunci) {
            throw ValidationException::withMessages(['split' => 'Sesi ini terkunci karena dipakai untuk uji akhir, jadi tidak bisa diubah.']);
        }
        $splitBaru = array_key_exists('split', $data) ? ($data['split'] ?: null) : $sesi->split;
        $catatanBaru = array_key_exists('catatan', $data) ? ($data['catatan'] ?: null) : $sesi->catatan;
        if (array_key_exists('split', $data)) {
            // A12: foto impor Spike A hanya boleh LATIH (fotonya mirip foto latih, tidak sah untuk validasi/uji).
            // "Otomatis" (kosong) juga ditolak: aturan bawaan manifest bisa menjadikannya VALIDASI/UJI.
            if ($splitBaru !== 'LATIH' && str_starts_with((string) $sesi->catatan, 'impor spike')) {
                throw ValidationException::withMessages(['split' => 'Sesi ini hanya boleh dipakai untuk latihan.']);
            }
            // Spec 8.3 dan 11: foto umpan balik selalu LATIH, tidak pernah VALIDASI atau UJI.
            if ($splitBaru !== 'LATIH' && $sesi->sumber === 'feedback') {
                throw ValidationException::withMessages(['split' => 'Sesi ini hanya boleh dipakai untuk latihan.']);
            }
        }
        $this->periksaAsing($sesi->kelas, $catatanBaru, $splitBaru, $sesi->id);
        if (array_key_exists('split', $data)) {
            $sesi->split = $splitBaru;
        }
        if (array_key_exists('catatan', $data)) {
            $sesi->catatan = $catatanBaru;
        }
        $sesi->save();

        return $sesi;
    }

    /**
     * Aturan produk asing (spec 8.5) untuk sesi yang catatannya diawali "asing:": harus berkelas BUKAN_PRODUK, punya nama
     * jenis, dan satu jenis hanya boleh berada di satu split (pipeline Python menolak retrain bila dilanggar).
     * $kecualiId = sesi yang sedang diubah (tidak dibandingkan dengan dirinya sendiri).
     */
    private function periksaAsing(string $kelas, ?string $catatan, ?string $split, ?int $kecualiId = null): void
    {
        if (! str_starts_with((string) $catatan, 'asing:')) {
            return;
        }
        if ($kelas !== $this->kelasBukanProduk()) {
            throw ValidationException::withMessages(['catatan' => 'Catatan "asing:" hanya untuk Bukan barang toko.']);
        }
        $jenis = trim(substr((string) $catatan, strlen('asing:')));
        if ($jenis === '') {
            throw ValidationException::withMessages(['catatan' => 'Nama benda wajib diisi setelah "asing:".']);
        }
        if ($split === null) {
            return;
        }
        $bentrok = VrSesi::where('kelas', $kelas)->where('catatan', 'like', 'asing:%')
            ->when($kecualiId !== null, fn ($q) => $q->where('id', '!=', $kecualiId))
            ->whereNotNull('split')->where('split', '!=', $split)->get()
            ->first(fn (VrSesi $s): bool => $this->adalahAsing($s) && $this->namaJenisAsing($s) === $jenis);
        if ($bentrok) {
            throw ValidationException::withMessages(['split' => "Benda \"{$jenis}\" sudah dipakai untuk tujuan lain (sesi #{$bentrok->id}). Pakai benda lain."]);
        }
    }

    /** Status data (spec 6.3). `ADA_DI_MODEL` baru bisa terjadi setelah ada model aktif (Fase 3 dst.). */
    public function status(bool $vrAktif, int $foto, int $sesi, bool $adaDiModel = false): string
    {
        if (! $vrAktif) {
            return 'TIDAK_AKTIF';
        }
        if ($foto < (int) config('vr.foto_min_per_sku') || $sesi < (int) config('vr.sesi_min_per_sku')) {
            return 'DATA_KURANG';
        }

        return $adaDiModel ? 'ADA_DI_MODEL' : 'SIAP_DILATIH';
    }

    public function statusBukanProduk(int $foto): string
    {
        return $foto >= self::BUKAN_PRODUK_MIN_FOTO ? 'SIAP_DILATIH' : 'DATA_KURANG';
    }

    /** Jumlah foto dan sesi (yang punya foto) per kelas: [kelas => ['foto' => n, 'sesi' => n]]. */
    public function hitung(): array
    {
        $hasil = [];
        $rows = DB::table('vr_foto')
            ->select('kelas', DB::raw('count(*) as foto'), DB::raw('count(distinct id_sesi) as sesi'))
            ->groupBy('kelas')->get();
        foreach ($rows as $row) {
            $hasil[$row->kelas] = ['foto' => (int) $row->foto, 'sesi' => (int) $row->sesi];
        }

        return $hasil;
    }

    /** Daftar langkah pemandu pengambilan foto (config `vr.langkah`). */
    public function langkah(): array
    {
        return array_values((array) config('vr.langkah'));
    }

    /**
     * Progres pemandu untuk satu barang, dibaca dari sesi yang sudah ada (tanpa kolom baru).
     * Sesi langkah ke-n dikenali dari catatannya ("Pemandu langkah n: ...") dan splitnya harus sama dengan split langkah;
     * sesi lain (hasil impor Spike, Mode lanjutan, umpan balik, sesi tambahan) tidak pernah dianggap langkah, jadi tidak
     * ikut terpakai atau menghalangi pemandu. Langkah selesai bila sesinya punya foto sebanyak target, atau sesi itu
     * terkunci (tidak bisa diubah lagi).
     *
     * @return array{langkah: array<int, array<string, mixed>>, aktif: ?int}
     */
    public function progresPemandu(string $kelas): array
    {
        $sesiPemandu = VrSesi::where('kelas', $kelas)->where('sumber', 'HP')->where('catatan', 'like', 'Pemandu langkah %')
            ->withCount('foto')->orderBy('id')->get();
        $hasil = [];
        $aktif = null;
        foreach ($this->langkah() as $i => $l) {
            $sesi = $sesiPemandu->first(fn (VrSesi $s): bool => str_starts_with((string) $s->catatan, 'Pemandu langkah '.($i + 1).':') && $s->split === $l['split']);
            $foto = (int) ($sesi?->foto_count ?? 0);
            $selesai = $sesi !== null && ($sesi->split_terkunci || $foto >= $l['foto']);
            $hasil[] = [
                'nomor' => $i + 1,
                'split' => $l['split'],
                'judul' => $l['judul'],
                'kondisi' => $l['kondisi'],
                'target' => (int) $l['foto'],
                'foto' => $foto,
                'selesai' => $selesai,
                'sesi_id' => $sesi?->id,
            ];
            if (! $selesai && $aktif === null) {
                $aktif = $i;
            }
        }

        return ['langkah' => $hasil, 'aktif' => $aktif];
    }

    public const JALUR_HASIL_CEK = 'vr/cek/hasil.json';

    /** Hasil pemeriksaan data terakhir (ditulis VrCekDataService), atau null bila belum pernah diperiksa. */
    public function hasilCek(): ?array
    {
        $disk = Storage::disk(self::DISK);
        if (! $disk->exists(self::JALUR_HASIL_CEK)) {
            return null;
        }
        $data = json_decode((string) $disk->get(self::JALUR_HASIL_CEK), true);

        return is_array($data) ? $data : null;
    }

    /**
     * Sesi tambahan dari pemeriksaan data terakhir, per kelas, beserta progresnya. Sesi tambahan dikenali dari catatan
     * `Tambahan <versi pemeriksaan> <id>: ...` (tanpa kolom baru), jadi pemeriksaan baru tidak tercampur dengan yang lama.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function tindakanPerKelas(): array
    {
        $hasil = $this->hasilCek();
        if ($hasil === null || empty($hasil['tindakan'])) {
            return [];
        }
        $versi = (string) ($hasil['versi'] ?? '');
        $sesi = VrSesi::where('catatan', 'like', "Tambahan {$versi} %")->withCount('foto')->get();
        $keluar = [];
        foreach ($hasil['tindakan'] as $t) {
            $s = $sesi->first(fn (VrSesi $x): bool => str_starts_with((string) $x->catatan, "Tambahan {$versi} {$t['id']}:"));
            $foto = (int) ($s?->foto_count ?? 0);
            $keluar[$t['kelas']][] = $t + [
                'versi' => $versi, 'sesi_id' => $s?->id, 'foto_ada' => $foto,
                'selesai' => $s !== null && ($s->split_terkunci || $foto >= (int) $t['foto']),
            ];
        }

        return $keluar;
    }

    /**
     * Barang yang muncul di pilihan pemandu: barang umum yang VR-nya belum aktif, datanya masih kurang (status DATA_KURANG),
     * sedang dikerjakan lewat pemandu, atau punya sesi tambahan dari pemeriksaan data. Barang lain tidak ditawarkan;
     * menambah data untuknya lewat mode lanjutan.
     *
     * @return array<int, array{id: string, nama: string, aktif: bool, tetap: bool, selesai: int, total: int, tambahan: int}>
     */
    public function daftarPemandu(): array
    {
        $hitung = $this->hitung();
        $total = count($this->langkah());
        // Barang yang sedang dikerjakan lewat pemandu tetap ditawarkan sampai langkahnya selesai, walau jumlah foto dan sesinya
        // sudah melewati syarat minimum sistem di tengah jalan.
        $dalamPemandu = VrSesi::where('catatan', 'like', 'Pemandu langkah%')->pluck('kelas')->unique()->flip();
        $tambahan = $this->tindakanPerKelas();
        $daftar = [];
        foreach (Barang::where('jenis', 'UMUM')->orderBy('nama_barang')->get() as $barang) {
            $h = $hitung[$barang->id_barang] ?? ['foto' => 0, 'sesi' => 0];
            $selesai = $barang->vr_aktif ? count(array_filter($this->progresPemandu($barang->id_barang)['langkah'], fn (array $l): bool => $l['selesai'])) : 0;
            $cukup = $barang->vr_aktif && $this->status(true, $h['foto'], $h['sesi']) !== 'DATA_KURANG';
            $masihDipandu = isset($dalamPemandu[$barang->id_barang]) && $selesai < $total;
            $belumTambahan = $barang->vr_aktif ? count(array_filter($tambahan[$barang->id_barang] ?? [], fn (array $t): bool => ! $t['selesai'])) : 0;
            if ($cukup && ! $masihDipandu && $belumTambahan === 0) {
                continue;
            }
            $daftar[] = [
                'id' => $barang->id_barang, 'nama' => $barang->nama_barang, 'aktif' => (bool) $barang->vr_aktif,
                'tetap' => ! $cukup || $masihDipandu, 'selesai' => $selesai, 'total' => $total, 'tambahan' => $belumTambahan,
            ];
        }

        return $daftar;
    }

    /**
     * Barang lain (bukan $kelas) yang masih punya sesi tambahan belum selesai, urut seperti hasil pemeriksaan.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $semua  hasil tindakanPerKelas()
     * @return array<int, array{kelas: string, nama: string, sesi: int}>
     */
    private function barangLain(string $kelas, array $semua): array
    {
        $lain = [];
        foreach ($semua as $k => $daftar) {
            $n = count(array_filter($daftar, fn (array $t): bool => ! $t['selesai']));
            if ($k !== $kelas && $n > 0 && $this->kelasValid((string) $k)) {
                $lain[] = ['kelas' => (string) $k, 'nama' => Barang::where('id_barang', $k)->value('nama_barang') ?? (string) $k, 'sesi' => $n];
            }
        }

        return $lain;
    }

    /**
     * Hapus sesi tambahan KOSONG dari pemeriksaan data yang sudah lewat. Sesi dibuat saat langkah dibuka; bila pemilik
     * berhenti sebelum memotret dan pemeriksaan diulang, sesi itu tidak dipakai lagi dan hanya mengotori daftar sesi.
     */
    public function bersihkanSesiTambahanKosong(string $versiBerlaku): int
    {
        return VrSesi::where('catatan', 'like', 'Tambahan cek-%')
            ->where('catatan', 'not like', "Tambahan {$versiBerlaku} %")
            ->where('split_terkunci', false)->whereDoesntHave('foto')->delete();
    }

    /** Sesi untuk satu langkah: pakai yang sudah ada (harus milik pengguna) atau buat baru dengan split yang ditentukan sistem. */
    private function sesiUntukLangkah(Pengguna $pengguna, string $kelas, ?int $sesiId, string $catatan, string $split): VrSesi
    {
        if ($sesiId !== null) {
            $sesi = VrSesi::findOrFail($sesiId);
            if ($sesi->id_pengguna !== $pengguna->id_pengguna) {
                throw ValidationException::withMessages(['kelas' => 'Sesi langkah ini dibuat pengguna lain. Lanjutkan dengan akun yang sama atau pakai mode lanjutan.']);
            }

            return $sesi;
        }

        return $this->buatSesi($pengguna, $kelas, $catatan, $split);
    }

    /**
     * Mulai atau lanjutkan langkah pemandu yang aktif untuk satu barang. Urutan: (1) 6 langkah tetap bila barang baru atau
     * datanya masih kurang; (2) sesi tambahan hasil pemeriksaan data; (3) selesai. Sesi langkah dipakai ulang bila sudah ada,
     * atau dibuat baru dengan split langkahnya. Hanya untuk barang; kelas BUKAN_PRODUK memakai mode lanjutan.
     */
    public function jalankanPemandu(Pengguna $pengguna, string $kelas): array
    {
        // Dua perangkat yang membuka langkah yang sama bersamaan tidak boleh membuat dua sesi: permintaan kedua menunggu
        // baris barang terkunci, lalu membaca sesi yang baru dibuat permintaan pertama.
        return DB::transaction(function () use ($pengguna, $kelas): array {
            Barang::where('id_barang', $kelas)->lockForUpdate()->first();

            return $this->jalankanPemanduTerkunci($pengguna, $kelas);
        });
    }

    private function jalankanPemanduTerkunci(Pengguna $pengguna, string $kelas): array
    {
        if ($kelas === $this->kelasBukanProduk()) {
            throw ValidationException::withMessages(['kelas' => 'Pemandu hanya untuk barang. Untuk foto bukan barang toko, pakai Mode lanjutan.']);
        }
        if (! $this->kelasValid($kelas)) {
            throw ValidationException::withMessages(['kelas' => 'Barang tidak ada, bukan barang umum, atau Pindai Visual belum diaktifkan untuk barang ini.']);
        }

        $progres = $this->progresPemandu($kelas);
        $ringkasan = $this->ringkasanKelas($kelas);
        $nama = Barang::where('id_barang', $kelas)->value('nama_barang');
        $tetap = $progres['aktif'] !== null
            && (($ringkasan['status'] ?? 'DATA_KURANG') === 'DATA_KURANG' || VrSesi::where('kelas', $kelas)->where('catatan', 'like', 'Pemandu langkah%')->exists());
        $semua = $this->tindakanPerKelas();
        $lain = $this->barangLain($kelas, $semua);

        if ($tetap) {
            $kekurangan = collect($progres['langkah'])->reject(fn (array $l): bool => $l['selesai'])
                ->map(fn (array $l): array => ['nomor' => $l['nomor'], 'split' => $l['split'], 'judul' => $l['judul'], 'kurang' => $l['target'] - $l['foto']])
                ->values()->all();
            $langkah = $progres['langkah'][$progres['aktif']];
            $sesi = $this->sesiUntukLangkah($pengguna, $kelas, $langkah['sesi_id'], "Pemandu langkah {$langkah['nomor']}: {$langkah['judul']}", $langkah['split']);
            if ($langkah['sesi_id'] === null) {
                $progres['langkah'][$progres['aktif']]['foto'] = 0;
            }
            $total = count($progres['langkah']);
            $next = $progres['langkah'][$progres['aktif'] + 1] ?? null;

            return [
                'kelas' => $kelas, 'nama' => $nama, 'jenis' => 'tetap', 'total_langkah' => $total,
                'progres' => array_map(fn (array $l): array => ['nomor' => $l['nomor'], 'split' => $l['split'], 'judul' => $l['judul'], 'target' => $l['target'], 'foto' => $l['foto'], 'selesai' => $l['selesai']], $progres['langkah']),
                'kekurangan' => $kekurangan, 'selesai' => false,
                'langkah' => ['nomor' => $langkah['nomor'], 'total' => $total, 'jenis' => 'tetap', 'split' => $langkah['split'], 'judul' => $langkah['judul'], 'target' => $langkah['target'], 'kondisi' => $langkah['kondisi'],
                    'berikutnya' => $next === null ? null : ['split' => $next['split'], 'judul' => $next['judul'], 'target' => $next['target']]],
                'sesi' => ['id' => $sesi->id, 'jumlah_foto' => $langkah['foto'], 'foto' => $sesi->foto()->orderBy('id')->get(['id'])->map(fn (VrFoto $f): array => ['id' => $f->id])->all()],
                'ringkasan' => $ringkasan, 'pemeriksaan' => null, 'tindakan_lain' => $lain,
            ];
        }

        $milik = $semua[$kelas] ?? [];
        $belum = array_values(array_filter($milik, fn (array $t): bool => ! $t['selesai']));
        $progresTambahan = array_map(fn (array $t, int $i): array => ['nomor' => $i + 1, 'split' => $t['split'], 'judul' => $t['judul'], 'target' => (int) $t['foto'], 'foto' => $t['foto_ada'], 'selesai' => $t['selesai']], $milik, array_keys($milik));
        $kekuranganTambahan = array_map(fn (array $t): array => ['nomor' => 0, 'split' => $t['split'], 'judul' => $t['judul'], 'kurang' => max(0, (int) $t['foto'] - $t['foto_ada'])], $belum);

        if ($belum !== []) {
            $t = $belum[0];
            $nomor = count($milik) - count($belum) + 1;
            $next = $belum[1] ?? null;
            $sesi = $this->sesiUntukLangkah($pengguna, $kelas, $t['sesi_id'], "Tambahan {$t['versi']} {$t['id']}: {$t['judul']}", $t['split']);

            return [
                'kelas' => $kelas, 'nama' => $nama, 'jenis' => 'tambahan', 'total_langkah' => count($milik),
                'progres' => $progresTambahan, 'kekurangan' => $kekuranganTambahan, 'selesai' => false,
                'langkah' => ['nomor' => $nomor, 'total' => count($milik), 'jenis' => 'tambahan', 'split' => $t['split'], 'judul' => $t['judul'], 'target' => (int) $t['foto'], 'kondisi' => $t['kondisi'],
                    'berikutnya' => $next === null ? null : ['split' => $next['split'], 'judul' => $next['judul'], 'target' => (int) $next['foto']]],
                'sesi' => ['id' => $sesi->id, 'jumlah_foto' => $t['sesi_id'] === null ? 0 : $t['foto_ada'], 'foto' => $sesi->foto()->orderBy('id')->get(['id'])->map(fn (VrFoto $f): array => ['id' => $f->id])->all()],
                'ringkasan' => $ringkasan, 'pemeriksaan' => null, 'tindakan_lain' => $lain,
            ];
        }

        $ok = $ringkasan !== null && $ringkasan['status'] !== 'DATA_KURANG';

        return [
            'kelas' => $kelas, 'nama' => $nama, 'jenis' => 'selesai', 'total_langkah' => count($progres['langkah']),
            'progres' => array_map(fn (array $l): array => ['nomor' => $l['nomor'], 'split' => $l['split'], 'judul' => $l['judul'], 'target' => $l['target'], 'foto' => $l['foto'], 'selesai' => $l['selesai']], $progres['langkah']),
            'kekurangan' => [], 'selesai' => true, 'langkah' => null, 'sesi' => null, 'ringkasan' => $ringkasan,
            'tindakan_lain' => $lain,
            'pemeriksaan' => [
                'ok' => $ok,
                'pesan' => $ok
                    ? 'Semua langkah selesai dan jumlah foto serta sesi memenuhi syarat sistem.'
                    : 'Semua langkah selesai, tetapi jumlah foto atau sesi belum memenuhi syarat sistem ('.config('vr.foto_min_per_sku').' foto, '.config('vr.sesi_min_per_sku').' sesi).',
            ],
        ];
    }

    /**
     * Tulis vr/export/{versi}/manifest.csv untuk pipeline Python (spec 9.1, 8.3, 8.5).
     * Kolom: path (relatif ke storage/app/private), kelas, sesi, split, asing, jenis, sumber.
     *
     * Split: nilai `split` sesi dipakai bila ada. Sesi dengan `split` kosong (bukan asing) ditentukan per kelas
     * menurut created_at: sesi terakhir = UJI (lalu dikunci), sebelumnya = VALIDASI, sisanya LATIH; kurang dari
     * 3 sesi berfoto = semua LATIH; kelas yang sudah punya UJI/VALIDASI tidak mendapat yang kedua.
     * Sesi asing (`catatan` diawali "asing:") wajib punya `split` eksplisit.
     * Kelas barang hanya ikut bila datanya cukup (6.3), kecuali $abaikanKecukupan (hanya untuk uji asap).
     * Sesi yang menjadi UJI dikunci kecuali $kunciUji = false (hanya untuk uji teknis agar data asli tidak berubah).
     *
     * @return array{path: string, jumlah: array<string, array<string, int>>, kelas: array<int, string>}
     */
    public function tulisManifest(string $versi, bool $abaikanKecukupan = false, bool $kunciUji = true): array
    {
        if (! preg_match('/^[A-Za-z0-9._-]{1,30}$/', $versi)) {
            throw ValidationException::withMessages(['versi' => 'Kode versi tidak valid.']);
        }

        $hitung = $this->hitung();
        $kelasIkut = [];
        foreach ($this->barangAktif() as $barang) {
            $h = $hitung[$barang->id_barang] ?? ['foto' => 0, 'sesi' => 0];
            if ($abaikanKecukupan ? $h['foto'] > 0 : $this->status(true, $h['foto'], $h['sesi']) !== 'DATA_KURANG') {
                $kelasIkut[] = $barang->id_barang;
            }
        }
        if ($kelasIkut === []) {
            throw ValidationException::withMessages(['kelas' => 'Tidak ada barang PV aktif dengan data cukup (foto dan sesi di bawah target).']);
        }
        $kelasIkut[] = $this->kelasBukanProduk();

        $sesiList = VrSesi::whereIn('kelas', $kelasIkut)->whereHas('foto')->orderBy('created_at')->orderBy('id')->get();
        $splitSesi = [];
        $belumSplit = [];
        foreach ($sesiList->groupBy('kelas') as $kelas => $sesiKelas) {
            // Sesi umpan balik selalu LATIH (8.3) dan tidak ikut menghitung "3 sesi" maupun menjadi calon UJI/VALIDASI.
            $biasa = $sesiKelas->filter(fn (VrSesi $s): bool => ! $this->adalahAsing($s) && $s->sumber !== 'feedback');
            $punyaUji = $biasa->contains(fn (VrSesi $s): bool => $s->split === 'UJI');
            $punyaVal = $biasa->contains(fn (VrSesi $s): bool => $s->split === 'VALIDASI');
            $kandidat = $biasa->filter(fn (VrSesi $s): bool => $s->split === null)->values();
            if ($biasa->count() >= 3) {
                $sisa = $kandidat->all();
                if (! $punyaUji && $sisa !== []) {
                    $uji = array_pop($sisa);
                    $splitSesi[$uji->id] = 'UJI';
                }
                if (! $punyaVal && $sisa !== []) {
                    $val = array_pop($sisa);
                    $splitSesi[$val->id] = 'VALIDASI';
                }
            }
            foreach ($kandidat as $s) {
                $splitSesi[$s->id] ??= 'LATIH';
            }
        }
        foreach ($sesiList as $s) {
            if ($this->adalahAsing($s) && ! in_array($s->split, self::SPLIT, true)) {
                $belumSplit[] = "#{$s->id} ({$s->catatan})";
            }
        }
        if ($belumSplit !== []) {
            throw ValidationException::withMessages(['split' => 'Data foto benda lain belum lengkap (tujuan foto belum dipilih). Periksa sesi '.implode(', ', $belumSplit).' di Mode lanjutan.']);
        }

        // Satu jenis produk asing hanya boleh di satu split dan sesi asing harus berkelas BUKAN_PRODUK dengan nama jenis (8.5).
        // Pipeline Python menolak data yang melanggar; periksa di sini supaya retrain gagal dengan pesan jelas sebelum berjalan.
        $jenisSplit = [];
        $asingSalah = [];
        foreach ($sesiList as $s) {
            if (! $this->adalahAsing($s)) {
                continue;
            }
            if ($s->kelas !== $this->kelasBukanProduk()) {
                $asingSalah[] = "#{$s->id} (harus dipilih sebagai Bukan barang toko)";
            }
            if ($this->namaJenisAsing($s) === '') {
                $asingSalah[] = "#{$s->id} (nama benda belum diisi)";
            }
            $jenisSplit[$this->namaJenisAsing($s)][$s->split] = true;
        }
        if ($asingSalah !== []) {
            throw ValidationException::withMessages(['catatan' => 'Data foto benda lain belum lengkap. Periksa sesi '.implode(', ', $asingSalah).' di Mode lanjutan.']);
        }
        foreach ($jenisSplit as $jenis => $splits) {
            if (count($splits) > 1) {
                throw ValidationException::withMessages(['split' => "Benda \"{$jenis}\" dipakai di lebih dari satu tujuan foto. Satu benda hanya boleh untuk satu tujuan foto."]);
            }
        }

        $barisCsv = [['path', 'kelas', 'sesi', 'split', 'asing', 'jenis', 'sumber']];
        $jumlah = [];
        $sesiUji = [];
        foreach ($sesiList as $s) {
            $asing = $this->adalahAsing($s);
            $feedback = $s->sumber === 'feedback';
            $split = $feedback ? 'LATIH' : ($s->split ?? $splitSesi[$s->id]);
            if ($split === 'UJI') {
                $sesiUji[] = $s->id;
            }
            foreach ($s->foto()->orderBy('id')->get() as $foto) {
                $barisCsv[] = [$foto->path, $s->kelas, $s->id, $split, $asing ? 1 : 0, $asing ? $this->namaJenisAsing($s) : '', $feedback ? 'feedback' : 'dataset'];
                $jumlah[$s->kelas][$split] = ($jumlah[$s->kelas][$split] ?? 0) + 1;
            }
        }

        $isi = '';
        foreach ($barisCsv as $baris) {
            $isi .= implode(',', array_map(fn ($v): string => '"'.str_replace('"', '""', (string) $v).'"', $baris))."\n";
        }
        $path = "vr/export/{$versi}/manifest.csv";
        if (! Storage::disk(self::DISK)->put($path, $isi)) {
            throw ValidationException::withMessages(['versi' => 'Data foto gagal disiapkan. Periksa ruang penyimpanan laptop.']);
        }
        // Sesi yang menjadi UJI (bawaan maupun dipilih pemilik, termasuk produk asing) dikunci supaya data uji tetap sama
        // antar retrain (8.3, 8.5). Pipeline Python juga mengunci sesi UJI yang pernah diekspor.
        if ($kunciUji && $sesiUji !== []) {
            VrSesi::whereIn('id', $sesiUji)->update(['split' => 'UJI', 'split_terkunci' => true]);
        }

        return ['path' => $path, 'jumlah' => $jumlah, 'kelas' => $kelasIkut];
    }

    private function adalahAsing(VrSesi $sesi): bool
    {
        return str_starts_with((string) $sesi->catatan, 'asing:');
    }

    private function namaJenisAsing(VrSesi $sesi): string
    {
        return trim(substr((string) $sesi->catatan, strlen('asing:')));
    }

    /** Baris ringkasan satu kelas (dipakai respons unggah/hapus supaya tabel ringkasan ikut diperbarui). */
    public function ringkasanKelas(string $kelas): ?array
    {
        foreach ($this->ringkasan() as $baris) {
            if ($baris['kelas'] === $kelas) {
                return $baris;
            }
        }

        return null;
    }

    /** Ringkasan per barang aktif + BUKAN_PRODUK (halaman foto training). */
    public function ringkasan(): array
    {
        $hitung = $this->hitung();
        $baris = [];
        foreach ($this->barangAktif() as $barang) {
            $h = $hitung[$barang->id_barang] ?? ['foto' => 0, 'sesi' => 0];
            $baris[] = [
                'kelas' => $barang->id_barang,
                'nama' => $barang->nama_barang,
                'foto' => $h['foto'],
                'sesi' => $h['sesi'],
                'status' => $this->status(true, $h['foto'], $h['sesi']),
            ];
        }
        $b = $hitung[$this->kelasBukanProduk()] ?? ['foto' => 0, 'sesi' => 0];
        $baris[] = [
            'kelas' => $this->kelasBukanProduk(),
            'nama' => 'Bukan barang toko',
            'foto' => $b['foto'],
            'sesi' => $b['sesi'],
            'status' => $this->statusBukanProduk($b['foto']),
        ];

        return $baris;
    }
}
