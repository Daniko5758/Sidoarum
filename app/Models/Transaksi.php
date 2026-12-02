<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Transaksi extends Model
{
    protected $table = 'transaksi';
    protected $primaryKey = 'id_transaksi';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $fillable = ['id_transaksi', 'id_pengguna', 'id_pelanggan', 'tanggal_transaksi', 'jenis_transaksi', 'total_bayar'];
    protected $casts = ['tanggal_transaksi' => 'datetime', 'total_bayar' => 'decimal:2'];
    public function pengguna(): BelongsTo { return $this->belongsTo(Pengguna::class, 'id_pengguna', 'id_pengguna'); }
    public function pelanggan(): BelongsTo { return $this->belongsTo(Pelanggan::class, 'id_pelanggan', 'id_pelanggan'); }
    public function detail(): HasMany { return $this->hasMany(DetailTransaksi::class, 'id_transaksi', 'id_transaksi'); }
}
