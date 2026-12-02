<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use App\Services\RestockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class RestockController extends Controller
{
    public function create(): View
    {
        return view('restock.create', ['barangs' => Barang::with(['umum', 'drs'])->orderBy('nama_barang')->get(), 'title' => 'Restock | Sidoarum Mart']);
    }

    public function findByBarcode(Request $request): JsonResponse
    {
        $barcode = $request->string('barcode')->trim()->toString();
        $barang = Barang::where('barcode', $barcode)->first();

        if (! $barang) {
            return response()->json(['message' => 'Data barang belum terdaftar.'], 404);
        }

        return response()->json([
            'id_barang' => $barang->id_barang,
            'nama_barang' => $barang->nama_barang,
            'jenis' => $barang->jenis,
        ]);
    }

    public function store(Request $request, RestockService $service): RedirectResponse
    {
        $data = $request->validate([
            'id_barang' => ['required', 'exists:barang,id_barang'],
            'jumlah' => ['required', 'integer', 'min:1', 'max:1000000'],
            'kondisi_drs' => ['nullable', 'in:isi_ulang,kemasan'],
        ]);
        $service->restock($request->user(), $data['id_barang'], (int) $data['jumlah'], $data['kondisi_drs'] ?? null);
        return back()->with('status', 'Stok berhasil ditambahkan.');
    }
}
