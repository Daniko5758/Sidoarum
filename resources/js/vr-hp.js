// Halaman kamera HP untuk mode VR: kirim frame 224x224 ke laptop lewat relay (spec VR 10.5 dan 14.2).
// Kamera hanya HP. Frame berikutnya dikirim setelah respons sebelumnya selesai (maks kirim_fps per detik).
import { bukaKamera, kameraTersedia, pesanGalatKamera } from './scanner/camera.js';
import { ambilFotoJpeg, kotakPanduanPersen } from './scanner/image-preprocess.js';

const halaman = document.querySelector('[data-vr-hp]');

if (halaman) {
    const d = halaman.dataset;
    const ukuran = Number(d.ukuran);
    const rasio = Number(d.rasio);
    const kualitas = Number(d.kualitas);
    const jeda = 1000 / Math.max(1, Number(d.fps));
    const csrf = document.querySelector('meta[name="csrf-token"]').content;

    const status = halaman.querySelector('[data-vr-status]');
    const statistik = halaman.querySelector('[data-vr-statistik]');
    const video = halaman.querySelector('[data-vr-video]');
    const frame = halaman.querySelector('[data-vr-frame]');
    const kotak = halaman.querySelector('[data-vr-kotak]');
    const tombol = halaman.querySelector('[data-vr-mulai]');

    let kamera = null;
    let berjalan = false;
    let terkirim = 0;
    let mulaiAt = 0;
    let gagalBeruntun = 0;
    const latensi = [];

    const tampil = (teks, galat = false) => {
        status.textContent = teks;
        status.classList.toggle('vr-pesan-galat', galat);
        status.setAttribute('role', galat ? 'alert' : 'status');
    };

    const median = (angka) => {
        const urut = [...angka].sort((a, b) => a - b);
        return urut.length ? urut[Math.floor(urut.length / 2)] : 0;
    };

    const perbaruiStatistik = () => {
        statistik.textContent = 'Mengirim gambar ke laptop…';
    };

    const berhenti = (pesan, galat = false) => {
        berjalan = false;
        kamera?.stop();
        kamera = null;
        tombol.textContent = 'Mulai kirim';
        tombol.disabled = false;
        if (pesan) tampil(pesan, galat);
    };

    const SESI_HABIS = 'Sesi habis atau ditutup. Buka ulang dari POS laptop dan login lagi.';

    const kirimSatu = async () => {
        const blob = await ambilFotoJpeg(video, { ukuran, rasio, kualitas });
        const t0 = performance.now();
        const respons = await fetch(d.kirimPath, {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf, 'Content-Type': 'image/jpeg' },
            body: blob,
        });
        if ([401, 404, 419].includes(respons.status)) throw Object.assign(new Error(SESI_HABIS), { sesiHabis: true });
        if (!respons.ok) {
            const data = await respons.json().catch(() => ({}));
            throw new Error(data.message || 'Gambar ditolak laptop. Tekan Pindai Visual lagi di laptop, lalu buka tautan baru.');
        }
        latensi.push(performance.now() - t0);
        if (latensi.length > 50) latensi.shift();
        terkirim += 1;
    };

    // Nomor putaran: Hentikan lalu Mulai kirim lagi dengan cepat membuat `berjalan` true kembali sebelum putaran lama
    // sempat berhenti; tanpa nomor ini dua putaran mengirim frame bersamaan (laju dua kali lipat).
    let putaran = 0;

    const loop = async (nomor) => {
        while (berjalan && nomor === putaran) {
            const mulai = performance.now();
            try {
                if (video.videoWidth > 0) {
                    await kirimSatu();
                    if (nomor !== putaran) return;
                    if (gagalBeruntun > 0) tampil('Terhubung ke laptop. Arahkan produk ke dalam kotak.');
                    gagalBeruntun = 0;
                    perbaruiStatistik();
                }
            } catch (error) {
                if (nomor !== putaran) return;
                if (error.sesiHabis) { berhenti(error.message, true); return; }
                gagalBeruntun += 1;
                tampil(gagalBeruntun >= 3 ? 'Koneksi ke laptop terputus. Mencoba lagi...' : 'Gambar gagal dikirim. Mencoba lagi...', true);
                await new Promise((r) => setTimeout(r, 1000));
            }
            const sisa = jeda - (performance.now() - mulai);
            if (sisa > 0) await new Promise((r) => setTimeout(r, sisa));
        }
    };

    const aturKotak = () => {
        const p = kotakPanduanPersen(video.videoWidth, video.videoHeight, rasio);
        frame.style.aspectRatio = `${video.videoWidth} / ${video.videoHeight}`;
        Object.assign(kotak.style, { left: `${p.kiri}%`, top: `${p.atas}%`, width: `${p.lebar}%`, height: `${p.tinggi}%` });
    };
    video.addEventListener('loadedmetadata', aturKotak);

    const mulai = async () => {
        if (berjalan) { berhenti('Pengiriman dihentikan.'); return; }
        if (!kameraTersedia()) { tampil(pesanGalatKamera(), true); return; }
        tombol.disabled = true;
        tampil('Meminta izin kamera...');
        let dibuka;
        try {
            dibuka = await bukaKamera(video);
        } catch (error) {
            tampil(pesanGalatKamera(error), true);
            tombol.disabled = false;
            return;
        }
        if (document.hidden) {
            // Halaman pindah ke latar saat izin kamera ditunggu: visibilitychange sudah lewat, jadi kamera dilepas di sini.
            dibuka.stop();
            tombol.disabled = false;
            tampil('Kamera tidak dinyalakan karena halaman tidak tampil. Ketuk Mulai kirim untuk mencoba lagi.');
            return;
        }
        kamera = dibuka;
        // Kamera diambil aplikasi lain atau terputus: tanpa ini video membeku dan frame yang sama terus dikirim.
        dibuka.stream.getVideoTracks()[0]?.addEventListener('ended', () => {
            if (kamera === dibuka) berhenti('Kamera terputus. Ketuk Mulai kirim untuk menyalakan lagi.', true);
        });
        terkirim = 0;
        gagalBeruntun = 0;
        latensi.length = 0;
        mulaiAt = performance.now();
        berjalan = true;
        tombol.textContent = 'Hentikan';
        tombol.disabled = false;
        tampil('Kamera aktif. Arahkan produk ke dalam kotak. Biarkan halaman ini terbuka dan layar menyala.');
        putaran += 1;
        loop(putaran);
    };

    tombol.addEventListener('click', mulai);
    // Kamera dilepas bila halaman ditutup atau berpindah ke latar.
    window.addEventListener('pagehide', () => berhenti());
    document.addEventListener('visibilitychange', () => {
        if (document.hidden && berjalan) berhenti('Pengiriman berhenti karena halaman tidak tampil. Ketuk Mulai kirim untuk melanjutkan.');
    });
}
