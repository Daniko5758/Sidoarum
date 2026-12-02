<?php

namespace App\Console\Commands;

use App\Services\VrService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/** Tulis manifest.csv untuk pipeline ML (spec VR 9.1). Dipakai Fase 3 dan nanti oleh retrain (Fase 7). */
class VrManifest extends Command
{
    protected $signature = 'vr:manifest {versi? : Versi model, mis. 20261107-1430 (bawaan: waktu sekarang)} {--abaikan-kecukupan : Ikutkan barang walau foto/sesi di bawah target (hanya untuk uji asap)} {--tanpa-kunci : Jangan mengunci sesi UJI di database (hanya untuk uji teknis)}';
    protected $description = 'Tulis manifest.csv dataset VR di storage/app/private/vr/export/{versi}/';

    public function handle(VrService $vr): int
    {
        $versi = (string) ($this->argument('versi') ?: now()->format('Ymd-Hi'));
        try {
            $hasil = $vr->tulisManifest($versi, (bool) $this->option('abaikan-kecukupan'), ! $this->option('tanpa-kunci'));
        } catch (ValidationException $e) {
            foreach ($e->errors() as $pesan) {
                $this->error(implode(' ', $pesan));
            }

            return self::FAILURE;
        }

        $baris = [];
        foreach ($hasil['jumlah'] as $kelas => $perSplit) {
            $baris[] = [$kelas, $perSplit['LATIH'] ?? 0, $perSplit['VALIDASI'] ?? 0, $perSplit['UJI'] ?? 0];
        }
        $this->table(['Kelas', 'LATIH', 'VALIDASI', 'UJI'], $baris);
        $this->info('Manifest ditulis: '.\Illuminate\Support\Facades\Storage::disk(\App\Services\VrService::DISK)->path($hasil['path']));

        return self::SUCCESS;
    }
}
