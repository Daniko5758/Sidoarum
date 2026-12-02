<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use App\Models\KategoriBarang;
use App\Services\VrService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class BarangController extends Controller
{
    public function index(VrService $vr): View
    {
        $kategoriTerpilih = (string) request('kategori', '');
        $jenisTerpilih = request('jenis') === 'DRS' ? 'DRS' : 'UMUM';
        $vrHitung = $vr->hitung();
        $barangs = Barang::with(['umum', 'drs'])
            ->where('jenis', $jenisTerpilih)
            ->when($kategoriTerpilih !== '', fn ($query) => $query->where('kategori_barang', $kategoriTerpilih))
            ->orderBy('nama_barang')
            ->get();

        return view('barang.index', [
            'barangs' => $barangs,
            'kategoris' => KategoriBarang::orderBy('nama_kategori')->get(),
            'kategoriTerpilih' => $kategoriTerpilih,
            'jenisTerpilih' => $jenisTerpilih,
            'vrInfo' => $barangs->mapWithKeys(fn (Barang $barang): array => [$barang->id_barang => [
                'foto' => $vrHitung[$barang->id_barang]['foto'] ?? 0,
                'sesi' => $vrHitung[$barang->id_barang]['sesi'] ?? 0,
                'status' => $vr->status((bool) $barang->vr_aktif, $vrHitung[$barang->id_barang]['foto'] ?? 0, $vrHitung[$barang->id_barang]['sesi'] ?? 0),
            ]])->all(),
            'title' => 'Produk | Sidoarum Mart',
        ]);
    }

    public function create(): View
    {
        return view('barang.create', ['title' => 'Tambah Produk | Sidoarum Mart', 'barang' => null, 'kategoris' => KategoriBarang::orderBy('nama_kategori')->get()]);
    }

    public function edit(Barang $barang): View
    {
        $barang->load(['umum', 'drs']);
        return view('barang.create', ['title' => 'Edit Produk | Sidoarum Mart', 'barang' => $barang, 'kategoris' => KategoriBarang::orderBy('nama_kategori')->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'nama_barang' => ['required', 'string', 'max:100'],
            'kategori_barang' => ['required', 'string', 'max:50', Rule::exists('kategori_barang', 'nama_kategori')],
            'jenis' => ['required', 'in:UMUM,DRS'],
            'batas_minimum' => ['required', 'integer', 'min:0', 'max:1000000'],
            'barcode' => ['nullable', 'string', 'max:100', 'unique:barang,barcode'],
            'harga_beli' => ['required_if:jenis,UMUM', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'margin' => ['nullable', 'numeric'],
            'harga_jual' => ['required_if:jenis,UMUM', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'stok' => ['required_if:jenis,UMUM', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'harga_beli_isi' => ['required_if:jenis,DRS', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'harga_isi' => ['required_if:jenis,DRS', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'harga_deposit' => ['required_if:jenis,DRS', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'stok_segel' => ['required_if:jenis,DRS', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'stok_kosong' => ['required_if:jenis,DRS', 'nullable', 'integer', 'min:0', 'max:1000000'],
        ]);

        DB::transaction(function () use ($data): void {
            $barang = Barang::create(collect($data)->only(['nama_barang', 'kategori_barang', 'jenis', 'batas_minimum', 'barcode'])->all());
            $this->syncJenisData($barang, $data);
        });

        return redirect()->route('barang.index')->with('status', 'Produk berhasil ditambahkan.');
    }

    public function update(Request $request, Barang $barang): RedirectResponse
    {
        $data = $request->validate([
            'nama_barang' => ['required', 'string', 'max:100'],
            'kategori_barang' => ['required', 'string', 'max:50', Rule::exists('kategori_barang', 'nama_kategori')],
            'jenis' => ['required', 'in:UMUM,DRS'],
            'batas_minimum' => ['required', 'integer', 'min:0', 'max:1000000'],
            'barcode' => ['nullable', 'string', 'max:100', Rule::unique('barang', 'barcode')->ignore($barang->getKey(), 'id_barang')],
            'harga_beli' => ['required_if:jenis,UMUM', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'margin' => ['nullable', 'numeric'],
            'harga_jual' => ['required_if:jenis,UMUM', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'stok' => ['required_if:jenis,UMUM', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'harga_beli_isi' => ['required_if:jenis,DRS', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'harga_isi' => ['required_if:jenis,DRS', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'harga_deposit' => ['required_if:jenis,DRS', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'stok_segel' => ['required_if:jenis,DRS', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'stok_kosong' => ['required_if:jenis,DRS', 'nullable', 'integer', 'min:0', 'max:1000000'],
        ]);

        // Jenis tidak boleh diubah bila barang sudah punya riwayat: baris DRS (aset deposit) atau data harga lama jadi yatim.
        if ($data['jenis'] !== $barang->jenis && $barang->detailTransaksi()->exists()) {
            throw ValidationException::withMessages(['jenis' => 'Jenis produk tidak dapat diubah karena sudah digunakan dalam transaksi.']);
        }

        DB::transaction(function () use ($barang, $data): void {
            $barang->update(collect($data)->only(['nama_barang', 'kategori_barang', 'jenis', 'batas_minimum', 'barcode'])->all());
            $this->syncJenisData($barang->refresh(), $data);
            // Barang DRS tidak masuk VR: kembalikan penanda ke false (penugasan eksplisit, bukan mass assignment).
            if ($barang->jenis === 'DRS' && $barang->vr_aktif) {
                $barang->vr_aktif = false;
                $barang->save();
            }
        });

        return redirect()->route('barang.index')->with('status', 'Produk berhasil diperbarui.');
    }

    public function destroy(Barang $barang, VrService $vr): RedirectResponse
    {
        if ($barang->detailTransaksi()->exists()) {
            return back()->with('error', 'Produk tidak dapat dihapus karena sudah digunakan dalam transaksi.');
        }

        $berkasVr = [];
        DB::transaction(function () use ($barang, $vr, &$berkasVr): void {
            $berkasVr = $vr->hapusDataBarang($barang->id_barang);
            $barang->umum()->delete();
            $barang->drs()->delete();
            $barang->delete();
        });
        $vr->hapusBerkas($berkasVr); // file foto dihapus sesudah commit

        return redirect()->route('barang.index')->with('deleted_status', 'Produk berhasil dihapus.');
    }

    private function syncJenisData(Barang $barang, array $data): void
    {
        if ($barang->jenis === 'UMUM') {
            $barang->drs()->delete();
            $barang->umum()->updateOrCreate([], [
                'harga_beli' => $data['harga_beli'],
                'harga_jual' => $data['harga_jual'],
                'margin' => $this->calculateMarginPercentage($data['harga_beli'], $data['harga_jual']),
                'stok' => $data['stok'],
            ]);
            return;
        }

        $barang->umum()->delete();
        $stokSegel = (int) $data['stok_segel'];
        $stokKosong = (int) $data['stok_kosong'];
        $barang->drs()->updateOrCreate([], [
            'harga_beli' => $data['harga_beli_isi'] ?? $data['harga_beli'] ?? $barang->drs?->harga_beli ?? 0,
            'harga_isi' => $data['harga_isi'],
            'harga_deposit' => $data['harga_deposit'],
            'stok_segel' => $stokSegel,
            'stok_kosong' => $stokKosong,
            'stok_kemasan' => $stokSegel + $stokKosong,
        ]);
    }

    private function calculateMarginPercentage(float|int|string $hargaBeli, float|int|string $hargaJual): float
    {
        $hargaBeli = (float) $hargaBeli;
        if ($hargaBeli === 0.0) {
            return 0.0;
        }

        return round((((float) $hargaJual - $hargaBeli) / $hargaBeli) * 100, 2);
    }
}
