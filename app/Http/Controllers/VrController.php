<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use App\Models\VrFoto;
use App\Models\VrSesi;
use App\Services\VrService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Foto training VR dan penanda vr_aktif. Semua route memakai role:PEMILIK (spec VR bagian 14). */
class VrController extends Controller
{
    public function __construct(private readonly VrService $vr)
    {
    }

    public function fotoTraining(Request $request): View
    {
        // Tanpa parameter: halaman pemandu (hanya ringkasan dan tombol Daftarkan VR). Dengan ?kelas= atau ?sesi=: mode lanjutan (manual).
        $modeManual = $request->has('kelas') || $request->has('sesi');
        $barangAktif = $this->vr->barangAktif();
        $kelas = $request->query('kelas');
        $kelas = is_string($kelas) ? $kelas : ''; // ?kelas[]=x (larik) tidak boleh membuat galat 500
        if ($kelas === '' || ! $this->vr->kelasValid($kelas)) {
            $kelas = $barangAktif->first()?->id_barang ?? $this->vr->kelasBukanProduk();
        }

        $daftarSesi = VrSesi::where('kelas', $kelas)->withCount('foto')->orderByDesc('id')->get();
        $sesiId = (int) $request->query('sesi', 0);
        $sesiAktif = $daftarSesi->firstWhere('id', $sesiId)
            ?? $daftarSesi->firstWhere('id_pengguna', $request->user()->id_pengguna)
            ?? $daftarSesi->first();

        $foto = $sesiAktif
            ? VrFoto::where('id_sesi', $sesiAktif->id)->orderBy('id')->paginate((int) config('vr.foto_per_halaman'))->withQueryString()
            : null;

        return view('vr.foto-training', [
            'title' => 'Foto Training PV | Sidoarum Mart',
            'barangAktif' => $barangAktif,
            'kelas' => $kelas,
            'bukanProduk' => $this->vr->kelasBukanProduk(),
            'daftarSesi' => $daftarSesi,
            'sesiAktif' => $sesiAktif,
            'foto' => $foto,
            'ringkasan' => $this->vr->ringkasan(),
            'modeManual' => $modeManual,
            'bukaPemandu' => ! $modeManual && $request->boolean('pemandu'),
            'pemanduBarang' => $modeManual ? [] : $this->vr->daftarPemandu(),
            'fotoUkuran' => (int) config('vr.foto_ukuran'),
            'cropRatio' => (float) config('vr.crop_ratio'),
            'jpegKualitas' => (float) config('vr.jpeg_kualitas'),
        ]);
    }

    /** POST /vr/pemandu/langkah — mulai atau lanjutkan langkah aktif pemandu untuk satu barang (sesi dan split ditentukan sistem). */
    public function langkahPemandu(Request $request): JsonResponse
    {
        $data = $request->validate(['kelas' => ['required', 'string', 'max:20']]);

        return response()->json($this->vr->jalankanPemandu($request->user(), $data['kelas']));
    }

    public function buatSesi(Request $request): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'kelas' => ['required', 'string', 'max:20'],
            'catatan' => ['nullable', 'string', 'max:255'],
            'split' => ['nullable', Rule::in(VrService::SPLIT)],
        ]);
        $sesi = $this->vr->buatSesi($request->user(), $data['kelas'], $data['catatan'] ?? null, $data['split'] ?? null);

        if ($request->expectsJson()) {
            return response()->json(['id' => $sesi->id, 'kelas' => $sesi->kelas, 'jumlah_foto' => 0, 'message' => 'Sesi baru dibuat.'], 201);
        }

        return redirect()->route('vr.foto-training.index', ['kelas' => $sesi->kelas, 'sesi' => $sesi->id])->with('status', 'Sesi baru dibuat.');
    }

    public function unggahFoto(Request $request): JsonResponse
    {
        $request->validate([
            'id_sesi' => ['required', 'integer', 'exists:vr_sesi,id'],
            'file' => ['required', 'file', 'max:'.(int) config('vr.foto_maks_kb')],
        ], [
            'id_sesi.exists' => 'Sesi tidak ditemukan.',
            'file.required' => 'Foto belum dipilih.',
            'file.max' => 'Foto tidak valid. Ambil ulang lewat tombol Ambil foto.',
        ]);
        $sesi = VrSesi::findOrFail($request->integer('id_sesi'));
        $foto = $this->vr->simpanFoto($request->user(), $sesi, $request->file('file'));

        return response()->json([
            'id' => $foto->id,
            'url_gambar' => route('vr.foto.gambar', $foto->id, false),
            'jumlah_foto_sesi' => $sesi->foto()->count(),
            'ringkasan' => $this->vr->ringkasanKelas($sesi->kelas),
        ], 201);
    }

    public function hapusFoto(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $foto = VrFoto::findOrFail($id);
        $idSesi = $foto->id_sesi;
        $kelas = $foto->kelas;
        $this->vr->hapusFoto($foto);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Foto dihapus.',
                'jumlah_foto_sesi' => VrFoto::where('id_sesi', $idSesi)->count(),
                'ringkasan' => $this->vr->ringkasanKelas($kelas),
            ]);
        }

        return redirect()->route('vr.foto-training.index', ['kelas' => $kelas, 'sesi' => $idSesi])->with('status', 'Foto dihapus.');
    }

    public function ubahSesi(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $sesi = VrSesi::findOrFail($id);
        $data = $request->validate([
            'split' => ['sometimes', 'nullable', Rule::in(VrService::SPLIT)],
            'catatan' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        $this->vr->ubahSesi($sesi, $data);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Sesi diperbarui.', 'split' => $sesi->split, 'catatan' => $sesi->catatan]);
        }

        return redirect()->route('vr.foto-training.index', ['kelas' => $sesi->kelas, 'sesi' => $sesi->id])->with('status', 'Sesi diperbarui.');
    }

    public function gambar(int $id): StreamedResponse
    {
        $foto = VrFoto::findOrFail($id);
        $disk = Storage::disk(VrService::DISK);
        abort_unless($disk->exists($foto->path), 404);

        return $disk->response($foto->path, null, ['Cache-Control' => 'private, max-age=3600']);
    }

    /** PATCH /barang/{barang}/vr — satu-satunya jalan mengubah vr_aktif (penugasan eksplisit, bukan mass assignment). */
    public function ubahVrAktif(Request $request, Barang $barang): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['vr_aktif' => ['required', 'boolean']]);
        if ($barang->jenis !== 'UMUM') {
            throw ValidationException::withMessages(['vr_aktif' => 'Hanya barang umum yang dapat memakai Pindai Visual.']);
        }

        $barang->vr_aktif = (bool) $data['vr_aktif'];
        $barang->save();
        $pesan = $barang->vr_aktif ? 'PV diaktifkan untuk '.$barang->nama_barang.'.' : 'PV dinonaktifkan untuk '.$barang->nama_barang.'.';

        if ($request->expectsJson()) {
            return response()->json(['vr_aktif' => $barang->vr_aktif, 'message' => $pesan]);
        }

        return back()->with('status', $pesan);
    }
}
