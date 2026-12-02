<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use App\Models\Pengguna;
use App\Models\VrFeedback;
use App\Services\VrFeedbackService;
use App\Services\VrService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Umpan balik ✗ dari kasir (semua peran login) dan halaman review (PEMILIK) — spec VR bagian 11 dan 14. */
class VrFeedbackController extends Controller
{
    public function __construct(private readonly VrFeedbackService $feedback, private readonly VrService $vr)
    {
    }

    /** POST /vr/feedback: multipart `file` (JPEG 224x224) + metadata. Tanpa id_barang_benar = "Lewati". */
    public function simpan(Request $request): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file'],
            'id_barang_prediksi' => ['nullable', 'string', 'max:20', Rule::exists('barang', 'id_barang')],
            'skor' => ['nullable', 'numeric', 'between:0,1'],
            'margin' => ['nullable', 'numeric', 'between:0,1'],
            'id_barang_benar' => ['nullable', 'string', 'max:20'],
            'sumber_label' => ['nullable', Rule::in(['KANDIDAT', 'CARI'])],
            'versi_model' => ['required', 'string', 'max:30'],
            'sumber_kamera' => ['nullable', Rule::in(['HP'])],
            'embedding' => ['nullable', 'string', 'max:40000'],
        ]);
        $data['embedding'] = isset($data['embedding']) ? json_decode($data['embedding'], true) : null;
        if (isset($request->embedding) && ! is_array($data['embedding'])) {
            throw ValidationException::withMessages(['embedding' => 'Embedding tidak valid.']);
        }

        $f = $this->feedback->simpan($request->user(), $request->file('file'), $data);

        return response()->json(['id' => $f->id, 'message' => 'Umpan balik tersimpan.'], 201);
    }

    public function review(): View
    {
        $dihapus = $this->feedback->bersihkanKedaluwarsa(); // cara utama pembersihan (spec 11 butir 7)
        $nama = Barang::pluck('nama_barang', 'id_barang');
        $pengguna = Pengguna::pluck('nama', 'id_pengguna');
        $kelasList = $this->vr->barangAktif()->map(fn (Barang $b): array => ['id' => $b->id_barang, 'nama' => $b->nama_barang])
            ->push(['id' => $this->vr->kelasBukanProduk(), 'nama' => 'Bukan barang Pindai Visual'])->all();

        return view('vr.review', [
            'title' => 'Review PV | Sidoarum Mart',
            'menunggu' => VrFeedback::where('status', VrFeedbackService::MENUNGGU)->orderBy('created_at')->paginate((int) config('vr.foto_per_halaman')),
            'jumlahTerverifikasi' => VrFeedback::where('status', VrFeedbackService::TERVERIFIKASI)->count(),
            'jumlahDitolak' => VrFeedback::where('status', VrFeedbackService::DITOLAK)->count(),
            'nama' => $nama,
            'pengguna' => $pengguna,
            'kelasList' => $kelasList,
            'maksPerKelas' => (int) config('vr.feedback_maks_per_kelas'),
            'dihapus' => $dihapus,
            'ttlHari' => (int) config('vr.feedback_ttl_hari'),
        ]);
    }

    public function gambar(int $id): StreamedResponse
    {
        $f = VrFeedback::findOrFail($id);
        abort_unless(Storage::disk(VrService::DISK)->exists($f->path), 404);

        return Storage::disk(VrService::DISK)->response($f->path, null, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=300']);
    }

    /** POST /vr/review/{id}: aksi setujui | koreksi | buang. */
    public function aksi(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'aksi' => ['required', Rule::in(['setujui', 'koreksi', 'buang'])],
            'id_barang_benar' => ['nullable', 'string', 'max:20'],
        ]);
        $f = VrFeedback::findOrFail($id);

        try {
            if ($data['aksi'] === 'buang') {
                $this->feedback->buang($f, $request->user());
                $pesan = 'Foto dibuang.';
            } else {
                if ($data['aksi'] === 'koreksi' && empty($data['id_barang_benar'])) {
                    throw ValidationException::withMessages(['id_barang_benar' => 'Pilih barang yang benar untuk mengoreksi.']);
                }
                [, $vektor] = $this->feedback->verifikasi($f, $request->user(), $data['aksi'] === 'koreksi' ? $data['id_barang_benar'] : null);
                $pesan = $vektor
                    ? 'Foto disimpan dan langsung membantu sistem mengenali barang ini.'
                    : 'Foto disimpan untuk latihan berikutnya.';
            }
        } catch (ValidationException $e) {
            if ($request->expectsJson()) {
                throw $e;
            }

            return back()->with('error', collect($e->errors())->flatten()->first());
        }

        return $request->expectsJson() ? response()->json(['message' => $pesan]) : back()->with('status', $pesan);
    }
}
