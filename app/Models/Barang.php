<?php

namespace App\Models;

use App\Models\Concerns\GeneratesSystemId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Barang extends Model
{
    use GeneratesSystemId;

    protected static string $idPrefix = 'BRG';

    protected $table = 'barang';
    protected $primaryKey = 'id_barang';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $fillable = ['id_barang', 'nama_barang', 'kategori_barang', 'jenis', 'batas_minimum', 'barcode'];
    // vr_aktif sengaja TIDAK di $fillable; ubah hanya lewat PATCH /barang/{barang}/vr (PEMILIK).
    protected $casts = ['batas_minimum' => 'integer', 'vr_aktif' => 'boolean'];

    public function vrFoto(): HasMany { return $this->hasMany(VrFoto::class, 'kelas', 'id_barang'); }
    public function vrSesi(): HasMany { return $this->hasMany(VrSesi::class, 'kelas', 'id_barang'); }
    public function umum(): HasOne { return $this->hasOne(BarangUmum::class, 'id_barang', 'id_barang'); }
    public function drs(): HasOne { return $this->hasOne(BarangDrs::class, 'id_barang', 'id_barang'); }
    public function detailTransaksi(): HasMany { return $this->hasMany(DetailTransaksi::class, 'id_barang', 'id_barang'); }
}
