@extends('layouts.app')

@section('content')
@php($editing = filled($barang))
@php($selectedJenis = old('jenis', $barang?->jenis ?? 'UMUM'))
@php($hargaBeli = old('harga_beli', $barang?->umum?->harga_beli !== null ? (float) $barang->umum->harga_beli : ''))
@php($hargaJual = old('harga_jual', $barang?->umum?->harga_jual !== null ? (float) $barang->umum->harga_jual : ''))
@php($hargaBeliIsi = old('harga_beli_isi', $barang?->drs?->harga_beli !== null ? (float) $barang->drs->harga_beli : ''))
@php($hargaIsi = old('harga_isi', $barang?->drs?->harga_isi !== null ? (float) $barang->drs->harga_isi : ''))
@php($hargaDeposit = old('harga_deposit', $barang?->drs?->harga_deposit !== null ? (float) $barang->drs->harga_deposit : ''))
<div class="page-heading"><div><h1>{{ $editing ? 'Edit Produk' : 'Tambah Produk' }}</h1></div></div>

<form method="POST" action="{{ $editing ? route('barang.update', $barang) : route('barang.store') }}" class="panel-card form-panel product-form">
    @csrf
    @if($editing)
        @method('PUT')
    @endif
    <section class="form-section" aria-labelledby="bagian-data">
        <h2 id="bagian-data">Data barang</h2>
        <div class="form-grid">
            <label class="is-wide" for="nama_barang">Nama barang<input id="nama_barang" name="nama_barang" value="{{ old('nama_barang', $barang?->nama_barang) }}" required></label>
            <label for="jenis">Jenis<select id="jenis" name="jenis" required><option value="UMUM" data-badge="UMUM" data-meta="Barang satuan biasa" @selected(old('jenis', $barang?->jenis) === 'UMUM')>Umum</option><option value="DRS" data-badge="DRS" data-meta="Galon atau LPG dengan deposit" @selected(old('jenis', $barang?->jenis) === 'DRS')>DRS</option></select></label>
            <label for="kategori_barang">Kategori<select id="kategori_barang" name="kategori_barang" required><option value="">Pilih kategori</option>@foreach($kategoris as $kategori)<option value="{{ $kategori->nama_kategori }}" @selected(old('kategori_barang', $barang?->kategori_barang) === $kategori->nama_kategori)>{{ $kategori->nama_kategori }}</option>@endforeach</select></label>
            <label for="barcode">Barcode
                <div class="input-with-action">
                    <input id="barcode" name="barcode" value="{{ old('barcode', $barang?->barcode) }}" placeholder="Ketik atau scan barcode">
                    <button class="pos-scan-button form-scan-button" type="button" data-open-barcode-scanner aria-label="Scan barcode dengan HP" title="Scan barcode dengan HP">
                        @include('partials.ph', ['name' => 'barcode', 'weight' => 'bold'])
                    </button>
                </div>
            </label>
            <label for="batas_minimum">Batas Minimum Stok<input id="batas_minimum" type="number" name="batas_minimum" value="{{ old('batas_minimum', $barang?->batas_minimum ?? 0) }}" min="0" required></label>
        </div>
    </section>
    <section class="form-section" aria-labelledby="bagian-harga">
        <h2 id="bagian-harga">Harga dan stok</h2>
        <div class="form-grid is-two">
            <label for="harga_beli" data-jenis-field="UMUM">Harga beli<input id="harga_beli" type="text" name="harga_beli" value="{{ $hargaBeli }}" min="0" inputmode="numeric" data-money-input></label>
            <label for="margin" data-jenis-field="UMUM">Margin (%)<input id="margin" data-no-stepper type="number" name="margin" value="{{ old('margin', $barang?->umum?->margin) }}" min="0" step="0.01" inputmode="decimal"><small class="field-note">Harga jual terhitung otomatis dari harga beli dan margin.</small></label>
            <label for="harga_jual" data-jenis-field="UMUM">Harga jual<input id="harga_jual" type="text" name="harga_jual" value="{{ $hargaJual }}" min="0" inputmode="numeric" data-money-input></label>
            <label for="stok" data-jenis-field="UMUM">Stok<input id="stok" type="number" name="stok" value="{{ old('stok', $barang?->umum?->stok ?? 0) }}" min="0"></label>
            <label for="harga_beli_isi" data-jenis-field="DRS">Harga beli isi<input id="harga_beli_isi" type="text" name="harga_beli_isi" value="{{ $hargaBeliIsi }}" min="0" inputmode="numeric" data-money-input></label>
            <label for="harga_isi" data-jenis-field="DRS">Harga jual isi<input id="harga_isi" type="text" name="harga_isi" value="{{ $hargaIsi }}" min="0" inputmode="numeric" data-money-input></label>
            <label for="harga_deposit" data-jenis-field="DRS">Harga deposit<input id="harga_deposit" type="text" name="harga_deposit" value="{{ $hargaDeposit }}" min="0" inputmode="numeric" data-money-input></label>
            <label for="stok_segel" data-jenis-field="DRS">Stok segel<input id="stok_segel" type="number" name="stok_segel" value="{{ old('stok_segel', $barang?->drs?->stok_segel ?? 0) }}" min="0"></label>
            <label for="stok_kosong" data-jenis-field="DRS">Stok kosong<input id="stok_kosong" type="number" name="stok_kosong" value="{{ old('stok_kosong', $barang?->drs?->stok_kosong ?? 0) }}" min="0"></label>
        </div>
    </section>
    <div class="form-actions"><a class="secondary-button" href="{{ route('barang.index') }}">Kembali</a><button class="primary-button with-arrow" type="submit">{{ $editing ? 'Simpan perubahan' : 'Simpan produk' }}</button></div>
</form>

<div class="pos-modal" data-barcode-modal data-scanner-start-url="{{ route('transaksi.barcode-scanner.start') }}" hidden aria-hidden="true">
    <div class="pos-modal-backdrop" data-barcode-close></div>
    <section class="pos-modal-dialog barcode-dialog" role="dialog" aria-modal="true" aria-labelledby="barcode-modal-title">
        <button class="pos-modal-close" type="button" aria-label="Tutup scanner barcode" title="Tutup scanner barcode" data-barcode-close><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
        <h2 id="barcode-modal-title">Scan barcode produk</h2>
        <p class="pos-modal-note" data-barcode-status>Kamera HP menyala otomatis selama jendela ini terbuka. Setelah 1 barcode terbaca, kode langsung masuk ke kolom Barcode dan jendela ini tertutup.</p>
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
</div>

<script>
    const jenisSelect = document.querySelector('#jenis');
    const jenisFields = document.querySelectorAll('[data-jenis-field]');
    const hargaBeliInput = document.querySelector('#harga_beli');
    const marginInput = document.querySelector('#margin');
    const hargaJualInput = document.querySelector('#harga_jual');
    let lastCalculatedHargaJual = '';
    let hargaJualEditedManually = false;

    const parseMoney = (value) => Number(String(value).replace(/\./g, '').replace(',', '.')) || 0;
    const formatMoney = (value) => Number(value || 0).toLocaleString('id-ID');

    const calculateHargaJual = () => {
        const hargaBeli = parseMoney(hargaBeliInput.value);
        const margin = Number(marginInput.value);
        if (!Number.isFinite(hargaBeli) || !Number.isFinite(margin) || hargaBeli < 0 || margin < 0) return;

        // Dibulatkan ke rupiah penuh: kolom uang membuang semua non-angka saat kirim, jadi "2.298,85" akan terkirim 229885.
        const hargaJual = Math.round(hargaBeli + (hargaBeli * margin / 100));
        lastCalculatedHargaJual = formatMoney(hargaJual);
        hargaJualInput.value = lastCalculatedHargaJual;
    };

    const syncJenisFields = () => {
        const selectedJenis = jenisSelect.value;

        jenisFields.forEach((field) => {
            const isActive = field.dataset.jenisField === selectedJenis;
            field.hidden = !isActive;
            field.setAttribute('aria-hidden', String(!isActive));
            field.querySelectorAll('input, select').forEach((input) => {
                input.disabled = !isActive;
                input.required = isActive;
            });
        });
    };

    jenisSelect.addEventListener('change', syncJenisFields);
    [hargaBeliInput, marginInput].forEach((input) => input.addEventListener('input', () => {
        if (!hargaJualEditedManually || hargaJualInput.value === lastCalculatedHargaJual) {
            hargaJualEditedManually = false;
            calculateHargaJual();
        }
    }));
    hargaJualInput.addEventListener('input', () => {
        hargaJualEditedManually = parseMoney(hargaJualInput.value) !== parseMoney(lastCalculatedHargaJual);
    });
    syncJenisFields();

    // Cegah klik ganda pada "Simpan produk" yang membuat dua produk sama. Tombol dinyalakan lagi bila halaman dipulihkan dari riwayat.
    const productForm = document.querySelector('.product-form');
    const productSubmit = productForm?.querySelector('button[type="submit"]');
    productForm?.addEventListener('submit', () => { if (productSubmit) productSubmit.disabled = true; });
    window.addEventListener('pageshow', (event) => { if (event.persisted && productSubmit) productSubmit.disabled = false; });

    // Scan barcode lewat kamera HP (Wi-Fi LAN atau kabel USB): 1 kali scan langsung mengisi kolom #barcode dan menutup modal.
    const csrfToken = @json(csrf_token());
    const barcodeInput = document.querySelector('#barcode');
    const barcodeModal = document.querySelector('[data-barcode-modal]');
    const openScannerButton = document.querySelector('[data-open-barcode-scanner]');
    let phoneScanner = null;
    let phoneScannerTimer = null;
    let phoneScannerPolling = false;
    let phoneScannerActive = false;
    let scanRun = 0;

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
            const expired = response.status === 401 || response.status === 419;
            const error = new Error(expired ? 'Sesi login sudah berakhir. Muat ulang halaman ini, lalu masuk lagi.' : (data.message || 'Permintaan tidak dapat diproses.'));
            error.data = data;
            error.status = response.status;
            throw error;
        }
        return data;
    };

    const phoneStatus = () => barcodeModal?.querySelector('[data-phone-scanner-status]');
    const phoneLinkPanel = () => barcodeModal?.querySelector('[data-phone-scanner-link]');
    const phoneNewButton = () => barcodeModal?.querySelector('[data-start-phone-scanner]');

    const setArmed = (aktif) => request(phoneScanner.armPath, { method: 'POST', body: new URLSearchParams({ aktif: aktif ? '1' : '0' }) });

    const stopBarcodePolling = () => {
        scanRun += 1;
        clearTimeout(phoneScannerTimer);
        phoneScannerTimer = null;
        phoneScannerActive = false;
        phoneScannerPolling = false;
    };

    const closeBarcodeScanner = ({ destroySession = false } = {}) => {
        stopBarcodePolling();
        if (phoneScanner) {
            if (destroySession) {
                const old = phoneScanner;
                phoneScanner = null;
                request(old.closePath, { method: 'DELETE' }).catch(() => {});
            } else {
                setArmed(false).catch(() => {});
            }
        }
        if (barcodeModal) {
            barcodeModal.hidden = true;
            barcodeModal.setAttribute('aria-hidden', 'true');
        }
    };

    const showPhoneConnection = (connected) => {
        const linkPanel = phoneLinkPanel();
        if (linkPanel) linkPanel.hidden = connected;
        if (phoneStatus()) {
            phoneStatus().textContent = connected
                ? 'HP tersambung. Arahkan kamera HP ke barcode produk.'
                : 'Buka tautan di HP (login dengan akun yang sama), atau scan QR ini.';
        }
    };

    const applyScannedBarcode = (barcode) => {
        if (barcodeInput) {
            barcodeInput.value = barcode;
            barcodeInput.dispatchEvent(new Event('input', { bubbles: true }));
            barcodeInput.dispatchEvent(new Event('change', { bubbles: true }));
        }
        closeBarcodeScanner();
        barcodeInput?.focus();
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
                applyScannedBarcode(result.barcode);
                return;
            }
            phoneScannerTimer = setTimeout(pollPhoneScanner, 400);
        } catch (error) {
            if (run !== scanRun) return;
            if ([401, 404, 419].includes(error.status)) {
                stopBarcodePolling();
                phoneScanner = null;
                if (phoneNewButton()) phoneNewButton().hidden = false;
                if (phoneStatus()) phoneStatus().textContent = 'Sesi scanner berakhir. Buat tautan baru untuk menyambungkan HP lagi.';
            } else {
                if (phoneStatus()) phoneStatus().textContent = 'Koneksi terganggu, mencoba lagi...';
                phoneScannerTimer = setTimeout(pollPhoneScanner, 1000);
            }
        } finally {
            if (run === scanRun) phoneScannerPolling = false;
        }
    };

    const createPhoneSession = async () => {
        const session = await request(barcodeModal.dataset.scannerStartUrl, { method: 'POST', body: new URLSearchParams() });
        const phoneUrl = `${window.location.origin}${session.phone_path}`;
        phoneScanner = { pollPath: session.poll_path, closePath: session.close_path, armPath: session.arm_path };
        barcodeModal.querySelector('[data-phone-scanner-url]').value = phoneUrl;
        barcodeModal.querySelector('[data-phone-scanner-qr]').innerHTML = window.createBarcodePairingQr ? window.createBarcodePairingQr(phoneUrl) : '';
    };

    const startPhoneScanner = async ({ fresh = false } = {}) => {
        if (!barcodeModal) return;
        const startButton = phoneNewButton();
        if (startButton) startButton.hidden = true;
        stopBarcodePolling();
        const run = scanRun;
        if (phoneStatus()) phoneStatus().textContent = 'Menyiapkan sesi scanner...';
        try {
            if (fresh && phoneScanner) {
                const old = phoneScanner;
                phoneScanner = null;
                request(old.closePath, { method: 'DELETE' }).catch(() => {});
            }
            if (!phoneScanner) await createPhoneSession();
            if (run !== scanRun) return;
            try {
                await setArmed(true);
            } catch (error) {
                if (error.status !== 404) throw error;
                await createPhoneSession();
                if (run !== scanRun) return;
                await setArmed(true);
            }
            if (run !== scanRun) {
                setArmed(false).catch(() => {});
                return;
            }
            phoneScannerActive = true;
            showPhoneConnection(false);
            if (phoneLinkPanel()) phoneLinkPanel().hidden = false;
            pollPhoneScanner();
        } catch (error) {
            if (run !== scanRun) return;
            if (startButton) startButton.hidden = false;
            if (phoneStatus()) phoneStatus().textContent = error.message || 'Sesi scanner gagal dibuat.';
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
        if (!barcodeModal) return;
        if (!barcodeModal.hidden && phoneScannerActive) return;
        barcodeModal.hidden = false;
        barcodeModal.setAttribute('aria-hidden', 'false');
        startPhoneScanner();
    };

    openScannerButton?.addEventListener('click', openBarcodeScanner);
    barcodeModal?.addEventListener('click', (event) => {
        if (event.target.closest('[data-barcode-close]')) closeBarcodeScanner();
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && barcodeModal && !barcodeModal.hidden) {
            closeBarcodeScanner();
        }
    });
    window.addEventListener('pagehide', () => {
        closeBarcodeScanner({ destroySession: true });
    });

</script>
@endsection
