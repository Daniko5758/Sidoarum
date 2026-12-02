<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VrFoto extends Model
{
    protected $table = 'vr_foto';
    public $timestamps = false;
    protected $fillable = ['id_sesi', 'kelas', 'path', 'lebar', 'tinggi', 'ukuran_byte', 'created_at'];
    protected $casts = ['created_at' => 'datetime'];

    public function sesi(): BelongsTo { return $this->belongsTo(VrSesi::class, 'id_sesi'); }
}
