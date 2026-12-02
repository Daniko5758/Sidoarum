<?php

namespace App\Http\Controllers;

use App\Models\Pengguna;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PenggunaController extends Controller
{
    public function index(): View { return view('pengguna.index', ['penggunas' => Pengguna::orderBy('nama')->get(), 'pengguna' => null, 'title' => 'Pengguna | Sidoarum Mart']); }

    public function edit(Pengguna $pengguna): View
    {
        return view('pengguna.index', ['penggunas' => Pengguna::orderBy('nama')->get(), 'pengguna' => $pengguna, 'title' => 'Edit Pengguna | Sidoarum Mart']);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'nama' => ['required', 'string', 'max:100'],
            'username' => ['required', 'string', 'max:50', 'unique:pengguna,username'],
            'password' => ['required', 'string', 'min:6'],
            'role' => ['required', 'in:PEMILIK,KASIR'],
        ]);
        Pengguna::create($data);
        return back()->with('status', 'Pengguna berhasil ditambahkan.');
    }

    public function update(Request $request, Pengguna $pengguna): RedirectResponse
    {
        $data = $request->validate([
            'nama' => ['required', 'string', 'max:100'],
            'username' => ['required', 'string', 'max:50', Rule::unique('pengguna', 'username')->ignore($pengguna->getKey(), 'id_pengguna')],
            'password' => ['nullable', 'string', 'min:6'],
            'role' => ['required', 'in:PEMILIK,KASIR'],
        ]);
        if (blank($data['password'] ?? null)) unset($data['password']);
        // Jangan sampai tidak ada PEMILIK: halaman pengguna hanya bisa dibuka PEMILIK.
        if ($pengguna->role === 'PEMILIK' && $data['role'] !== 'PEMILIK' && Pengguna::where('role', 'PEMILIK')->count() <= 1) {
            return back()->with('error', 'Peran PEMILIK terakhir tidak dapat diubah. Jadikan pengguna lain sebagai PEMILIK terlebih dahulu.');
        }
        $pengguna->update($data);
        return redirect()->route('pengguna.index')->with('status', 'Pengguna berhasil diperbarui.');
    }

    public function destroy(Pengguna $pengguna): RedirectResponse
    {
        if ($pengguna->is(auth()->user())) {
            return back()->with('error', 'Akun yang sedang digunakan tidak dapat dihapus.');
        }
        if ($pengguna->transaksi()->exists()) {
            return back()->with('error', 'Pengguna tidak dapat dihapus karena sudah memiliki riwayat transaksi.');
        }
        DB::transaction(fn () => $pengguna->delete());
        return redirect()->route('pengguna.index')->with('deleted_status', 'Pengguna berhasil dihapus.');
    }
}
