<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VrSesi extends Model
{
    protected $table = 'vr_sesi';
    protected $fillable = ['kelas', 'sumber', 'id_pengguna', 'split', 'split_terkunci', 'catatan'];
    protected $casts = ['split_terkunci' => 'boolean'];

    public function foto(): HasMany { return $this->hasMany(VrFoto::class, 'id_sesi'); }
    public function pengguna(): BelongsTo { return $this->belongsTo(Pengguna::class, 'id_pengguna', 'id_pengguna'); }
}
