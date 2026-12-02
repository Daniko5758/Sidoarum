<?php

namespace App\Http\Controllers;

use App\Models\Pelanggan;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PelangganController extends Controller
{
    public function index(): View
    {
        return view('pelanggan.index', [
            'pelanggans' => $this->pelangganList(),
            'pelanggan' => null,
            'title' => 'Pelanggan | Sidoarum Mart',
        ]);
    }

    public function edit(Pelanggan $pelanggan): View
    {
        return view('pelanggan.index', ['pelanggans' => $this->pelangganList(), 'pelanggan' => $pelanggan, 'title' => 'Edit Pelanggan | Sidoarum Mart']);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'nama_pelanggan' => ['required', 'string', 'max:100'],
            'no_hp' => ['required', 'string', 'regex:/^\+?[0-9]{8,15}$/', 'unique:pelanggan,no_hp'],
        ]);
        Pelanggan::create($data);
        return back()->with('status', 'Pelanggan berhasil ditambahkan.');
    }

    public function update(Request $request, Pelanggan $pelanggan): RedirectResponse
    {
        $data = $request->validate([
            'nama_pelanggan' => ['required', 'string', 'max:100'],
            'no_hp' => ['required', 'string', 'regex:/^\+?[0-9]{8,15}$/', Rule::unique('pelanggan', 'no_hp')->ignore($pelanggan->getKey(), 'id_pelanggan')],
        ]);
        $pelanggan->update($data);
        return redirect()->route('pelanggan.index')->with('status', 'Pelanggan berhasil diperbarui.');
    }

    public function destroy(Pelanggan $pelanggan): RedirectResponse
    {
        if ($pelanggan->transaksi()->exists() || $pelanggan->asetDepositAktif()->exists()) {
            return back()->with('error', 'Pelanggan tidak dapat dihapus karena masih memiliki riwayat transaksi atau deposit aktif.');
        }
        DB::transaction(fn () => $pelanggan->delete());
        return redirect()->route('pelanggan.index')->with('deleted_status', 'Pelanggan berhasil dihapus.');
    }

    private function pelangganList()
    {
        return Pelanggan::with([
            'asetDepositAktif' => fn ($query) => $query->where('kuantitas_aktif', '>', 0),
            'asetDepositAktif.master',
            'asetDepositAktif.detailTransaksi.transaksi',
        ])->withCount('transaksi')->orderBy('nama_pelanggan')->get();
    }
}
