<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AsetDepositAktif extends Model
{
    protected $table = 'aset_deposit_aktif';
    protected $primaryKey = 'id_deposit';
    public $incrementing = false;
    public $timestamps = false;
    protected $fillable = ['id_deposit', 'id_pelanggan', 'id_barang', 'id_detail_trans', 'kuantitas_aktif', 'tanggal_deposit', 'nilai_deposit_satuan'];
    protected $casts = ['tanggal_deposit' => 'datetime', 'kuantitas_aktif' => 'integer', 'nilai_deposit_satuan' => 'decimal:2'];
    public function pelanggan(): BelongsTo { return $this->belongsTo(Pelanggan::class, 'id_pelanggan', 'id_pelanggan'); }
    public function barang(): BelongsTo { return $this->belongsTo(BarangDrs::class, 'id_barang', 'id_barang'); }
    /** Master barang langsung (untuk menampilkan nama barang tanpa lewat tabel barang_drs). */
    public function master(): BelongsTo { return $this->belongsTo(Barang::class, 'id_barang', 'id_barang'); }
    public function detailTransaksi(): BelongsTo { return $this->belongsTo(DetailTransaksi::class, 'id_detail_trans', 'id_detail_trans'); }
}
