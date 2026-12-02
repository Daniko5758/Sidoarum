<?php

namespace App\Models;

use App\Models\Concerns\GeneratesSystemId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Pelanggan extends Model
{
    use GeneratesSystemId;

    protected static string $idPrefix = 'CUS';
    protected $table = 'pelanggan';
    protected $primaryKey = 'id_pelanggan';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $fillable = ['id_pelanggan', 'no_hp', 'nama_pelanggan'];
    public function transaksi(): HasMany { return $this->hasMany(Transaksi::class, 'id_pelanggan', 'id_pelanggan'); }
    public function asetDepositAktif(): HasMany { return $this->hasMany(AsetDepositAktif::class, 'id_pelanggan', 'id_pelanggan'); }
}
