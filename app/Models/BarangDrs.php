<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BarangDrs extends Model
{
    protected $table = 'barang_drs';
    protected $primaryKey = 'id_barang';
    public $incrementing = false;
    public $timestamps = false;
    protected $fillable = ['id_barang', 'harga_beli', 'harga_isi', 'harga_deposit', 'stok_segel', 'stok_kosong', 'stok_kemasan'];
    protected $casts = ['harga_beli' => 'decimal:2', 'harga_isi' => 'decimal:2', 'harga_deposit' => 'decimal:2', 'stok_segel' => 'integer', 'stok_kosong' => 'integer', 'stok_kemasan' => 'integer'];

    protected static function booted(): void
    {
        static::saving(function (self $drs): void {
            $drs->stok_kemasan = (int) ($drs->stok_segel ?? 0) + (int) ($drs->stok_kosong ?? 0);
        });
    }

    public function barang(): BelongsTo { return $this->belongsTo(Barang::class, 'id_barang', 'id_barang'); }
    public function asetDepositAktif(): HasMany { return $this->hasMany(AsetDepositAktif::class, 'id_barang', 'id_barang'); }
}
