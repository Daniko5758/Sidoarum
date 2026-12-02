<?php

namespace App\Http\Controllers;

use App\Services\VrCekDataService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Pemeriksaan data sebelum latih ulang (Tahap B pemandu foto training). Semua route memakai role:PEMILIK. */
class VrCekDataController extends Controller
{
    public function __construct(private readonly VrCekDataService $cek)
    {
    }

    /** POST /vr/cek-data — mulai pemeriksaan; `kelas` (opsional) = barang yang sedang didaftarkan. */
    public function mulai(Request $request): JsonResponse
    {
        $data = $request->validate(['kelas' => ['nullable', 'string', 'max:20']]);
        try {
            return response()->json($this->cek->mulai($request->user(), $data['kelas'] ?? null), 202);
        } catch (HttpException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        }
    }

    /** GET /vr/cek-data/status — status proses dan, bila selesai, hasil pemeriksaan. */
    public function status(): JsonResponse
    {
        return response()->json($this->cek->status());
    }
}
