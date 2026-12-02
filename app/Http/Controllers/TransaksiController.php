<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use App\Models\Transaksi;
use App\Services\PenjualanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TransaksiController extends Controller
{
    private function barcodeScannerCacheKey(string $token): string
    {
        return "transaksi:barcode-scanner:{$token}";
    }

    private function ownedBarcodeScannerSession(string $token, Request $request): ?array
    {
        $state = Cache::get($this->barcodeScannerCacheKey($token));

        return is_array($state) && (string) ($state['owner_id'] ?? '') === (string) $request->user()->getAuthIdentifier()
            ? $state
            : null;
    }

    // Sesi scanner HP bertahan antar-scan. Kamera HP hanya menyala bila laptop "mengaktifkan" (arm) sesi;
    // status aktif dan denyut HP disimpan di key terpisah agar tidak menimpa `barcode` pada state utama.
    private function barcodeScannerAktifKey(string $token): string
    {
        return $this->barcodeScannerCacheKey($token).':aktif';
    }

    private function barcodeScannerHpKey(string $token): string
    {
        return $this->barcodeScannerCacheKey($token).':hp';
    }

    private function barcodeScannerTtl(): \DateTimeInterface
    {
        return now()->addMinutes(120);
    }

    public function startBarcodeScanner(Request $request): JsonResponse
    {
        $token = Str::random(64);
        Cache::put($this->barcodeScannerCacheKey($token), [
            'owner_id' => $request->user()->getAuthIdentifier(),
            'barcode' => null,
            'antrian' => [],
        ], $this->barcodeScannerTtl());

        return response()->json([
            'phone_path' => route('transaksi.barcode-scanner.phone', ['token' => $token], false),
            'poll_path' => route('transaksi.barcode-scanner.poll', ['token' => $token], false),
            'close_path' => route('transaksi.barcode-scanner.close', ['token' => $token], false),
            'arm_path' => route('transaksi.barcode-scanner.arm', ['token' => $token], false),
        ]);
    }

    /** Laptop mengaktifkan (aktif=1) atau menonaktifkan (aktif=0) kamera HP selama menu Scan barcode terbuka. */
    public function armBarcodeScanner(string $token, Request $request): JsonResponse
    {
        $data = $request->validate(['aktif' => ['required', 'boolean']]);
        $state = $this->ownedBarcodeScannerSession($token, $request);
        abort_unless($state, 404);

        if ($data['aktif']) {
            // Sesi diaktifkan: buang hasil lama yang belum terambil dan perpanjang masa sesi.
            $state['barcode'] = null;
            $state['antrian'] = [];
            Cache::put($this->barcodeScannerCacheKey($token), $state, $this->barcodeScannerTtl());
            Cache::put($this->barcodeScannerAktifKey($token), true, $this->barcodeScannerTtl());
        } else {
            Cache::forget($this->barcodeScannerAktifKey($token));
        }

        return response()->json(['aktif' => (bool) $data['aktif']]);
    }

    /** Dipanggil HP berkala: melaporkan bahwa HP terhubung dan menanyakan apakah kamera harus menyala. */
    public function stateBarcodeScanner(string $token, Request $request): JsonResponse
    {
        abort_unless($this->ownedBarcodeScannerSession($token, $request), 404);
        Cache::put($this->barcodeScannerHpKey($token), now()->getTimestamp(), $this->barcodeScannerTtl());

        return response()->json(['aktif' => (bool) Cache::get($this->barcodeScannerAktifKey($token), false)]);
    }

    public function barcodeScanner(string $token, Request $request): View
    {
        abort_unless($this->ownedBarcodeScannerSession($token, $request), 404);

        return view('transaksi.barcode-scanner', [
            'token' => $token,
            'receivePath' => route('transaksi.barcode-scanner.receive', ['token' => $token], false),
            'statePath' => route('transaksi.barcode-scanner.state', ['token' => $token], false),
        ]);
    }

    public function receiveBarcodeScannerResult(string $token, Request $request): JsonResponse
    {
        $data = $request->validate(['barcode' => ['required', 'string', 'max:100']]);
        $state = $this->ownedBarcodeScannerSession($token, $request);
        abort_unless($state, 404);
        abort_unless(Cache::get($this->barcodeScannerAktifKey($token), false), 409, 'Scanner belum diaktifkan dari laptop. Tekan Scan barcode di laptop.');

        $barcode = trim($data['barcode']);
        $antrian = is_array($state['antrian'] ?? null) ? $state['antrian'] : [];
        if ($antrian === [] && ! empty($state['barcode'])) {
            $antrian[] = $state['barcode'];
        }
        $antrian[] = $barcode;
        $state['antrian'] = $antrian;
        $state['barcode'] = $antrian[0];
        Cache::put($this->barcodeScannerCacheKey($token), $state, $this->barcodeScannerTtl());
        // Sesi tetap aktif selama menu Scan barcode di laptop belum ditutup.
        Cache::put($this->barcodeScannerAktifKey($token), true, $this->barcodeScannerTtl());

        return response()->json(['message' => 'Barcode dikirim ke POS.']);
    }

    public function pollBarcodeScanner(string $token, Request $request): JsonResponse
    {
        $state = $this->ownedBarcodeScannerSession($token, $request);
        abort_unless($state, 404);

        $antrian = is_array($state['antrian'] ?? null) ? $state['antrian'] : [];
        if ($antrian === [] && ($state['barcode'] ?? null) !== null) {
            $antrian = [$state['barcode']];
        }
        $barcode = array_shift($antrian);
        if ($barcode !== null) {
            $state['antrian'] = array_values($antrian);
            $state['barcode'] = $state['antrian'][0] ?? null;
            Cache::put($this->barcodeScannerCacheKey($token), $state, $this->barcodeScannerTtl());
        }

        $hpAt = (int) Cache::get($this->barcodeScannerHpKey($token), 0);

        return response()->json([
            'barcode' => $barcode,
            'hp_terhubung' => $hpAt > 0 && now()->getTimestamp() - $hpAt <= 5,
        ]);
    }

    public function closeBarcodeScanner(string $token, Request $request): JsonResponse
    {
        abort_unless($this->ownedBarcodeScannerSession($token, $request), 404);
        Cache::forget($this->barcodeScannerCacheKey($token));
        Cache::forget($this->barcodeScannerAktifKey($token));
        Cache::forget($this->barcodeScannerHpKey($token));

        return response()->json(['message' => 'Sesi scanner ditutup.']);
    }

    public function create(Request $request): View
    {
        $query = Barang::with('umum')->where('jenis', 'UMUM')->orderBy('nama_barang');
        if ($request->filled('q')) {
            $search = $request->string('q')->toString();
            $query->where(fn ($builder) => $builder
                ->where('nama_barang', 'like', "%{$search}%")
                ->orWhere('id_barang', 'like', "%{$search}%")
                ->orWhere('barcode', 'like', "%{$search}%"));
        }

        $cart = session('cart_transaksi', []);
        $cartStocks = Barang::with('umum')->whereIn('id_barang', array_keys($cart))->get()->keyBy('id_barang');

        // Harga di session bisa sudah usang (pemilik mengubah harga); checkout memakai harga terbaru, jadi tampilkan itu.
        foreach ($cart as $idBarang => $item) {
            $terbaru = $cartStocks->get($idBarang);
            if ($terbaru?->umum) {
                $cart[$idBarang]['name'] = $terbaru->nama_barang;
                $cart[$idBarang]['price'] = (float) $terbaru->umum->harga_jual;
            }
        }

        return view('transaksi.create', [
            'barangs' => $query->get(),
            'cart' => $cart,
            'cartStocks' => $cartStocks,
            'title' => 'Transaksi | Sidoarum Mart',
        ]);
    }

    public function search(Request $request): JsonResponse
    {
        $query = Barang::with('umum')->where('jenis', 'UMUM')->orderBy('nama_barang');
        $search = $request->string('q')->toString();

        if ($search !== '') {
            $query->where(fn ($builder) => $builder
                ->where('nama_barang', 'like', "%{$search}%")
                ->orWhere('id_barang', 'like', "%{$search}%")
                ->orWhere('barcode', 'like', "%{$search}%"));
        }

        $products = $query->get()->map(fn (Barang $barang) => [
            'id' => $barang->id_barang,
            'name' => $barang->nama_barang,
            'price' => (float) $barang->umum?->harga_jual,
            'stock' => (int) ($barang->umum?->stok ?? 0),
        ])->values();

        return response()->json(['products' => $products, 'count' => $products->count()]);
    }

    public function addToCart(Request $request): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['id_barang' => ['required', 'exists:barang,id_barang'], 'jumlah' => ['required', 'integer', 'min:1']]);
        $cart = session('cart_transaksi', []);
        $barang = Barang::with('umum')->where('jenis', 'UMUM')->find($data['id_barang']);
        if (! $barang) return $this->errorResponse($request, 'id_barang', 'Barang ini tidak dijual lewat kasir umum.', $cart);
        if (! $barang->umum) return $this->errorResponse($request, 'id_barang', 'Data harga barang belum lengkap.', $cart);
        $current = (int) ($cart[$barang->id_barang]['quantity'] ?? 0);
        $requested = $current + (int) $data['jumlah'];
        if ($requested > $barang->umum->stok) {
            return $this->errorResponse($request, 'jumlah', "Jumlah melebihi stok {$barang->nama_barang} yang tersedia ({$barang->umum->stok}).", $cart);
        }
        $cart[$barang->id_barang] = ['name' => $barang->nama_barang, 'price' => (float) $barang->umum->harga_jual, 'quantity' => $current + (int) $data['jumlah']];
        session(['cart_transaksi' => $cart]);
        if ($request->expectsJson()) {
            return response()->json($this->cartPayload($cart) + ['message' => 'Barang ditambahkan ke keranjang.']);
        }
        return back()->with('status', 'Barang ditambahkan ke keranjang.');
    }

    /** Barcode hasil scan HP: cari barang UMUM dengan barcode persis sama lalu masukkan 1 ke keranjang. */
    public function addByBarcode(Request $request): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['barcode' => ['required', 'string', 'max:100']]);
        $barcode = trim($data['barcode']);
        $barang = Barang::where('jenis', 'UMUM')->where('barcode', $barcode)->first();
        if (! $barang) {
            return response()->json(['message' => "Data barang dengan barcode {$barcode} tidak ditemukan."], 404);
        }

        $request->merge(['id_barang' => $barang->id_barang, 'jumlah' => 1]);

        return $this->addToCart($request);
    }

    public function updateCart(Request $request, string $idBarang): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['jumlah' => ['required', 'integer', 'min:1']]);
        $cart = session('cart_transaksi', []);
        $barang = Barang::with('umum')->where('jenis', 'UMUM')->find($idBarang);
        if (! $barang || ! $barang->umum) return $this->errorResponse($request, 'jumlah', 'Barang tidak tersedia.', $cart);
        if ((int) $data['jumlah'] > $barang->umum->stok) {
            return $this->errorResponse($request, 'jumlah', "Jumlah melebihi stok {$barang->nama_barang} yang tersedia ({$barang->umum->stok}).", $cart);
        }
        if (isset($cart[$idBarang])) $cart[$idBarang]['quantity'] = (int) $data['jumlah'];
        session(['cart_transaksi' => $cart]);
        if ($request->expectsJson()) {
            return response()->json($this->cartPayload($cart) + ['message' => 'Jumlah barang diperbarui.']);
        }
        return back()->with('status', 'Jumlah barang diperbarui.');
    }

    public function removeFromCart(Request $request, string $idBarang): RedirectResponse|JsonResponse
    {
        $cart = session('cart_transaksi', []);
        unset($cart[$idBarang]);
        session(['cart_transaksi' => $cart]);
        if ($request->expectsJson()) {
            return response()->json($this->cartPayload($cart) + ['message' => 'Barang dihapus dari keranjang.']);
        }
        return back()->with('status', 'Barang dihapus dari keranjang.');
    }

    public function checkout(Request $request, PenjualanService $service): RedirectResponse|JsonResponse
    {
        // Batas atas = kapasitas kolom DECIMAL(14,2); tanpa batas, angka sangat besar menjadi INF dan respons JSON gagal setelah transaksi tersimpan.
        $data = $request->validate(['jumlah_bayar' => ['required', 'numeric', 'min:0', 'max:999999999999']]);
        try {
            $result = $service->checkout($request->user(), session('cart_transaksi', []), (float) $data['jumlah_bayar']);
        } catch (ValidationException $e) {
            if (! $request->expectsJson()) throw $e;

            // Sertakan keranjang terbaru (stok/harga) supaya layar kasir bisa menyesuaikan diri.
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
                'cart' => $this->cartPayload(session('cart_transaksi', [])),
            ], 422);
        }
        session()->forget('cart_transaksi');
        if ($request->expectsJson()) {
            return response()->json([
                'transaction_id' => $result['transaksi']->id_transaksi,
                'total' => $result['total'],
                'jumlah_bayar' => (float) $data['jumlah_bayar'],
                'kembalian' => $result['kembalian'],
                'items' => $result['items'],
                'receipt_url' => route('transaksi.receipt', $result['transaksi']->id_transaksi),
                'message' => 'Transaksi berhasil disimpan.',
            ]);
        }
        return redirect()->route('transaksi.create')->with('status', "Transaksi {$result['transaksi']->id_transaksi} berhasil. Kembalian: Rp " . number_format($result['kembalian'], 0, ',', '.') . '.');
    }

    public function receipt(string $idTransaksi): View
    {
        $transaksi = Transaksi::with(['pengguna', 'detail.barang'])->findOrFail($idTransaksi);

        return view('transaksi.receipt', compact('transaksi'));
    }

    private function cartPayload(array $cart): array
    {
        $barangs = Barang::with('umum')->whereIn('id_barang', array_keys($cart))->get()->keyBy('id_barang');
        $items = collect($cart)->map(function (array $item, string $idBarang) use ($barangs): array {
            $barang = $barangs->get($idBarang);
            $quantity = (int) ($item['quantity'] ?? 0);
            // Harga dan nama terbaru dari database menang atas salinan di session (checkout juga memakai harga terbaru).
            $price = (float) ($barang?->umum?->harga_jual ?? $item['price'] ?? 0);

            return [
                'id' => $idBarang,
                'name' => $barang?->nama_barang ?? $item['name'] ?? $idBarang,
                'price' => $price,
                'quantity' => $quantity,
                'stock' => (int) ($barang?->umum?->stok ?? 0),
                'subtotal' => round($price * $quantity, 2),
            ];
        })->values();

        return [
            'items' => $items,
            'total' => round($items->sum('subtotal'), 2),
            'item_count' => $items->count(),
        ];
    }

    private function errorResponse(Request $request, string $field, string $message, array $cart = []): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'errors' => [$field => [$message]],
                'cart' => $this->cartPayload($cart),
            ], 422);
        }

        return back()->withErrors([$field => $message]);
    }
}
