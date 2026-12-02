<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Relay frame kamera HP -> laptop untuk mode VR (spec VR 10.5 dan 14.2).
 * Meniru pola sesi barcode di TransaksiController. Hanya frame terakhir yang disimpan di Cache
 * (tidak pernah ke disk). Sengaja tanpa throttle (spec VR, aturan VR).
 */
class VrScannerController extends Controller
{
    private function cacheKey(string $token): string
    {
        return "transaksi:vr-scanner:{$token}";
    }

    private function sesiMilik(string $token, Request $request): ?array
    {
        $state = Cache::get($this->cacheKey($token));

        return is_array($state) && (string) ($state['owner_id'] ?? '') === (string) $request->user()->getAuthIdentifier()
            ? $state
            : null;
    }

    private function ttl(): \DateTimeInterface
    {
        return now()->addMinutes((int) config('vr.sesi_ttl_menit'));
    }

    public function mulai(Request $request): JsonResponse
    {
        $token = Str::random(64);
        Cache::put($this->cacheKey($token), [
            'owner_id' => $request->user()->getAuthIdentifier(),
            'seq' => 0,
            'frame' => null,
            'frame_at' => null,
        ], $this->ttl());

        return response()->json([
            'phone_path' => route('transaksi.vr-scanner.phone', ['token' => $token], false),
            'poll_path' => route('transaksi.vr-scanner.poll', ['token' => $token], false),
            'close_path' => route('transaksi.vr-scanner.close', ['token' => $token], false),
        ]);
    }

    public function halamanHp(string $token, Request $request): View
    {
        abort_unless($this->sesiMilik($token, $request), 404);

        return view('transaksi.vr-scanner', [
            'token' => $token,
            'kirimPath' => route('transaksi.vr-scanner.send', ['token' => $token], false),
            'frameUkuran' => (int) config('vr.frame_ukuran'),
            'cropRatio' => (float) config('vr.crop_ratio'),
            'kirimFps' => (int) config('vr.kirim_fps'),
            'jpegKualitas' => (float) config('vr.jpeg_kualitas'),
        ]);
    }

    /** HP mengirim satu frame: badan = JPEG mentah 224x224. */
    public function kirim(string $token, Request $request): JsonResponse
    {
        $state = $this->sesiMilik($token, $request);
        abort_unless($state, 404);

        $maks = (int) config('vr.frame_maks_kb') * 1024;
        if ((int) $request->header('Content-Length', 0) > $maks) { // tolak sebelum badan dibaca
            return response()->json(['message' => 'Ukuran frame tidak valid.'], 422);
        }
        $badan = $request->getContent();
        if ($badan === '' || strlen($badan) > $maks) {
            return response()->json(['message' => 'Ukuran frame tidak valid.'], 422);
        }
        if (strncmp($badan, "\xFF\xD8\xFF", 3) !== 0) {
            return response()->json(['message' => 'Frame harus berupa JPEG.'], 422);
        }
        $info = @getimagesizefromstring($badan);
        $ukuran = (int) config('vr.frame_ukuran');
        if (! $info || $info[2] !== IMAGETYPE_JPEG || $info[0] !== $ukuran || $info[1] !== $ukuran) {
            return response()->json(['message' => "Frame harus JPEG {$ukuran}x{$ukuran}."], 422);
        }

        $state['seq'] = (int) ($state['seq'] ?? 0) + 1;
        $state['frame'] = base64_encode($badan);
        $state['frame_at'] = now()->getTimestamp();
        Cache::put($this->cacheKey($token), $state, $this->ttl());

        return response()->json(['seq' => $state['seq']]);
    }

    /** Laptop mengambil frame terbaru; 204 bila tidak ada yang lebih baru. */
    public function ambil(string $token, Request $request): JsonResponse|Response
    {
        $state = $this->sesiMilik($token, $request);
        abort_unless($state, 404);

        $after = $request->query('after', 0);
        if (! is_numeric($after) || (int) $after < 0 || (string) (int) $after !== (string) $after) {
            return response()->json(['message' => 'Parameter after harus bilangan bulat tidak negatif.'], 422);
        }

        $seq = (int) ($state['seq'] ?? 0);
        $frameAt = $state['frame_at'] ?? null;
        $kedaluwarsa = $frameAt === null || now()->getTimestamp() - (int) $frameAt > (int) config('vr.frame_ttl_detik');
        if (empty($state['frame']) || $seq <= (int) $after || $kedaluwarsa) {
            return response()->noContent();
        }

        return response()->json(['seq' => $seq, 'image' => $state['frame']]);
    }

    /** Data kartu hasil VR (spec VR 14.3): bentuk sama dengan transaksi/search ditambah vr_aktif. 404 bila bukan barang UMUM. */
    public function kartu(string $id): JsonResponse
    {
        $barang = Barang::with('umum')->where('id_barang', $id)->where('jenis', 'UMUM')->first();
        abort_unless($barang, 404);

        return response()->json([
            'id' => $barang->id_barang,
            'name' => $barang->nama_barang,
            'price' => $barang->umum ? (float) $barang->umum->harga_jual : null,
            'stock' => (int) ($barang->umum?->stok ?? 0),
            'vr_aktif' => (bool) $barang->vr_aktif,
        ]);
    }

    public function tutup(string $token, Request $request): JsonResponse
    {
        abort_unless($this->sesiMilik($token, $request), 404);
        Cache::forget($this->cacheKey($token));

        return response()->json(['message' => 'Sesi Pindai Visual sudah ditutup.']);
    }
}
