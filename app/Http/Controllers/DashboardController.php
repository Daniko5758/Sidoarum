<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use App\Models\Transaksi;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class DashboardController extends Controller
{
    /** Zona waktu toko. Jam di layar kasir dan sapaan dashboard sudah memakai zona ini. */
    private const ZONA_TOKO = 'Asia/Jakarta';

    public function index(): View
    {
        $barangs = Barang::with(['umum', 'drs'])->orderBy('nama_barang')->get();
        $stokMinimum = $barangs->filter(function (Barang $barang): bool {
            $stok = $barang->jenis === 'UMUM' ? $barang->umum?->stok : $barang->drs?->stok_segel;
            return $stok !== null && $stok <= $barang->batas_minimum;
        })->values();

        // "Hari ini" menurut jam toko (00:00 s.d. 23:59 WIB). Sejak 2026-11-16 zona aplikasi dan data sama (Asia/Jakarta),
        // jadi konversi di bawah tidak mengubah apa pun; dipertahankan supaya tetap benar bila config('app.timezone') diganti.
        $awalHari = Carbon::now(self::ZONA_TOKO)->startOfDay();
        $zonaData = config('app.timezone');
        $transaksiHariIni = Transaksi::with('detail')
            ->where('jenis_transaksi', 'PENJUALAN')
            ->where('tanggal_transaksi', '>=', $awalHari->copy()->setTimezone($zonaData)->toDateTimeString())
            ->where('tanggal_transaksi', '<', $awalHari->copy()->addDay()->setTimezone($zonaData)->toDateTimeString())
            ->get(['id_transaksi', 'tanggal_transaksi', 'total_bayar']);
        $nilaiPenjualan = fn (Transaksi $transaksi): float => $transaksi->detail->isEmpty()
            ? (float) $transaksi->total_bayar
            : (float) $transaksi->detail
                ->whereIn('jenis_detail', ['PENJUALAN_UMUM', 'DEPOSIT_DRS', 'TUKAR_DRS'])
                ->sum(fn ($detail) => $detail->jenis_detail === 'PENJUALAN_UMUM'
                    ? (float) $detail->subtotal
                    : round((float) $detail->harga_satuan * $detail->kuantitas, 2));
        $penjualanPerJam = $transaksiHariIni->map(fn ($transaksi) => [
            'jam' => $transaksi->tanggal_transaksi->copy()->setTimezone(self::ZONA_TOKO)->hour,
            'total' => $nilaiPenjualan($transaksi),
        ]);
        $grafikPenjualan = collect(range(0, 11))->map(function (int $blok) use ($penjualanPerJam): array {
            $mulaiJam = $blok * 2;
            $akhirJam = $mulaiJam + 1;
            return [
                'label' => str_pad((string) $mulaiJam, 2, '0', STR_PAD_LEFT),
                'total' => $penjualanPerJam->filter(fn (array $baris) => $baris['jam'] >= $mulaiJam && $baris['jam'] <= $akhirJam)->sum('total'),
            ];
        })->values();

        return view('dashboard.daily', [
            'heading' => 'Dashboard',
            'title' => 'Dashboard | Sidoarum Mart',
            'stokMinimum' => $stokMinimum,
            'totalPenjualan' => round((float) $penjualanPerJam->sum('total'), 2),
            'jumlahTransaksi' => $transaksiHariIni->count(),
            'grafikPenjualan' => $grafikPenjualan,
        ]);
    }
}
