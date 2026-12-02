<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use App\Models\AsetDepositAktif;
use App\Models\Pelanggan;
use App\Models\Transaksi;
use App\Services\DrsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DrsController extends Controller
{
    public function index(Request $request): View
    {
        $barangs = Barang::with('drs')->where('jenis', 'DRS')->orderBy('nama_barang')->get();
        // Ringkasan hanya untuk tampilan (kartu angka di halaman DRS); tidak mengubah data.
        $asetAktif = AsetDepositAktif::where('kuantitas_aktif', '>', 0);
        $ringkasan = [
            'segel' => (int) $barangs->sum(fn ($barang) => $barang->drs?->stok_segel ?? 0),
            'kosong' => (int) $barangs->sum(fn ($barang) => $barang->drs?->stok_kosong ?? 0),
            'pelanggan' => (int) (clone $asetAktif)->distinct()->count('id_pelanggan'),
            'unit' => (int) (clone $asetAktif)->sum('kuantitas_aktif'),
            'nilai' => (float) (clone $asetAktif)->selectRaw('COALESCE(SUM(kuantitas_aktif * nilai_deposit_satuan), 0) as total')->value('total'),
        ];

        // Setelah form ditolak server, pelanggan yang tadi dipilih harus tampil lagi (labelnya) supaya tidak tersisa id tersembunyi tanpa label.
        $idLama = $request->old('id_pelanggan');
        $pelangganLama = is_string($idLama) && $idLama !== '' ? Pelanggan::find($idLama) : null;

        return view('drs.index', ['barangs' => $barangs, 'ringkasan' => $ringkasan, 'pelangganLama' => $pelangganLama, 'title' => 'Transaksi DRS | Sidoarum Mart']);
    }

    public function searchCustomers(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $query = trim((string) ($data['q'] ?? ''));
        if (mb_strlen($query) < 2) return response()->json(['customers' => []]);

        return response()->json(['customers' => Pelanggan::query()
            ->where('nama_pelanggan', 'like', "%{$query}%")
            ->orWhere('no_hp', 'like', "%{$query}%")
            ->orderBy('nama_pelanggan')
            ->limit(10)
            ->get(['id_pelanggan', 'nama_pelanggan', 'no_hp'])]);
    }

    public function customerAssets(Pelanggan $pelanggan): JsonResponse
    {
        $assets = AsetDepositAktif::with('master')->where('id_pelanggan', $pelanggan->id_pelanggan)
            ->where('kuantitas_aktif', '>', 0)->get()->groupBy('id_barang')->map(function ($items) {
                $first = $items->first();
                return [
                    'id_barang' => $first->id_barang,
                    'nama_barang' => $first->master?->nama_barang ?? 'Barang tidak ditemukan',
                    'kuantitas_aktif' => (int) $items->sum('kuantitas_aktif'),
                ];
            })->values();

        return response()->json(['customer' => $pelanggan->only(['id_pelanggan', 'nama_pelanggan', 'no_hp']), 'assets' => $assets]);
    }

    public function deposit(Request $request, DrsService $service): RedirectResponse
    {
        $data = $request->validate([
            'id_barang' => ['required', 'string', 'max:20', 'exists:barang,id_barang'],
            'jumlah' => ['required', 'integer', 'min:1'],
            'id_pelanggan' => ['nullable', 'string', 'max:20', 'exists:pelanggan,id_pelanggan'],
            'nama_pelanggan' => ['nullable', 'string', 'max:100', 'required_without:id_pelanggan'],
            'no_hp' => ['nullable', 'string', 'regex:/^\+?[0-9]{8,15}$/', 'required_without:id_pelanggan'],
        ]);
        $result = $service->deposit($request->user(), $data);
        return redirect()->route('drs.index')->with('drs_success', $this->successPayload('Deposit DRS', $result['transaksi'], $result['total'], 'dibayar'));
    }

    public function tukar(Request $request, DrsService $service): RedirectResponse
    {
        $data = $request->validate(['id_barang' => ['required', 'string', 'max:20', 'exists:barang,id_barang'], 'jumlah' => ['required', 'integer', 'min:1'], 'kemasan_layak' => ['accepted']]);
        $result = $service->tukar($request->user(), $data);
        return redirect()->route('drs.index')->with('drs_success', $this->successPayload('Tukar kemasan DRS', $result['transaksi'], $result['total'], 'dibayar'));
    }

    public function refund(Request $request, DrsService $service): RedirectResponse
    {
        $data = $this->validateRefund($request, true);
        $data['kemasan_layak'] = $request->boolean('kemasan_layak');
        $result = $service->refund($request->user(), $data);
        return redirect()->route('drs.index')->with('drs_success', $this->successPayload('Refund DRS', $result['transaksi'], $result['nilai_refund'], 'direfund'));
    }

    public function quoteRefund(Request $request, DrsService $service): JsonResponse
    {
        return response()->json($service->quoteRefund($this->validateRefund($request)));
    }

    public function receipt(string $idTransaksi): View
    {
        $transaksi = Transaksi::with(['pengguna', 'pelanggan', 'detail.barang'])->findOrFail($idTransaksi);
        return view('drs.receipt', compact('transaksi'));
    }

    private function validateRefund(Request $request, bool $requireLayak = false): array
    {
        if (! $request->has('refund_items') && $request->filled('id_barang')) {
            $request->merge(['refund_items' => [['id_barang' => $request->input('id_barang'), 'jumlah' => $request->input('jumlah')]]]);
        }

        $rules = [
            'id_pelanggan' => ['required', 'string', 'max:20', 'exists:pelanggan,id_pelanggan'],
            'refund_items' => ['required', 'array', 'min:1'],
            'refund_items.*.id_barang' => ['required', 'string', 'max:20', 'exists:barang,id_barang'],
            'refund_items.*.jumlah' => ['required', 'integer', 'min:1'],
        ];
        if ($requireLayak) $rules['kemasan_layak'] = ['accepted'];

        return $request->validate($rules);
    }

    private function successPayload(string $title, Transaksi $transaksi, float $total, string $verb): array
    {
        return ['title' => $title . ' berhasil', 'transaction_id' => $transaksi->id_transaksi, 'total' => $total, 'verb' => $verb, 'receipt_url' => route('drs.receipt', $transaksi->id_transaksi)];
    }
}
