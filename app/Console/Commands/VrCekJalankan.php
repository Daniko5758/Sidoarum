<?php

namespace App\Console\Commands;

use App\Services\VrCekDataService;
use Illuminate\Console\Command;

/**
 * Menjalankan pemeriksaan data VR (pipeline `--cek`) untuk satu versi sementara.
 * Diluncurkan otomatis oleh VrCekDataService::mulai sebagai proses terlepas; bukan untuk dijalankan manual.
 */
class VrCekJalankan extends Command
{
    protected $signature = 'vr:cek-jalankan {versi : versi sementara berbentuk cek-YYYYMMDD-HHMMSS}';
    protected $description = 'Jalankan pemeriksaan data VR (dipanggil otomatis oleh tombol Periksa data)';
    protected $hidden = true;

    public function handle(VrCekDataService $layanan): int
    {
        try {
            return $layanan->jalankan((string) $this->argument('versi')) === 0 ? self::SUCCESS : self::FAILURE;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
