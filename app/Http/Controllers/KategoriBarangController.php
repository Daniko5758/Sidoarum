<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use App\Models\KategoriBarang;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class KategoriBarangController extends Controller
{
    public function index(): View
    {
        return view('kategori_barang.index', [
            'kategoris' => KategoriBarang::withCount('barang')->orderBy('nama_kategori')->get(),
            'title' => 'Kategori Produk | Sidoarum Mart',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'nama_kategori' => ['required', 'string', 'max:50', 'unique:kategori_barang,nama_kategori'],
        ]);

        KategoriBarang::create($data);

        return redirect()->route('barang.kategori.index')->with('status', 'Kategori berhasil ditambahkan.');
    }

    public function edit(KategoriBarang $kategori): View
    {
        return view('kategori_barang.edit', [
            'kategori' => $kategori,
            'title' => 'Edit Kategori | Sidoarum Mart',
        ]);
    }

    public function update(Request $request, KategoriBarang $kategori): RedirectResponse
    {
        $data = $request->validate([
            'nama_kategori' => [
                'required',
                'string',
                'max:50',
                Rule::unique('kategori_barang', 'nama_kategori')->ignore($kategori->getKey()),
            ],
        ]);

        $namaLama = $kategori->nama_kategori;
        DB::transaction(function () use ($kategori, $data, $namaLama): void {
            $kategori->update($data);
            Barang::where('kategori_barang', $namaLama)->update(['kategori_barang' => $data['nama_kategori']]);
        });

        return redirect()->route('barang.kategori.index')->with('status', 'Kategori berhasil diperbarui dan data barang terkait sudah disesuaikan.');
    }

    public function destroy(KategoriBarang $kategori): RedirectResponse
    {
        $jumlahBarang = $kategori->barang()->count();
        if ($jumlahBarang > 0) {
            return back()->with('error', "Kategori \"{$kategori->nama_kategori}\" tidak dapat dihapus karena masih digunakan oleh {$jumlahBarang} barang. Ubah kategori barang tersebut terlebih dahulu.");
        }

        $kategori->delete();

        return redirect()->route('barang.kategori.index')->with('deleted_status', 'Kategori berhasil dihapus.');
    }
}
