@extends('layouts.app')

@section('content')
<div class="page-heading">
    <div><h1>Review PV: foto koreksi dari kasir</h1></div>
</div>

<section class="panel-card data-panel vr-panel">
    <div class="panel-heading">
        <div>
            <h2>Menunggu diperiksa ({{ $menunggu->total() }})</h2>
            <p class="panel-help">Foto ini dikirim kasir saat menekan Tolak pada kartu Pindai Visual. Setujui kalau barang usulan kasir benar, Koreksi kalau salah, atau Buang kalau fotonya tidak layak. Foto yang disetujui dipakai untuk melatih sistem (maksimal {{ $maksPerKelas }} foto koreksi per barang). Foto yang tidak diperiksa dalam {{ $ttlHari }} hari terhapus otomatis.</p>
        </div>
        <span class="catalog-count">{{ $jumlahTerverifikasi }} disetujui · {{ $jumlahDitolak }} dibuang</span>
    </div>

    @if($menunggu->isEmpty())
        <div class="empty-list"><span class="empty-icon blue-soft">✓</span><strong>Tidak ada foto yang menunggu</strong><small>Foto koreksi muncul di sini setelah kasir menekan Tolak pada kartu Pindai Visual.</small></div>
    @else
        <div class="table-wrap">
            <table>
                <thead><tr><th>Foto</th><th>Tebakan sistem</th><th>Barang usulan kasir</th><th>Masuk</th><th>Aksi</th></tr></thead>
                <tbody>
                @foreach($menunggu as $f)
                    <tr>
                        <td><img class="vr-review-foto" src="{{ route('vr.feedback.gambar', $f->id) }}" alt="Foto koreksi #{{ $f->id }}" width="112" height="112" loading="lazy"></td>
                        <td>
                            <strong>{{ $f->id_barang_prediksi ? ($nama[$f->id_barang_prediksi] ?? $f->id_barang_prediksi) : '—' }}</strong>
                        </td>
                        <td>
                            @if($f->id_barang_benar)
                                <strong>{{ $nama[$f->id_barang_benar] ?? $f->id_barang_benar }}</strong>
                            @else
                                <span class="badge umum">Dilewati kasir</span>
                            @endif
                        </td>
                        <td><small>{{ $f->created_at?->timezone('Asia/Jakarta')->format('d/m H:i') }}<br>{{ $pengguna[$f->id_pengguna] ?? '—' }}</small></td>
                        <td>
                            <div class="vr-review-aksi">
                                <form method="POST" action="{{ route('vr.review.aksi', $f->id) }}">
                                    @csrf
                                    <input type="hidden" name="aksi" value="setujui">
                                    <button class="primary-button compact-button" type="submit" @disabled(! $f->id_barang_benar) title="{{ $f->id_barang_benar ? 'Setujui barang usulan kasir' : 'Kasir tidak memilih barang. Pakai Koreksi.' }}">Setujui</button>
                                </form>
                                <form method="POST" action="{{ route('vr.review.aksi', $f->id) }}" class="vr-review-koreksi">
                                    @csrf
                                    <input type="hidden" name="aksi" value="koreksi">
                                    <label class="sr-only" for="koreksi-{{ $f->id }}">Barang yang benar untuk foto #{{ $f->id }}</label>
                                    <select id="koreksi-{{ $f->id }}" name="id_barang_benar" data-no-search required>
                                        <option value="">Pilih barang yang benar</option>
                                        @foreach($kelasList as $k)
                                            <option value="{{ $k['id'] }}">{{ $k['nama'] }}</option>
                                        @endforeach
                                    </select>
                                    <button class="secondary-button compact-button" type="submit">Koreksi</button>
                                </form>
                                <form method="POST" action="{{ route('vr.review.aksi', $f->id) }}"
                                      data-confirm data-confirm-tone="danger" data-confirm-title="Buang foto ini?"
                                      data-confirm-message="Foto dihapus permanen dan tidak dipakai untuk melatih sistem." data-confirm-label="Buang">
                                    @csrf
                                    <input type="hidden" name="aksi" value="buang">
                                    <button class="secondary-button compact-button" type="submit">Buang</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        {{ $menunggu->links() }}
    @endif
</section>
@endsection
