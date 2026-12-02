<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BarangUmum extends Model
{
    protected $table = 'barang_umum';
    protected $primaryKey = 'id_barang';
    public $incrementing = false;
    public $timestamps = false;
    protected $fillable = ['id_barang', 'harga_beli', 'harga_jual', 'margin', 'stok'];
    protected $casts = ['harga_beli' => 'decimal:2', 'harga_jual' => 'decimal:2', 'margin' => 'decimal:2', 'stok' => 'integer'];
    public function barang(): BelongsTo { return $this->belongsTo(Barang::class, 'id_barang', 'id_barang'); }
}
