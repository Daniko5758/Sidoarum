<?php

namespace App\Console\Commands;

use App\Models\VrSesi;
use App\Services\VrService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Impor foto dengan struktur <folder>/<kelas>/<sesi>/<nomor>.jpg sebagai vr_sesi/vr_foto (spec VR 17, Fase 1; A12).
 * Idempoten: sesi dengan kelas dan catatan "impor spike <sesi>" yang sudah ada dilewati.
 */
class VrImporFoto extends Command
{
    protected $signature = 'vr:impor-foto {folder : Folder berisi <kelas>/<sesi>/<nomor>.jpg} {--peta= : CSV dua kolom kode,id_barang}';
    protected $description = 'Impor foto training (mis. foto Spike A) sebagai sesi LATIH';

    public function handle(VrService $vr): int
    {
        $folder = rtrim((string) $this->argument('folder'), '\\/');
        if (! is_dir($folder)) {
            $this->error("Folder tidak ditemukan: {$folder}");

            return self::FAILURE;
        }

        $peta = $this->bacaPeta((string) $this->option('peta'));
        if ($peta === null) {
            return self::FAILURE;
        }

        // Petakan folder kelas -> id kelas sebelum menyentuh apa pun.
        $kelasFolder = collect(File::directories($folder))->mapWithKeys(fn (string $d): array => [basename($d) => $d]);
        $tidakDipetakan = [];
        $tidakAktif = [];
        $rencana = [];
        foreach ($kelasFolder as $kode => $dir) {
            $kelas = $kode === $vr->kelasBukanProduk() ? $kode : ($peta[$kode] ?? null);
            if ($kelas === null) {
                $tidakDipetakan[] = $kode;
                continue;
            }
            if (! $vr->kelasValid($kelas)) {
                $tidakAktif[] = "{$kode} → {$kelas}";
                continue;
            }
            $rencana[$kode] = [$kelas, $dir];
        }
        if ($tidakDipetakan !== [] || $tidakAktif !== []) {
            if ($tidakDipetakan !== []) {
                $this->error('Kode tidak ada di peta CSV: '.implode(', ', $tidakDipetakan));
            }
            if ($tidakAktif !== []) {
                $this->error('Barang tidak ada, bukan UMUM, atau VR belum aktif: '.implode(', ', $tidakAktif));
            }
            $this->line('Tidak ada yang diimpor.');

            return self::FAILURE;
        }

        $ukuran = (int) config('vr.foto_ukuran');
        $impor = 0;
        $ditolak = 0;
        $sesiBaru = 0;
        $sesiLewat = 0;

        foreach ($rencana as [$kelas, $dir]) {
            foreach (collect(File::directories($dir))->sort() as $dirSesi) {
                $namaSesi = basename($dirSesi);
                $catatan = "impor spike {$namaSesi}";
                if (VrSesi::where('kelas', $kelas)->where('catatan', $catatan)->exists()) {
                    $sesiLewat++;
                    $this->line("Lewati {$kelas}/{$namaSesi}: sudah diimpor.");
                    continue;
                }

                $berkas = collect(File::files($dirSesi))
                    ->filter(fn ($f): bool => in_array(strtolower($f->getExtension()), ['jpg', 'jpeg'], true))
                    ->sortBy(fn ($f): string => $f->getFilename());
                $siap = [];
                foreach ($berkas as $f) {
                    $isi = (string) file_get_contents($f->getRealPath());
                    $info = @getimagesizefromstring($isi);
                    if ($info === false || ($info[2] ?? null) !== IMAGETYPE_JPEG || $info[0] !== $ukuran || $info[1] !== $ukuran) {
                        $ditolak++;
                        $this->warn("Ditolak {$f->getPathname()}: bukan JPEG {$ukuran}×{$ukuran}.");
                        continue;
                    }
                    $siap[] = [$isi, $info[0], $info[1]];
                }
                if ($siap === []) {
                    continue;
                }

                $tertulis = [];
                try {
                    DB::transaction(function () use ($vr, $kelas, $catatan, $siap, &$tertulis): void {
                        $sesi = VrSesi::create([
                            'kelas' => $kelas, 'sumber' => 'HP', 'id_pengguna' => null,
                            'split' => 'LATIH', 'split_terkunci' => false, 'catatan' => $catatan,
                        ]);
                        foreach ($siap as [$isi, $lebar, $tinggi]) {
                            $tertulis[] = $vr->simpanBerkas($sesi, $isi, $lebar, $tinggi)->path;
                        }
                    });
                } catch (\Throwable $e) {
                    $vr->hapusBerkas($tertulis); // rollback database; buang file yang sudah terlanjur ditulis
                    $this->error("Gagal mengimpor {$kelas}/{$namaSesi}: {$e->getMessage()}");

                    return self::FAILURE;
                }
                $sesiBaru++;
                $impor += count($siap);
                $this->line("Impor {$kelas}/{$namaSesi}: ".count($siap).' foto.');
            }
        }

        $this->info("Selesai: {$impor} foto, {$sesiBaru} sesi baru, {$sesiLewat} sesi dilewati, {$ditolak} foto ditolak.");

        return self::SUCCESS;
    }

    /** @return array<string, string>|null kode => id_barang, null bila CSV tidak bisa dibaca */
    private function bacaPeta(string $path): ?array
    {
        if ($path === '' || ! is_file($path)) {
            $this->error('Opsi --peta wajib dan harus menunjuk ke file CSV (kode,id_barang).');

            return null;
        }
        $peta = [];
        $handle = fopen($path, 'r');
        $baris = 0;
        while (($row = fgetcsv($handle)) !== false) {
            $baris++;
            if ($row === [null] || count($row) < 2) {
                continue;
            }
            [$kode, $id] = [trim($row[0], " \t\n\r\0\x0B\xEF\xBB\xBF"), trim($row[1])];
            if ($baris === 1 && strtolower($kode) === 'kode') {
                continue;
            }
            if ($kode !== '' && $id !== '') {
                $peta[$kode] = $id;
            }
        }
        fclose($handle);

        return $peta;
    }
}
