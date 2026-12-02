<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VrModel extends Model
{
    protected $table = 'vr_model';
    protected $fillable = [
        'versi', 'path', 'status', 'top1_validasi', 'top1_uji', 'meta', 'progres', 'tahap', 'log_tail',
        'pid', 'heartbeat_at', 'dibuat_oleh', 'diaktifkan_oleh', 'diaktifkan_at',
    ];
    protected $casts = ['meta' => 'array', 'heartbeat_at' => 'datetime', 'diaktifkan_at' => 'datetime'];
}
