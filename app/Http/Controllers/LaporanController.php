<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use App\Models\DetailTransaksi;
use App\Models\Transaksi;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LaporanController extends Controller
{
    /** Zona waktu toko. Tanggal filter dan jam yang ditampilkan mengikuti jam toko (WIB), sama dengan jam di layar kasir. */
    private const ZONA_TOKO = 'Asia/Jakarta';

    public function penjualan(Request $request): View
    {
        [$mulai, $sampai] = $this->periode($request);
        [$awal, $akhir] = $this->batasWaktu($mulai, $sampai);
        $transactions = Transaksi::with([
            'pengguna',
            'detail' => fn ($query) => $query->where('jenis_detail', 'PENJUALAN_UMUM')->with('barang.umum'),
        ])->where('jenis_transaksi', 'PENJUALAN')
            ->where('tanggal_transaksi', '>=', $awal)
            ->where('tanggal_transaksi', '<', $akhir)
            ->whereHas('detail', fn ($query) => $query->where('jenis_detail', 'PENJUALAN_UMUM'))
            ->latest('tanggal_transaksi')
            ->get();

        foreach ($transactions as $transaksi) {
            foreach ($transaksi->detail as $detail) {
                $hargaBeli = (float) ($detail->harga_beli_satuan ?? $detail->barang?->umum?->harga_beli ?? 0);
                $detail->setAttribute('harga_beli_efektif', $hargaBeli);
                $detail->setAttribute('laba', round(((float) $detail->harga_satuan - $hargaBeli) * $detail->kuantitas, 2));
            }
            $transaksi->setAttribute('laba', round((float) $transaksi->detail->sum('laba'), 2));
        }

        return view('laporan.penjualan', $this->dataPeriode($mulai, $sampai) + $this->dataPreset($mulai, $sampai) + [
            'transactions' => $transactions,
            'total' => $transactions->sum('total_bayar'),
            'laba' => round((float) $transactions->sum('laba'), 2),
            'kuantitas' => $transactions->sum(fn ($transaksi) => $transaksi->detail->sum('kuantitas')),
            'transaksiCount' => $transactions->count(),
            'title' => 'Laporan Penjualan | Sidoarum Mart',
        ]);
    }

    /**
     * Analisis perputaran barang UMUM pada periode: fast, medium, slow moving, dan barang yang tidak terjual.
     * Ukuran = jumlah terjual (seri: nilai penjualan, lalu nama). Dari barang yang terjual, sepertiga teratas = Fast,
     * sepertiga terbawah = Slow, sisanya Medium. Barang DRS tidak dihitung (dilaporkan terpisah di laporan DRS).
     */
    public function analisis(Request $request): View
    {
        [$mulai, $sampai] = $this->periode($request);
        [$awal, $akhir] = $this->batasWaktu($mulai, $sampai);

        $agregat = DetailTransaksi::query()
            ->join('transaksi', 'transaksi.id_transaksi', '=', 'detail_transaksi.id_transaksi')
            ->where('transaksi.jenis_transaksi', 'PENJUALAN')
            ->where('detail_transaksi.jenis_detail', 'PENJUALAN_UMUM')
            ->where('transaksi.tanggal_transaksi', '>=', $awal)
            ->where('transaksi.tanggal_transaksi', '<', $akhir)
            ->groupBy('detail_transaksi.id_barang')
            ->selectRaw('detail_transaksi.id_barang as id_barang, SUM(detail_transaksi.kuantitas) as terjual, SUM(detail_transaksi.subtotal) as nilai, COUNT(DISTINCT detail_transaksi.id_transaksi) as frekuensi')
            ->get()
            ->keyBy('id_barang');

        $baris = Barang::with('umum')->where('jenis', 'UMUM')->get()->map(fn (Barang $barang) => [
            'barang' => $barang,
            'terjual' => (int) ($agregat[$barang->id_barang]->terjual ?? 0),
            'nilai' => (float) ($agregat[$barang->id_barang]->nilai ?? 0),
            'frekuensi' => (int) ($agregat[$barang->id_barang]->frekuensi ?? 0),
            'stok' => (int) ($barang->umum?->stok ?? 0),
        ])->sort(fn ($a, $b) => [$b['terjual'], $b['nilai'], $a['barang']->nama_barang] <=> [$a['terjual'], $a['nilai'], $b['barang']->nama_barang])->values();

        $terjual = $baris->where('terjual', '>', 0)->count();
        $dataCukup = $terjual >= 3;
        $sepertiga = intdiv($terjual, 3);
        $totalNilai = $baris->sum('nilai');
        $baris = $baris->map(function (array $b, int $i) use ($terjual, $dataCukup, $sepertiga, $totalNilai) {
            $b['peringkat'] = $b['terjual'] > 0 ? $i + 1 : null;
            $b['kontribusi'] = $totalNilai > 0 ? $b['nilai'] / $totalNilai * 100 : 0;
            $b['status'] = match (true) {
                $b['terjual'] === 0 => 'TIDAK_TERJUAL',
                ! $dataCukup => null,
                $i < $sepertiga => 'FAST',
                $i >= $terjual - $sepertiga => 'SLOW',
                default => 'MEDIUM',
            };

            return $b;
        });

        return view('laporan.analisis', $this->dataPeriode($mulai, $sampai) + $this->dataPreset($mulai, $sampai) + [
            'baris' => $baris,
            'dataCukup' => $dataCukup,
            'jumlahFast' => $baris->where('status', 'FAST')->count(),
            'jumlahSlow' => $baris->where('status', 'SLOW')->count(),
            'jumlahTidakTerjual' => $baris->where('status', 'TIDAK_TERJUAL')->count(),
            'title' => 'Analisis Barang | Sidoarum Mart',
        ]);
    }

    public function drs(Request $request): View
    {
        [$mulai, $sampai] = $this->periode($request);
        [$awal, $akhir] = $this->batasWaktu($mulai, $sampai);
        $jenis = ['DEPOSIT_DRS', 'TUKAR_DRS', 'REFUND_DRS'];
        $transactions = Transaksi::with(['pengguna', 'pelanggan', 'detail.barang.drs'])->where('tanggal_transaksi', '>=', $awal)->where('tanggal_transaksi', '<', $akhir)->whereHas('detail', fn ($query) => $query->whereIn('jenis_detail', $jenis))->latest('tanggal_transaksi')->get();
        $rows = $transactions->flatMap(fn ($transaksi) => $transaksi->detail->whereIn('jenis_detail', $jenis)->map(function ($detail) use ($transaksi): array {
            $isPenjualanIsi = in_array($detail->jenis_detail, ['DEPOSIT_DRS', 'TUKAR_DRS'], true);
            $hargaBeli = (float) ($detail->harga_beli_satuan ?? $detail->barang?->drs?->harga_beli ?? 0);
            $penjualanIsi = $isPenjualanIsi ? round((float) $detail->harga_satuan * $detail->kuantitas, 2) : 0.0;
            $labaIsi = $isPenjualanIsi ? round(((float) $detail->harga_satuan - $hargaBeli) * $detail->kuantitas, 2) : 0.0;
            $nilaiDeposit = match ($detail->jenis_detail) {
                'DEPOSIT_DRS' => round((float) ($detail->nilai_deposit_satuan !== null ? $detail->nilai_deposit_satuan * $detail->kuantitas : (float) $detail->subtotal - $penjualanIsi), 2),
                'REFUND_DRS' => -round((float) $detail->subtotal, 2),
                default => 0.0,
            };

            return [
                'tanggal' => $transaksi->tanggal_transaksi->copy()->setTimezone(self::ZONA_TOKO),
                'id_transaksi' => $transaksi->id_transaksi,
                'jenis' => $detail->jenis_detail,
                'pelanggan' => $transaksi->pelanggan?->nama_pelanggan ?? '-',
                'barang' => $detail->barang->nama_barang,
                'kuantitas' => $detail->kuantitas,
                'penjualan_isi' => $penjualanIsi,
                'laba_isi' => $labaIsi,
                'nilai_deposit' => $nilaiDeposit,
                'nilai' => $detail->jenis_detail === 'REFUND_DRS' ? -(float) $detail->subtotal : (float) $detail->subtotal,
            ];
        }));

        return view('laporan.drs', $this->dataPeriode($mulai, $sampai) + $this->dataPreset($mulai, $sampai) + [
            'rows' => $rows,
            'penjualanIsi' => round((float) $rows->sum('penjualan_isi'), 2),
            'labaIsi' => round((float) $rows->sum('laba_isi'), 2),
            'totalDeposit' => round((float) $rows->sum('nilai_deposit'), 2),
            'totalRefund' => round((float) $rows->where('jenis', 'REFUND_DRS')->sum(fn ($r) => abs((float) $r['nilai_deposit'])), 2),
            'total' => round((float) $rows->sum('nilai'), 2),
            'kuantitas' => $rows->sum('kuantitas'),
            'transaksiCount' => $transactions->count(),
            'title' => 'Laporan DRS | Sidoarum Mart',
        ]);
    }

    private function periode(Request $request): array
    {
        $data = $request->validate([
            'mulai' => ['nullable', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d'],
        ], [
            'mulai.date_format' => 'Tanggal mulai bukan tanggal yang valid.',
            'sampai.date_format' => 'Tanggal sampai bukan tanggal yang valid.',
        ]);
        $sekarang = Carbon::now(self::ZONA_TOKO);
        $mulai = $data['mulai'] ?? $sekarang->copy()->startOfMonth()->toDateString();
        $sampai = $data['sampai'] ?? $sekarang->toDateString();
        // Dicek setelah nilai bawaan dipakai, supaya periode terbalik juga tertangkap saat salah satu kolom kosong.
        if ($sampai < $mulai) {
            throw ValidationException::withMessages(['sampai' => 'Tanggal sampai harus sama dengan atau setelah tanggal mulai.']);
        }
        return [$mulai, $sampai];
    }

    /** Batas waktu [awal, akhir) untuk tanggal_transaksi: hari pertama pukul 00:00 s.d. sebelum 00:00 hari sesudah hari terakhir (jam toko), dalam zona penyimpanan data. */
    private function batasWaktu(string $mulai, string $sampai): array
    {
        $zonaData = config('app.timezone');
        return [
            Carbon::createFromFormat('!Y-m-d', $mulai, self::ZONA_TOKO)->setTimezone($zonaData)->toDateTimeString(),
            Carbon::createFromFormat('!Y-m-d', $sampai, self::ZONA_TOKO)->addDay()->setTimezone($zonaData)->toDateTimeString(),
        ];
    }

    private function dataPeriode(string $mulai, string $sampai): array
    {
        return ['mulai' => $mulai, 'sampai' => $sampai];
    }

    /**
     * Tombol periode cepat, dihitung dari hari ini (jam toko) saat laporan dibuka: hari ini, 7 hari terakhir
     * (hari ini dan 6 hari sebelumnya), dan bulan ini (tanggal 1 sampai hari ini). Hanya satu tombol yang menyala.
     */
    private function dataPreset(string $mulai, string $sampai): array
    {
        $hariIni = Carbon::now(self::ZONA_TOKO);
        $akhir = $hariIni->toDateString();
        $preset = [
            ['label' => 'Hari ini', 'mulai' => $akhir],
            ['label' => '7 hari terakhir', 'mulai' => $hariIni->copy()->subDays(6)->toDateString()],
            ['label' => 'Bulan ini', 'mulai' => $hariIni->copy()->startOfMonth()->toDateString()],
        ];
        $sudahAktif = false;
        foreach ($preset as &$item) {
            $item['sampai'] = $akhir;
            $item['aktif'] = ! $sudahAktif && $item['mulai'] === $mulai && $akhir === $sampai;
            $sudahAktif = $sudahAktif || $item['aktif'];
        }

        return ['preset' => $preset];
    }
}
