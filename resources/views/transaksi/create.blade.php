@extends('layouts.app')

@section('content')
@php($total = collect($cart)->sum(fn ($item) => $item['price'] * $item['quantity']))
<div class="pos-page" data-pos-page
    data-search-url="{{ route('transaksi.search') }}"
    data-add-url="{{ route('transaksi.cart.add') }}"
    data-update-url="{{ route('transaksi.cart.update', ['idBarang' => '__ID__']) }}"
    data-remove-url="{{ route('transaksi.cart.remove', ['idBarang' => '__ID__']) }}"
    data-checkout-url="{{ route('transaksi.checkout') }}"
    data-scanner-start-url="{{ route('transaksi.barcode-scanner.start') }}"
    data-barcode-url="{{ route('transaksi.cart.barcode') }}">
    <div class="page-heading">
        <div>
            <h1>Transaksi <em>baru</em></h1>
            </div>
    </div>


    <section class="pos-layout">
        <div class="pos-catalog panel-card">
            <div class="panel-heading">
                <div><h2>Pilih barang</h2></div>
                <span class="catalog-count" data-catalog-count>{{ $barangs->count() }} hasil</span>
            </div>
            <form class="catalog-search" method="GET" action="{{ route('transaksi.create') }}" data-search-form>
                <label class="sr-only" for="q">Cari barang</label>
                <input id="q" name="q" value="{{ request('q') }}" placeholder="Ketik nama atau ID barang..." autocomplete="off" data-product-search>
                <button class="pos-scan-button" type="button" data-open-barcode-scanner aria-label="Scan barcode" title="Scan barcode">
                    @include('partials.ph', ['name' => 'barcode', 'weight' => 'bold'])
                </button>
                <button class="pos-scan-button" type="button" data-open-vr aria-label="Pindai Visual" title="Pindai Visual">
                    @include('partials.ph', ['name' => 'camera', 'weight' => 'bold'])
                </button>
            </form>
            <section class="vr-mode barcode-mode" data-barcode-modal hidden aria-label="Scan barcode produk">
                <div class="vr-mode-head">
                    <h3 id="barcode-modal-title">Scan barcode produk</h3>
                    <button class="icon-button" type="button" aria-label="Tutup scanner barcode" title="Tutup scanner barcode" data-barcode-close><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
                </div>
                <p class="vr-bantuan" data-barcode-status>Kamera HP menyala otomatis selama menu ini terbuka. Arahkan ke barcode produk; barang langsung masuk keranjang.</p>
                <div class="phone-scanner-panel" data-phone-scanner>
                    <div><strong>Gunakan kamera HP</strong><p data-phone-scanner-status role="status" aria-live="polite">Menyiapkan sesi scanner...</p></div>
                    <button class="dark-button compact-button" type="button" data-start-phone-scanner hidden>Buat tautan baru</button>
                    <div class="phone-scanner-link" data-phone-scanner-link hidden>
                        <div class="phone-scanner-qr" data-phone-scanner-qr></div>
                        <input type="text" readonly aria-label="Tautan scanner HP" data-phone-scanner-url>
                        <button class="secondary-button compact-button" type="button" data-copy-phone-scanner>Salin tautan</button>
                    </div>
                </div>
            </section>
            <section class="vr-mode" data-vr-mode hidden aria-label="Pindai Visual"
                data-csrf="{{ csrf_token() }}"
                data-start-url="{{ route('transaksi.vr-scanner.start') }}"
                data-barang-url="{{ url('/vr/barang') }}/__ID__"
                data-cari-url="{{ route('transaksi.search') }}"
                data-feedback-url="{{ route('vr.feedback.store') }}"
                data-model-url="{{ url(config('vr.models_url')) }}"
                data-poll-ms="{{ config('vr.poll_ms') }}"
                data-frame-ttl="{{ config('vr.frame_ttl_detik') }}">
                <div class="vr-mode-head">
                    <h3>Pindai Visual</h3>
                    <button class="icon-button" type="button" data-vr-tutup aria-label="Tutup Pindai Visual" title="Tutup Pindai Visual"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
                </div>
                <p class="vr-peringatan" data-vr-peringatan hidden>Hasil Pindai Visual mungkin belum tepat. Selalu periksa kartu sebelum menekan Setujui.</p>
                <p class="vr-bantuan">Letakkan 1 produk, sisi depan, di dalam kotak. Pindai Visual hanya untuk barang yang sudah didaftarkan. Barang lain lewat barcode atau pencarian.</p>
                <div class="vr-mode-badan">
                    <div class="vr-pair" data-vr-pair hidden>
                        <div class="phone-scanner-qr" data-vr-qr></div>
                        <input type="text" readonly aria-label="Tautan kamera HP untuk Pindai Visual" data-vr-url>
                    </div>
                    <div class="vr-bingkai" data-vr-bingkai data-status="kosong"><img alt="Pratinjau gambar dari kamera HP" data-vr-img></div>
                    <span class="badge vr-badge" data-vr-badge data-status="kosong">Tidak ada produk</span>
                </div>
                <p class="vr-pesan" data-vr-pesan role="status" aria-live="polite"></p>
                <details class="vr-detail">
                    <summary>Lihat detail teknis</summary>
                    <p class="vr-statistik" data-vr-stat></p>
                </details>
            </section>
            <div class="product-grid" data-product-grid>
                @forelse($barangs as $barang)
                    @php($stokTersedia = (int) ($barang->umum?->stok ?? 0))
                    <article class="product-card" data-product-card data-id-barang="{{ $barang->id_barang }}" data-stock="{{ $stokTersedia }}">
                        <div><span class="badge umum">UMUM</span><h3>{{ $barang->nama_barang }}</h3><small class="product-stock">Stok tersedia: <strong data-available>{{ $stokTersedia }}</strong><em class="product-incart" data-incart hidden></em></small></div>
                        <div class="product-card-footer">
                            <strong>Rp {{ number_format((float) $barang->umum?->harga_jual, 0, ',', '.') }}</strong>
                            <form class="add-to-cart-form" method="POST" action="{{ route('transaksi.cart.add') }}" data-add-to-cart>
                                @csrf
                                <input type="hidden" name="id_barang" value="{{ $barang->id_barang }}">
                                <label class="sr-only" for="jumlah-{{ $barang->id_barang }}">Jumlah {{ $barang->nama_barang }}</label>
                                <input class="quantity-input" id="jumlah-{{ $barang->id_barang }}" type="number" name="jumlah" value="1" min="1" max="{{ $stokTersedia }}" {{ $stokTersedia < 1 ? 'disabled' : '' }}>
                                <button class="dark-button compact-button" type="submit" {{ $stokTersedia < 1 ? 'disabled' : '' }}>{{ $stokTersedia < 1 ? 'Stok habis' : 'Tambah' }}</button>
                            </form>
                        </div>
                    </article>
                @empty
                    <div class="empty-list compact"><span class="empty-icon blue-soft">!</span><strong>Barang tidak ditemukan</strong><small>Coba gunakan nama atau ID barang lain.</small></div>
                @endforelse
            </div>
        </div>

        <aside class="pos-cart panel-card" id="pos-cart">
            <div class="panel-heading">
                <div><h2>Keranjang</h2></div>
                <span class="catalog-count" data-cart-count>{{ count($cart) }} item</span>
            </div>
            <div data-cart-content>
                @if($cart)
                    <div class="cart-items">
                        @foreach($cart as $idBarang => $item)
                            @php($stokKeranjang = (int) ($cartStocks->get($idBarang)?->umum?->stok ?? 0))
                            <div class="cart-item" data-cart-item data-unit-price="{{ $item['price'] }}">
                                <div class="cart-item-copy"><strong>{{ $item['name'] }}</strong><small>Rp {{ number_format($item['price'], 0, ',', '.') }} / item - Stok {{ $stokKeranjang }}</small></div>
                                <div class="cart-quantity">
                                    <label class="sr-only" for="cart-quantity-{{ $idBarang }}">Jumlah {{ $item['name'] }}</label>
                                    <input id="cart-quantity-{{ $idBarang }}" aria-label="Jumlah {{ $item['name'] }}" type="number" name="jumlah" value="{{ $item['quantity'] }}" min="1" max="{{ $stokKeranjang }}" data-cart-quantity data-valid="{{ $item['quantity'] }}" data-id-barang="{{ $idBarang }}">
                                </div>
                                    <button class="remove-button" type="button" aria-label="Hapus {{ $item['name'] }}" title="Hapus barang" data-remove-cart data-id-barang="{{ $idBarang }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7l1-3h4l1 3" /></svg></button>
                                <strong class="cart-line-subtotal" data-line-subtotal>Rp {{ number_format($item['price'] * $item['quantity'], 0, ',', '.') }}</strong>
                            </div>
                        @endforeach
                    </div>
                    <div class="cart-summary"><span>Total</span><strong data-cart-total>Rp {{ number_format($total, 0, ',', '.') }}</strong></div>
                    <form class="checkout-form" method="POST" action="{{ route('transaksi.checkout') }}" data-checkout-form data-total="{{ $total }}">
                        @csrf
                        <label for="jumlah_bayar">Pembayaran<input id="jumlah_bayar" type="text" name="jumlah_bayar" min="{{ $total }}" required placeholder="Masukkan jumlah bayar" inputmode="numeric" data-money-input data-payment-input><span class="payment-suggestions-label">Rekomendasi nominal</span><span class="payment-suggestions" role="group" aria-label="Rekomendasi nominal pembayaran"><button class="payment-suggestion" type="button" data-payment-suggestion="10000">Rp 10.000</button><button class="payment-suggestion" type="button" data-payment-suggestion="20000">Rp 20.000</button><button class="payment-suggestion" type="button" data-payment-suggestion="50000">Rp 50.000</button><button class="payment-suggestion" type="button" data-payment-suggestion="100000">Rp 100.000</button></span><span class="payment-error" data-payment-error role="alert" hidden>Uang pembayaran masih kurang.</span></label>
                        <button class="primary-button with-arrow" type="submit" data-checkout-submit>Konfirmasi pembayaran</button>
                    </form>
                @else
                    <div class="empty-list compact"><span class="empty-icon blue-soft">+</span><strong>Keranjang masih kosong</strong><small>Tambahkan barang dari katalog untuk memulai transaksi.</small></div>
                @endif
            </div>
        </aside>
        <button class="primary-button cart-fab" type="button" data-cart-fab hidden aria-label="Lihat keranjang"><span class="cart-fab-count" data-cart-fab-count>0</span><span class="cart-fab-label">Lihat keranjang</span><strong data-cart-fab-total>Rp 0</strong></button>
    </section>
</div>

{{-- Modal hasil Scan Visual: latar seluruh layar diburamkan, kamera dan deteksi dijeda selama modal tampil (vr.js). --}}
<div class="pos-modal vr-modal" data-vr-modal hidden>
    <div class="pos-modal-backdrop"></div>
    <section class="pos-modal-dialog vr-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="vr-modal-judul">
        <article class="vr-kartu-hasil" data-vr-kartu hidden>
            <p class="vr-modal-status"><span class="badge vr-badge" data-status="dikenali">Produk dikenali</span></p>
            <div class="vr-kartu-badan">
                <img class="vr-kartu-foto" alt="Foto produk dari kamera HP" data-vr-kartu-foto hidden>
                <div class="vr-kartu-isi">
                    <h2 id="vr-modal-judul" data-vr-nama></h2>
                    <p class="vr-kartu-harga">Harga <strong data-vr-harga></strong></p>
                    <span class="badge vr-badge" data-status="habis" data-vr-habis hidden>Stok habis</span>
                </div>
            </div>
            <p class="vr-kartu-pesan" data-vr-kartu-pesan role="alert" hidden></p>
            <div class="vr-kartu-aksi">
                <button class="vr-aksi vr-aksi-tolak" type="button" data-vr-tolak aria-label="Tolak" title="Tolak, produk ini salah"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg><span>Tolak</span></button>
                <button class="vr-aksi vr-aksi-setuju" type="button" data-vr-setuju aria-label="Setujui" title="Setujui, masukkan ke keranjang"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg><span>Setujui</span></button>
            </div>
        </article>
        <section class="vr-label" data-vr-label hidden aria-labelledby="vr-label-judul">
            <h2 id="vr-label-judul">Produk yang benar apa?</h2>
            <p class="pos-modal-note">Pilih produk yang benar agar pengenalan berikutnya lebih baik.</p>
            <div class="vr-kandidat" data-vr-kandidat></div>
            <label class="sr-only" for="vr-cari">Cari nama barang</label>
            <input id="vr-cari" type="search" data-vr-cari placeholder="Cari nama barang..." autocomplete="off">
            <div class="vr-cari-hasil" data-vr-cari-hasil></div>
            <p class="vr-kartu-pesan" data-vr-label-pesan role="alert" hidden></p>
            <button class="secondary-button" type="button" data-vr-lewati>Lewati, scan ulang</button>
        </section>
    </section>
</div>

<div class="pos-modal" data-checkout-modal hidden aria-hidden="true">
    <div class="pos-modal-backdrop" data-modal-close></div>
    <section class="pos-modal-dialog success-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="checkout-result-title">
        <button class="pos-modal-close" type="button" aria-label="Tutup" title="Tutup" data-modal-close><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
        @include('partials.status-icon', ['type' => 'success'])
        <h2 id="checkout-result-title">Transaksi tersimpan</h2>
        <p class="pos-modal-note" data-checkout-transaction></p>
        <dl class="payment-summary">
            <div><dt>Total belanja</dt><dd data-checkout-total>Rp 0</dd></div>
            <div><dt>Jumlah bayar</dt><dd data-checkout-paid>Rp 0</dd></div>
            <div class="change-row"><dt>Kembalian</dt><dd data-checkout-change>Rp 0</dd></div>
        </dl>
        <div class="pos-modal-actions success-modal-actions">
            <button class="dark-button" type="button" data-print-receipt>Cetak struk</button>
            <button class="primary-button with-arrow" type="button" data-new-transaction>Transaksi baru</button>
        </div>
    </section>
</div>

@vite('resources/js/vr.js')
@endsection

@push('scripts')
<script>
(() => {
    const page = document.querySelector('[data-pos-page]');
    if (!page) return;

    const csrfToken = @json(csrf_token());
    const productGrid = page.querySelector('[data-product-grid]');
    const cartContent = page.querySelector('[data-cart-content]');
    const catalogCount = page.querySelector('[data-catalog-count]');
    const cartCount = page.querySelector('[data-cart-count]');
    const modal = document.querySelector('[data-checkout-modal]');
    const checkoutTransaction = modal?.querySelector('[data-checkout-transaction]');
    const checkoutTotal = modal?.querySelector('[data-checkout-total]');
    const checkoutPaid = modal?.querySelector('[data-checkout-paid]');
    const checkoutChange = modal?.querySelector('[data-checkout-change]');
    const barcodeModal = document.querySelector('[data-barcode-modal]');
    const barcodeStatus = barcodeModal?.querySelector('[data-barcode-status]');
    let receiptUrl = '';
    let phoneScanner = null;
    let phoneScannerTimer = null;
    let phoneScannerPolling = false;
    let phoneScannerActive = false;
    // Naik setiap kali pemantauan scanner dihentikan atau dimulai ulang; permintaan lama yang selesai terlambat diabaikan.
    let scanRun = 0;
    let searchSeq = 0;
    let checkoutBusy = false;
    const quantityTimers = new Map();

    const money = (value) => new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(Number(value) || 0);

    // Di HP keranjang ada di bawah daftar barang. Tombol melayang membawa kasir ke keranjang dan menampilkan jumlah serta total.
    // Dipindah ke <body> supaya position: fixed tidak terpengaruh transform di dalam konten; disembunyikan saat keranjang sudah terlihat.
    const cartFab = page.querySelector('[data-cart-fab]');
    const cartPanel = page.querySelector('.pos-cart');
    let fabItems = 0;
    let cartTerlihat = false;
    const tampilkanFab = () => { if (cartFab) cartFab.hidden = fabItems < 1 || cartTerlihat; };
    const syncFab = (items, total) => {
        if (!cartFab) return;
        fabItems = Number(items) || 0;
        cartFab.querySelector('[data-cart-fab-count]').textContent = String(fabItems);
        cartFab.querySelector('[data-cart-fab-total]').textContent = `Rp ${money(total)}`;
        tampilkanFab();
    };
    if (cartFab) {
        document.body.append(cartFab);
        cartFab.addEventListener('click', () => cartPanel?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
        if (cartPanel && 'IntersectionObserver' in window) {
            new IntersectionObserver(([entry]) => { cartTerlihat = entry.isIntersecting; tampilkanFab(); }).observe(cartPanel);
        }
        syncFab({{ count($cart) }}, {{ (float) $total }});
    }
    const escapeHtml = (value) => String(value).replace(/[&<>'"]/g, (character) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#039;', '"': '&quot;' }[character]));
    // Umpan balik kecil (tambah/ubah/hapus keranjang) tidak memakai modal; hanya kegagalan yang tampil (Docs/DESIGN.md 22).
    const setFeedback = (message = '', type = 'error') => {
        if (!message || type !== 'error') return;
        window.notify?.({ type: 'error', title: 'Keranjang belum diperbarui', message });
    };

    const setPaymentError = (form, message = '') => {
        const input = form.querySelector('[data-payment-input]');
        const error = form.querySelector('[data-payment-error]');
        if (error) {
            error.textContent = message;
            error.hidden = !message;
        }
        input?.setAttribute('aria-invalid', String(Boolean(message)));
    };

    const paymentIsValid = (form) => {
        const input = form.querySelector('[data-payment-input]');
        const paid = window.parseRupiah ? window.parseRupiah(input?.value) : Number(input?.value || 0);
        const total = Number(form.dataset.total || 0);
        const valid = paid >= total && paid > 0;
        setPaymentError(form, valid ? '' : 'Uang pembayaran masih kurang.');
        return valid;
    };

    const request = async (url, options = {}) => {
        const response = await fetch(url, {
            ...options,
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(options.body ? { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' } : {}),
                ...(options.method && options.method !== 'GET' ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                ...(options.headers || {}),
            },
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            // 401/419 = sesi login atau token CSRF sudah tidak berlaku (halaman terbuka terlalu lama).
            const expired = response.status === 401 || response.status === 419;
            const error = new Error(expired ? 'Sesi login sudah berakhir. Muat ulang halaman ini, lalu masuk lagi.' : (data.message || 'Permintaan tidak dapat diproses.'));
            error.data = data;
            error.status = response.status;
            throw error;
        }
        return data;
    };

    const productMarkup = (product) => {
        const disabled = Number(product.stock) < 1;
        return `<article class="product-card" data-product-card data-id-barang="${escapeHtml(product.id)}" data-stock="${Number(product.stock) || 0}"><div><span class="badge umum">UMUM</span><h3>${escapeHtml(product.name)}</h3><small class="product-stock">Stok tersedia: <strong data-available>${product.stock}</strong><em class="product-incart" data-incart hidden></em></small></div><div class="product-card-footer"><strong>Rp ${money(product.price)}</strong><form class="add-to-cart-form" method="POST" action="${page.dataset.addUrl}" data-add-to-cart><input type="hidden" name="id_barang" value="${escapeHtml(product.id)}"><label class="sr-only" for="jumlah-${escapeHtml(product.id)}">Jumlah ${escapeHtml(product.name)}</label><input class="quantity-input" id="jumlah-${escapeHtml(product.id)}" type="number" name="jumlah" value="1" min="1" max="${product.stock}" ${disabled ? 'disabled' : ''}><button class="dark-button compact-button" type="submit" ${disabled ? 'disabled' : ''}>${disabled ? 'Stok habis' : 'Tambah'}</button></form></div></article>`;
    };

    const renderProducts = (data) => {
        catalogCount.textContent = `${data.count} hasil`;
        productGrid.innerHTML = data.products.length ? data.products.map(productMarkup).join('') : '<div class="empty-list compact"><span class="empty-icon blue-soft">!</span><strong>Barang tidak ditemukan</strong><small>Coba gunakan nama atau ID barang lain.</small></div>';
        syncProductCards();
    };

    // Scan barcode HP: HP hanya kamera. Menu Scan barcode di laptop menjaga sesi dan kamera HP tetap aktif
    // untuk scan beruntun (termasuk lintas transaksi) sampai kasir menutup menu Scan barcode di laptop.
    const phoneStatus = () => barcodeModal?.querySelector('[data-phone-scanner-status]');
    const phoneLinkPanel = () => barcodeModal?.querySelector('[data-phone-scanner-link]');
    const phoneNewButton = () => barcodeModal?.querySelector('[data-start-phone-scanner]');
    let lastScannedNote = '';

    const setArmed = (aktif) => request(phoneScanner.armPath, { method: 'POST', body: new URLSearchParams({ aktif: aktif ? '1' : '0' }) });

    const stopBarcodePolling = () => {
        scanRun += 1;
        clearTimeout(phoneScannerTimer);
        phoneScannerTimer = null;
        phoneScannerActive = false;
        phoneScannerPolling = false;
    };

    const closeBarcodeScanner = () => {
        stopBarcodePolling();
        lastScannedNote = '';
        if (phoneScanner) {
            const old = phoneScanner;
            phoneScanner = null;
            request(old.closePath, { method: 'DELETE' }).catch(() => {});
        }
        if (barcodeModal) {
            barcodeModal.hidden = true;
            barcodeModal.setAttribute('aria-hidden', 'true');
        }
    };

    const addBarcodeToCart = async (barcode) => {
        try {
            renderCart(await request(page.dataset.barcodeUrl, { method: 'POST', body: new URLSearchParams({ barcode }) }));
            lastScannedNote = `Barcode ${barcode} masuk keranjang. Arahkan kamera HP ke barcode berikutnya.`;
            if (phoneStatus()) phoneStatus().textContent = lastScannedNote;
        } catch (error) {
            if (error.data?.cart) renderCart(error.data.cart);
            window.notify?.({
                type: 'error',
                title: error.status === 404 ? 'Barang tidak ditemukan' : 'Barang belum masuk keranjang',
                message: error.message,
            });
        }
    };

    const showPhoneConnection = (connected) => {
        const linkPanel = phoneLinkPanel();
        if (linkPanel) linkPanel.hidden = connected;
        if (!connected) lastScannedNote = '';
        phoneStatus().textContent = connected
            ? (lastScannedNote || 'HP tersambung. Arahkan kamera HP ke barcode produk.')
            : 'Buka tautan di HP (login dengan akun yang sama), atau scan QR ini.';
    };

    const pollPhoneScanner = async () => {
        if (!phoneScanner || !phoneScannerActive || phoneScannerPolling) return;
        const run = scanRun;
        phoneScannerPolling = true;
        try {
            const result = await request(phoneScanner.pollPath);
            if (run !== scanRun) return;
            showPhoneConnection(Boolean(result.hp_terhubung));
            if (result.barcode) {
                await addBarcodeToCart(result.barcode);
                if (run !== scanRun) return;
            }
            phoneScannerTimer = setTimeout(pollPhoneScanner, 400);
        } catch (error) {
            if (run !== scanRun) return;
            if ([401, 404, 419].includes(error.status)) {
                stopBarcodePolling();
                phoneScanner = null;
                lastScannedNote = '';
                phoneNewButton().hidden = false;
                phoneStatus().textContent = 'Sesi scanner berakhir. Buat tautan baru untuk menyambungkan HP lagi.';
            } else {
                // Gangguan jaringan sesaat tidak boleh memutus sesi (tautan di HP akan ikut tidak berlaku); coba lagi.
                phoneStatus().textContent = 'Koneksi terganggu, mencoba lagi...';
                phoneScannerTimer = setTimeout(pollPhoneScanner, 1000);
            }
        } finally {
            if (run === scanRun) phoneScannerPolling = false;
        }
    };

    const createPhoneSession = async () => {
        const session = await request(page.dataset.scannerStartUrl, { method: 'POST', body: new URLSearchParams() });
        const phoneUrl = `${window.location.origin}${session.phone_path}`;
        phoneScanner = { pollPath: session.poll_path, closePath: session.close_path, armPath: session.arm_path };
        barcodeModal.querySelector('[data-phone-scanner-url]').value = phoneUrl;
        barcodeModal.querySelector('[data-phone-scanner-qr]').innerHTML = window.createBarcodePairingQr(phoneUrl);
    };

    // Buat sesi bila belum ada, aktifkan kamera HP, lalu mulai memantau hasilnya.
    const startPhoneScanner = async ({ fresh = false } = {}) => {
        const startButton = phoneNewButton();
        startButton.hidden = true;
        stopBarcodePolling();
        lastScannedNote = '';
        const run = scanRun;
        phoneStatus().textContent = 'Menyiapkan sesi scanner...';
        try {
            if (fresh && phoneScanner) {
                const old = phoneScanner;
                phoneScanner = null;
                request(old.closePath, { method: 'DELETE' }).catch(() => {});
            }
            if (!phoneScanner) await createPhoneSession();
            if (run !== scanRun) return; // menu sudah ditutup (atau dibuka ulang) selagi menunggu server
            try {
                await setArmed(true);
            } catch (error) {
                if (error.status !== 404) throw error;
                await createPhoneSession(); // sesi lama sudah kedaluwarsa
                if (run !== scanRun) return;
                await setArmed(true);
            }
            if (run !== scanRun) {
                // Menu ditutup saat perintah aktifkan masih berjalan: tutup sesi scanner.
                if (phoneScanner) {
                    const old = phoneScanner;
                    phoneScanner = null;
                    request(old.closePath, { method: 'DELETE' }).catch(() => {});
                }
                return;
            }
            phoneScannerActive = true;
            showPhoneConnection(false);
            phoneLinkPanel().hidden = false;
            pollPhoneScanner();
        } catch (error) {
            if (run !== scanRun) return;
            startButton.hidden = false;
            phoneStatus().textContent = error.message || 'Sesi scanner gagal dibuat.';
        }
    };

    barcodeModal?.querySelector('[data-start-phone-scanner]')?.addEventListener('click', () => startPhoneScanner({ fresh: true }));
    barcodeModal?.querySelector('[data-copy-phone-scanner]')?.addEventListener('click', async (event) => {
        const input = barcodeModal.querySelector('[data-phone-scanner-url]');
        try {
            await navigator.clipboard.writeText(input.value);
            event.currentTarget.textContent = 'Tautan tersalin';
        } catch {
            input.focus();
            input.select();
            document.execCommand('copy');
            event.currentTarget.textContent = 'Tautan tersalin';
        }
    });

    const openBarcodeScanner = () => {
        if (!barcodeModal || !barcodeStatus) return;
        if (!barcodeModal.hidden && phoneScannerActive) return;
        barcodeModal.hidden = false;
        barcodeModal.setAttribute('aria-hidden', 'false');
        barcodeStatus.textContent = 'Kamera HP menyala otomatis selama menu ini terbuka. Arahkan ke barcode produk; barang langsung masuk keranjang.';
        startPhoneScanner();
    };

    page.querySelector('[data-open-barcode-scanner]')?.addEventListener('click', openBarcodeScanner);
    barcodeModal?.addEventListener('click', (event) => {
        if (event.target.closest('[data-barcode-close]')) closeBarcodeScanner();
    });
    window.addEventListener('pagehide', () => {
        stopBarcodePolling();
        if (phoneScanner) {
            const old = phoneScanner;
            phoneScanner = null;
            fetch(old.closePath, {
                method: 'DELETE',
                keepalive: true,
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrfToken },
            }).catch(() => {});
        }
    });

    const emptyCart = '<div class="empty-list compact"><span class="empty-icon blue-soft">+</span><strong>Keranjang masih kosong</strong><small>Tambahkan barang dari katalog untuk memulai transaksi.</small></div>';

    const renderCart = (data) => {
        const previous = new Map([...cartContent.querySelectorAll('[data-cart-quantity]')].map((input) => [input.dataset.idBarang, input.value]));
        const previousTotal = cartContent.querySelector('[data-cart-total]')?.textContent;
        // Isian pembayaran dipertahankan (beserta fokusnya) saat keranjang digambar ulang oleh respons yang datang belakangan.
        const oldPayment = cartContent.querySelector('[data-payment-input]');
        const keptPayment = oldPayment?.value || '';
        const paymentHadFocus = Boolean(oldPayment) && document.activeElement === oldPayment;
        cartCount.textContent = `${data.item_count} item`;
        syncFab(data.item_count, data.total);
        // Stok dari server di keranjang lebih baru daripada stok yang tercetak di kartu barang.
        data.items.forEach((item) => {
            const card = [...productGrid.querySelectorAll('[data-product-card]')].find((node) => node.dataset.idBarang === String(item.id));
            if (card && Number.isFinite(Number(item.stock))) card.dataset.stock = String(Math.max(0, Number(item.stock)));
        });
        if (!data.items.length) {
            cartContent.innerHTML = emptyCart;
            syncProductCards();
            return;
        }

        const items = data.items.map((item) => `<div class="cart-item" data-cart-item data-unit-price="${item.price}"><div class="cart-item-copy"><strong>${escapeHtml(item.name)}</strong><small>Rp ${money(item.price)} / item - Stok ${item.stock}</small></div><div class="cart-quantity"><label class="sr-only" for="cart-quantity-${escapeHtml(item.id)}">Jumlah ${escapeHtml(item.name)}</label><input id="cart-quantity-${escapeHtml(item.id)}" aria-label="Jumlah ${escapeHtml(item.name)}" type="number" name="jumlah" value="${item.quantity}" min="1" max="${item.stock}" data-cart-quantity data-valid="${item.quantity}" data-id-barang="${escapeHtml(item.id)}"></div><button class="remove-button" type="button" aria-label="Hapus ${escapeHtml(item.name)}" title="Hapus barang" data-remove-cart data-id-barang="${escapeHtml(item.id)}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7l1-3h4l1 3" /></svg></button><strong class="cart-line-subtotal" data-line-subtotal>Rp ${money(item.subtotal)}</strong></div>`).join('');
        cartContent.innerHTML = `<div class="cart-items">${items}</div><div class="cart-summary"><span>Total</span><strong data-cart-total>Rp ${money(data.total)}</strong></div><form class="checkout-form" method="POST" action="${page.dataset.checkoutUrl}" data-checkout-form data-total="${data.total}"><input type="hidden" name="_token" value="${csrfToken}"><label for="jumlah_bayar">Pembayaran<input id="jumlah_bayar" type="text" name="jumlah_bayar" min="${data.total}" required placeholder="Masukkan jumlah bayar" inputmode="numeric" data-money-input data-payment-input><span class="payment-suggestions-label">Rekomendasi nominal</span><span class="payment-suggestions" role="group" aria-label="Rekomendasi nominal pembayaran"><button class="payment-suggestion" type="button" data-payment-suggestion="10000">Rp 10.000</button><button class="payment-suggestion" type="button" data-payment-suggestion="20000">Rp 20.000</button><button class="payment-suggestion" type="button" data-payment-suggestion="50000">Rp 50.000</button><button class="payment-suggestion" type="button" data-payment-suggestion="100000">Rp 100.000</button></span><span class="payment-error" data-payment-error role="alert" hidden>Uang pembayaran masih kurang.</span></label><button class="primary-button with-arrow" type="submit" data-checkout-submit>Konfirmasi pembayaran</button></form>`;
        const newPayment = cartContent.querySelector('[data-payment-input]');
        if (newPayment && keptPayment) {
            newPayment.value = keptPayment;
            if (paymentHadFocus) {
                newPayment.focus();
                newPayment.setSelectionRange?.(keptPayment.length, keptPayment.length);
            }
        }
        cartContent.querySelectorAll('[data-cart-quantity]').forEach((input) => {
            const row = input.closest('[data-cart-item]');
            if (!previous.has(input.dataset.idBarang)) row.classList.add('is-new');
            else if (previous.get(input.dataset.idBarang) !== input.value) row.classList.add('is-changed');
        });
        const totalNode = cartContent.querySelector('[data-cart-total]');
        if (totalNode && previousTotal && previousTotal !== totalNode.textContent) {
            totalNode.classList.add('is-bump');
            const before = Number(String(previousTotal).replace(/\D/g, '')) || 0;
            window.animateNumber?.(totalNode, Number(data.total) || 0, { from: before, duration: 520, prefix: 'Rp ' });
        }
        syncProductCards();
    };

    const updateLocalTotals = (input) => {
        const item = input.closest('[data-cart-item]');
        const quantity = Math.max(0, Number(input.value) || 0);
        const subtotal = Number(item.dataset.unitPrice) * quantity;
        item.querySelector('[data-line-subtotal]').textContent = `Rp ${money(subtotal)}`;
        const total = [...page.querySelectorAll('[data-cart-item]')].reduce((sum, row) => sum + Number(row.dataset.unitPrice) * (Number(row.querySelector('[data-cart-quantity]').value) || 0), 0);
        const totalElement = page.querySelector('[data-cart-total]');
        const payment = page.querySelector('#jumlah_bayar');
        const checkoutForm = page.querySelector('[data-checkout-form]');
        if (totalElement) window.animateNumber ? window.animateNumber(totalElement, total, { from: Number(String(totalElement.textContent).replace(/[^0-9]/g, '')) || 0, duration: 380, prefix: 'Rp ' }) : (totalElement.textContent = `Rp ${money(total)}`);
        if (payment) payment.min = total;
        if (checkoutForm) checkoutForm.dataset.total = total;
    };

    // Kartu barang dan keranjang saling memperbarui: batas jumlah di kartu = stok - yang sudah ada di keranjang.
    const syncProductCards = () => {
        const inCart = new Map();
        cartContent.querySelectorAll('[data-cart-quantity]').forEach((field) => inCart.set(field.dataset.idBarang, Math.max(0, parseInt(field.value, 10) || 0)));
        productGrid.querySelectorAll('[data-product-card]').forEach((card) => {
            const stock = Number(card.dataset.stock) || 0;
            const used = inCart.get(card.dataset.idBarang) || 0;
            const available = Math.max(0, stock - used);
            const field = card.querySelector('[name="jumlah"]');
            const button = card.querySelector('button[type="submit"]');
            const availableNode = card.querySelector('[data-available]');
            const noteNode = card.querySelector('[data-incart]');
            if (availableNode) availableNode.textContent = String(available);
            if (noteNode) { noteNode.textContent = used ? `${used} di keranjang` : ''; noteNode.hidden = !used; }
            if (!field || !button) return;
            const empty = available < 1;
            field.max = String(empty ? 1 : available);
            const current = parseInt(field.value, 10) || 1;
            field.value = String(Math.min(Math.max(current, 1), empty ? 1 : available));
            field.disabled = empty;
            button.disabled = empty;
            button.textContent = stock < 1 ? 'Stok habis' : (empty ? 'Maks. di keranjang' : 'Tambah');
        });
    };
    syncProductCards();

    page.querySelector('[data-product-search]').addEventListener('input', (event) => {
        clearTimeout(page.searchTimer);
        page.searchTimer = setTimeout(async () => {
            // Hanya jawaban pencarian terbaru yang boleh tampil; jawaban lama yang tiba terlambat dibuang.
            const seq = ++searchSeq;
            try {
                const data = await request(`${page.dataset.searchUrl}?q=${encodeURIComponent(event.target.value)}`);
                if (seq === searchSeq) renderProducts(data);
            } catch (error) {
                if (seq === searchSeq) setFeedback(error.message);
            }
        }, 180);
    });

    const submitCheckout = async (checkoutForm) => {
        if (!paymentIsValid(checkoutForm)) {
            setFeedback('');
            checkoutForm.querySelector('[data-payment-input]')?.focus();
            return;
        }
        const itemCount = [...page.querySelectorAll('[data-cart-quantity]')].reduce((sum, input) => sum + (Number(input.value) || 0), 0);
        const totalDue = Number(checkoutForm.dataset.total || 0);
        const paidNow = window.parseRupiah(checkoutForm.querySelector('[data-payment-input]').value);
        const confirmed = await window.openConfirmModal({
            tone: 'primary',
            icon: 'cash',
            title: 'Konfirmasi pembayaran',
            message: 'Pastikan uang tunai sudah diterima sebelum transaksi disimpan.',
            details: [['Jumlah barang', `${itemCount} item`], ['Total belanja', `Rp ${money(totalDue)}`], ['Uang dibayar', `Rp ${money(paidNow)}`], ['Kembalian', `Rp ${money(paidNow - totalDue)}`]],
            confirmLabel: 'Simpan transaksi',
            keepOpen: true,
        });
        if (!confirmed) return;
        const button = checkoutForm.querySelector('[data-checkout-submit]');
        button.disabled = true;
        try {
            window.normalizeRupiahForm?.(checkoutForm);
            const data = await request(page.dataset.checkoutUrl, { method: 'POST', body: new URLSearchParams(new FormData(checkoutForm)) });
            receiptUrl = data.receipt_url;
            // Kartu barang dicetak sebelum transaksi: kurangi stoknya sebanyak yang terjual supaya tidak menampilkan stok lama.
            (data.items || []).forEach((sold) => {
                const card = [...productGrid.querySelectorAll('[data-product-card]')].find((node) => node.dataset.idBarang === String(sold.id));
                if (card) card.dataset.stock = String(Math.max(0, (Number(card.dataset.stock) || 0) - (Number(sold.quantity) || 0)));
            });
            renderCart({ items: [], item_count: 0, total: 0 });
            if (modal && checkoutTransaction && checkoutTotal && checkoutPaid && checkoutChange) {
                checkoutTransaction.textContent = `Nomor transaksi ${data.transaction_id}`;
                checkoutTotal.textContent = `Rp ${money(data.total)}`;
                checkoutPaid.textContent = `Rp ${money(data.jumlah_bayar)}`;
                checkoutChange.textContent = `Rp ${money(data.kembalian)}`;
                modal.hidden = false;
                modal.setAttribute('aria-hidden', 'false');
            }
            setFeedback('');
        } catch (error) {
            // Gagal karena stok/harga berubah: server mengirim keranjang terbaru, gambar ulang supaya layar sinkron.
            if (error.data?.cart) renderCart(error.data.cart);
            const liveForm = cartContent.querySelector('[data-checkout-form]');
            const payment = liveForm?.querySelector('[data-payment-input]');
            if (payment && window.formatRupiah) payment.value = window.formatRupiah(payment.value); // normalizeRupiahForm tadi membuang titik ribuan
            const paymentError = error.data?.errors?.jumlah_bayar?.[0];
            if (paymentError && liveForm) {
                setPaymentError(liveForm, paymentError);
                payment?.focus();
                setFeedback('');
            } else {
                setFeedback(error.message);
            }
        } finally {
            button.disabled = false;
            window.closeConfirmModal?.();
        }
    };

    page.addEventListener('submit', async (event) => {
        const addForm = event.target.closest('[data-add-to-cart]');
        if (addForm) {
            event.preventDefault();
            const button = addForm.querySelector('button[type="submit"]');
            const qtyField = addForm.querySelector('[name="jumlah"]');
            const qty = parseInt(qtyField.value, 10);
            const maxQty = Number(qtyField.max) || 0;
            if (!(qty >= 1) || qty > maxQty) {
                setFeedback(maxQty < 1 ? 'Stok barang ini sudah habis di keranjang.' : `Jumlah harus antara 1 dan ${maxQty}.`);
                syncProductCards();
                return;
            }
            button.disabled = true;
            try {
                renderCart(await request(page.dataset.addUrl, { method: 'POST', body: new URLSearchParams(new FormData(addForm)) }));
                setFeedback('Barang ditambahkan ke keranjang.', 'success');
                addForm.querySelector('[name="jumlah"]').value = 1;
            } catch (error) {
                if (error.data?.cart) renderCart(error.data.cart);
                setFeedback(error.message);
            } finally {
                syncProductCards();
            }
            return;
        }

        const checkoutForm = event.target.closest('[data-checkout-form]');
        if (!checkoutForm) return;
        event.preventDefault();
        // Enter/klik ganda tidak boleh membuka dua konfirmasi atau menyimpan transaksi dua kali.
        if (checkoutBusy) return;
        checkoutBusy = true;
        try {
            await submitCheckout(checkoutForm);
        } finally {
            checkoutBusy = false;
        }
    });

    page.addEventListener('input', (event) => {
        const paymentInput = event.target.closest('[data-payment-input]');
        if (paymentInput) {
            setPaymentError(paymentInput.closest('[data-checkout-form]'));
            return;
        }

        const input = event.target.closest('[data-cart-quantity]');
        if (!input) return;
        updateLocalTotals(input);
        syncProductCards();
        const id = input.dataset.idBarang;
        clearTimeout(quantityTimers.get(id));
        quantityTimers.set(id, setTimeout(async () => {
            if (!input.value || Number(input.value) < 1 || Number(input.value) > Number(input.max)) return;
            try {
                const url = page.dataset.updateUrl.replace('__ID__', encodeURIComponent(id));
                renderCart(await request(url, { method: 'PATCH', body: new URLSearchParams({ jumlah: input.value }) }));
                setFeedback('Jumlah barang diperbarui.', 'success');
            } catch (error) {
                if (error.data?.cart) renderCart(error.data.cart);
                setFeedback(error.message);
            }
        }, 220));
    });

    page.addEventListener('click', async (event) => {
        const paymentSuggestion = event.target.closest('[data-payment-suggestion]');
        if (paymentSuggestion) {
            const paymentInput = page.querySelector('[data-payment-input]');
            if (paymentInput) {
                paymentInput.value = money(paymentSuggestion.dataset.paymentSuggestion);
                paymentInput.dispatchEvent(new Event('input', { bubbles: true }));
                paymentInput.focus();
            }
            return;
        }

        const removeButton = event.target.closest('[data-remove-cart]');
        if (!removeButton) return;
        const itemName = removeButton.closest('[data-cart-item]')?.querySelector('.cart-item-copy strong')?.textContent?.trim() || 'Barang';
        const confirmed = window.openConfirmModal
            ? await window.openConfirmModal({
                title: 'Hapus barang dari keranjang?',
                message: 'Barang "' + itemName + '" akan dihapus dari transaksi saat ini.',
                confirmLabel: 'Hapus barang',
            })
            : true;
        if (!confirmed) return;
        removeButton.disabled = true;
        const row = removeButton.closest('[data-cart-item]');
        row?.classList.add('is-removing');
        await new Promise((resolve) => setTimeout(resolve, 230));
        try {
            const url = page.dataset.removeUrl.replace('__ID__', encodeURIComponent(removeButton.dataset.idBarang));
            renderCart(await request(url, { method: 'DELETE' }));
            setFeedback('Barang dihapus dari keranjang.', 'success');
        } catch (error) {
            setFeedback(error.message);
            row?.classList.remove('is-removing');
            removeButton.disabled = false;
        }
    });

    const closeModal = () => {
        modal.hidden = true;
        modal.setAttribute('aria-hidden', 'true');
    };
    modal?.addEventListener('click', (event) => {
        if (event.target.closest('[data-modal-close]')) closeModal();
        if (event.target.closest('[data-print-receipt]') && receiptUrl) window.open(receiptUrl, '_blank', 'noopener');
        if (event.target.closest('[data-new-transaction]')) closeModal();
    });

    // Scan Visual (VR): modul VR tidak menyentuh keranjang; ✓ mengirim `vr:tambah`, di sini diproses
    // lewat endpoint keranjang yang sama, lalu dibalas `vr:tambah-selesai` {ok, pesan} (spec VR 10.1).
    document.addEventListener('vr:tambah', async (event) => {
        const { id_barang: idBarang, jumlah } = event.detail || {};
        const selesai = (ok, pesan) => document.dispatchEvent(new CustomEvent('vr:tambah-selesai', { detail: { ok, pesan } }));
        try {
            renderCart(await request(page.dataset.addUrl, { method: 'POST', body: new URLSearchParams({ id_barang: idBarang, jumlah: String(jumlah || 1) }) }));
            selesai(true, 'Barang ditambahkan ke keranjang.');
        } catch (error) {
            if (error.data?.cart) renderCart(error.data.cart);
            selesai(false, error.message);
        }
    });
})();
</script>
@endpush
