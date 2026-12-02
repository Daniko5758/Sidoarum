<?php

namespace App\Support;

use Symfony\Component\Process\Process;

/**
 * Pembungkus proses sistem untuk retrain VR (spec VR bagian 12). Dipisah dari VrModelService supaya tes bisa
 * menggantinya dengan tiruan (tidak ada proses asli yang berjalan di tes).
 */
class VrProsesPeluncur
{
    /**
     * Jalankan `php artisan vr:retrain-jalankan <id>` sebagai proses terlepas (pola Spike C7).
     * Pipa tidak diwariskan, jadi respons HTTP tidak menunggu proses selesai.
     * Perintah tetap, hanya id numerik yang disisipkan. Mengembalikan PID pembungkus cmd, atau null bila gagal.
     */
    public function luncurkan(int $idModel): ?int
    {
        $nul = ['file', 'NUL', 'w'];
        $perintah = 'cmd /c start "" /B "'.PHP_BINARY.'" artisan vr:retrain-jalankan '.$idModel;

        $proses = @proc_open($perintah, [0 => ['file', 'NUL', 'r'], 1 => $nul, 2 => $nul], $pipes, base_path());
        if (! is_resource($proses)) {
            return null;
        }
        $status = proc_get_status($proses);

        return isset($status['pid']) ? (int) $status['pid'] : 0;
    }

    /**
     * Jalankan `php artisan vr:cek-jalankan <versi>` (pemeriksaan data) sebagai proses terlepas, dengan cara yang sama
     * seperti luncurkan(). Versi dipastikan berbentuk `cek-YYYYMMDD-HHMMSS` sebelum disisipkan ke perintah.
     */
    public function luncurkanCek(string $versi): ?int
    {
        if (! preg_match('/^cek-\d{8}-\d{6}$/', $versi)) {
            return null;
        }
        $nul = ['file', 'NUL', 'w'];
        $perintah = 'cmd /c start "" /B "'.PHP_BINARY.'" artisan vr:cek-jalankan '.$versi;

        $proses = @proc_open($perintah, [0 => ['file', 'NUL', 'r'], 1 => $nul, 2 => $nul], $pipes, base_path());
        if (! is_resource($proses)) {
            return null;
        }
        $status = proc_get_status($proses);

        return isset($status['pid']) ? (int) $status['pid'] : 0;
    }

    /** Apakah PID masih ada di daftar proses Windows. Bila tasklist sendiri gagal, dianggap hidup (tidak menuduh salah). */
    public function masihHidup(int $pid): bool
    {
        $proses = new Process(['tasklist', '/FI', 'PID eq '.$pid, '/FO', 'CSV', '/NH']);
        $proses->setTimeout(15);
        try {
            $proses->run();
        } catch (\Throwable) {
            return true;
        }
        if (! $proses->isSuccessful()) {
            return true;
        }

        return str_contains($proses->getOutput(), '"'.$pid.'"');
    }
}
