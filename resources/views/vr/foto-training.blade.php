@extends('layouts.app')

@section('content')
<div class="page-heading">
    <div><h1>Foto Training PV</h1></div>
</div>

<div data-vr-foto-page
     data-mode="{{ $modeManual ? 'manual' : 'pemandu' }}"
     data-csrf="{{ csrf_token() }}"
     data-sesi-url="{{ route('vr.foto-training.sesi') }}"
     data-foto-url="{{ route('vr.foto-training.foto') }}"
     data-hapus-url="{{ url('/vr/foto-training/foto') }}"
     data-ubah-sesi-url="{{ url('/vr/foto-training/sesi') }}"
     data-index-url="{{ route('vr.foto-training.index') }}"
     data-pemandu-url="{{ route('vr.pemandu.langkah') }}"
     data-aktif-url="{{ url('/barang') }}"
     data-gambar-url="{{ url('/vr/foto') }}"
     data-model-url="{{ route('vr.model.index') }}"
     data-cek-url="{{ route('vr.cek-data.mulai') }}"
     data-cek-status-url="{{ route('vr.cek-data.status') }}"
     data-kelas="{{ $modeManual ? $kelas : '' }}"
     data-sesi-id="{{ $modeManual ? $sesiAktif?->id : '' }}"
     data-sesi-ids="{{ $modeManual ? $daftarSesi->pluck('id')->implode(',') : '' }}"
     data-ukuran="{{ $fotoUkuran }}"
     data-rasio="{{ $cropRatio }}"
     data-kualitas="{{ $jpegKualitas }}">

    {{-- Ringkasan hanya tampil bila panel Ambil foto (pemandu atau Mode lanjutan) tidak tampil. --}}
    <section class="panel-card data-panel vr-panel" data-ringkasan-panel {{ $modeManual || $bukaPemandu ? 'hidden' : '' }}>
        <div class="panel-heading">
            <div><h2>Ringkasan per barang</h2><p class="panel-help">Target per barang: {{ config('vr.foto_min_per_sku') }} foto dari minimal {{ config('vr.sesi_min_per_sku') }} sesi. Bukan barang toko: minimal {{ \App\Services\VrService::BUKAN_PRODUK_MIN_FOTO }} foto. Sesi = satu kali pengambilan foto dengan kondisi yang sama (latar, cahaya, posisi).</p></div>
            <div class="panel-heading-actions">
                <a class="secondary-button compact-button" href="{{ route('vr.foto-training.index', ['kelas' => $barangAktif->first()?->id_barang ?? $bukanProduk]) }}" title="Atur sesi dan tujuan foto sendiri, atau foto benda yang bukan barang toko">Mode lanjutan</a>
                <button class="secondary-button compact-button" type="button" data-cek-buka title="Jalankan latihan percobaan (laptop akan bekerja berat sekitar 2 menit) untuk memeriksa apakah data foto siap dilatih ulang">Periksa data</button>
                <button class="primary-button" type="button" data-pemandu-buka>Daftarkan PV</button>
            </div>
        </div>
        <div class="table-wrap"><table><thead><tr><th>Barang</th><th>Foto</th><th>Sesi</th><th>Status</th></tr></thead><tbody>
            @foreach($ringkasan as $r)
                <tr data-ringkasan-kelas="{{ $r['kelas'] }}">
                    <td><strong>{{ $r['nama'] }}</strong></td>
                    <td data-ringkasan-foto>{{ $r['foto'] }}</td>
                    <td data-ringkasan-sesi>{{ $r['sesi'] }}</td>
                    <td><span class="badge vr-status vr-status-{{ strtolower($r['status']) }}" data-ringkasan-status>{{ \App\Services\VrService::labelStatus($r['status']) }}</span></td>
                </tr>
            @endforeach
        </tbody></table></div>
    </section>

    <section class="panel-card vr-panel" data-ambil-panel {{ $modeManual || $bukaPemandu ? '' : 'hidden' }}>
        @if($modeManual)
            <div class="panel-heading">
                <div><h2>Ambil foto (mode lanjutan)</h2><p class="panel-help">Pilih barang, buat sesi untuk satu kondisi (latar, cahaya, posisi), atur tujuan foto bila perlu, lalu ketuk Ambil foto. Satu ketukan menyimpan satu foto. Untuk barang baru, pakai Daftarkan PV agar sesi dan tujuan foto ditentukan sistem.</p></div>
                <div class="panel-heading-actions">
                    <a class="secondary-button compact-button" href="{{ route('vr.foto-training.index') }}">Kembali ke ringkasan</a>
                    <a class="primary-button" href="{{ route('vr.foto-training.index', ['pemandu' => 1]) }}">Daftarkan PV</a>
                </div>
            </div>

            @if($barangAktif->isEmpty())
                <p class="vr-pesan" role="status">Belum ada barang dengan Pindai Visual aktif. Aktifkan lewat kolom PV di halaman Produk, atau pakai Daftarkan PV. Pilihan Bukan barang toko tetap bisa dipakai.</p>
            @endif

            <div class="vr-kontrol">
                <label for="vr-kelas">Barang
                    <select id="vr-kelas" data-vr-kelas data-no-search>
                        @foreach($barangAktif as $b)
                            <option value="{{ $b->id_barang }}" @selected($kelas === $b->id_barang)>{{ $b->nama_barang }}</option>
                        @endforeach
                        <option value="{{ $bukanProduk }}" @selected($kelas === $bukanProduk)>Bukan barang toko</option>
                    </select>
                </label>
                <label for="vr-sesi">Sesi
                    <select id="vr-sesi" data-vr-sesi data-no-search @disabled($daftarSesi->isEmpty())>
                        @forelse($daftarSesi as $s)
                            <option value="{{ $s->id }}" @selected($sesiAktif?->id === $s->id)>#{{ $s->id }} · {{ $s->foto_count }} foto · {{ $s->created_at?->format('d/m H:i') }}{{ $s->split ? ' · '.\App\Services\VrService::labelSplit($s->split) : '' }}{{ $s->catatan ? ' · '.\Illuminate\Support\Str::limit($s->catatan, 24) : '' }}</option>
                        @empty
                            <option value="">Belum ada sesi</option>
                        @endforelse
                    </select>
                </label>
                @if($sesiAktif)
                    <label for="vr-split">Tujuan foto
                        <select id="vr-split" data-vr-split @disabled($sesiAktif->split_terkunci)>
                            <option value="">Otomatis</option>
                            @foreach(\App\Services\VrService::SPLIT as $sp)
                                <option value="{{ $sp }}" @selected($sesiAktif->split === $sp)>{{ \App\Services\VrService::labelSplit($sp) }} ({{ $sp }})</option>
                            @endforeach
                        </select>
                    </label>
                @endif
            </div>

            <form class="vr-sesi-baru" data-vr-sesi-baru>
                <label for="vr-catatan">Catatan sesi (opsional)
                    <input id="vr-catatan" type="text" name="catatan" maxlength="255" placeholder="mis. siang, meja depan, lampu putih">
                </label>
                <button class="secondary-button" type="submit">Sesi baru</button>
            </form>
        @else
            <div class="panel-heading">
                <div><h2>Ambil foto</h2><p class="panel-help">Pilih barang. Sistem membuat sesi dan menentukan tujuan foto di tiap langkah, jadi Anda hanya perlu mengikuti petunjuk dan memotret.</p></div>
                <div class="panel-heading-actions">
                    <a class="secondary-button compact-button" href="{{ route('vr.foto-training.index') }}" title="Foto yang sudah diambil tersimpan; Anda bisa melanjutkannya kapan saja">Kembali ke ringkasan</a>
                </div>
            </div>

            <div class="vr-kontrol">
                <label for="pemandu-barang">Barang
                    <select id="pemandu-barang" data-pemandu-barang data-no-search>
                        <option value="" selected>Pilih barang</option>
                        @foreach($pemanduBarang as $b)
                            <option value="{{ $b['id'] }}" data-nama="{{ $b['nama'] }}" data-aktif="{{ $b['aktif'] ? 1 : 0 }}" data-tetap="{{ $b['tetap'] ? 1 : 0 }}" data-selesai="{{ $b['selesai'] }}" data-total="{{ $b['total'] }}" data-tambahan="{{ $b['tambahan'] }}">{{ $b['nama'] }}{{ $b['tambahan'] > 0 ? ' · perlu '.$b['tambahan'].' sesi tambahan' : ($b['aktif'] ? ($b['tetap'] && $b['selesai'] > 0 ? ' · langkah '.$b['selesai'].' dari '.$b['total'].' selesai' : '') : ' · PV belum aktif') }}</option>
                        @endforeach
                    </select>
                </label>
            </div>
            @if(empty($pemanduBarang))
                <p class="vr-pesan" role="status">Semua barang umum sudah punya data cukup. Untuk menambah foto, pakai Mode lanjutan.</p>
            @endif

            <div class="pemandu-langkah" data-pemandu-langkah hidden>
                <div class="pemandu-langkah-kepala">
                    <div>
                        <span class="eyebrow" data-pemandu-nomor></span>
                        <h3 data-pemandu-judul></h3>
                    </div>
                    <span class="badge" data-pemandu-split></span>
                </div>
                <div class="pemandu-batang" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" data-pemandu-batang><span></span></div>
                <p class="pemandu-hitung"><strong data-pemandu-foto>0</strong> dari <span data-pemandu-target>0</span> foto di langkah ini</p>
                <button class="secondary-button compact-button" type="button" data-pemandu-petunjuk>Lihat petunjuk</button>
            </div>
        @endif

        <div class="vr-kamera" data-vr-kamera hidden>
            <div class="vr-kamera-frame" data-vr-frame>
                <video data-vr-video autoplay muted playsinline></video>
                <span class="vr-kotak" data-vr-kotak aria-hidden="true"></span>
            </div>
            <div class="vr-kamera-aksi">
                <button class="secondary-button" type="button" data-vr-nyala>Nyalakan kamera</button>
                <button class="primary-button" type="button" data-vr-ambil disabled>Ambil foto</button>
            </div>
        </div>
        <p class="vr-pesan" data-vr-info-laptop hidden>Pengambilan foto hanya lewat HP. Buka halaman ini di browser HP (https://&lt;IP-LAN&gt;:8443) dan masuk dengan akun pemilik. Di laptop Anda bisa memilih barang, melihat petunjuk dan ringkasan, dan menghapus foto.</p>
        <p class="vr-pesan" data-vr-pesan role="status" aria-live="polite">{{ $modeManual ? ($sesiAktif ? 'Sesi aktif: #'.$sesiAktif->id.'.' : 'Buat sesi baru untuk mulai mengambil foto.') : 'Pilih barang untuk mulai.' }}</p>

        <div class="vr-foto-bagian">
            <h3>Foto di sesi ini (<span data-vr-jumlah>{{ $modeManual ? ($sesiAktif?->foto_count ?? 0) : 0 }}</span>)</h3>
            @if($modeManual && $foto && $foto->count())
                @php($namaKelasFoto = $kelas === $bukanProduk ? 'Bukan barang toko' : ($barangAktif->firstWhere('id_barang', $kelas)?->nama_barang ?? $kelas))
                <ul class="vr-foto-grid" data-vr-grid>
                    @foreach($foto as $f)
                        <li data-foto-id="{{ $f->id }}">
                            <img src="{{ route('vr.foto.gambar', $f->id) }}" alt="Foto {{ $f->id }} {{ $namaKelasFoto }}" width="{{ $f->lebar }}" height="{{ $f->tinggi }}" loading="lazy">
                            <button class="vr-hapus" type="button" data-vr-hapus="{{ $f->id }}" aria-label="Hapus foto {{ $f->id }}" title="Hapus foto">×</button>
                        </li>
                    @endforeach
                </ul>
                @if($foto->hasPages())
                    <nav class="vr-halaman" aria-label="Halaman foto">
                        @if($foto->previousPageUrl())<a class="secondary-button compact-button" href="{{ $foto->previousPageUrl() }}">Sebelumnya</a>@endif
                        <span>Halaman {{ $foto->currentPage() }} dari {{ $foto->lastPage() }}</span>
                        @if($foto->nextPageUrl())<a class="secondary-button compact-button" href="{{ $foto->nextPageUrl() }}">Berikutnya</a>@endif
                    </nav>
                @endif
            @else
                <ul class="vr-foto-grid" data-vr-grid hidden></ul>
                <p class="table-empty" data-vr-kosong>Belum ada foto di sesi ini.</p>
            @endif
        </div>
    </section>

    @unless($modeManual)
        <section class="panel-card vr-panel" data-cek-panel hidden>
            <div class="panel-heading"><div><h2>Memeriksa data</h2><p class="panel-help">Sistem menjalankan latihan percobaan dengan data yang ada (laptop akan bekerja berat sekitar 2 menit). Jangan menutup halaman. Tidak ada model yang disimpan.</p></div></div>
            <div class="pemandu-langkah">
                <div class="pemandu-batang" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" data-cek-batang><span></span></div>
                <p class="pemandu-hitung" data-cek-tahap role="status" aria-live="polite">Menyiapkan…</p>
            </div>
        </section>
    @endunless
</div>

@vite('resources/js/vr-foto-training.js')
@endsection
