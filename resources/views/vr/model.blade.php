@extends('layouts.app')

@section('content')
<div class="page-heading">
    <div><h1>Model PV</h1></div>
</div>

<div data-model-page
     data-csrf="{{ csrf_token() }}"
     data-retrain-url="{{ route('vr.retrain') }}"
     data-status-url="{{ route('vr.model.status') }}"
     data-aktifkan-url="{{ route('vr.model.aktifkan', ['__ID__']) }}"
     data-kembalikan-url="{{ route('vr.model.kembalikan', ['__ID__']) }}"
     data-python-siap="{{ $python_siap ? '1' : '0' }}"
     data-bisa-retrain="{{ $bisa_retrain ? '1' : '0' }}">

    <div class="model-top">
        <section class="panel-card vr-panel model-card">
            <div class="panel-heading">
                <div><h2>Model aktif</h2><p class="panel-help">Model yang dipakai Pindai Visual di kasir.</p></div>
            </div>
            <div class="model-body" data-model-aktif aria-live="polite"></div>
        </section>

        <section class="panel-card vr-panel model-card">
            <div class="panel-heading">
                <div><h2>Latih ulang</h2><p class="panel-help">Melatih model baru dari foto training terbaru. Hasilnya berstatus kandidat dan tidak aktif otomatis.</p></div>
            </div>
            <div class="model-body">
                <p class="panel-help" data-cek-ringkasan>
                    @if($cek)
                        Pemeriksaan data terakhir {{ \Illuminate\Support\Carbon::parse($cek['waktu'])->timezone(config('app.timezone'))->format('d/m/Y H:i') }}:
                        {{ $cek['lolos_semua'] ? 'lolos.' : ($cek['bisa_dilatih'] ? 'ada barang yang masih lemah ('.$cek['jumlah_tindakan'].' sesi tambahan disarankan).' : 'data foto belum memenuhi syarat; model baru jangan diaktifkan dulu.') }}
                    @else
                        Data belum pernah diperiksa. Tombol Periksa data ada di halaman Foto Training PV. Latih ulang tetap bisa dijalankan.
                    @endif
                </p>
                <button class="primary-button" type="button" data-model-retrain title="Latih ulang model" aria-label="Latih ulang model">
                    @include('partials.ph', ['name' => 'cpu', 'weight' => 'bold'])<span>Latih ulang</span>
                </button>
                <p class="model-alasan" data-model-alasan role="status" hidden></p>
            </div>
        </section>
    </div>

    <section class="panel-card vr-panel model-card" data-model-berjalan hidden>
        <div class="panel-heading">
            <div><h2>Proses berjalan</h2><p class="panel-help">Halaman memperbarui diri tiap 2 detik. Proses tetap berjalan bila halaman ditutup.</p></div>
            <span class="badge warning" data-berjalan-versi></span>
        </div>
        <div class="model-body">
            <div class="model-progress-head">
                <strong data-berjalan-tahap>Menyiapkan</strong>
                <span class="model-persen" data-berjalan-persen>0%</span>
            </div>
            <div class="model-meter" role="progressbar" aria-label="Progres pelatihan" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" data-berjalan-meter><u style="width:0%"></u></div>
            <details class="model-lipat">
                <summary>Lihat detail teknis</summary>
                <pre class="model-log" data-berjalan-log tabindex="0" aria-label="Detail teknis proses"></pre>
            </details>
        </div>
    </section>

    <section class="panel-card data-panel vr-panel model-card">
        <div class="panel-heading">
            <div><h2>Riwayat model</h2><p class="panel-help">Kandidat = model baru, belum dipakai kasir (harus diaktifkan manual). Arsip = model lama, bisa dipakai lagi.</p></div>
            <span class="catalog-count" data-riwayat-jumlah></span>
        </div>
        <div data-model-riwayat></div>
    </section>
</div>

<script type="application/json" id="model-vr-data">@json($status)</script>
<script type="application/json" id="model-vr-nama-kelas">@json($nama_kelas ?? [])</script>
@endsection

@push('scripts')
<script>
(() => {
    const page = document.querySelector('[data-model-page]');
    if (!page) return;

    const csrfToken = page.dataset.csrf;
    const pythonSiap = page.dataset.pythonSiap === '1';
    const bisaRetrain = page.dataset.bisaRetrain === '1';
    const FLASH_KEY = 'sidoarum-model-vr-flash';
    const TAHAP = {
        ekspor_dataset: 'Menyiapkan foto',
        training: 'Melatih',
        evaluasi: 'Menguji',
        kalibrasi: 'Mengatur tingkat yakin',
        ekspor_onnx: 'Menyimpan model',
        vektor_referensi: 'Menyiapkan foto acuan',
        selesai: 'Selesai',
    };
    const NAMA_KELAS = JSON.parse(document.getElementById('model-vr-nama-kelas')?.textContent || '{}');
    const namaKelas = (k) => (k === 'BUKAN_PRODUK' ? 'Bukan barang toko' : (NAMA_KELAS[k] || k));
    const STATUS = {
        AKTIF: { label: 'Aktif', badge: 'success' },
        KANDIDAT: { label: 'Kandidat', badge: 'info' },
        ARSIP: { label: 'Arsip', badge: 'umum' },
        GAGAL: { label: 'Gagal', badge: 'danger' },
        BERJALAN: { label: 'Berjalan', badge: 'warning' },
    };

    const els = {
        aktif: page.querySelector('[data-model-aktif]'),
        retrain: page.querySelector('[data-model-retrain]'),
        alasan: page.querySelector('[data-model-alasan]'),
        berjalan: page.querySelector('[data-model-berjalan]'),
        bVersi: page.querySelector('[data-berjalan-versi]'),
        bTahap: page.querySelector('[data-berjalan-tahap]'),
        bPersen: page.querySelector('[data-berjalan-persen]'),
        bMeter: page.querySelector('[data-berjalan-meter]'),
        bLog: page.querySelector('[data-berjalan-log]'),
        riwayat: page.querySelector('[data-model-riwayat]'),
        jumlah: page.querySelector('[data-riwayat-jumlah]'),
    };

    let state = JSON.parse(document.getElementById('model-vr-data').textContent);
    let busy = false;
    let pollTimer = null;
    let polling = false;

    const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const num = (value) => (value === null || value === undefined || value === '' || Number.isNaN(Number(value)) ? null : Number(value));
    const persen = (value) => {
        const n = num(value);
        return n === null ? '–' : `${(n * 100).toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 })}%`;
    };
    const poin = (value) => {
        const n = num(value);
        if (n === null) return '–';
        const v = n * 100;
        const text = Math.abs(v).toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
        return `${v > 0 ? '+' : v < 0 ? '−' : ''}${text} poin`;
    };
    const tanggal = (value, pendek = false) => {
        if (!value) return '–';
        const text = String(value);
        const plain = text.match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?!.*(?:Z|[+-]\d{2}:?\d{2}))/);
        if (plain) return `${plain[3]}/${plain[2]}${pendek ? '' : `/${plain[1]}`} ${plain[4]}:${plain[5]}`;
        const date = new Date(text);
        if (Number.isNaN(date.getTime())) return text;
        const opsi = { timeZone: 'Asia/Jakarta', day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false };
        if (!pendek) opsi.year = 'numeric';
        return new Intl.DateTimeFormat('id-ID', opsi).format(date).replace(',', '');
    };
    const progres = (value) => {
        let n = num(value) ?? 0;
        if (n > 0 && n <= 1 && !Number.isInteger(n)) n *= 100;
        return Math.max(0, Math.min(100, Math.round(n)));
    };
    const tahapLabel = (tahap) => TAHAP[tahap] || (tahap ? String(tahap).replace(/_/g, ' ') : 'Menyiapkan');
    const badge = (status) => {
        const s = STATUS[status] || { label: status || '–', badge: 'umum' };
        return `<span class="badge ${s.badge}">${esc(s.label)}</span>`;
    };
    const ikonPeringatan = '<svg class="ph" viewBox="0 0 256 256" fill="currentColor" aria-hidden="true" focusable="false"><path d="M236.8,188.09,149.35,36.22h0a24.76,24.76,0,0,0-42.7,0L19.2,188.09a23.51,23.51,0,0,0,0,23.72A24.35,24.35,0,0,0,40.55,224h174.9a24.35,24.35,0,0,0,21.33-12.19A23.51,23.51,0,0,0,236.8,188.09ZM222.93,203.8a8.5,8.5,0,0,1-7.48,4.2H40.55a8.5,8.5,0,0,1-7.48-4.2,7.59,7.59,0,0,1,0-7.72L120.52,44.21a8.75,8.75,0,0,1,15,0l87.45,151.87A7.59,7.59,0,0,1,222.93,203.8ZM120,144V104a8,8,0,0,1,16,0v40a8,8,0,0,1-16,0Zm20,36a12,12,0,1,1-12-12A12,12,0,0,1,140,180Z"/></svg>';

    /* ---------- Permintaan ke server (pola `request` di transaksi/create) ---------- */
    const request = async (url, options = {}) => {
        const response = await fetch(url, {
            ...options,
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(options.method && options.method !== 'GET' ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                ...(options.headers || {}),
            },
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            const error = new Error(data.message || 'Permintaan tidak dapat diproses.');
            error.status = response.status;
            throw error;
        }
        return data;
    };
    const flashAndReload = (payload) => {
        try { sessionStorage.setItem(FLASH_KEY, JSON.stringify(payload)); } catch { /* abaikan */ }
        window.location.reload();
    };
    const tampilkanFlash = () => {
        if (!window.notify) {
            window.addEventListener('DOMContentLoaded', tampilkanFlash, { once: true });
            return;
        }
        let payload = null;
        try {
            payload = JSON.parse(sessionStorage.getItem(FLASH_KEY) || 'null');
            sessionStorage.removeItem(FLASH_KEY);
        } catch { /* abaikan */ }
        if (payload) window.notify(payload);
    };

    /* ---------- Render ---------- */
    const renderAktif = () => {
        const m = state.model_aktif;
        if (!m) {
            els.aktif.innerHTML = '<div class="model-kosong"><strong>Belum ada model aktif</strong><small>Pindai Visual di kasir belum bisa dipakai sampai ada model yang diaktifkan.</small></div>';
            return;
        }
        els.aktif.innerHTML = `
            <div class="model-aktif-versi"><span class="model-versi">${esc(m.versi)}</span>${badge('AKTIF')}</div>
            <dl class="model-stat">
                <div><dt>Keakuratan tebakan <small>(makin tinggi makin baik)</small></dt><dd>${persen(m.top1_uji)}</dd></div>
                <div><dt>Salah kenali benda lain <small>(makin kecil makin baik)</small></dt><dd>${persen(m.salah_terima_produk_asing)}</dd></div>
                <div><dt>Aktif sejak</dt><dd>${esc(tanggal(m.diaktifkan_at))}</dd></div>
            </dl>${detailAktif(m)}`;
    };
    const detailAktif = (m) => (rincianValid(m.rincian) ? `
            <button class="secondary-button compact-button" type="button" data-detail-aktif aria-expanded="false" aria-controls="model-detail-aktif" title="Tampilkan detail model aktif">Detail</button>
            <div class="model-detail-aktif" id="model-detail-aktif" hidden>
                ${tabelPerSku(m, null, true)}
                <div class="model-sku"><h3>Barang yang sering tertukar</h3>${barangTertukar(m)}</div>
            </div>` : '');

    const renderRetrain = () => {
        const berjalan = !!state.model_berjalan;
        let alasan = '';
        if (!pythonSiap) alasan = 'Program pelatihan belum terpasang di komputer ini, jadi latih ulang belum bisa dijalankan.';
        else if (berjalan) alasan = 'Sedang ada proses pelatihan yang berjalan.';
        else if (!bisaRetrain) alasan = 'Latih ulang belum bisa dijalankan sekarang (data belum memenuhi syarat atau ada proses lain).';
        const nonaktif = !!alasan || busy;
        els.retrain.disabled = nonaktif;
        els.retrain.setAttribute('aria-disabled', nonaktif ? 'true' : 'false');
        els.alasan.hidden = !alasan;
        els.alasan.textContent = alasan;
    };

    const renderBerjalan = () => {
        const m = state.model_berjalan;
        els.berjalan.hidden = !m;
        if (!m) return;
        const p = progres(m.progres);
        els.bVersi.textContent = m.versi || '';
        els.bTahap.textContent = tahapLabel(m.tahap);
        els.bPersen.textContent = `${p}%`;
        els.bMeter.setAttribute('aria-valuenow', String(p));
        els.bMeter.querySelector('u').style.width = `${p}%`;
        const log = m.log_tail || '';
        if (els.bLog.textContent !== log) {
            const bawah = els.bLog.scrollTop + els.bLog.clientHeight >= els.bLog.scrollHeight - 24;
            els.bLog.textContent = log || 'Menunggu keluaran proses…';
            if (bawah) els.bLog.scrollTop = els.bLog.scrollHeight;
        }
    };

    const perbandingan = (m) => {
        const p = m.perbandingan;
        if (!p) return '';
        const k = p.kandidat || {};
        const a = p.aktif || null;
        const selisihTolak = a && num(k.salah_terima_produk_asing) !== null && num(a.salah_terima_produk_asing) !== null
            ? num(k.salah_terima_produk_asing) - num(a.salah_terima_produk_asing) : null;
        const peringatan = p.lebih_buruk
            ? `<p class="model-peringatan" role="alert">${ikonPeringatan}<span><strong>Model baru lebih buruk dari model aktif (keakuratannya lebih rendah atau lebih sering salah kenali benda lain).</strong> Sebaiknya jangan diaktifkan kecuali Anda yakin dengan alasannya.</span></p>`
            : '';
        if (!a) {
            return `<div class="model-banding">${peringatan}<p class="model-banding-ket">Belum ada model aktif sebagai pembanding.</p></div>`;
        }
        return `
            <div class="model-banding">
                ${peringatan}
                <div class="model-banding-wrap"><table class="model-banding-tabel">
                    <caption class="sr-only">Perbandingan model ${esc(k.versi)} dengan model aktif ${esc(a.versi)}</caption>
                    <thead><tr><th scope="col">Penilaian</th><th scope="col">Aktif (${esc(a.versi)})</th><th scope="col">Kandidat (${esc(k.versi)})</th><th scope="col">Selisih</th></tr></thead>
                    <tbody>
                        <tr><th scope="row">Keakuratan tebakan <small>(makin tinggi makin baik)</small></th><td>${persen(a.top1_uji)}</td><td>${persen(k.top1_uji)}</td><td class="${selisihKelas(p.selisih_top1_uji, true)}">${poin(p.selisih_top1_uji)}</td></tr>
                        <tr><th scope="row">Salah kenali benda lain <small>(makin kecil makin baik)</small></th><td>${persen(a.salah_terima_produk_asing)}</td><td>${persen(k.salah_terima_produk_asing)}</td><td class="${selisihKelas(selisihTolak, false)}">${poin(selisihTolak)}</td></tr>
                    </tbody>
                </table></div>
            </div>`;
    };
    const selisihKelas = (value, tinggiBaik) => {
        const n = num(value);
        if (n === null || n === 0) return '';
        return (n > 0) === tinggiBaik ? 'is-baik' : 'is-buruk';
    };

    const tidakSah = (m) => m.sah_untuk_gerbang === false || m.kalibrasi_sah === false;
    const peringatanGerbang = (m) => (tidakSah(m)
        ? `<p class="model-peringatan is-kuning" role="alert">${ikonPeringatan}<span><strong>Hasil uji model ini belum bisa dipercaya karena data fotonya belum memenuhi syarat.</strong> Sebaiknya jangan diaktifkan dulu.</span></p>`
        : '');

    const modelAktifLengkap = () => state.model_aktif || (state.models || []).find((x) => x.status === 'AKTIF') || null;
    const rincianValid = (r) => !!(r && Array.isArray(r.kelas) && r.kelas.length && r.per_sku && typeof r.per_sku === 'object');

    const tabelPerSku = (k, a, aktif = false) => {
        const rk = k.rincian;
        const ra = rincianValid(a && a.rincian) ? a.rincian : null;
        const baris = rk.kelas.map((kelas) => {
            const dk = rk.per_sku[kelas] || null;
            const da = ra ? (ra.per_sku[kelas] || null) : null;
            const nk = dk ? num(dk.top1_gabungan) : null;
            const na = da ? num(da.top1_gabungan) : null;
            const selisih = nk !== null && na !== null ? nk - na : null;
            return `<tr>
                <th scope="row"><span class="model-kelas">${esc(namaKelas(kelas))}</span></th>
                <td>${dk && num(dk.n) !== null ? esc(num(dk.n)) : '–'}</td>
                ${ra ? `<td>${persen(na)}</td>` : ''}
                <td>${persen(nk)}</td>
                ${ra ? `<td class="${selisihKelas(selisih, true)}">${poin(selisih)}</td>` : ''}
            </tr>`;
        }).join('');
        return `
            <div class="model-sku">
                <h3>Keakuratan per barang</h3>
                <div class="model-banding-wrap"><table class="model-banding-tabel model-sku-tabel">
                    <caption class="sr-only">Keakuratan per barang model ${esc(k.versi)}${ra ? ` dibandingkan dengan model aktif ${esc(a.versi)}` : ''}</caption>
                    <thead><tr><th scope="col">Barang</th><th scope="col">Jumlah foto uji</th>${ra ? `<th scope="col">Aktif (${esc(a.versi)})</th>` : ''}<th scope="col">${aktif ? 'Keakuratan' : `Kandidat (${esc(k.versi)})`}</th>${ra ? '<th scope="col">Selisih</th>' : ''}</tr></thead>
                    <tbody>${baris}</tbody>
                </table></div>
                ${ra || aktif ? '' : '<p class="model-banding-ket">Model aktif tidak punya rincian per barang, jadi hanya angka kandidat yang ditampilkan.</p>'}
            </div>`;
    };

    const barangTertukar = (k) => {
        const r = k.rincian;
        const kelas = r.kelas;
        const mat = Array.isArray(r.confusion) ? r.confusion : [];
        if (!mat.length) return '<p class="model-banding-ket">Tidak ada barang yang tertukar.</p>';
        const baris = Math.min(kelas.length, mat.length);
        const daftar = [];
        for (let i = 0; i < baris; i += 1) {
            const row = Array.isArray(mat[i]) ? mat[i] : [];
            const lebar = Math.min(row.length, kelas.length);
            for (let j = 0; j < lebar; j += 1) {
                const v = num(row[j]);
                if (i !== j && v !== null && v > 0) {
                    daftar.push({ asli: namaKelas(kelas[i]), tebakan: namaKelas(kelas[j]), n: v });
                }
            }
        }
        daftar.sort((a, b) => b.n - a.n);
        if (!daftar.length) return '<p class="model-banding-ket">Tidak ada barang yang tertukar.</p>';
        const item = daftar.map((d) => `<li><strong>${esc(d.asli)}</strong> dikira <strong>${esc(d.tebakan)}</strong>: ${esc(d.n)} foto</li>`).join('');
        return `<ul class="model-tertukar">${item}</ul>`;
    };

    const rincianBlok = (m) => {
        if (!rincianValid(m.rincian)) return '';
        const a = modelAktifLengkap();
        return `${tabelPerSku(m, a && a.id !== m.id ? a : null)}
            <details class="model-lipat">
                <summary>Barang yang sering tertukar</summary>
                ${barangTertukar(m)}
            </details>`;
    };

    const aksiSel = (m) => {
        const tombol = [];
        if (m.dapat_diaktifkan) tombol.push(`<button class="primary-button compact-button" type="button" data-aksi="aktifkan" data-id="${esc(m.id)}" title="Aktifkan model ${esc(m.versi)}" aria-label="Aktifkan model ${esc(m.versi)}">Aktifkan</button>`);
        if (m.dapat_dikembalikan) tombol.push(`<button class="secondary-button compact-button" type="button" data-aksi="kembalikan" data-id="${esc(m.id)}" title="Kembalikan ke model ${esc(m.versi)}" aria-label="Kembalikan ke model ${esc(m.versi)}">Kembalikan</button>`);
        return tombol.length ? `<div class="model-aksi">${tombol.join('')}</div>` : '<span class="model-tidak">–</span>';
    };

    const renderRiwayat = () => {
        const models = Array.isArray(state.models) ? state.models : [];
        els.jumlah.textContent = `${models.length} model`;
        // Polling menggambar ulang riwayat tiap 2 detik; bagian detail lipat yang sedang dibuka harus tetap terbuka.
        const terbuka = new Set([...els.riwayat.querySelectorAll('details[open]')].map((el) => el.closest('article')?.getAttribute('aria-label')));
        if (!models.length) {
            els.riwayat.innerHTML = '<div class="empty-list"><span class="empty-icon blue-soft">○</span><strong>Belum ada model</strong><small>Tekan Latih ulang untuk membuat model pertama.</small></div>';
            return;
        }
        const detail = [];
        const baris = models.map((m) => {
            let isi = '';
            if (m.status === 'KANDIDAT') isi = [peringatanGerbang(m), perbandingan(m), rincianBlok(m)].join('');
            else if (m.status === 'GAGAL' && m.log_tail) isi = `<details class="model-lipat"><summary>Lihat detail teknis</summary><pre class="model-log is-kecil" tabindex="0" aria-label="Detail teknis model gagal ${esc(m.versi)}">${esc(m.log_tail)}</pre></details>`;
            if (isi.trim()) {
                detail.push(`
                    <article class="model-detail" aria-label="Detail model ${esc(m.versi)}">
                        <header><strong>${esc(m.versi)}</strong>${badge(m.status)}<span class="model-detail-judul">${m.status === 'KANDIDAT' ? 'Dibandingkan dengan model aktif' : 'Pelatihan gagal'}</span>${m.status === 'KANDIDAT' ? aksiSel(m) : ''}</header>
                        ${isi}
                    </article>`);
            }
            return `
                <tr>
                    <td><strong>${esc(m.versi)}</strong>${m.status === 'BERJALAN' ? `<small>${esc(tahapLabel(m.tahap))} · ${progres(m.progres)}%</small>` : ''}</td>
                    <td>${badge(m.status)}</td>
                    <td class="num">${persen(m.top1_uji)}</td>
                    <td class="num">${persen(m.salah_terima_produk_asing)}</td>
                    <td><small class="model-tgl">${esc(tanggal(m.dibuat_at, true))}</small></td>
                    <td>${aksiSel(m)}</td>
                </tr>`;
        }).join('');
        els.riwayat.innerHTML = `
            <div class="table-wrap">
                <table class="model-tabel">
                    <thead><tr><th>Versi</th><th>Status</th><th>Keakuratan tebakan <small>(makin tinggi makin baik)</small></th><th>Salah kenali benda lain <small>(makin kecil makin baik)</small></th><th>Dibuat</th><th>Aksi</th></tr></thead>
                    <tbody>${baris}</tbody>
                </table>
            </div>
            ${detail.length ? `<div class="model-detail-list">${detail.join('')}</div>` : ''}`;
        if (terbuka.size) {
            els.riwayat.querySelectorAll('details').forEach((el) => {
                if (terbuka.has(el.closest('article')?.getAttribute('aria-label'))) el.open = true;
            });
        }
    };

    const renderSemua = () => {
        renderAktif();
        renderRetrain();
        renderBerjalan();
        renderRiwayat();
    };

    /* ---------- Aksi ---------- */
    const galat = (error) => window.notify({ type: 'error', title: 'Tidak dapat diproses', message: error.message || 'Permintaan tidak dapat diproses.' });

    const jalankan = async (url, konfirmasi, judulSukses) => {
        if (busy) return;
        const ok = await window.openConfirmModal({ ...konfirmasi, keepOpen: true });
        if (!ok) return;
        busy = true;
        renderRetrain();
        try {
            const data = await request(url, { method: 'POST' });
            window.closeConfirmModal();
            flashAndReload({ type: 'success', title: judulSukses, message: data.message || '' });
        } catch (error) {
            window.closeConfirmModal();
            busy = false;
            renderRetrain();
            galat(error);
        }
    };

    els.retrain.addEventListener('click', () => {
        if (els.retrain.disabled) return;
        jalankan(page.dataset.retrainUrl, {
            tone: 'primary',
            title: 'Latih ulang model?',
            message: 'Pelatihan berjalan di latar belakang.',
            confirmLabel: 'Mulai latih',
            icon: 'check',
        }, 'Pelatihan dimulai');
    });

    els.aktif.addEventListener('click', (event) => {
        const tombol = event.target.closest('[data-detail-aktif]');
        if (!tombol) return;
        const buka = tombol.getAttribute('aria-expanded') !== 'true';
        tombol.setAttribute('aria-expanded', buka ? 'true' : 'false');
        tombol.textContent = buka ? 'Tutup detail' : 'Detail';
        tombol.title = buka ? 'Sembunyikan detail model aktif' : 'Tampilkan detail model aktif';
        els.aktif.querySelector('#model-detail-aktif').hidden = !buka;
    });

    els.riwayat.addEventListener('click', (event) => {
        const tombol = event.target.closest('[data-aksi]');
        if (!tombol) return;
        const model = (state.models || []).find((m) => String(m.id) === tombol.dataset.id);
        if (!model) return;
        if (tombol.dataset.aksi === 'aktifkan') {
            const lebihBuruk = !!(model.perbandingan && model.perbandingan.lebih_buruk);
            const belumSah = tidakSah(model);
            const buruk = lebihBuruk || belumSah;
            const catatan = [];
            if (lebihBuruk) catatan.push('Model ini lebih buruk dari model aktif (keakuratannya lebih rendah atau lebih sering salah kenali benda lain).');
            if (belumSah) catatan.push('Hasil uji model ini belum bisa dipercaya karena data fotonya belum memenuhi syarat. Sebaiknya jangan diaktifkan dulu.');
            jalankan(page.dataset.aktifkanUrl.replace('__ID__', encodeURIComponent(model.id)), {
                tone: buruk ? 'danger' : 'primary',
                title: `Aktifkan model ${model.versi}?`,
                message: buruk
                    ? `${catatan.join(' ')} Kasir akan langsung memakai model ini setelah diaktifkan.`
                    : 'Kasir akan langsung memakai model ini. Model yang aktif sekarang dipindah ke arsip.',
                confirmLabel: 'Aktifkan',
                icon: buruk ? 'alert' : 'check',
            }, 'Model diaktifkan');
        } else if (tombol.dataset.aksi === 'kembalikan') {
            jalankan(page.dataset.kembalikanUrl.replace('__ID__', encodeURIComponent(model.id)), {
                tone: 'primary',
                title: `Kembalikan ke model ${model.versi}?`,
                message: 'Model ini menjadi aktif lagi dan model yang aktif sekarang dipindah ke arsip.',
                confirmLabel: 'Kembalikan',
                icon: 'check',
            }, 'Model dikembalikan');
        }
    });

    /* ---------- Polling status selama ada proses berjalan ---------- */
    const berhentiPoll = () => { if (pollTimer) { clearInterval(pollTimer); pollTimer = null; } };
    const poll = async () => {
        if (polling) return;
        polling = true;
        try {
            const data = await request(page.dataset.statusUrl, { method: 'GET' });
            const sebelum = state.model_berjalan;
            state = data;
            if (sebelum && !data.model_berjalan) {
                berhentiPoll();
                const hasil = (data.models || []).find((m) => m.id === sebelum.id);
                if (hasil && hasil.status === 'GAGAL') flashAndReload({ type: 'error', title: 'Pelatihan gagal', message: `Model ${hasil.versi} gagal dilatih. Lihat detail teknis di riwayat model.` });
                else flashAndReload({ type: 'success', title: 'Pelatihan selesai', message: hasil ? `Model ${hasil.versi} siap ditinjau sebagai kandidat. Periksa angkanya sebelum mengaktifkan.` : 'Model baru siap ditinjau.' });
                return;
            }
            renderBerjalan();
            renderRiwayat();
        } catch (error) {
            if (error.status === 401 || error.status === 419) {
                berhentiPoll();
                galat(new Error('Sesi berakhir. Muat ulang halaman dan masuk kembali.'));
            }
        } finally {
            polling = false;
        }
    };
    const mulaiPoll = () => {
        if (pollTimer || !state.model_berjalan) return;
        pollTimer = setInterval(poll, 2000);
    };

    renderSemua();
    tampilkanFlash();
    mulaiPoll();
})();
</script>
@endpush
