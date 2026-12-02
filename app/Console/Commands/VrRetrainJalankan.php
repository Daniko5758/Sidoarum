<?php

namespace App\Console\Commands;

use App\Models\VrModel;
use App\Services\VrModelService;
use Illuminate\Console\Command;

/**
 * Menjalankan pipeline retrain untuk satu baris vr_model (spec VR bagian 12 butir 3).
 * Diluncurkan otomatis oleh VrModelService::mulai sebagai proses terlepas; bukan untuk dijalankan manual.
 */
class VrRetrainJalankan extends Command
{
    protected $signature = 'vr:retrain-jalankan {id : id baris vr_model berstatus BERJALAN}';
    protected $description = 'Jalankan pipeline retrain VR (dipanggil otomatis oleh tombol Latih ulang)';
    protected $hidden = true;

    public function handle(VrModelService $layanan): int
    {
        $model = VrModel::find((int) $this->argument('id'));
        if (! $model) {
            $this->error('Model tidak ditemukan.');

            return self::FAILURE;
        }
        if ($model->status !== VrModelService::BERJALAN) {
            $this->error('Model ini tidak berstatus BERJALAN.');

            return self::FAILURE;
        }

        try {
            return $layanan->jalankan($model) === 0 ? self::SUCCESS : self::FAILURE;
        } catch (\Throwable $e) {
            $layanan->tandaiGagal($model, 'Galat tak terduga: '.$e->getMessage());
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
