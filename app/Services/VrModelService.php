<?php

namespace App\Services;

use App\Models\Pengguna;
use App\Models\VrModel;
use App\Support\VrProsesPeluncur;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;

/**
 * Retrain, status, aktivasi, dan pengembalian model VR (spec VR bagian 12, 14.1, 15).
 * Python tidak mengakses MySQL: Laravel menulis manifest.csv, menjalankan ml/run_pipeline.py dengan perintah tetap,
 * lalu membaca progress.json dan laporan_evaluasi.json. Galat bisnis dilempar sebagai HttpException (409/422)
 * atau ValidationException (data kurang) dan diubah controller menjadi JSON {message}.
 */
class VrModelService
{
    public const BERJALAN = 'BERJALAN';
    public const KANDIDAT = 'KANDIDAT';
    public const AKTIF = 'AKTIF';
    public const ARSIP = 'ARSIP';
    public const GAGAL = 'GAGAL';

    /** Heartbeat lebih tua dari ini = proses dianggap terputus (spec 12 butir 4). */
    public const MENIT_TERPUTUS = 5;

    /** Berkas yang disalin ke public/models/ lebih dulu (spec 12 hasil butir 3). model_meta.json menyusul paling akhir. */
    public const BERKAS_UTAMA = ['product_classifier.onnx', 'classes.json', 'reference.json'];
    public const BERKAS_META = 'model_meta.json';

    /** Kunci laporan_evaluasi.json yang diringkas ke kolom `meta`. */
    private const KUNCI_RINGKASAN = [
        'versi', 'sah_untuk_gerbang', 'kalibrasi_sah', 'top1_validasi', 'top1_uji', 'top1_uji_classifier', 'top1_uji_knn',
        'salah_terima', 'salah_tolak', 'salah_terima_produk_asing', 'n_produk_asing_uji', 'waktu_inferensi_ms',
        'jumlah_foto', 'kelas', 'per_sku', 'confusion_gabungan',
    ];

    /** Jeda antar pembacaan progress.json saat proses berjalan (mikrodetik). */
    public int $jedaMikrodetik = 1_000_000;

    public function __construct(private readonly VrService $vr, private readonly VrProsesPeluncur $peluncur)
    {
    }

    /** Folder `output` atau `data` pipeline: bawaan di bawah ml_path, bisa dipindah lewat VR_ML_OUTPUT / VR_ML_DATA. */
    public static function folderMl(string $jenis): string
    {
        $khusus = (string) config("vr.ml_{$jenis}_path");

        return $khusus !== ''
            ? rtrim($khusus, '/\\')
            : rtrim((string) config('vr.ml_path'), '/\\').DIRECTORY_SEPARATOR.$jenis;
    }

    /** Env untuk proses Python; folder hanya dikirim bila dipindah, sehingga bawaannya tidak berubah. */
    public static function envPipeline(): array
    {
        return ['PYTHONIOENCODING' => 'utf-8'] + array_filter([
            'VR_STORAGE_DIR' => config('vr.storage_dir'),
            'VR_ML_OUTPUT' => config('vr.ml_output_path'),
            'VR_ML_DATA' => config('vr.ml_data_path'),
        ]);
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

    /** Buat baris vr_model BERJALAN, tulis manifest, lalu luncurkan proses terlepas. */
    public function mulai(Pengguna $pengguna): VrModel
    {
        $this->tandaiTerputus();
        if (! $this->pythonSiap()) {
            throw new HttpException(422, 'Program pelatihan belum terpasang di komputer ini.');
        }
        $versi = now()->format('Ymd-Hi');

        $model = DB::transaction(function () use ($pengguna, $versi): VrModel {
            // tandaiTerputus() sudah menandai yang mati/terputus; sisanya (termasuk proses hidup dengan heartbeat basi) = sibuk
            $sibuk = VrModel::where('status', self::BERJALAN)->lockForUpdate()->exists();
            if ($sibuk) {
                throw new HttpException(409, 'Latih ulang sedang berjalan. Tunggu sampai selesai.');
            }
            if (VrModel::where('versi', $versi)->exists()) {
                throw new HttpException(409, 'Tunggu satu menit lalu coba lagi.');
            }
            if (app(VrCekDataService::class)->sedangBerjalan()) {
                throw new HttpException(409, 'Pemeriksaan data sedang berjalan. Tunggu sampai selesai.');
            }

            return VrModel::create([
                'versi' => $versi,
                'path' => "vr/models/{$versi}",
                'status' => self::BERJALAN,
                'progres' => 0,
                'tahap' => 'ekspor_dataset',
                'heartbeat_at' => now(),
                'dibuat_oleh' => $pengguna->id_pengguna,
            ]);
        });

        try {
            $this->vr->tulisManifest($versi);
        } catch (\Throwable $e) { // data kurang (ValidationException) atau disk gagal: batalkan baris
            $model->delete();
            throw $e;
        }

        if ($this->peluncur->luncurkan($model->id) === null) {
            $this->tandaiGagal($model, 'Gagal memulai proses');
        }

        return $model->refresh();
    }

    // ------------------------------------------------------------- jalankan

    /**
     * Dipanggil `vr:retrain-jalankan` (proses terlepas): jalankan pipeline Python, sinkronkan progres tiap ±1 detik,
     * arsipkan keluaran, lalu tetapkan KANDIDAT atau GAGAL. Mengembalikan kode keluar (0 = KANDIDAT).
     */
    public function jalankan(VrModel $model): int
    {
        $python = (string) config('vr.python');
        if ($python === '' || ! is_file($python)) {
            $this->tandaiGagal($model, 'Program pelatihan belum terpasang di komputer ini.');

            return 1;
        }
        $skrip = rtrim((string) config('vr.ml_path'), '/\\').DIRECTORY_SEPARATOR.'run_pipeline.py';
        $manifest = $this->disk()->path("vr/export/{$model->versi}/manifest.csv"); // = storage/app/private/vr/export/{versi}/manifest.csv
        if (! is_file($skrip) || ! is_file($manifest)) {
            $this->tandaiGagal($model, 'Data pelatihan tidak ditemukan.');

            return 1;
        }

        $proses = new Process([$python, $skrip, '--versi', $model->versi, '--manifest', $manifest], base_path());
        $proses->setTimeout(null);
        $proses->setEnv(self::envPipeline());
        $proses->start();
        $model->update(['pid' => $proses->getPid(), 'heartbeat_at' => now()]);

        $galat = '';
        while ($proses->isRunning()) {
            $model->refresh()->update(['heartbeat_at' => now()]); // runner masih hidup; progress.json bisa lama tak berubah
            $this->sinkronProgres($model->refresh());
            $galat = substr($galat.$proses->getIncrementalErrorOutput(), -2000);
            $proses->getIncrementalOutput();
            $proses->clearOutput();
            $proses->clearErrorOutput();
            usleep($this->jedaMikrodetik);
        }
        $galat = substr($galat.$proses->getIncrementalErrorOutput(), -2000);
        $kode = (int) $proses->getExitCode();

        // pid dikosongkan lebih dulu agar status tidak salah menandai "terputus" saat keluaran sedang diarsipkan
        $model->refresh()->update(['pid' => null, 'heartbeat_at' => now()]);
        $this->sinkronProgres($model->refresh());

        $progress = $this->bacaProgress($model->versi);
        $arsipGalat = null;
        try {
            $this->arsipkanKeluaran($model->versi);
        } catch (\Throwable $e) {
            $arsipGalat = 'Keluaran model gagal diarsipkan: '.$e->getMessage();
        }

        $selesai = $kode === 0 && ($progress['status'] ?? null) === 'SELESAI';
        if ($selesai && $arsipGalat === null) {
            $laporan = $this->bacaJson($this->jalurKeluaran($model->versi).DIRECTORY_SEPARATOR.'laporan_evaluasi.json');
            if ($laporan === null) {
                $this->tandaiGagal($model, 'Hasil evaluasi model tidak ditemukan atau rusak.');

                return 1;
            }
            $model->refresh()->update([
                'status' => self::KANDIDAT,
                'progres' => 100,
                'top1_validasi' => isset($laporan['top1_validasi']) ? round((float) $laporan['top1_validasi'], 4) : null,
                'top1_uji' => isset($laporan['top1_uji']) ? round((float) $laporan['top1_uji'], 4) : null,
                'meta' => array_intersect_key($laporan, array_flip(self::KUNCI_RINGKASAN)),
                'heartbeat_at' => now(),
            ]);

            return 0;
        }

        // Penyebab asli (pipeline GAGAL, atau kode keluar + stderr) didahulukan; galat arsip hanya bila pipeline sendiri sukses.
        $pesan = '';
        if (($progress['status'] ?? null) === 'GAGAL') {
            $pesan = implode("\n", (array) ($progress['log_tail'] ?? []));
        }
        if ($pesan === '' && ! $selesai) {
            $pesan = "Proses Python berhenti dengan kode {$kode}.".($galat !== '' ? "\n".trim($galat) : '');
        }
        if ($pesan === '' && $arsipGalat !== null) {
            $pesan = $arsipGalat;
        }
        if ($pesan === '') {
            $pesan = 'Hasil pipeline tidak dapat dipakai.';
        }
        $this->tandaiGagal($model, $pesan);

        return 1;
    }

    /** Tandai GAGAL; model aktif tidak disentuh. */
    public function tandaiGagal(VrModel $model, string $pesan): void
    {
        $model->refresh()->update(['status' => self::GAGAL, 'log_tail' => $pesan, 'pid' => null, 'heartbeat_at' => now()]);
    }

    private function jalurKeluaran(string $versi): string
    {
        return self::folderMl('output').DIRECTORY_SEPARATOR.$versi;
    }

    private function bacaJson(string $jalur): ?array
    {
        if (! is_file($jalur)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($jalur), true);

        return is_array($data) ? $data : null;
    }

    private function bacaProgress(string $versi): ?array
    {
        return $this->bacaJson($this->jalurKeluaran($versi).DIRECTORY_SEPARATOR.'progress.json');
    }

    /** Salin seluruh ml/output/{versi}/ ke vr/models/{versi}/ (disk local). */
    private function arsipkanKeluaran(string $versi): void
    {
        $sumber = $this->jalurKeluaran($versi);
        if (! is_dir($sumber)) {
            throw new \RuntimeException('Folder hasil pelatihan tidak ditemukan.');
        }
        $disk = $this->disk();
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sumber, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $berkas) {
            if (! $berkas->isFile()) {
                continue;
            }
            $relatif = str_replace('\\', '/', substr($berkas->getPathname(), strlen($sumber) + 1));
            $aliran = fopen($berkas->getPathname(), 'rb');
            if ($aliran === false) {
                throw new \RuntimeException('Hasil pelatihan tidak dapat dibaca.');
            }
            try {
                if (! $disk->put("vr/models/{$versi}/{$relatif}", $aliran)) {
                    throw new \RuntimeException('Hasil pelatihan gagal disimpan. Periksa ruang penyimpanan laptop.');
                }
            } finally {
                fclose($aliran);
            }
        }
    }

    // ------------------------------------------------------------- progres

    /** Baca progress.json; perbarui baris hanya bila `updated_at` di berkas berubah dari yang terakhir terlihat. */
    public function sinkronProgres(VrModel $model): void
    {
        if ($model->status !== self::BERJALAN) {
            return;
        }
        $data = $this->bacaProgress($model->versi);
        if ($data === null || ! isset($data['updated_at'])) {
            return;
        }
        $meta = (array) $model->meta;
        if (($meta['progress_updated_at'] ?? null) === $data['updated_at']) {
            return;
        }
        $meta['progress_updated_at'] = $data['updated_at'];
        $model->update([
            'progres' => max(0, min(100, (int) ($data['progres'] ?? 0))),
            'tahap' => isset($data['tahap']) ? substr((string) $data['tahap'], 0, 30) : $model->tahap,
            'log_tail' => implode("\n", array_map('strval', (array) ($data['log_tail'] ?? []))),
            'heartbeat_at' => now(),
            'meta' => $meta,
        ]);
    }

    /** Proses terputus (laptop mati, proses dihentikan): heartbeat > 5 menit, atau pid terisi tetapi sudah tidak ada. */
    public function tandaiTerputus(): void
    {
        $batas = now()->subMinutes(self::MENIT_TERPUTUS);
        foreach (VrModel::where('status', self::BERJALAN)->get() as $model) {
            $lama = $model->heartbeat_at === null || $model->heartbeat_at->lt($batas);
            $prosesMati = $model->pid !== null && ! $this->peluncur->masihHidup((int) $model->pid);
            if ($prosesMati && ! $lama && in_array($this->bacaProgress($model->versi)['status'] ?? null, ['SELESAI', 'GAGAL'], true)) {
                continue; // Python sudah selesai menulis hasil; runner sedang menetapkan KANDIDAT/GAGAL
            }
            // Satu tahap pipeline bisa lama tanpa memperbarui progress.json; selama proses Python masih hidup, jangan dianggap terputus.
            $prosesHidup = $model->pid !== null && ! $prosesMati;
            if ($prosesMati || ($lama && ! $prosesHidup)) {
                $model->update(['status' => self::GAGAL, 'log_tail' => 'Proses terputus', 'pid' => null]);
            }
        }
    }

    /** Dipakai endpoint status dan halaman: tandai terputus, lalu sinkronkan model yang masih berjalan. */
    public function segarkan(): void
    {
        $this->tandaiTerputus();
        foreach (VrModel::where('status', self::BERJALAN)->get() as $model) {
            $this->sinkronProgres($model);
        }
    }

    // --------------------------------------------------------------- status

    public function adaBerjalan(): bool
    {
        return VrModel::where('status', self::BERJALAN)->exists();
    }

    /** Bentuk JSON halaman model (kontrak: lihat controller dan spec 14.1). */
    public function status(): array
    {
        $semua = VrModel::orderByDesc('id')->get();
        $aktif = $semua->firstWhere('status', self::AKTIF);
        $berjalan = $semua->firstWhere('status', self::BERJALAN);

        return [
            'model_berjalan' => $berjalan ? [
                'id' => $berjalan->id,
                'versi' => $berjalan->versi,
                'progres' => (int) $berjalan->progres,
                'tahap' => $berjalan->tahap,
                'log_tail' => (string) $berjalan->log_tail,
                'heartbeat_at' => $berjalan->heartbeat_at?->toIso8601String(),
            ] : null,
            'model_aktif' => $aktif ? $this->bentuk($aktif, $aktif) : null,
            'models' => $semua->map(fn (VrModel $m): array => $this->bentuk($m, $aktif))->values()->all(),
        ];
    }

    private function bentuk(VrModel $model, ?VrModel $aktif): array
    {
        $meta = (array) $model->meta;

        return [
            'id' => $model->id,
            'versi' => $model->versi,
            'status' => $model->status,
            'progres' => (int) $model->progres,
            'tahap' => $model->tahap,
            'log_tail' => (string) $model->log_tail,
            'top1_validasi' => $model->top1_validasi !== null ? (float) $model->top1_validasi : null,
            'top1_uji' => $model->top1_uji !== null ? (float) $model->top1_uji : null,
            'salah_terima_produk_asing' => isset($meta['salah_terima_produk_asing']) ? (float) $meta['salah_terima_produk_asing'] : null,
            'salah_tolak' => isset($meta['salah_tolak']) ? (float) $meta['salah_tolak'] : null,
            'kalibrasi_sah' => isset($meta['kalibrasi_sah']) ? (bool) $meta['kalibrasi_sah'] : null,
            'sah_untuk_gerbang' => isset($meta['sah_untuk_gerbang']) ? (bool) $meta['sah_untuk_gerbang'] : null,
            'dibuat_at' => $model->created_at?->format('d M Y H:i'),
            'diaktifkan_at' => $model->diaktifkan_at?->format('d M Y H:i'),
            'dapat_diaktifkan' => $model->status === self::KANDIDAT,
            'dapat_dikembalikan' => $model->status === self::ARSIP,
            'rincian' => isset($meta['per_sku']) ? [
                'kelas' => array_values((array) ($meta['kelas'] ?? [])),
                'per_sku' => (array) $meta['per_sku'],
                'confusion' => (array) ($meta['confusion_gabungan'] ?? []),
            ] : null,
            'perbandingan' => $model->status === self::KANDIDAT ? $this->perbandingan($model, $aktif) : null,
        ];
    }

    /** Perbandingan kandidat dengan model aktif (data uji tetap). `lebih_buruk` memicu peringatan di dialog Aktifkan. */
    public function perbandingan(VrModel $kandidat, ?VrModel $aktif = null): array
    {
        $aktif ??= VrModel::where('status', self::AKTIF)->first();
        $ringkas = function (VrModel $m): array {
            $meta = (array) $m->meta;

            return [
                'versi' => $m->versi,
                'top1_uji' => $m->top1_uji !== null ? round((float) $m->top1_uji, 4) : null,
                'salah_terima_produk_asing' => isset($meta['salah_terima_produk_asing']) ? round((float) $meta['salah_terima_produk_asing'], 4) : null,
            ];
        };
        $k = $ringkas($kandidat);
        $a = $aktif ? $ringkas($aktif) : null;

        $selisih = $a !== null && $k['top1_uji'] !== null && $a['top1_uji'] !== null ? round($k['top1_uji'] - $a['top1_uji'], 4) : null;
        $lebihBuruk = $a !== null && (
            ($selisih !== null && $selisih < 0)
            || ($k['salah_terima_produk_asing'] !== null && $a['salah_terima_produk_asing'] !== null && $k['salah_terima_produk_asing'] > $a['salah_terima_produk_asing'])
        );

        return ['lebih_buruk' => $lebihBuruk, 'selisih_top1_uji' => $selisih, 'aktif' => $a, 'kandidat' => $k];
    }

    // ------------------------------------------------- aktivasi / kembalikan

    public function aktifkan(VrModel $model, Pengguna $pengguna): void
    {
        $this->jadikanAktif($model, $pengguna, self::KANDIDAT, 'Hanya model Kandidat yang bisa diaktifkan.');
    }

    public function kembalikan(VrModel $model, Pengguna $pengguna): void
    {
        $this->jadikanAktif($model, $pengguna, self::ARSIP, 'Hanya model Arsip yang bisa dikembalikan.');
    }

    /**
     * Satu transaksi: AKTIF lama -> ARSIP, model ini -> AKTIF, lalu salin berkas ke public/models/.
     * Bila penyalinan gagal, transaksi dibatalkan dan model aktif lama tidak berubah.
     */
    private function jadikanAktif(VrModel $model, Pengguna $pengguna, string $statusSyarat, string $pesanTolak): void
    {
        DB::transaction(function () use ($model, $pengguna, $statusSyarat, $pesanTolak): void {
            $baru = VrModel::lockForUpdate()->findOrFail($model->id);
            if ($baru->status !== $statusSyarat) {
                throw new HttpException(422, $pesanTolak);
            }
            VrModel::where('status', self::AKTIF)->update(['status' => self::ARSIP]);
            $baru->update(['status' => self::AKTIF, 'diaktifkan_oleh' => $pengguna->id_pengguna, 'diaktifkan_at' => now()]);
            $this->salinKeModelPublik($baru->versi);
        });
        $model->refresh();
    }

    /**
     * vr/models/{versi}/ -> public/models/. Semua berkas disalin dulu ke nama sementara (bagian yang rawan gagal,
     * mis. disk penuh); lalu 3 berkas utama di-rename, dan model_meta.json PALING AKHIR supaya kasir tidak pernah
     * melihat model setengah jadi (spec 12).
     */
    private function salinKeModelPublik(string $versi): void
    {
        $tujuan = rtrim((string) config('vr.models_path'), '/\\');
        if (! is_dir($tujuan) && ! @mkdir($tujuan, 0775, true) && ! is_dir($tujuan)) {
            throw new HttpException(500, 'Model gagal dipasang. Model aktif tidak berubah.');
        }
        $disk = $this->disk();
        $semua = [...self::BERKAS_UTAMA, self::BERKAS_META];
        foreach ($semua as $nama) {
            if (! $disk->exists("vr/models/{$versi}/{$nama}")) {
                throw new HttpException(500, 'Model gagal dipasang. Model aktif tidak berubah.');
            }
        }

        $sementara = [];
        try {
            foreach ($semua as $nama) {
                $masuk = $disk->readStream("vr/models/{$versi}/{$nama}");
                $jalur = $tujuan.DIRECTORY_SEPARATOR.$nama.'.tmp-'.bin2hex(random_bytes(4));
                $keluar = $masuk ? @fopen($jalur, 'wb') : false;
                if (! $masuk || $keluar === false) {
                    throw new HttpException(500, 'Model gagal dipasang. Model aktif tidak berubah.');
                }
                $sementara[$nama] = $jalur;
                $ok = stream_copy_to_stream($masuk, $keluar);
                fclose($masuk);
                $tutup = fclose($keluar);
                if ($ok === false || ! $tutup) {
                    throw new HttpException(500, 'Model gagal dipasang. Model aktif tidak berubah.');
                }
            }
            $terpasang = []; // nama => jalur cadangan berkas lama (null bila sebelumnya tidak ada)
            try {
                foreach ($semua as $nama) { // model_meta.json terakhir
                    $akhir = $tujuan.DIRECTORY_SEPARATOR.$nama;
                    $cadangan = null;
                    if (is_file($akhir)) {
                        $cadangan = $akhir.'.bak-'.bin2hex(random_bytes(4));
                        if (! @copy($akhir, $cadangan)) {
                            throw new HttpException(500, 'Model gagal dipasang. Model aktif tidak berubah.');
                        }
                    }
                    $terpasang[$nama] = $cadangan;
                    if (! @rename($sementara[$nama], $akhir)) {
                        throw new HttpException(500, 'Model gagal dipasang. Model lama dipulihkan.');
                    }
                    unset($sementara[$nama]);
                }
            } catch (\Throwable $e) {
                foreach (array_reverse($terpasang, true) as $nama => $cadangan) { // pulihkan berkas lama
                    $akhir = $tujuan.DIRECTORY_SEPARATOR.$nama;
                    if ($cadangan !== null) {
                        @copy($cadangan, $akhir);
                    } elseif (! isset($sementara[$nama])) {
                        @unlink($akhir);
                    }
                }
                throw $e;
            } finally {
                foreach ($terpasang as $cadangan) {
                    if ($cadangan !== null) {
                        @unlink($cadangan);
                    }
                }
            }
        } finally {
            foreach ($sementara as $jalur) {
                @unlink($jalur);
            }
        }
    }
}
