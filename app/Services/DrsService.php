<?php

namespace App\Services;

use App\Models\AsetDepositAktif;
use App\Models\Barang;
use App\Models\Pelanggan;
use App\Models\Pengguna;
use App\Models\Transaksi;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DrsService
{
    public function deposit(Pengguna $pengguna, array $data): array
    {
        return DB::transaction(function () use ($pengguna, $data): array {
            $barang = $this->lockDrs($data['id_barang']);
            $jumlah = (int) $data['jumlah'];
            if ($barang->stok_segel < $jumlah) throw ValidationException::withMessages(['jumlah' => 'Stok segel tidak mencukupi.']);
            $pelanggan = $this->resolveCustomer($data);
            $hargaBeli = (float) ($barang->harga_beli ?? 0);
            $hargaIsi = (float) $barang->harga_isi;
            $hargaDeposit = (float) $barang->harga_deposit;
            $subtotal = round(($hargaIsi + $hargaDeposit) * $jumlah, 2);
            $transaksi = $this->createTransaction($pengguna, 'PENJUALAN', $pelanggan, $subtotal);
            $detail = $transaksi->detail()->create(['id_detail_trans' => $this->id('DTL'), 'id_barang' => $barang->id_barang, 'jenis_detail' => 'DEPOSIT_DRS', 'kuantitas' => $jumlah, 'subtotal' => $subtotal, 'harga_satuan' => $hargaIsi, 'harga_beli_satuan' => $hargaBeli, 'nilai_deposit_satuan' => $hargaDeposit]);
            $barang->decrement('stok_segel', $jumlah);
            $barang->update(['stok_kemasan' => (int) $barang->stok_segel + (int) $barang->stok_kosong]);
            AsetDepositAktif::create(['id_deposit' => $this->id('AST'), 'id_pelanggan' => $pelanggan->id_pelanggan, 'id_barang' => $barang->id_barang, 'id_detail_trans' => $detail->id_detail_trans, 'kuantitas_aktif' => $jumlah, 'tanggal_deposit' => now(), 'nilai_deposit_satuan' => $hargaDeposit]);
            return ['transaksi' => $transaksi, 'pelanggan' => $pelanggan, 'total' => $subtotal];
        });
    }

    public function tukar(Pengguna $pengguna, array $data): array
    {
        return DB::transaction(function () use ($pengguna, $data): array {
            $barang = $this->lockDrs($data['id_barang']);
            $jumlah = (int) $data['jumlah'];
            if ($barang->stok_segel < $jumlah) throw ValidationException::withMessages(['jumlah' => 'Stok segel tidak mencukupi.']);
            $hargaBeli = (float) ($barang->harga_beli ?? 0);
            $hargaIsi = (float) $barang->harga_isi;
            $subtotal = round($hargaIsi * $jumlah, 2);
            $transaksi = $this->createTransaction($pengguna, 'PENJUALAN', null, $subtotal);
            $transaksi->detail()->create(['id_detail_trans' => $this->id('DTL'), 'id_barang' => $barang->id_barang, 'jenis_detail' => 'TUKAR_DRS', 'kuantitas' => $jumlah, 'subtotal' => $subtotal, 'harga_satuan' => $hargaIsi, 'harga_beli_satuan' => $hargaBeli]);
            $barang->decrement('stok_segel', $jumlah);
            $barang->increment('stok_kosong', $jumlah);
            $barang->update(['stok_kemasan' => (int) $barang->stok_segel + (int) $barang->stok_kosong]);
            return ['transaksi' => $transaksi, 'total' => $subtotal];
        });
    }

    public function quoteRefund(array $data): array
    {
        $pelanggan = Pelanggan::find($data['id_pelanggan']);
        if (! $pelanggan) throw ValidationException::withMessages(['id_pelanggan' => 'Pelanggan tidak ditemukan.']);
        return $this->calculateRefund($pelanggan, $this->normalizeRefundItems($data['refund_items']));
    }

    public function refund(Pengguna $pengguna, array $data): array
    {
        return DB::transaction(function () use ($pengguna, $data): array {
            $pelanggan = Pelanggan::whereKey($data['id_pelanggan'])->first();
            if (! $pelanggan) throw ValidationException::withMessages(['id_pelanggan' => 'Pelanggan tidak ditemukan.']);
            $items = $this->normalizeRefundItems($data['refund_items']);
            // Urutan kunci sama seperti deposit/tukar: baris barang_drs dulu (urut id_barang), baru aset deposit.
            // Kalau terbalik, refund dan deposit pelanggan yang sama bisa saling menunggu (deadlock).
            $kunciDrs = [];
            foreach (collect($items)->sortBy('id_barang')->all() as $item) $kunciDrs[$item['id_barang']] = $this->lockDrs($item['id_barang']);
            $refund = $this->calculateRefund($pelanggan, $items, true);
            $nilaiRefund = 0.0;
            $transaksi = $this->createTransaction($pengguna, 'REFUND', $pelanggan, (float) $refund['total']);

            foreach ($refund['items'] as $item) {
                $barang = $kunciDrs[$item['id_barang']];
                $sisa = $item['jumlah'];
                $aset = AsetDepositAktif::where('id_pelanggan', $pelanggan->id_pelanggan)->where('id_barang', $barang->id_barang)->where('kuantitas_aktif', '>', 0)->orderBy('tanggal_deposit')->orderBy('id_deposit')->lockForUpdate()->get();
                $nilaiItem = 0.0;
                foreach ($aset as $deposit) {
                    if ($sisa === 0) break;
                    $diambil = min($sisa, $deposit->kuantitas_aktif);
                    $nilaiItem += $diambil * (float) $deposit->nilai_deposit_satuan;
                    $deposit->decrement('kuantitas_aktif', $diambil);
                    $sisa -= $diambil;
                }
                $nilaiRefund += $nilaiItem;
                $transaksi->detail()->create(['id_detail_trans' => $this->id('DTL'), 'id_barang' => $barang->id_barang, 'jenis_detail' => 'REFUND_DRS', 'kuantitas' => $item['jumlah'], 'subtotal' => $nilaiItem, 'harga_satuan' => 0, 'nilai_deposit_satuan' => round($nilaiItem / $item['jumlah'], 2)]);
                $barang->increment('stok_kosong', $item['jumlah']);
                $barang->update(['stok_kemasan' => (int) $barang->stok_segel + (int) $barang->stok_kosong]);
            }

            return ['transaksi' => $transaksi, 'nilai_refund' => round($nilaiRefund, 2), 'items' => $refund['items']];
        });
    }

    private function normalizeRefundItems(array $items): array
    {
        $normalized = [];
        foreach ($items as $item) {
            $idBarang = (string) ($item['id_barang'] ?? '');
            $jumlah = (int) ($item['jumlah'] ?? 0);
            if ($idBarang === '' || $jumlah < 1) continue;
            $normalized[$idBarang] = ($normalized[$idBarang] ?? 0) + $jumlah;
        }
        if ($normalized === []) throw ValidationException::withMessages(['refund_items' => 'Pilih minimal satu aset deposit untuk direfund.']);
        return collect($normalized)->map(fn (int $jumlah, string $idBarang) => ['id_barang' => $idBarang, 'jumlah' => $jumlah])->values()->all();
    }

    private function calculateRefund(Pelanggan $pelanggan, array $items, bool $lock = false): array
    {
        $total = 0.0;
        $calculated = [];
        foreach ($items as $item) {
            $query = AsetDepositAktif::where('id_pelanggan', $pelanggan->id_pelanggan)->where('id_barang', $item['id_barang'])->where('kuantitas_aktif', '>', 0)->orderBy('tanggal_deposit')->orderBy('id_deposit');
            if ($lock) $query->lockForUpdate();
            $aset = $query->get();
            if ($aset->sum('kuantitas_aktif') < $item['jumlah']) throw ValidationException::withMessages(['refund_items' => 'Jumlah refund melebihi aset deposit aktif pelanggan.']);
            $sisa = $item['jumlah'];
            $nilai = 0.0;
            foreach ($aset as $deposit) {
                if ($sisa === 0) break;
                $diambil = min($sisa, $deposit->kuantitas_aktif);
                $nilai += $diambil * (float) $deposit->nilai_deposit_satuan;
                $sisa -= $diambil;
            }
            $total += $nilai;
            $calculated[] = $item + ['nilai_refund' => round($nilai, 2)];
        }
        return ['total' => round($total, 2), 'items' => $calculated];
    }

    private function lockDrs(string $idBarang)
    {
        $barang = Barang::where('jenis', 'DRS')->whereKey($idBarang)->first();
        if (! $barang) throw ValidationException::withMessages(['id_barang' => 'Barang DRS tidak ditemukan.']);
        $drs = $barang->drs()->lockForUpdate()->first();
        if (! $drs) throw ValidationException::withMessages(['id_barang' => 'Data barang DRS belum lengkap.']);
        return $drs;
    }

    private function resolveCustomer(array $data): Pelanggan
    {
        if (! empty($data['id_pelanggan'])) {
            $pelanggan = Pelanggan::whereKey($data['id_pelanggan'])->first();
            if (! $pelanggan) throw ValidationException::withMessages(['id_pelanggan' => 'Pelanggan tidak ditemukan.']);
            return $pelanggan;
        }
        if (empty($data['nama_pelanggan']) || empty($data['no_hp'])) throw ValidationException::withMessages(['id_pelanggan' => 'Pilih pelanggan atau isi data pelanggan baru.']);
        $existing = Pelanggan::where('no_hp', $data['no_hp'])->first();
        if ($existing) return $existing;
        return Pelanggan::create(['nama_pelanggan' => $data['nama_pelanggan'], 'no_hp' => $data['no_hp']]);
    }

    private function createTransaction(Pengguna $pengguna, string $jenis, ?Pelanggan $pelanggan, float $total): Transaksi
    {
        return Transaksi::create(['id_transaksi' => $this->id('TRX'), 'id_pengguna' => $pengguna->id_pengguna, 'id_pelanggan' => $pelanggan?->id_pelanggan, 'tanggal_transaksi' => now(), 'jenis_transaksi' => $jenis, 'total_bayar' => $total]);
    }

    private function id(string $prefix): string
    {
        return $prefix . now()->format('ymdHis') . Str::upper(Str::random(5));
    }
}
