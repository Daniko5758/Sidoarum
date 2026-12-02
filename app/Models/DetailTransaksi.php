<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DetailTransaksi extends Model
{
    protected $table = 'detail_transaksi';
    protected $primaryKey = 'id_detail_trans';
    public $incrementing = false;
    public $timestamps = false;
    protected $keyType = 'string';
    protected $fillable = ['id_detail_trans', 'id_transaksi', 'id_barang', 'jenis_detail', 'kuantitas', 'subtotal', 'harga_satuan', 'harga_beli_satuan', 'nilai_deposit_satuan'];
    protected $casts = ['kuantitas' => 'integer', 'subtotal' => 'decimal:2', 'harga_satuan' => 'decimal:2', 'harga_beli_satuan' => 'decimal:2', 'nilai_deposit_satuan' => 'decimal:2'];
    public function transaksi(): BelongsTo { return $this->belongsTo(Transaksi::class, 'id_transaksi', 'id_transaksi'); }
    public function barang(): BelongsTo { return $this->belongsTo(Barang::class, 'id_barang', 'id_barang'); }
}
