<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VrFeedback extends Model
{
    protected $table = 'vr_feedback';
    public $timestamps = false;
    protected $fillable = [
        'path', 'id_barang_prediksi', 'skor', 'margin', 'id_barang_benar', 'sumber_label', 'status',
        'id_pengguna', 'versi_model', 'sumber_kamera', 'direview_oleh', 'direview_at', 'created_at',
    ];
    protected $casts = ['direview_at' => 'datetime', 'created_at' => 'datetime'];
}
