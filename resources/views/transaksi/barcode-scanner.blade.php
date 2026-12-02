<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Scanner Barcode | Sidoarum Mart</title>
    @include('partials.theme-init')
    @include('partials.favicon')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="phone-scanner-page">
    <main class="phone-scanner-card" data-phone-scanner-page data-receive-path="{{ $receivePath }}" data-state-path="{{ $statePath }}">
        <p class="eyebrow">Scanner POS</p>
        <h1>Scan barcode dari HP</h1>
        <p class="pos-modal-note" data-phone-scanner-status role="status" aria-live="polite">Menghubungkan ke laptop...</p>
        <div class="barcode-video-frame" data-phone-scanner-frame hidden><video data-phone-scanner-video autoplay muted playsinline></video><span class="barcode-guide" aria-hidden="true"></span></div>
        <p class="phone-scanner-result" data-phone-scanner-result role="status" aria-live="polite"></p>
        <button class="primary-button" type="button" data-phone-scanner-toggle disabled>Aktifkan kamera</button>
    </main>
    <script type="module">
        // HP hanya kamera. Laptop yang membuka sesi lewat menu Scan barcode; di HP pengguna bisa mengaktifkan
        // atau menonaktifkan kamera kapan saja selama sesi di laptop masih terbuka.
        const page = document.querySelector('[data-phone-scanner-page]');
        const video = page.querySelector('[data-phone-scanner-video]');
        const frame = page.querySelector('[data-phone-scanner-frame]');
        const status = page.querySelector('[data-phone-scanner-status]');
        const resultText = page.querySelector('[data-phone-scanner-result]');
        const toggleButton = page.querySelector('[data-phone-scanner-toggle]');
        const csrfToken = document.querySelector('meta[name="csrf-token"]').content;
        const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
        const JEDA_SCAN_BERIKUTNYA_MS = 1200;
        let scanner = null;
        let opening = false;
        let submitting = false;
        let ended = false;
        let laptopAktif = false;
        let kameraDiaktifkanHp = true;
        let timer = null;

        const syncToggleButton = () => {
            if (!toggleButton) return;
            const kameraMenyala = Boolean(scanner || opening);
            toggleButton.textContent = kameraMenyala ? 'Nonaktifkan kamera' : 'Aktifkan kamera';
            toggleButton.disabled = ended || opening || (!kameraMenyala && !laptopAktif);
            toggleButton.setAttribute('aria-pressed', String(kameraMenyala));
        };

        const stopScanner = () => {
            scanner?.stop();
            scanner = null;
            frame.hidden = true;
            syncToggleButton();
        };

        const idle = (message) => {
            stopScanner();
            status.textContent = message;
        };

        const sendBarcode = async (barcode) => {
            submitting = true;
            navigator.vibrate?.(120);
            status.textContent = 'Mengirim barcode ke laptop...';
            resultText.textContent = barcode;
            try {
                const response = await fetch(page.dataset.receivePath, {
                    method: 'POST',
                    headers: { ...headers, 'X-CSRF-TOKEN': csrfToken, 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
                    body: new URLSearchParams({ barcode }),
                });
                if ([401, 404, 419].includes(response.status)) {
                    ended = true;
                    laptopAktif = false;
                    idle('Sesi berakhir. Tekan Scan barcode di laptop, lalu buka tautan baru.');
                    return;
                }
                const data = await response.json().catch(() => ({}));
                if (!response.ok) throw new Error(data.message || 'Barcode gagal dikirim. Periksa koneksi laptop.');
                if (kameraDiaktifkanHp && scanner) {
                    status.textContent = 'Terkirim ke laptop. Arahkan kamera ke barcode berikutnya.';
                }
                await new Promise((resolve) => setTimeout(resolve, JEDA_SCAN_BERIKUTNYA_MS));
            } catch (error) {
                if (kameraDiaktifkanHp && scanner) {
                    status.textContent = error.message;
                }
                await new Promise((resolve) => setTimeout(resolve, JEDA_SCAN_BERIKUTNYA_MS));
            } finally {
                submitting = false;
                if (!laptopAktif && !opening && scanner) {
                    idle('Terkirim ke laptop. Menunggu perintah Scan barcode dari laptop.');
                }
            }
        };

        const startScanner = async () => {
            if (scanner || opening || ended || !kameraDiaktifkanHp) return;
            if (!window.createBarcodeScanner || !navigator.mediaDevices?.getUserMedia) {
                kameraDiaktifkanHp = false;
                status.textContent = 'Kamera tidak tersedia. Buka halaman ini lewat HTTPS atau alamat localhost, dan izinkan akses kamera.';
                syncToggleButton();
                return;
            }
            opening = true;
            resultText.textContent = '';
            status.textContent = 'Membuka kamera...';
            frame.hidden = false;
            syncToggleButton();
            try {
                const created = window.createBarcodeScanner(video, (barcode) => {
                    if (submitting || ended || !kameraDiaktifkanHp || scanner !== created) return;
                    sendBarcode(barcode);
                });
                scanner = created;
                await created.start();
                if (scanner !== created || !kameraDiaktifkanHp || ended) {
                    // Dihentikan saat kamera masih dibuka (pengguna menekan Nonaktifkan atau sesi ditutup):
                    // stop() saat itu belum punya kendali, jadi kamera baru dilepas sekarang.
                    created.stop();
                    return;
                }
                status.textContent = 'Arahkan kamera ke barcode produk. Barcode terbaca otomatis.';
            } catch (error) {
                kameraDiaktifkanHp = false;
                stopScanner();
                status.textContent = error.name === 'NotAllowedError'
                    ? 'Izin kamera ditolak. Izinkan akses kamera dari pengaturan browser HP.'
                    : 'Kamera gagal dibuka. Pastikan halaman memakai HTTPS atau localhost dan kamera tidak sedang dipakai aplikasi lain.';
            } finally {
                opening = false;
                syncToggleButton();
            }
        };

        toggleButton?.addEventListener('click', () => {
            if (ended || opening) return;
            if (scanner) {
                kameraDiaktifkanHp = false;
                submitting = false;
                idle('Kamera dinonaktifkan. Ketuk Aktifkan kamera untuk mulai scan lagi.');
            } else if (laptopAktif) {
                kameraDiaktifkanHp = true;
                startScanner();
            }
        });

        // Tanya laptop apakah sesi scan aktif. Sekaligus menandai HP terhubung.
        const check = async () => {
            if (ended) return;
            try {
                const response = await fetch(page.dataset.statePath, { headers });
                if ([401, 404, 419].includes(response.status)) {
                    ended = true;
                    laptopAktif = false;
                    idle('Sesi berakhir. Tekan Scan barcode di laptop, lalu buka tautan baru.');
                    return;
                }
                const data = await response.json();
                laptopAktif = Boolean(data.aktif);
                syncToggleButton();
                if (laptopAktif) {
                    if (kameraDiaktifkanHp) startScanner();
                } else if (!submitting && !opening && scanner) {
                    idle('Menunggu perintah Scan barcode dari laptop.');
                } else if (!submitting && !opening && !scanner && !resultText.textContent) {
                    status.textContent = 'Terhubung. Tekan Scan barcode di laptop untuk mulai.';
                }
            } catch {
                if (!scanner && !submitting) status.textContent = 'Tidak bisa menjangkau laptop. Periksa koneksi.';
            }
            timer = setTimeout(check, 600);
        };

        check();
        window.addEventListener('pagehide', () => { ended = true; clearTimeout(timer); stopScanner(); }, { once: true });
    </script>
</body>
</html>
