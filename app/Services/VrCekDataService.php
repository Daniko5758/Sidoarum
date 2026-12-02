<?php

namespace App\Services;

use App\Models\Barang;
use App\Models\Pengguna;
use App\Models\VrModel;
use App\Support\VrProsesPeluncur;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;

/**
 * Pemeriksaan data sebelum latih ulang (Tahap B pemandu foto training).
 * Menjalankan pipeline asli dengan `--cek` pada manifest sementara: kunci sesi UJI tidak disimpan (database maupun
 * ml/data/uji_terkunci.json) dan tidak ada model yang dibuat. Hasilnya (akurasi per barang, kalibrasi, kebocoran)
 * dipetakan menjadi daftar sesi tambahan per barang. Pola prosesnya sama dengan VrModelService (proses terlepas,
 * progress.json, heartbeat), tetapi status disimpan di berkas, bukan di tabel vr_model (tanpa migrasi).
 */
class VrCekDataService
{
    public const BERJALAN = 'BERJALAN';
    public const SELESAI = 'SELESAI';
    public const GAGAL = 'GAGAL';
    public const MENIT_TERPUTUS = 5;
    public const JALUR_STATUS = 'vr/cek/status.json';

    /** Jeda antar pembacaan progress.json saat proses berjalan (mikrodetik). */
    public int $jedaMikrodetik = 1_000_000;

    public function __construct(private readonly VrService $vr, private readonly VrProsesPeluncur $peluncur)
    {
    }

    private function disk()
    {
        return Storage::disk(VrService::DISK);
    }

    public function pythonSiap(): bool
    {
        $python = (string) config('vr.python');

        return $python !== '' && is_file($python);
    }

    // ---------------------------------------------------------------- mulai

    /** Tulis manifest sementara (tanpa mengunci UJI), catat status BERJALAN, lalu luncurkan proses terlepas. */
    public function mulai(Pengguna $pengguna, ?string $fokus = null): array
    {
        $this->tandaiTerputus();
        if (! $this->pythonSiap()) {
            throw new HttpException(422, 'Program pelatihan belum terpasang di komputer ini.');
        }
        if (VrModel::where('status', VrModelService::BERJALAN)->exists()) {
            throw new HttpException(409, 'Latih ulang sedang berjalan. Tunggu sampai selesai.');
        }
        if ($this->sedangBerjalan()) {
            throw new HttpException(409, 'Pemeriksaan data sedang berjalan.');
        }
        if ($fokus !== null) {
            if ($fokus === $this->vr->kelasBukanProduk() || ! $this->vr->kelasValid($fokus)) {
                throw new HttpException(422, 'Barang tidak ada, bukan barang umum, atau Pindai Visual belum aktif.');
            }
            $r = $this->vr->ringkasanKelas($fokus);
            if ($r === null || $r['status'] === 'DATA_KURANG') {
                throw new HttpException(422, 'Data barang ini belum cukup ('.config('vr.foto_min_per_sku').' foto, '.config('vr.sesi_min_per_sku').' sesi). Selesaikan pengambilan foto dulu.');
            }
        }

        $versi = 'cek-'.now()->format('Ymd-His');
        $this->vr->tulisManifest($versi, false, false); // ValidationException bila data kurang; UJI tidak dikunci
        $this->tulisStatus([
            'versi' => $versi, 'status' => self::BERJALAN, 'progres' => 0, 'tahap' => 'ekspor_dataset', 'log_tail' => '',
            'fokus' => $fokus, 'dibuat_oleh' => $pengguna->id_pengguna, 'pid' => null,
            'mulai_at' => now()->toIso8601String(), 'heartbeat_at' => now()->toIso8601String(),
        ]);
        if ($this->peluncur->luncurkanCek($versi) === null) {
            $this->akhiri($versi, self::GAGAL, 'Gagal memulai proses.');
        }

        return $this->status();
    }

    // ------------------------------------------------------------- jalankan

    /** Dipanggil `vr:cek-jalankan` (proses terlepas). Mengembalikan kode keluar (0 = hasil tersedia). */
    public function jalankan(string $versi): int
    {
        $status = $this->bacaStatus();
        if (! preg_match('/^cek-\d{8}-\d{6}$/', $versi) || ! $status || $status['versi'] !== $versi || $status['status'] !== self::BERJALAN) {
            return 1;
        }
        $python = (string) config('vr.python');
        $skrip = rtrim((string) config('vr.ml_path'), '/\\').DIRECTORY_SEPARATOR.'run_pipeline.py';
        $manifest = $this->disk()->path("vr/export/{$versi}/manifest.csv");
        if ($python === '' || ! is_file($python) || ! is_file($skrip) || ! is_file($manifest)) {
            $this->akhiri($versi, self::GAGAL, 'Program atau data pemeriksaan tidak ditemukan.');
            $this->bersihkan($versi);

            return 1;
        }

        $proses = new Process([$python, $skrip, '--versi', $versi, '--manifest', $manifest, '--cek'], base_path());
        $proses->setTimeout(null);
        $proses->setEnv(VrModelService::envPipeline());
        $proses->start();
        $this->perbaruiStatus(['pid' => $proses->getPid()]);

        $galat = '';
        while ($proses->isRunning()) {
            $this->sinkronProgres($versi);
            $galat = substr($galat.$proses->getIncrementalErrorOutput(), -2000);
            $proses->getIncrementalOutput();
            $proses->clearOutput();
            $proses->clearErrorOutput();
            usleep($this->jedaMikrodetik);
        }
        $galat = substr($galat.$proses->getIncrementalErrorOutput(), -2000);
        $kode = (int) $proses->getExitCode();
        $this->perbaruiStatus(['pid' => null]);
        $this->sinkronProgres($versi);

        $laporan = $this->bacaJson($this->jalurKeluaran($versi).DIRECTORY_SEPARATOR.'laporan_evaluasi.json');
        $progress = $this->bacaJson($this->jalurKeluaran($versi).DIRECTORY_SEPARATOR.'progress.json');
        try {
            if ($laporan !== null) {
                $nama = Barang::whereIn('id_barang', (array) ($laporan['kelas'] ?? []))->pluck('nama_barang', 'id_barang')->all();
                $hasil = $this->analisis($laporan, $status['fokus'] ?? null, $nama, $versi);
                $this->disk()->put(VrService::JALUR_HASIL_CEK, json_encode($hasil, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $this->vr->bersihkanSesiTambahanKosong($versi);
                $this->akhiri($versi, self::SELESAI, '');

                return 0;
            }
            $pesan = '';
            if (($progress['status'] ?? null) === 'GAGAL') {
                $pesan = implode("\n", (array) ($progress['log_tail'] ?? []));
            }
            if ($pesan === '') {
                $pesan = "Proses Python berhenti dengan kode {$kode}.".($galat !== '' ? "\n".trim($galat) : '');
            }
            $this->akhiri($versi, self::GAGAL, $pesan);

            return 1;
        } finally {
            $this->bersihkan($versi);
        }
    }

    /** Tetapkan status akhir; hasil.json lama dari versi yang gagal tidak dihapus. */
    private function akhiri(string $versi, string $status, string $pesan): void
    {
        $this->perbaruiStatus(['status' => $status, 'progres' => 100, 'pesan' => $pesan, 'pid' => null], $versi);
    }

    /** Hapus keluaran sementara: ml/output/{versi}, ml/data/{versi}, dan vr/export/{versi}. Hanya untuk versi `cek-...`. */
    private function bersihkan(string $versi): void
    {
        if (! preg_match('/^cek-\d{8}-\d{6}$/', $versi)) {
            return;
        }
        File::deleteDirectory($this->jalurKeluaran($versi));
        File::deleteDirectory(VrModelService::folderMl('data').DIRECTORY_SEPARATOR.$versi);
        $this->disk()->deleteDirectory("vr/export/{$versi}");
    }

    private function jalurKeluaran(string $versi): string
    {
        return VrModelService::folderMl('output').DIRECTORY_SEPARATOR.$versi;
    }

    private function sinkronProgres(string $versi): void
    {
        $data = $this->bacaJson($this->jalurKeluaran($versi).DIRECTORY_SEPARATOR.'progress.json');
        $ubah = ['heartbeat_at' => now()->toIso8601String()];
        if ($data !== null) {
            $ubah['progres'] = max(0, min(99, (int) ($data['progres'] ?? 0)));
            $ubah['tahap'] = substr((string) ($data['tahap'] ?? ''), 0, 30);
            $ubah['log_tail'] = implode("\n", array_map('strval', (array) ($data['log_tail'] ?? [])));
        }
        $this->perbaruiStatus($ubah, $versi);
    }

    // --------------------------------------------------------------- status

    private function bacaStatus(): ?array
    {
        return $this->bacaJsonDisk(self::JALUR_STATUS);
    }

    private function tulisStatus(array $data): void
    {
        $this->disk()->put(self::JALUR_STATUS, json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    /** Gabungkan perubahan ke status; bila $versi diberikan dan sudah bukan versi berjalan, abaikan. */
    private function perbaruiStatus(array $ubah, ?string $versi = null): void
    {
        $status = $this->bacaStatus();
        if ($status === null || ($versi !== null && $status['versi'] !== $versi)) {
            return;
        }
        $this->tulisStatus($ubah + $status + ['heartbeat_at' => now()->toIso8601String()]);
    }

    public function sedangBerjalan(): bool
    {
        $this->tandaiTerputus();

        return ($this->bacaStatus()['status'] ?? null) === self::BERJALAN;
    }

    /** Proses terputus: heartbeat > 5 menit dan proses Python tidak ada lagi. */
    public function tandaiTerputus(): void
    {
        $status = $this->bacaStatus();
        if ($status === null || $status['status'] !== self::BERJALAN) {
            return;
        }
        $heartbeat = isset($status['heartbeat_at']) ? \Carbon\Carbon::parse($status['heartbeat_at']) : null;
        $lama = $heartbeat === null || $heartbeat->lt(now()->subMinutes(self::MENIT_TERPUTUS));
        $pid = $status['pid'] ?? null;
        $hidup = $pid !== null && $this->peluncur->masihHidup((int) $pid);
        if ($lama && ! $hidup) {
            $this->perbaruiStatus(['status' => self::GAGAL, 'pesan' => 'Proses pemeriksaan terputus.', 'pid' => null]);
            $this->bersihkan((string) $status['versi']);
        }
    }

    /** Bentuk JSON untuk halaman: status proses dan, bila selesai, hasil analisis. */
    public function status(): array
    {
        $this->tandaiTerputus();
        $status = $this->bacaStatus();
        if ($status === null) {
            return ['status' => 'TIDAK_ADA', 'hasil' => $this->vr->hasilCek()];
        }
        $hasil = $this->vr->hasilCek();

        return [
            'status' => $status['status'],
            'versi' => $status['versi'],
            'fokus' => $status['fokus'] ?? null,
            'progres' => (int) ($status['progres'] ?? 0),
            'tahap' => (string) ($status['tahap'] ?? ''),
            'log_tail' => (string) ($status['log_tail'] ?? ''),
            'pesan' => (string) ($status['pesan'] ?? ''),
            'hasil' => $status['status'] === self::SELESAI && $hasil && ($hasil['versi'] ?? null) === $status['versi'] ? $hasil : null,
        ];
    }

    /** Ringkasan satu baris untuk halaman Model VR: kapan data terakhir diperiksa dan hasilnya. */
    public function ringkasan(): ?array
    {
        $hasil = $this->vr->hasilCek();
        if ($hasil === null) {
            return null;
        }

        return [
            'waktu' => $hasil['waktu'] ?? null,
            'lolos_semua' => (bool) ($hasil['lolos_semua'] ?? false),
            'bisa_dilatih' => (bool) ($hasil['bisa_dilatih'] ?? false),
            'jumlah_tindakan' => count((array) ($hasil['tindakan'] ?? [])),
        ];
    }

    // -------------------------------------------------------------- analisis

    /**
     * Ubah laporan_evaluasi.json menjadi hasil pemeriksaan per barang dan daftar sesi tambahan.
     * Batas lolos per barang: Top-1 uji ≥ config('vr.cek_top1_barang'). Bila kalibrasi tidak sah, ambang masih bernilai awal,
     * jadi Top-1 per barang dihitung dari classifier saja (tanpa ambang). Pesan dan tindakan kalibrasi mengikuti kode penyebab
     * dari ml/calibrate.py (`kalibrasi.alasan_kode` di laporan; lihat pesanKalibrasi). Aturan sesi tambahan adalah usulan,
     * bukan hasil uji.
     *
     * @param  array<string, string>  $nama  id_barang => nama
     */
    public function analisis(array $laporan, ?string $fokus, array $nama, string $versi): array
    {
        $kelas = array_values((array) ($laporan['kelas'] ?? []));
        $bp = $this->vr->kelasBukanProduk();
        $idxBp = array_search($bp, $kelas, true);
        $kalSah = (bool) ($laporan['kalibrasi_sah'] ?? false);
        $kebocoran = (float) ($laporan['kebocoran_persen'] ?? 0);
        $batas = (float) config('vr.cek_top1_barang');
        $matriks = (array) ($kalSah ? ($laporan['confusion_gabungan'] ?? []) : ($laporan['confusion'] ?? []));
        $namaDari = fn (string $k): string => $nama[$k] ?? $k;

        $barang = [];
        foreach ($kelas as $i => $k) {
            if ($k === $bp) {
                continue;
            }
            $s = (array) (($laporan['per_sku'] ?? [])[$k] ?? []);
            $n = (int) ($s['n'] ?? 0);
            $metrik = $kalSah ? ($s['top1_gabungan'] ?? null) : ($s['top1_classifier'] ?? null);
            $metrik = $metrik === null ? null : (float) $metrik;
            $baris = (array) ($matriks[$i] ?? []);
            $ditolak = $kalSah ? (int) ($baris[count($kelas)] ?? 0) + ($idxBp !== false ? (int) ($baris[$idxBp] ?? 0) : 0) : ($idxBp !== false ? (int) ($baris[$idxBp] ?? 0) : 0);
            $tertukar = [];
            foreach ($kelas as $j => $k2) {
                if ($j !== $i && $k2 !== $bp && (int) ($baris[$j] ?? 0) > 0) {
                    $tertukar[$k2] = (int) $baris[$j];
                }
            }
            arsort($tertukar);
            $lolos = $n > 0 && $metrik !== null && $metrik >= $batas;

            $masalah = [];
            if ($n === 0 || $metrik === null) {
                $masalah[] = 'Tidak ada foto uji akhir untuk barang ini.';
            } elseif (! $lolos) {
                $masalah[] = sprintf('Keakuratan tebakan %d%% (batas %d%%)%s.', round($metrik * 100), round($batas * 100), $kalSah ? '' : ', nilai sementara karena tingkat yakin sistem belum diatur');
            }
            if ($n > 0 && $ditolak / $n >= 0.2) {
                $masalah[] = "{$ditolak} dari {$n} foto uji akhir tidak dikenali.";
            }
            $teratas = array_key_first($tertukar);
            if ($teratas !== null && $tertukar[$teratas] >= 2) {
                $masalah[] = "Sering tertukar dengan {$namaDari($teratas)} ({$tertukar[$teratas]} foto).";
            }

            $barang[$k] = [
                'kelas' => $k, 'nama' => $namaDari($k), 'n_uji' => $n, 'top1' => $metrik === null ? null : round($metrik, 4),
                'metrik' => $kalSah ? 'gabungan' : 'classifier', 'lolos' => $lolos, 'ditolak' => $ditolak,
                'tertukar' => $tertukar, 'masalah' => $lolos ? [] : $masalah,
            ];
        }

        // ---- sesi tambahan
        $tindakan = [];
        $tambah = function (string $k, string $split, string $judul, string $jenis) use (&$tindakan, $namaDari): void {
            $tindakan[] = [
                'kelas' => $k, 'nama' => $namaDari($k), 'split' => $split,
                'foto' => (int) config('vr.cek_foto_'.strtolower($split === 'LATIH' ? 'latih' : $split)), 'judul' => $judul,
                'kondisi' => (array) config("vr.kondisi_tambahan.{$jenis}"),
            ];
        };
        foreach ($barang as $k => $b) {
            if ($b['lolos']) {
                continue;
            }
            $teratas = array_key_first($b['tertukar']);
            if ($teratas !== null && $b['tertukar'][$teratas] >= max(2, $b['ditolak'])) {
                $tambah($k, 'LATIH', "Foto pembeda dari {$namaDari($teratas)}", 'tertukar');
            } else {
                $tambah($k, 'LATIH', 'Foto tambahan dengan kondisi baru', 'ditolak');
            }
        }
        $masalahGlobal = [];
        $kalibrasi = (array) ($laporan['kalibrasi'] ?? []);
        [$pesanKal, $mintaValidasi] = $kalSah ? [[], false]
            : $this->pesanKalibrasi(array_values(array_filter((array) ($kalibrasi['alasan_kode'] ?? []), 'is_string')), array_values(array_filter((array) ($kalibrasi['alasan'] ?? []), 'is_string')));
        array_push($masalahGlobal, ...$pesanKal);
        if ($mintaValidasi) {
            $sasaran = $fokus !== null && isset($barang[$fokus]) ? [$fokus] : [];
            if ($sasaran === []) { // tanpa barang fokus: dua barang dengan Top-1 terendah
                $urut = $barang;
                uasort($urut, fn ($a, $b) => ($a['top1'] ?? 0) <=> ($b['top1'] ?? 0));
                $sasaran = array_slice(array_keys($urut), 0, 2);
            }
            foreach ($sasaran as $k) {
                $tambah($k, 'VALIDASI', 'Foto pengecekan yang lebih sulit', 'validasi');
            }
        }
        if ($kebocoran > 30.0) {
            $masalahGlobal[] = 'Foto uji akhir terlalu mirip dengan foto latihan, jadi hasil uji tidak bisa dipercaya. Ambil foto uji akhir dengan latar dan cahaya yang berbeda.';
            if ($fokus !== null && isset($barang[$fokus])) {
                $tambah($fokus, 'UJI', 'Foto uji akhir dengan latar dan cahaya yang belum pernah dipakai', 'uji');
            }
        }
        foreach ((array) ($laporan['peringatan_data'] ?? []) as $p) {
            $masalahGlobal[] = $this->terjemahkanPeringatanData((string) $p, $namaDari, $bp);
        }

        // urutan per barang: LATIH, VALIDASI, UJI; id unik per pemeriksaan
        $urutSplit = array_flip(VrService::SPLIT);
        usort($tindakan, fn ($a, $b) => [$a['kelas'], $urutSplit[$a['split']]] <=> [$b['kelas'], $urutSplit[$b['split']]]);
        foreach ($tindakan as $i => &$t) {
            $t = ['id' => 't'.($i + 1)] + $t;
        }
        unset($t);

        $semuaLolos = $barang !== [] && ! in_array(false, array_column($barang, 'lolos'), true);
        $lolosSemua = $kalSah && $kebocoran <= 30.0 && $semuaLolos;

        return [
            'versi' => $versi, 'waktu' => now()->toIso8601String(), 'fokus' => $fokus,
            'bisa_dilatih' => $kalSah, 'lolos_semua' => $lolosSemua,
            'lolos_fokus' => $fokus !== null && isset($barang[$fokus]) ? ($kalSah && $kebocoran <= 30.0 && $barang[$fokus]['lolos']) : null,
            'kalibrasi_sah' => $kalSah, 'kebocoran_persen' => round($kebocoran, 1), 'top1_uji' => isset($laporan['top1_uji']) ? round((float) $laporan['top1_uji'], 4) : null,
            'batas_top1' => $batas, 'jumlah_foto' => $laporan['jumlah_foto'] ?? null,
            'barang' => $barang, 'masalah_global' => $masalahGlobal, 'tindakan' => $tindakan,
        ];
    }

    /**
     * Pesan untuk pemilik bila kalibrasi tidak sah, sesuai kode penyebab dari ml/calibrate.py (`alasan_kode`), dan apakah
     * sesi VALIDASI barang yang lebih sulit memang membantu. Sesi VALIDASI hanya diminta bila validasi terlalu mudah
     * (temperature_mentok, validasi_tanpa_kesalahan). Kode tidak dikenal atau tidak ada: pesan umum tanpa tindakan, supaya
     * pemilik tidak disuruh memotret tanpa sebab yang jelas.
     *
     * @param  array<int, string>  $kode
     * @param  array<int, string>  $alasan  teks alasan dari pipeline (dipakai bila kode tidak dikenal)
     * @return array{0: array<int, string>, 1: bool}
     */
    public function pesanKalibrasi(array $kode, array $alasan): array
    {
        $pesan = ['Tingkat yakin sistem belum dapat diatur, jadi model baru hasil latih ulang belum boleh diaktifkan.'];
        $teks = [
            'tanpa_asing' => 'Foto pengecekan belum memuat benda lain yang bukan barang toko. Tambahkan satu sesi lewat Mode lanjutan: pilih Bukan barang toko, tujuan Pengecekan, lalu isi catatan sesi dengan "asing: <nama benda>" (pakai benda yang belum dipakai di tujuan foto lain).',
            'temperature_mentok' => 'Tingkat yakin sistem belum dapat diatur karena foto pengecekan hampir tanpa kesalahan. Ambil foto pengecekan yang lebih sulit.',
            'validasi_tanpa_kesalahan' => 'Foto pengecekan terlalu mudah, jadi tingkat yakin sistem belum bisa diuji. Ambil foto pengecekan yang lebih sulit; bila ada, tambahkan juga foto benda lain yang mirip barang dagangan (buka Mode lanjutan, pilih Bukan barang toko, tujuan Pengecekan, catatan sesi "asing: <nama benda>").',
            'tanpa_kombinasi' => 'Sistem belum cukup membedakan barang dagangan dari benda lain. Tambah foto latihan untuk barang yang masih lemah, serta foto benda lain yang mirip barang dagangan (buka Mode lanjutan, pilih Bukan barang toko, tujuan Latihan, catatan sesi "asing: <nama benda>").',
        ];
        $mintaValidasi = false;
        $dikenal = array_values(array_intersect(array_keys($teks), $kode));
        foreach ($dikenal as $k) {
            $pesan[] = $teks[$k];
            $mintaValidasi = $mintaValidasi || in_array($k, ['temperature_mentok', 'validasi_tanpa_kesalahan'], true);
        }

        return [$pesan, $mintaValidasi];
    }

    private function terjemahkanPeringatanData(string $peringatan, callable $namaDari, string $bukanProduk): string
    {
        if (preg_match('/^Tidak ada foto split (LATIH|VALIDASI|UJI)\.?$/i', $peringatan, $m)) {
            return 'Belum ada foto untuk tujuan '.VrService::labelSplit(strtoupper($m[1])).'.';
        }
        if (preg_match('/^Split (VALIDASI|UJI) tidak memuat produk asing/i', $peringatan, $m)) {
            $label = strtolower(VrService::labelSplit(strtoupper($m[1])));

            return "Foto {$label} belum memuat benda lain yang bukan barang toko.";
        }
        if (preg_match('/^Kelas (\S+) tidak punya foto LATIH\.?$/i', $peringatan, $m)) {
            $nama = $m[1] === $bukanProduk ? 'Bukan barang toko' : $namaDari($m[1]);

            return "{$nama} belum punya foto latihan.";
        }

        return str_replace([$bukanProduk, ' (8.5)', '(8.5)'], ['Bukan barang toko', '', ''], $peringatan);
    }

    // ----------------------------------------------------------------- berkas

    private function bacaJson(string $jalur): ?array
    {
        if (! is_file($jalur)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($jalur), true);

        return is_array($data) ? $data : null;
    }

    private function bacaJsonDisk(string $jalur): ?array
    {
        if (! $this->disk()->exists($jalur)) {
            return null;
        }
        $data = json_decode((string) $this->disk()->get($jalur), true);

        return is_array($data) ? $data : null;
    }
}
