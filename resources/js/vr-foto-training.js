// Halaman Foto Training VR (spec VR bagian 8). Kamera hanya di HP; di laptop halaman tanpa kamera (A10).
// Dua mode: "pemandu" (bawaan; sistem membuat sesi dan menentukan split tiap langkah) dan "manual" (mode lanjutan).
import { bukaKamera, kameraTersedia, perangkatSentuh, pesanGalatKamera } from './scanner/camera.js';
import { ambilFotoJpeg, kotakPanduanPersen } from './scanner/image-preprocess.js';
import { buatPeminta } from './vr-pemandu-minta.js';
import { labelLangkah, modalHasilCek, namaSplit, persen, pesanKonfirmasi, pesanLangkahSelesai, pesanPetunjuk, rincianPetunjuk, tercapai, teksTahapCek } from './vr-pemandu-teks.js';

const halaman = document.querySelector('[data-vr-foto-page]');

if (halaman) {
    const d = halaman.dataset;
    const modePemandu = d.mode === 'pemandu';
    const ukuran = Number(d.ukuran);
    const rasio = Number(d.rasio);
    const kualitas = Number(d.kualitas);
    const kelas = d.kelas;
    const sesiIds = (d.sesiIds || '').split(',').filter(Boolean).map(Number);
    let sesiId = d.sesiId ? Number(d.sesiId) : null;

    const pesan = halaman.querySelector('[data-vr-pesan]');
    const grid = halaman.querySelector('[data-vr-grid]');
    const kosong = halaman.querySelector('[data-vr-kosong]');
    const jumlah = halaman.querySelector('[data-vr-jumlah]');
    const panelKamera = halaman.querySelector('[data-vr-kamera]');
    const infoLaptop = halaman.querySelector('[data-vr-info-laptop]');
    const video = halaman.querySelector('[data-vr-video]');
    const kotak = halaman.querySelector('[data-vr-kotak]');
    const frame = halaman.querySelector('[data-vr-frame]');
    const tombolNyala = halaman.querySelector('[data-vr-nyala]');
    const tombolAmbil = halaman.querySelector('[data-vr-ambil]');
    let kamera = null;
    let mengunggah = false;
    let langkahPenuh = false; // pemandu: target langkah tercapai, pengambilan foto ditahan sampai pindah langkah

    const kunciSesi = `vr.sesi.${kelas}`;
    const simpanSesi = (id) => {
        try { localStorage.setItem(kunciSesi, String(id)); } catch { /* penyimpanan tidak tersedia */ }
    };
    const bacaSesi = () => {
        try { return Number(localStorage.getItem(kunciSesi)) || null; } catch { return null; }
    };

    const tampilkan = (teks, galat = false) => {
        pesan.textContent = teks;
        pesan.classList.toggle('vr-pesan-galat', galat);
        pesan.setAttribute('role', galat ? 'alert' : 'status');
    };

    const pindah = (params) => {
        const url = new URL(d.indexUrl, window.location.origin);
        Object.entries(params).forEach(([k, v]) => v !== null && v !== undefined && url.searchParams.set(k, v));
        window.location.assign(url.toString());
    };

    // Mode manual: sesi aktif tersimpan di perangkat ini; pulihkan bila URL tidak menyebut sesi.
    if (!modePemandu) {
        const punyaParamSesi = new URL(window.location.href).searchParams.has('sesi');
        const tersimpan = bacaSesi();
        if (!punyaParamSesi && tersimpan && tersimpan !== sesiId && sesiIds.includes(tersimpan)) {
            pindah({ kelas, sesi: tersimpan });
        } else if (sesiId) {
            simpanSesi(sesiId);
        }
    }

    const kirim = async (url, { method = 'POST', body = null } = {}) => {
        const respons = await fetch(url, {
            method,
            body,
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': d.csrf,
                ...(body && !(body instanceof FormData) ? { 'Content-Type': 'application/json' } : {}),
            },
        });
        const data = await respons.json().catch(() => ({}));
        if (!respons.ok) {
            const pertama = data.errors ? Object.values(data.errors).flat()[0] : null;
            const masalahSesi = respons.status === 401 || respons.status === 419
                ? 'Sesi login habis. Muat ulang halaman dan login lagi.'
                : null;
            throw new Error(pertama || data.message || masalahSesi || 'Permintaan gagal. Periksa koneksi ke laptop.');
        }
        return data;
    };

    const perbaruiRingkasan = (r) => {
        if (!r) return;
        const baris = halaman.querySelector(`[data-ringkasan-kelas="${CSS.escape(r.kelas)}"]`);
        if (!baris) return;
        baris.querySelector('[data-ringkasan-foto]').textContent = r.foto;
        baris.querySelector('[data-ringkasan-sesi]').textContent = r.sesi;
        const status = baris.querySelector('[data-ringkasan-status]');
        const labelStatus = { TIDAK_AKTIF: 'Belum aktif', DATA_KURANG: 'Foto kurang', SIAP_DILATIH: 'Siap dilatih', ADA_DI_MODEL: 'Sudah dikenali' };
        status.textContent = labelStatus[r.status] || r.status.replaceAll('_', ' ');
        status.className = `badge vr-status vr-status-${r.status.toLowerCase()}`;
    };

    const segarkanTombol = () => {
        tombolAmbil.disabled = !kamera || !sesiId || mengunggah || langkahPenuh;
    };

    const setJumlah = (n) => {
        jumlah.textContent = n;
        const ada = n > 0;
        if (grid) grid.hidden = !ada;
        if (kosong) kosong.hidden = ada;
    };

    const tambahKeGrid = (id, url) => {
        if (!grid) return;
        const li = document.createElement('li');
        li.dataset.fotoId = id;
        const img = document.createElement('img');
        img.src = url;
        img.alt = `Foto ${id}`;
        img.width = ukuran;
        img.height = ukuran;
        img.loading = 'lazy';
        const tombol = document.createElement('button');
        tombol.type = 'button';
        tombol.className = 'vr-hapus';
        tombol.dataset.vrHapus = id;
        tombol.setAttribute('aria-label', `Hapus foto ${id}`);
        tombol.title = 'Hapus foto';
        tombol.textContent = '×';
        li.append(img, tombol);
        grid.append(li);
    };

    // ---------- Kamera (hanya HP) ----------
    const kameraDidukung = perangkatSentuh() && kameraTersedia();
    const aturKotak = () => {
        const p = kotakPanduanPersen(video.videoWidth, video.videoHeight, rasio);
        frame.style.aspectRatio = `${video.videoWidth} / ${video.videoHeight}`;
        Object.assign(kotak.style, { left: `${p.kiri}%`, top: `${p.atas}%`, width: `${p.lebar}%`, height: `${p.tinggi}%` });
    };
    const matikanKamera = () => {
        kamera?.stop();
        kamera = null;
        tombolNyala.textContent = 'Nyalakan kamera';
        segarkanTombol();
    };
    const nyalakanKamera = async () => {
        if (kamera || !kameraDidukung) return;
        tombolNyala.disabled = true;
        try {
            const dibuka = await bukaKamera(video);
            if (document.hidden) {
                // Halaman pindah ke latar saat izin kamera ditunggu: visibilitychange sudah lewat, lepas kamera di sini.
                dibuka.stop();
                tampilkan('Kamera tidak dinyalakan karena halaman tidak tampil. Ketuk Nyalakan kamera untuk mencoba lagi.');
                return;
            }
            kamera = dibuka;
            tombolNyala.textContent = 'Matikan kamera';
            segarkanTombol();
            tampilkan(sesiId
                ? 'Kamera aktif. Arahkan produk ke dalam kotak, lalu ketuk Ambil foto.'
                : 'Kamera aktif. Pilih barang atau buat sesi dulu sebelum mengambil foto.');
        } catch (error) {
            tampilkan(pesanGalatKamera(error), true);
        } finally {
            tombolNyala.disabled = false;
        }
    };

    if (!perangkatSentuh()) {
        infoLaptop.hidden = false;
    } else if (!kameraTersedia()) {
        tampilkan(pesanGalatKamera(), true);
    } else {
        panelKamera.hidden = modePemandu; // pemandu: kamera tampil setelah langkah dimulai
        video.addEventListener('loadedmetadata', aturKotak);
        window.addEventListener('pagehide', matikanKamera);
        document.addEventListener('visibilitychange', () => { if (document.hidden) matikanKamera(); });

        tombolNyala.addEventListener('click', async () => {
            if (kamera) { matikanKamera(); tampilkan('Kamera dimatikan.'); return; }
            await nyalakanKamera();
        });
    }

    // ---------- Pemandu ----------
    // Modal konfirmasi memakai satu lapisan bersama: modal yang dibuka saat animasi keluar modal sebelumnya
    // (210 ms, ui.js) ikut tersembunyi. Pemandu sering membuka modal berurutan, jadi beri jeda dulu.
    const bukaModal = async (opsi) => {
        await new Promise((selesai) => setTimeout(selesai, 260));
        return window.openConfirmModal(opsi);
    };
    let kelasPemandu = '';
    let langkah = null; // langkah aktif dari server: {nomor, total, jenis, split, judul, target, kondisi}
    let menungguLanjut = false;
    let tindakanLain = []; // barang lain yang masih punya sesi tambahan (dari respons langkah aktif)
    let sudahDitawari = false; // modal "Sesi selesai" sudah menawarkan barang berikutnya

    const kartu = halaman.querySelector('[data-pemandu-langkah]');
    const pilihBarang = halaman.querySelector('[data-pemandu-barang]');
    const tombolPetunjuk = halaman.querySelector('[data-pemandu-petunjuk]');

    const perbaruiKartu = (n) => {
        if (!kartu || !langkah) return;
        kartu.querySelector('[data-pemandu-foto]').textContent = n;
        const batang = kartu.querySelector('[data-pemandu-batang]');
        const p = persen(n, langkah.target);
        batang.setAttribute('aria-valuenow', String(p));
        batang.firstElementChild.style.width = `${p}%`;
    };

    const isiKartu = () => {
        kartu.hidden = false;
        kartu.querySelector('[data-pemandu-nomor]').textContent = labelLangkah(langkah);
        kartu.querySelector('[data-pemandu-judul]').textContent = langkah.judul;
        kartu.querySelector('[data-pemandu-split]').textContent = namaSplit(langkah.split);
        kartu.querySelector('[data-pemandu-target]').textContent = langkah.target;
        tombolPetunjuk.textContent = 'Lihat petunjuk';
        menungguLanjut = false;
    };

    const isiGrid = (daftar) => {
        if (grid) grid.replaceChildren();
        daftar.forEach((f) => tambahKeGrid(f.id, `${d.gambarUrl}/${f.id}/gambar`));
        setJumlah(daftar.length);
    };

    const tampilkanPetunjuk = async () => {
        const sudah = Number(jumlah.textContent) || 0;
        const mulai = await bukaModal({
            tone: 'info',
            title: `${labelLangkah(langkah)} · ${namaSplit(langkah.split)}`,
            message: pesanPetunjuk(langkah),
            details: rincianPetunjuk(langkah, sudah),
            wide: true,
            align: 'left',
            confirmLabel: 'Mulai ambil foto',
            cancelLabel: 'Nanti',
        });
        if (mulai) await nyalakanKamera();
    };

    // ---- Pemeriksaan data: uji coba pipeline asli di server, lalu hasilnya menentukan sesi tambahan (jika ada)
    const panelCek = halaman.querySelector('[data-cek-panel]');
    const jeda = (ms) => new Promise((selesai) => setTimeout(selesai, ms));

    const perbaruiPanelCek = (status) => {
        if (!panelCek) return;
        const batang = panelCek.querySelector('[data-cek-batang]');
        const p = Math.max(0, Math.min(100, Number(status.progres) || 0));
        batang.setAttribute('aria-valuenow', String(p));
        batang.firstElementChild.style.width = `${p}%`;
        panelCek.querySelector('[data-cek-tahap]').textContent = teksTahapCek(status.tahap, p);
    };

    const tungguCek = async () => {
        for (;;) {
            const status = await kirim(d.cekStatusUrl, { method: 'GET' });
            perbaruiPanelCek(status);
            if (status.status !== 'BERJALAN') return status;
            await jeda(2000);
        }
    };

    // Pilihan barang diubah lewat skrip tanpa memicu modal konfirmasi ("Ambil data untuk ...?").
    let mengembalikan = false;
    const setPilihan = (nilai) => {
        mengembalikan = true;
        pilihBarang.value = nilai;
        pilihBarang.dispatchEvent(new Event('change', { bubbles: true }));
        mengembalikan = false;
    };
    const pilihOpsi = (nilai) => {
        if (pilihBarang && [...pilihBarang.options].some((o) => o.value === nilai)) setPilihan(nilai);
    };

    // Mulai (atau lanjutkan) sesi untuk satu barang: aktifkan VR bila belum, lalu minta sesi dari server.
    const mulaiUntuk = async (id) => {
        const opsi = [...(pilihBarang?.options || [])].find((o) => o.value === id);
        if (opsi && opsi.dataset.aktif === '0') {
            await kirim(`${d.aktifUrl}/${encodeURIComponent(id)}/vr`, { method: 'PATCH', body: JSON.stringify({ vr_aktif: true }) });
            opsi.dataset.aktif = '1';
        }
        kelasPemandu = id;
        matikanKamera();
        await mintaLangkah();
    };

    // Panel Ambil foto dan ringkasan per barang tidak pernah tampil bersamaan.
    const ringkasanPanel = halaman.querySelector('[data-ringkasan-panel]');
    const bukaPanelAmbil = () => {
        const panel = halaman.querySelector('[data-ambil-panel]');
        if (panel) panel.hidden = false;
        if (ringkasanPanel) ringkasanPanel.hidden = true;

        return panel;
    };

    // Pindah ke barang lain di halaman yang sama (tanpa muat ulang): buka form foto, pilih barangnya, lalu mulai.
    const mulaiTambahan = async (kelas) => {
        bukaPanelAmbil();
        pilihOpsi(kelas);
        await mulaiUntuk(kelas);
    };

    const tampilkanHasilCek = async (status) => {
        if (status.status !== 'SELESAI' || !status.hasil) {
            await window.notify?.({ type: 'error', title: 'Pemeriksaan data gagal', message: 'Pemeriksaan data gagal. Coba lagi. Kalau masih gagal, lihat detail teknis.' });
            return;
        }
        const isi = modalHasilCek(status.hasil);
        if (isi.confirmLabel === 'Mengerti') {
            await window.notify?.({ type: 'warning', title: isi.title, message: isi.message, items: isi.items });
            return;
        }
        const ya = await bukaModal({ tone: 'info', title: isi.title, message: isi.message, groups: isi.groups, summary: isi.summary, wide: isi.wide, confirmLabel: isi.confirmLabel, cancelLabel: isi.cancelLabel });
        if (ya && isi.tindakan) {
            // "Proses" (semua berurutan, mulai dari barang fokus atau pertama) atau "Ambil" (satu barang pilihan; `ya` = id barang):
            // pindah ke form foto (muat ulang halaman supaya daftar barang terbaru) dan sesi pertama langsung dimulai.
            const fokus = status.hasil.fokus;
            const punyaFokus = (status.hasil.tindakan || []).some((t) => t.kelas === fokus);
            const url = new URL(d.indexUrl, window.location.origin);
            url.searchParams.set('pemandu', '1');
            url.searchParams.set('mulai', typeof ya === 'string' ? ya : (punyaFokus ? fokus : isi.kelas));
            window.location.assign(url);
        } else if (ya && isi.lolos) {
            window.location.assign(d.modelUrl);
        } else {
            window.location.assign(d.indexUrl); // muat ulang agar pilihan barang dan ringkasan mengikuti hasil terbaru
        }
    };

    const jalankanCek = async (fokus) => {
        if (!panelCek) return;
        panelCek.hidden = false;
        panelCek.scrollIntoView({ behavior: 'smooth', block: 'start' });
        perbaruiPanelCek({ progres: 0, tahap: 'ekspor_dataset' });
        try {
            try {
                await kirim(d.cekUrl, { body: JSON.stringify({ kelas: fokus || null }) });
            } catch (error) {
                if (!/sedang berjalan/i.test(error.message)) throw error; // pemeriksaan lain masih jalan: ikuti saja progresnya
            }
            const status = await tungguCek();
            panelCek.hidden = true;
            await tampilkanHasilCek(status);
        } catch (error) {
            panelCek.hidden = true;
            tampilkan(error.message, true);
            await window.notify?.({ type: 'error', title: 'Pemeriksaan data tidak dapat dijalankan', message: error.message });
        }
    };

    // Semua langkah selesai: barang lain yang masih butuh sesi tambahan ditawarkan dulu, lalu data diperiksa.
    const tampilkanSelesai = async (data) => {
        matikanKamera();
        langkah = null;
        kartu.hidden = true;
        if (!data.pemeriksaan.ok) {
            await window.notify?.({ type: 'warning', title: 'Data belum memenuhi syarat', message: data.pemeriksaan.pesan, items: data.kekurangan.map((k) => `Langkah ${k.nomor} (${namaSplit(k.split)}): kurang ${k.kurang} foto`) });
            return;
        }
        const lain = data.tindakan_lain || [];
        const ditawari = sudahDitawari;
        sudahDitawari = false;
        if (lain.length) {
            const lanjut = ditawari || await bukaModal({
                tone: 'info',
                title: `Sesi tambahan ${data.nama} selesai`,
                message: `Masih ada ${lain.length} barang lain yang perlu foto tambahan. Lanjut ke barang berikutnya, atau periksa data sekarang?`,
                details: lain.map((b) => [b.nama, `${b.sesi} sesi tambahan`]),
                confirmLabel: `Lanjut ke ${lain[0].nama}`,
                cancelLabel: 'Periksa data sekarang',
            });
            if (lanjut) {
                await mulaiTambahan(lain[0].kelas);
                return;
            }
        }
        await jalankanCek(data.kelas);
    };

    const terapkan = async (data) => {
        perbaruiRingkasan(data.ringkasan);
        if (data.selesai) {
            await tampilkanSelesai(data);
            return;
        }
        langkah = data.langkah;
        tindakanLain = data.tindakan_lain || [];
        sesiId = data.sesi.id;
        langkahPenuh = tercapai(data.sesi.jumlah_foto, langkah.target);
        isiKartu();
        isiGrid(data.sesi.foto);
        perbaruiKartu(data.sesi.jumlah_foto);
        if (kameraDidukung) panelKamera.hidden = false;
        segarkanTombol();
        tampilkan(`${labelLangkah(langkah)} (${namaSplit(langkah.split)}): ${langkah.judul}.`);
        await tampilkanPetunjuk();
    };

    // Penjaga hanya menutupi permintaan ke server; memproses jawabannya (modal, pindah barang) berjalan di luar penjaga.
    const mintaLangkah = buatPeminta({
        ambil: () => kirim(d.pemanduUrl, { body: JSON.stringify({ kelas: kelasPemandu }) }),
        terapkan: (data) => terapkan(data),
    });

    const langkahSelesai = async () => {
        langkahPenuh = true;
        segarkanTombol();
        const lain = tindakanLain;
        const isi = pesanLangkahSelesai(langkah, lain);
        const lanjut = await bukaModal({ tone: 'info', ...isi, cancelLabel: 'Berhenti dulu' });
        if (lanjut) {
            // Pertanyaan "lanjut ke barang berikutnya" sudah dijawab di modal ini; jangan ditanyakan lagi.
            sudahDitawari = lain.length > 0 && langkah.nomor >= langkah.total;
            try {
                await mintaLangkah();
            } catch (error) {
                tampilkan(error.message, true);
            } finally {
                sudahDitawari = false;
            }
            return;
        }
        matikanKamera();
        menungguLanjut = true;
        tombolPetunjuk.textContent = langkah.nomor >= langkah.total ? 'Periksa data' : `Lanjut ke ${langkah.jenis === 'tambahan' ? 'tambahan' : 'langkah'} ${langkah.nomor + 1}`;
        tampilkan('Progres tersimpan. Pilih barang yang sama lagi atau tekan tombol di atas untuk melanjutkan.');
    };

    if (modePemandu) {
        halaman.querySelector('[data-pemandu-buka]')?.addEventListener('click', () => {
            const panel = bukaPanelAmbil();
            panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
            pilihBarang?.focus({ preventScroll: true });
        });

        halaman.querySelector('[data-cek-buka]')?.addEventListener('click', () => { jalankanCek(null); });

        pilihBarang?.addEventListener('change', async () => {
            if (mengembalikan || !pilihBarang.value) return;
            const id = pilihBarang.value;
            const opsi = pilihBarang.selectedOptions[0];
            const info = {
                nama: opsi.dataset.nama,
                aktif: opsi.dataset.aktif === '1',
                tetap: opsi.dataset.tetap !== '0',
                selesai: Number(opsi.dataset.selesai),
                total: Number(opsi.dataset.total),
                tambahan: Number(opsi.dataset.tambahan) || 0,
            };
            const ya = await bukaModal({
                tone: 'info',
                title: `Ambil data untuk ${info.nama}?`,
                message: pesanKonfirmasi(info),
                confirmLabel: 'Ya, mulai',
                cancelLabel: 'Batal',
            });
            if (!ya) { setPilihan(kelasPemandu); return; }
            try {
                await mulaiUntuk(id);
            } catch (error) {
                tampilkan(error.message, true);
                setPilihan(kelasPemandu);
            }
        });

        // Datang dari tombol "Proses" di modal hasil pemeriksaan: sesi pertama langsung dimulai tanpa bertanya lagi.
        const mulaiOtomatis = new URLSearchParams(window.location.search).get('mulai');
        if (mulaiOtomatis) {
            const bersih = new URL(window.location.href);
            bersih.searchParams.delete('mulai');
            window.history.replaceState(null, '', bersih);
            bukaPanelAmbil().scrollIntoView({ block: 'start' });
            pilihOpsi(mulaiOtomatis);
            mulaiUntuk(mulaiOtomatis).catch((error) => tampilkan(error.message, true));
        }

        tombolPetunjuk?.addEventListener('click', async () => {
            if (!langkah) return;
            try {
                if (menungguLanjut) await mintaLangkah();
                else await tampilkanPetunjuk();
            } catch (error) {
                tampilkan(error.message, true);
            }
        });
    } else {
        // ---------- Mode manual ----------
        halaman.querySelector('[data-vr-kelas]')?.addEventListener('change', (e) => pindah({ kelas: e.target.value }));
        halaman.querySelector('[data-vr-sesi]')?.addEventListener('change', (e) => {
            if (e.target.value) { simpanSesi(e.target.value); pindah({ kelas, sesi: e.target.value }); }
        });

        halaman.querySelector('[data-vr-split]')?.addEventListener('change', async (e) => {
            try {
                await kirim(`${d.ubahSesiUrl}/${sesiId}`, { method: 'PATCH', body: JSON.stringify({ split: e.target.value || null }) });
                tampilkan('Tujuan foto sesi diperbarui.');
            } catch (error) {
                tampilkan(error.message, true);
            }
        });

        halaman.querySelector('[data-vr-sesi-baru]')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            const catatan = e.target.querySelector('[name=catatan]').value.trim();
            const tombol = e.target.querySelector('button');
            tombol.disabled = true;
            try {
                const sesi = await kirim(d.sesiUrl, { body: JSON.stringify({ kelas, catatan: catatan || null }) });
                simpanSesi(sesi.id);
                pindah({ kelas, sesi: sesi.id });
            } catch (error) {
                tampilkan(error.message, true);
                tombol.disabled = false;
            }
        });
    }

    // Hapus foto (konfirmasi lewat dialog aplikasi, bukan confirm() bawaan browser)
    halaman.addEventListener('click', async (e) => {
        const tombol = e.target.closest('[data-vr-hapus]');
        if (!tombol) return;
        const id = tombol.dataset.vrHapus;
        const ya = await window.openConfirmModal?.({ title: 'Hapus foto?', message: 'Foto ini akan dihapus permanen dari data foto.', confirmLabel: 'Hapus' });
        if (!ya) return;
        tombol.disabled = true;
        try {
            const hasil = await kirim(`${d.hapusUrl}/${id}`, { method: 'DELETE' });
            tombol.closest('li')?.remove();
            setJumlah(hasil.jumlah_foto_sesi);
            perbaruiRingkasan(hasil.ringkasan);
            if (modePemandu && langkah) {
                perbaruiKartu(hasil.jumlah_foto_sesi);
                langkahPenuh = tercapai(hasil.jumlah_foto_sesi, langkah.target);
                segarkanTombol();
            }
            tampilkan('Foto dihapus.');
        } catch (error) {
            tombol.disabled = false;
            tampilkan(error.message, true);
        }
    });

    tombolAmbil.addEventListener('click', async () => {
        if (!kamera || !sesiId || mengunggah || langkahPenuh) return;
        mengunggah = true;
        segarkanTombol();
        let capai = false;
        try {
            const blob = await ambilFotoJpeg(video, { ukuran, rasio, kualitas });
            const form = new FormData();
            form.append('id_sesi', String(sesiId));
            form.append('file', blob, 'foto.jpg');
            const hasil = await kirim(d.fotoUrl, { body: form });
            tambahKeGrid(hasil.id, hasil.url_gambar);
            setJumlah(hasil.jumlah_foto_sesi);
            perbaruiRingkasan(hasil.ringkasan);
            if (modePemandu && langkah) {
                perbaruiKartu(hasil.jumlah_foto_sesi);
                tampilkan(`Foto tersimpan (${hasil.jumlah_foto_sesi} dari ${langkah.target} di langkah ini).`);
                capai = tercapai(hasil.jumlah_foto_sesi, langkah.target);
            } else {
                tampilkan(`Foto tersimpan (${hasil.jumlah_foto_sesi} di sesi ini).`);
            }
        } catch (error) {
            tampilkan(error.message, true);
        } finally {
            mengunggah = false;
            segarkanTombol();
        }
        if (capai) await langkahSelesai();
    });
}
