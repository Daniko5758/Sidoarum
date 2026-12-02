<?php

namespace App\Http\Controllers;

use App\Models\VrModel;
use App\Services\VrModelService;
use App\Services\VrService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Halaman model VR: status, retrain, aktifkan, kembalikan. Semua route memakai role:PEMILIK (spec VR bagian 12 dan 14.1). */
class VrModelController extends Controller
{
    public function __construct(private readonly VrModelService $model, private readonly VrService $vr)
    {
    }

    public function index(): View
    {
        $this->model->segarkan();
        $python = (string) config('vr.python');

        return view('vr.model', [
            'title' => 'Model PV | Sidoarum Mart',
            'status' => $this->model->status(),
            'python_siap' => $python !== '' && is_file($python),
            'ringkasan_data' => $this->vr->ringkasan(),
            'bisa_retrain' => ! $this->model->adaBerjalan(),
            'cek' => app(\App\Services\VrCekDataService::class)->ringkasan(),
            'nama_kelas' => \App\Models\Barang::pluck('nama_barang', 'id_barang')
                ->put((string) config('vr.kelas_bukan_produk', 'BUKAN_PRODUK'), 'Bukan barang toko')
                ->all(),
        ]);
    }

    /** POST /vr/retrain: 409 bila sudah berjalan atau versi kembar, 422 bila data kurang. */
    public function retrain(Request $request): JsonResponse
    {
        try {
            $baru = $this->model->mulai($request->user());
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first() ?? 'Data foto belum cukup untuk latih ulang.'], 422);
        } catch (HttpExceptionInterface $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        }

        return response()->json([
            'ok' => true,
            'message' => $baru->status === VrModelService::BERJALAN ? 'Latih ulang dimulai.' : 'Latih ulang gagal dimulai.',
            'status' => $this->model->status(),
        ], $baru->status === VrModelService::BERJALAN ? 202 : 500);
    }

    /** GET /vr/model/status: dipolling halaman tiap 2 detik. */
    public function status(): JsonResponse
    {
        $this->model->segarkan();

        return response()->json($this->model->status());
    }

    public function aktifkan(Request $request, int $id): JsonResponse
    {
        return $this->ubah(fn (VrModel $m) => $this->model->aktifkan($m, $request->user()), $id, 'Model diaktifkan. Kasir memakai model ini pada pemuatan berikutnya.');
    }

    public function kembalikan(Request $request, int $id): JsonResponse
    {
        return $this->ubah(fn (VrModel $m) => $this->model->kembalikan($m, $request->user()), $id, 'Model dikembalikan dan diaktifkan.');
    }

    private function ubah(callable $aksi, int $id, string $pesanSukses): JsonResponse
    {
        $m = VrModel::findOrFail($id);
        try {
            $aksi($m);
        } catch (HttpExceptionInterface $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        }

        return response()->json(['ok' => true, 'message' => $pesanSukses]);
    }
}
