<?php

namespace App\Services;

use App\Models\Barang;
use App\Models\Pengguna;
use App\Models\Transaksi;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PenjualanService
{
    public function checkout(Pengguna $pengguna, array $cart, float $jumlahBayar): array
    {
        if ($cart === []) {
            throw ValidationException::withMessages(['checkout' => 'Keranjang masih kosong.']);
        }

        return DB::transaction(function () use ($pengguna, $cart, $jumlahBayar): array {
            $ids = array_keys($cart);
            $barangs = Barang::with('umum')->whereIn('id_barang', $ids)->lockForUpdate()->get()->keyBy('id_barang');

            if ($barangs->count() !== count($ids)) {
                $hilang = collect($ids)->reject(fn ($id) => $barangs->has((string) $id))->map(fn ($id) => $cart[$id]['name'] ?? (string) $id)->implode(', ');
                throw ValidationException::withMessages(['checkout' => "Barang berikut sudah tidak tersedia, hapus dari keranjang: {$hilang}."]);
            }

            $total = 0.0;
            $details = [];
            foreach ($cart as $idBarang => $item) {
                $barang = $barangs->get($idBarang);
                $quantity = (int) ($item['quantity'] ?? 0);

                if ($barang->jenis !== 'UMUM' || ! $barang->umum) {
                    throw ValidationException::withMessages(['checkout' => "Barang {$barang->nama_barang} bukan barang umum."]);
                }
                if ($quantity < 1) {
                    throw ValidationException::withMessages(['checkout' => "Jumlah {$barang->nama_barang} tidak valid."]);
                }
                if ($barang->umum->stok < $quantity) {
                    throw ValidationException::withMessages(['checkout' => "Stok {$barang->nama_barang} tidak mencukupi."]);
                }

                $harga = (float) $barang->umum->harga_jual;
                $subtotal = round($harga * $quantity, 2);
                $total += $subtotal;
                $details[] = compact('barang', 'quantity', 'harga', 'subtotal');
            }

            $total = round($total, 2);
            if ($jumlahBayar < $total) {
                throw ValidationException::withMessages(['jumlah_bayar' => 'Jumlah pembayaran kurang dari total transaksi.']);
            }

            $transaksi = Transaksi::create([
                'id_transaksi' => $this->id('TRX'),
                'id_pengguna' => $pengguna->getKey(),
                'tanggal_transaksi' => now(),
                'jenis_transaksi' => 'PENJUALAN',
                'total_bayar' => $total,
            ]);

            foreach ($details as $detail) {
                $transaksi->detail()->create([
                    'id_detail_trans' => $this->id('DTL'),
                    'id_barang' => $detail['barang']->getKey(),
                    'jenis_detail' => 'PENJUALAN_UMUM',
                    'kuantitas' => $detail['quantity'],
                    'subtotal' => $detail['subtotal'],
                    'harga_satuan' => $detail['harga'],
                    'harga_beli_satuan' => (float) $detail['barang']->umum->harga_beli,
                ]);
                $detail['barang']->umum->decrement('stok', $detail['quantity']);
            }

            return [
                'transaksi' => $transaksi,
                'total' => $total,
                'kembalian' => round($jumlahBayar - $total, 2),
                'items' => collect($details)->map(fn (array $detail) => [
                    'id' => $detail['barang']->id_barang,
                    'name' => $detail['barang']->nama_barang,
                    'price' => $detail['harga'],
                    'quantity' => $detail['quantity'],
                    'subtotal' => $detail['subtotal'],
                ])->values()->all(),
            ];
        });
    }

    private function id(string $prefix): string
    {
        return $prefix . now()->format('ymdHis') . Str::upper(Str::random(5));
    }
}
