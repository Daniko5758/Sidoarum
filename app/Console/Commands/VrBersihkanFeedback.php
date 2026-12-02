<?php

namespace App\Console\Commands;

use App\Services\VrFeedbackService;
use Illuminate\Console\Command;

/** Hapus umpan balik MENUNGGU yang lewat VR_FEEDBACK_TTL_DAYS (spec VR 11 butir 7). Cara utama: otomatis saat halaman review dibuka. */
class VrBersihkanFeedback extends Command
{
    protected $signature = 'vr:bersihkan-feedback';
    protected $description = 'Hapus umpan balik VR berstatus MENUNGGU yang sudah kedaluwarsa';

    public function handle(VrFeedbackService $feedback): int
    {
        $this->info('Dihapus: '.$feedback->bersihkanKedaluwarsa().' foto umpan balik kedaluwarsa.');

        return self::SUCCESS;
    }
}
