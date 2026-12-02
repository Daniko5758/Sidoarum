// Mode Scan Visual di halaman kasir (spec VR 10.1-10.3, Docs/DESIGN.md bagian 40). Entry Vite terpisah, hanya dimuat di transaksi/create.
// Modul ini TIDAK menyentuh keranjang: ✓ mengirim event `vr:tambah`, skrip inline halaman membalas `vr:tambah-selesai`.
import { GalatVr, PemindaiVr, PenjalanModel, muatModel } from './scanner/visual-recognition.js';
import { STATUS } from './scanner/vr-state.js';

const panel = document.querySelector('[data-vr-mode]');
const tombolBuka = document.querySelector('[data-open-vr]');
const modal = document.querySelector('[data-vr-modal]');

if (panel && tombolBuka && modal) {
    const d = panel.dataset;
    const $ = (selektor) => panel.querySelector(selektor);
    const $m = (selektor) => modal.querySelector(selektor);
    // Modal dipindah ke <body> agar latar blur menutup seluruh layar (sidebar dan bilah atas), sama seperti modal notifikasi.
    // Di dalam konten halaman, blur hanya mengenai area konten.
    document.body.append(modal);
    const pesan = $('[data-vr-pesan]');
    const peringatan = $('[data-vr-peringatan]');
    const pasang = $('[data-vr-pair]');
    const qr = $('[data-vr-qr]');
    const urlInput = $('[data-vr-url]');
    const bingkai = $('[data-vr-bingkai]');
    const gambar = $('[data-vr-img]');
    const badge = $('[data-vr-badge]');
    const statistik = $('[data-vr-stat]');
    const kartu = $m('[data-vr-kartu]');
    const kartuFoto = $m('[data-vr-kartu-foto]');
    const namaEl = $m('[data-vr-nama]');
    const hargaEl = $m('[data-vr-harga]');
    const habisEl = $m('[data-vr-habis]');
    const kartuPesan = $m('[data-vr-kartu-pesan]');
    const tombolSetuju = $m('[data-vr-setuju]');
    const tombolTolak = $m('[data-vr-tolak]');
    const panelLabel = $m('[data-vr-label]');
    const kandidatEl = $m('[data-vr-kandidat]');
    const cariInput = $m('[data-vr-cari]');
    const cariHasil = $m('[data-vr-cari-hasil]');
    const labelPesan = $m('[data-vr-label-pesan]');
    const tombolLewati = $m('[data-vr-lewati]');
    let versiModel = '';
    let cariTimer = null;

    let pemindai = null;
    let penjalan = null;
    let sesi = null;
    // `generasi` naik tiap mode ditutup; pembukaan yang masih memuat model/sesi dari generasi lama dibatalkan.
    // `membuka` = generasi pembukaan yang sedang memuat (null bila tidak ada).
    let generasi = 0;
    let membuka = null;
    let kartuNomor = 0;
    let barangKartu = null;
    let terhubung = false;
    let ditolak = null;
    let abaikanPanel = false;

    const rupiah = (angka) => `Rp ${new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(Number(angka) || 0)}`;
    const tampil = (teks, galat = false) => {
        pesan.textContent = teks;
        pesan.classList.toggle('vr-pesan-galat', galat);
    };
    const notifikasi = (message) => window.notify?.({ type: 'error', title: 'Pindai Visual', message });

    // Teks status wajib menyertai warna bingkai (Docs/DESIGN.md 35 dan 40.2).
    const TAMPILAN = {
        [STATUS.SIAP]: ['kosong', 'Tidak ada produk'],
        [STATUS.MENGAMATI]: ['mengamati', 'Mengamati…'],
        [STATUS.KARTU]: ['dikenali', 'Produk dikenali'],
        [STATUS.PANEL_LABEL]: ['dikenali', 'Produk dikenali'],
        [STATUS.MENUNGGU_KOSONG]: ['kosong', 'Angkat produk dari kotak'],
    };
    const tampilkanStatus = (status) => {
        const [kode, teks] = TAMPILAN[status] ?? TAMPILAN[STATUS.SIAP];
        bingkai.dataset.status = kode;
        badge.textContent = teks;
        badge.dataset.status = kode;
    };

    const sembunyikanKartu = () => {
        kartuNomor += 1; // hasil permintaan data kartu yang terlambat diabaikan
        barangKartu = null;
        kartu.hidden = true;
        kartuFoto.removeAttribute('src');
        kartuPesan.hidden = true;
        kartuPesan.textContent = '';
    };

    const atur = (tombol, aktif) => { tombol.disabled = !aktif; };

    // Modal tampil selama kartu atau panel label tampil. Fokus dipindah ke tombol utama agar bisa dipakai dengan keyboard.
    const perbaruiModal = () => {
        const tampilModal = !kartu.hidden || !panelLabel.hidden;
        if (modal.hidden === !tampilModal) {
            // Kartu baru tampil saat animasi keluar modal (ui.js, 210 ms) masih berjalan, mis. sesudah memilih label di
            // panel: modal tampak "terbuka" padahal pewaktu ui.js akan menyembunyikannya di bawah kartu. Ubah atribut
            // `hidden` dua kali supaya ui.js membatalkan animasi keluarnya.
            if (tampilModal && modal.classList.contains('is-leaving')) {
                modal.hidden = true;
                modal.hidden = false;
                modal.setAttribute('aria-hidden', 'false');
            }
            return;
        }
        modal.hidden = !tampilModal;
        modal.setAttribute('aria-hidden', String(!tampilModal));
    };
    const pantauModal = new MutationObserver(perbaruiModal);
    pantauModal.observe(kartu, { attributes: true, attributeFilter: ['hidden'] });
    pantauModal.observe(panelLabel, { attributes: true, attributeFilter: ['hidden'] });
    const fokusKartu = () => { (tombolSetuju.disabled ? tombolTolak : tombolSetuju).focus({ preventScroll: true }); };

    // Pesan dasar sesuai koneksi HP; dipulihkan setelah jeda tab atau galat sementara.
    const pesanKoneksi = () => tampil(terhubung
        ? 'Kamera HP terhubung. Letakkan 1 produk, sisi depan, di dalam kotak.'
        : 'Menunggu kamera HP…');

    const tampilkanKartu = async (id) => {
        const nomor = (kartuNomor += 1);
        kartu.hidden = true;
        let data = null;
        try {
            const respons = await fetch(d.barangUrl.replace('__ID__', encodeURIComponent(id)), { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            if (respons.ok) data = await respons.json();
        } catch { /* ditangani di bawah */ }
        if (nomor !== kartuNomor || !pemindai) return; // mode ditutup atau kartu lain menggantikan
        if (!data || data.vr_aktif === false) {
            // Barang tidak ada atau VR-nya dimatikan: hasil diabaikan, tidak ada kartu (spec 15).
            abaikanPanel = true; // lewat PANEL_LABEL tanpa membuka panel dan tanpa umpan balik
            pemindai.kirim({ tipe: 'tolak' });
            abaikanPanel = false;
            pemindai.kirim({ tipe: 'lewati' });
            tampil('Barang ini belum bisa dikenali Pindai Visual. Pakai pencarian atau barcode.');
            return;
        }
        barangKartu = data;
        namaEl.textContent = data.name;
        hargaEl.textContent = data.price === null ? '-' : rupiah(data.price);
        const habis = Number(data.stock) < 1;
        habisEl.hidden = !habis;
        kartuPesan.hidden = true;
        atur(tombolSetuju, !habis && data.price !== null);
        atur(tombolTolak, true);
        const frameKartu = pemindai?.snapshot?.frame;
        if (frameKartu) { kartuFoto.src = `data:image/jpeg;base64,${frameKartu}`; kartuFoto.hidden = false; } else { kartuFoto.hidden = true; }
        kartu.hidden = false;
        fokusKartu();
        tampil(habis ? 'Stok habis.' : 'Periksa produk, lalu tekan Setujui atau Tolak.');
    };

    const tanganiEfek = (efek) => {
        if (efek.tipe === 'kartu') {
            tampilkanKartu(efek.id);
        } else if (efek.tipe === 'tambah') {
            atur(tombolSetuju, false);
            atur(tombolTolak, false);
            document.dispatchEvent(new CustomEvent('vr:tambah', { detail: { id_barang: efek.id, jumlah: 1 } }));
        } else if (efek.tipe === 'panel' && !abaikanPanel) {
            bukaPanelLabel(efek.ditolak);
        }
    };

    // ---- Panel label benar dan umpan balik ✗ (spec VR 10.4 dan 11) ----
    const base64KeBlob = (b64) => {
        const bin = atob(b64);
        const bytes = new Uint8Array(bin.length);
        for (let i = 0; i < bin.length; i += 1) bytes[i] = bin.charCodeAt(i);
        return new Blob([bytes], { type: 'image/jpeg' });
    };

    const ambilBarang = async (id) => {
        try {
            const respons = await fetch(d.barangUrl.replace('__ID__', encodeURIComponent(id)), { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            return respons.ok ? await respons.json() : null;
        } catch {
            return null;
        }
    };

    /** Simpan crop terakhir + prediksi model. Tanpa idBenar = "Lewati". Sekali per frame pemicu; kasir tidak menunggu. */
    const kirimUmpanBalik = (idBenar, sumberLabel) => {
        const snap = pemindai?.snapshot;
        if (!snap || snap.terkirim) return;
        snap.terkirim = true;
        const form = new FormData();
        form.append('file', base64KeBlob(snap.frame), 'crop.jpg');
        form.append('id_barang_prediksi', snap.hasil.id);
        form.append('skor', snap.hasil.p1.toFixed(4));
        form.append('margin', Math.max(0, snap.hasil.margin).toFixed(4));
        form.append('versi_model', versiModel);
        form.append('sumber_kamera', 'HP');
        form.append('embedding', JSON.stringify(Array.from(snap.hasil.embedding, (v) => Number(v.toFixed(6)))));
        if (idBenar) {
            form.append('id_barang_benar', idBenar);
            form.append('sumber_label', sumberLabel);
        }
        fetch(d.feedbackUrl, { method: 'POST', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': d.csrf }, body: form })
            .then((respons) => { if (!respons.ok) throw new Error('gagal'); })
            .catch(() => tampil('Foto koreksi belum tersimpan; pemindaian tetap berjalan.', true));
    };

    const tutupPanelLabel = () => {
        clearTimeout(cariTimer);
        panelLabel.hidden = true;
        kandidatEl.replaceChildren();
        cariHasil.replaceChildren();
        cariInput.value = '';
        labelPesan.hidden = true;
        ditolak = null;
    };

    const tombolBarang = (id, nama, sumber) => {
        const tombol = document.createElement('button');
        tombol.type = 'button';
        tombol.className = 'secondary-button';
        tombol.textContent = nama;
        tombol.addEventListener('click', () => pilihLabel(id, sumber));
        return tombol;
    };

    const pilihLabel = async (id, sumber) => {
        const data = await ambilBarang(id);
        if (!pemindai) return;
        if (!data || data.vr_aktif === false) {
            labelPesan.textContent = 'Barang ini tidak termasuk Pindai Visual. Tambahkan lewat pencarian atau barcode.';
            labelPesan.hidden = false;
            return;
        }
        kirimUmpanBalik(id, sumber);
        tutupPanelLabel();
        pemindai.kirim({ tipe: 'pilih_label', id }); // kembali ke KARTU untuk produk pilihan
    };

    const bukaPanelLabel = async (idDitolak) => {
        ditolak = idDitolak;
        sembunyikanKartu();
        labelPesan.hidden = true;
        cariInput.value = '';
        cariHasil.replaceChildren();
        panelLabel.hidden = false;
        tombolLewati.focus({ preventScroll: true });
        tampil('Pilih produk yang benar, cari namanya, atau lewati.');
        const kandidat = (pemindai?.snapshot?.hasil.kandidat ?? []).filter((k) => k.id !== idDitolak).slice(0, 3);
        const daftar = await Promise.all(kandidat.map(async (k) => ({ id: k.id, nama: (await ambilBarang(k.id))?.name ?? k.id })));
        if (ditolak !== idDitolak || panelLabel.hidden) return; // panel sudah ditutup atau diganti
        kandidatEl.replaceChildren(...daftar.map((k) => tombolBarang(k.id, k.nama, 'KANDIDAT')));
    };

    cariInput.addEventListener('input', () => {
        clearTimeout(cariTimer);
        cariTimer = setTimeout(async () => {
            const q = cariInput.value.trim();
            if (!q) { cariHasil.replaceChildren(); return; }
            try {
                const respons = await fetch(`${d.cariUrl}?q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                const data = await respons.json();
                if (cariInput.value.trim() !== q) return; // hasil basi
                cariHasil.replaceChildren(...data.products.filter((p) => p.id !== ditolak).slice(0, 6).map((p) => tombolBarang(p.id, `${p.name} · ${rupiah(p.price)}`, 'CARI')));
            } catch {
                cariHasil.replaceChildren();
            }
        }, 250);
    });

    tombolLewati.addEventListener('click', () => {
        if (!pemindai) return;
        kirimUmpanBalik(null, null);
        tutupPanelLabel();
        pemindai.kirim({ tipe: 'lewati' });
        tampil('Dilewati. Angkat produk dari kotak, lalu letakkan lagi.');
    });

    document.addEventListener('vr:tambah-selesai', (event) => {
        if (!pemindai) return;
        const { ok, pesan: teks } = event.detail || {};
        pemindai.kirim({ tipe: 'tambah_selesai', ok: Boolean(ok) });
        if (ok) {
            const nama = barangKartu?.name;
            sembunyikanKartu();
            tampil(nama ? `${nama} ditambahkan ke keranjang. Angkat produk dari kotak.` : 'Ditambahkan ke keranjang. Angkat produk dari kotak.');
        } else {
            kartuPesan.textContent = teks || 'Barang belum ditambahkan ke keranjang.';
            kartuPesan.hidden = false;
            atur(tombolSetuju, Number(barangKartu?.stock) >= 1 && barangKartu?.price !== null);
            atur(tombolTolak, true);
        }
    });

    tombolSetuju.addEventListener('click', () => pemindai?.kirim({ tipe: 'setuju' }));
    tombolTolak.addEventListener('click', () => pemindai?.kirim({ tipe: 'tolak' }));

    const panggil = (url, method, tambahan = {}) => fetch(url, {
        method,
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': d.csrf },
        ...tambahan,
    });

    const bersihkan = () => {
        pemindai?.hentikan();
        penjalan?.hentikan(); // worker bisa sudah dibuat walau pemindai belum (galat saat membuka)
        pemindai = null;
        penjalan = null;
        tutupPanelLabel();
        sembunyikanKartu();
        gambar.removeAttribute('src');
        pasang.hidden = true;
        terhubung = false;
        statistik.textContent = '';
        tampilkanStatus(STATUS.SIAP);
    };

    const tutup = async ({ tutupPanel = true } = {}) => {
        generasi += 1; // membatalkan pembukaan yang masih memuat (kalau tidak, sesi kamera HP muncul sendiri di panel tertutup)
        const lama = sesi;
        sesi = null;
        bersihkan();
        if (tutupPanel) panel.hidden = true;
        if (lama) { try { await panggil(lama.closePath, 'DELETE'); } catch { /* sesi kedaluwarsa sendiri */ } }
    };

    const buka = async () => {
        if (pemindai || membuka === generasi) return;
        const g = generasi;
        const batal = () => g !== generasi;
        membuka = g;
        panel.hidden = false;
        peringatan.hidden = true;
        tampilkanStatus(STATUS.SIAP);
        tampil('Menyiapkan Pindai Visual…');
        panel.setAttribute('aria-busy', 'true');
        try {
            const model = await muatModel(d.modelUrl);
            if (batal()) return; // panel ditutup saat model diunduh
            peringatan.hidden = model.meta.kalibrasi_sah !== false;
            versiModel = String(model.meta.version);
            penjalan = new PenjalanModel();
            await penjalan.init(model.onnx);
            if (batal()) return;

            const respons = await panggil(d.startUrl, 'POST');
            const data = await respons.json().catch(() => ({}));
            if (batal()) {
                // Ditutup saat sesi dibuat: sesi yang baru jadi ini tidak akan dipakai siapa pun, tutup di server.
                if (respons.ok && data.close_path) panggil(data.close_path, 'DELETE').catch(() => {});
                return;
            }
            if (!respons.ok) throw new Error(data.message || 'Sesi kamera HP gagal dibuat.');
            sesi = { closePath: data.close_path };
            const urlHp = `${window.location.origin}${data.phone_path}`;
            urlInput.value = urlHp;
            qr.innerHTML = window.createBarcodePairingQr ? window.createBarcodePairingQr(urlHp) : '';
            pasang.hidden = false;
            const lokal = ['localhost', '127.0.0.1', '[::1]'].includes(window.location.hostname);
            tampil(lokal
                ? 'Kamera HP belum bisa tersambung dari alamat ini. Minta pemilik menyalakan sambungan USB (lihat Panduan), atau buka aplikasi lewat https://<IP-LAN>:8443.'
                : 'Buka tautan di HP (akun sama, Wi-Fi sama), lalu ketuk Mulai kirim.');

            let hitung = 0;
            pemindai = new PemindaiVr({
                model,
                penjalan,
                pollPath: data.poll_path,
                pollMs: Number(d.pollMs) || 150,
                frameTtlMs: (Number(d.frameTtl) || 10) * 1000,
                callback: {
                    onStatus: (state) => tampilkanStatus(state.status),
                    onFrame: (b64) => {
                        const status = pemindai?.state?.status;
                        if (status === STATUS.KARTU || status === STATUS.PANEL_LABEL) return; // pause: pratinjau berhenti sampai kasir memilih
                        gambar.src = `data:image/jpeg;base64,${b64}`;
                    },
                    onKoneksi: (nyambung) => {
                        terhubung = nyambung;
                        pasang.hidden = nyambung;
                        pesanKoneksi();
                    },
                    onJeda: (jeda) => (jeda ? tampil('Tab kasir harus tampil di depan.', true) : pesanKoneksi()),
                    onEfek: tanganiEfek,
                    onHasil: () => {
                        hitung += 1;
                        if (hitung % 10 === 0) {
                            const s = pemindai?.statistik();
                            if (s) statistik.textContent = `Inferensi median ${s.inferensiMedianMs.toFixed(1)} ms · ${s.frame} frame diproses`;
                        }
                    },
                    onSesiHabis: () => {
                        notifikasi('Sesi kamera HP berakhir. Buka Pindai Visual lagi untuk menyambungkan ulang.');
                        sesi = null;
                        tutup();
                    },
                    onGalat: (teks) => (teks ? tampil(teks, true) : pesanKoneksi()),
                },
            });
            pemindai.mulai();
        } catch (error) {
            if (batal()) return; // galat akibat penutupan (mis. worker dihentikan saat init): tidak perlu dilaporkan
            if (error instanceof GalatVr && error.kode === 'tidak_ada') {
                tampil('Model PV belum tersedia.', true);
            } else {
                tampil(error.message || 'Pindai Visual gagal dibuka.', true);
                notifikasi(error.message || 'Pindai Visual gagal dibuka.');
            }
            await tutup({ tutupPanel: error instanceof GalatVr && error.kode === 'tidak_ada' ? false : true });
        } finally {
            if (membuka === g) {
                membuka = null;
                panel.removeAttribute('aria-busy');
            }
        }
    };

    tombolBuka.addEventListener('click', buka);
    $('[data-vr-tutup]').addEventListener('click', () => tutup());
    // Halaman ditutup, dimuat ulang, atau ditinggalkan: lepas pemindai dan tutup sesi di server. Tanpa DELETE, HP terus
    // mengirim frame (tiap frame memperpanjang umur sesi) dan kameranya menyala sampai halaman HP ditutup.
    window.addEventListener('pagehide', () => {
        generasi += 1;
        const lama = sesi;
        sesi = null;
        bersihkan();
        panel.hidden = true;
        if (lama) panggil(lama.closePath, 'DELETE', { keepalive: true }).catch(() => {});
    });
}
