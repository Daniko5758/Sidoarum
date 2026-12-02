<?php

namespace App\Services;

use App\Models\Barang;
use App\Models\Pengguna;
use App\Models\Transaksi;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RestockService
{
    public function restock(Pengguna $pengguna, string $idBarang, int $quantity, ?string $kondisiDrs = null): Transaksi
    {
        return DB::transaction(function () use ($pengguna, $idBarang, $quantity, $kondisiDrs): Transaksi {
            $barang = Barang::with(['umum', 'drs'])->whereKey($idBarang)->lockForUpdate()->first();
            if (! $barang) {
                throw ValidationException::withMessages(['id_barang' => 'Barang tidak ditemukan.']);
            }
            if ($quantity < 1) {
                throw ValidationException::withMessages(['jumlah' => 'Jumlah restock harus lebih besar dari 0.']);
            }

            $nilaiDeposit = null;
            if ($barang->jenis === 'UMUM') {
                if (! $barang->umum) throw ValidationException::withMessages(['id_barang' => 'Data barang umum belum lengkap.']);
                $barang->umum->increment('stok', $quantity);
                $jenisDetail = 'BARANG_MASUK_UMUM';
                $harga = (float) $barang->umum->harga_beli;
            } else {
                if (! $barang->drs) throw ValidationException::withMessages(['id_barang' => 'Data barang DRS belum lengkap.']);
                if (! in_array($kondisiDrs, ['isi_ulang', 'kemasan'], true)) {
                    throw ValidationException::withMessages(['kondisi_drs' => 'Pilih jenis restock DRS yang akan dilakukan.']);
                }
                if ($kondisiDrs === 'isi_ulang') {
                    if ($barang->drs->stok_kosong < $quantity) {
                        throw ValidationException::withMessages(['jumlah' => "Stok kemasan kosong tidak mencukupi untuk isi ulang (tersedia: {$barang->drs->stok_kosong})."]);
                    }
                    $barang->drs->decrement('stok_kosong', $quantity);
                    $barang->drs->increment('stok_segel', $quantity);
                } else {
                    $barang->drs->increment('stok_segel', $quantity);
                    $nilaiDeposit = (float) $barang->drs->harga_deposit;
                }
                $barang->drs->update(['stok_kemasan' => (int) $barang->drs->stok_segel + (int) $barang->drs->stok_kosong]);
                $jenisDetail = 'BARANG_MASUK_DRS';
                $harga = (float) ($barang->drs->harga_beli > 0 ? $barang->drs->harga_beli : $barang->drs->harga_isi);
            }

            $transaksi = Transaksi::create([
                'id_transaksi' => 'TRX' . now()->format('ymdHis') . Str::upper(Str::random(5)),
                'id_pengguna' => $pengguna->getKey(),
                'tanggal_transaksi' => now(),
                'jenis_transaksi' => 'BARANG_MASUK',
                'total_bayar' => 0,
            ]);
            $transaksi->detail()->create([
                'id_detail_trans' => 'DTL' . now()->format('ymdHis') . Str::upper(Str::random(5)),
                'id_barang' => $barang->getKey(),
                'jenis_detail' => $jenisDetail,
                'kuantitas' => $quantity,
                'subtotal' => 0,
                'harga_satuan' => $harga,
                'nilai_deposit_satuan' => $nilaiDeposit,
            ]);

            return $transaksi;
        });
    }
}
