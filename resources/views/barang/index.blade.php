@extends('layouts.app')

@section('content')
<div class="page-heading">
    <div><h1>Produk</h1></div>
    @if(auth()->user()->role === 'PEMILIK')<div class="page-heading-actions"><a class="dark-button" href="{{ route('barang.kategori.index') }}">Kelola kategori</a><a class="primary-button with-arrow" href="{{ route('barang.create') }}">Tambah produk</a></div>@endif
</div>

<section class="panel-card data-panel">
    <div class="panel-heading"><div><h2>Daftar produk ({{ $barangs->count() }})</h2><p class="panel-help">Tampilkan master barang berdasarkan jenis dan kategori.</p></div></div>
    <form class="product-filter" method="GET" action="{{ route('barang.index') }}">
        <label for="filter-jenis">Jenis barang<select id="filter-jenis" name="jenis" onchange="this.form.submit()"><option value="UMUM" @selected($jenisTerpilih === 'UMUM')>Umum</option><option value="DRS" @selected($jenisTerpilih === 'DRS')>DRS</option></select></label>
        <label for="filter-kategori">Kategori Barang<select id="filter-kategori" name="kategori" onchange="this.form.submit()"><option value="">Semua kategori</option>@foreach($kategoris as $kategori)<option value="{{ $kategori->nama_kategori }}" @selected($kategoriTerpilih === $kategori->nama_kategori)>{{ $kategori->nama_kategori }}</option>@endforeach</select></label>
        @if($kategoriTerpilih !== '')<a class="secondary-button" href="{{ route('barang.index', ['jenis' => $jenisTerpilih]) }}">Reset kategori</a>@endif
    </form>
    <div class="table-wrap"><table><thead><tr><th>Nama</th><th>Kategori</th><th>Jenis</th>
        @if($jenisTerpilih === 'DRS')
            <th class="num">Harga Jual Isi</th><th class="num">Harga Deposit</th><th class="num">Stok Segel</th><th class="num">Stok Kosong</th><th class="num">Stok Kemasan</th>
        @else
            <th class="num">Harga Jual</th><th class="num">Stok</th><th>PV</th>
        @endif
        <th class="actions">Aksi</th></tr></thead><tbody>
        @php($statusPvLabel = ['TIDAK_AKTIF' => 'Belum aktif', 'DATA_KURANG' => 'Foto kurang', 'SIAP_DILATIH' => 'Siap dilatih', 'ADA_DI_MODEL' => 'Sudah dikenali'])
        @forelse($barangs as $barang)
            <tr>
                <td><strong>{{ $barang->nama_barang }}</strong><small>{{ $barang->barcode ?: 'Tanpa barcode' }}</small></td>
                <td>{{ $barang->kategori_barang }}</td>
                <td><span class="badge {{ strtolower($barang->jenis) }}">{{ $barang->jenis }}</span></td>
                @if($jenisTerpilih === 'DRS')
                    <td class="num">{{ $barang->drs ? 'Rp '.number_format((float) $barang->drs->harga_isi, 0, ',', '.') : '—' }}</td>
                    <td class="num">{{ $barang->drs ? 'Rp '.number_format((float) $barang->drs->harga_deposit, 0, ',', '.') : '—' }}</td>
                    <td class="num">{{ $barang->drs?->stok_segel ?? '—' }}</td>
                    <td class="num">{{ $barang->drs?->stok_kosong ?? '—' }}</td>
                    <td class="num">{{ $barang->drs ? ($barang->drs->stok_kemasan ?? ($barang->drs->stok_segel + $barang->drs->stok_kosong)) : '—' }}</td>
                @else
                    <td class="num">{{ $barang->umum ? 'Rp '.number_format((float) $barang->umum->harga_jual, 0, ',', '.') : '—' }}</td>
                    <td class="num">{{ $barang->umum?->stok ?? '—' }}</td>
                    @php($vr = $vrInfo[$barang->id_barang] ?? ['foto' => 0, 'sesi' => 0, 'status' => 'TIDAK_AKTIF'])
                    <td><div class="vr-cell"><span class="badge vr-status vr-status-{{ strtolower($vr['status']) }}">{{ $vr['status_label'] ?? ($statusPvLabel[$vr['status']] ?? str_replace('_', ' ', $vr['status'])) }}</span><small>{{ $vr['foto'] }} foto · {{ $vr['sesi'] }} sesi</small></div></td>
                @endif
                <td>@if(auth()->user()->role === 'PEMILIK')<div class="table-actions"><a class="icon-action" href="{{ route('barang.edit', $barang) }}" title="Edit produk" aria-label="Edit {{ $barang->nama_barang }}">@include('partials.icon', ['name' => 'edit'])</a>@if($jenisTerpilih !== 'DRS') @if(auth()->user()->role === 'PEMILIK')<form method="POST" action="{{ route('barang.vr', $barang) }}" data-confirm @if($barang->vr_aktif) data-confirm-tone="danger" data-confirm-icon="power" data-confirm-title="Nonaktifkan Pindai Visual?" data-confirm-message="&quot;{{ $barang->nama_barang }}&quot; tidak akan dikenali lagi oleh kamera di kasir. Foto training yang sudah ada tetap tersimpan." data-confirm-label="Nonaktifkan" @else data-confirm-tone="primary" data-confirm-icon="power" data-confirm-title="Aktifkan Pindai Visual?" data-confirm-message="&quot;{{ $barang->nama_barang }}&quot; akan masuk daftar barang untuk foto training dan pengenalan kamera di kasir." data-confirm-label="Aktifkan" @endif>@csrf @method('PATCH')<input type="hidden" name="vr_aktif" value="{{ $barang->vr_aktif ? 0 : 1 }}"><button class="icon-action is-primary" type="submit" title="{{ $barang->vr_aktif ? 'Nonaktifkan' : 'Aktifkan' }} PV" aria-label="{{ $barang->vr_aktif ? 'Nonaktifkan' : 'Aktifkan' }} PV untuk {{ $barang->nama_barang }}">@include('partials.icon', ['name' => 'power'])</button></form>@endif @endif<form method="POST" action="{{ route('barang.destroy', $barang) }}" data-confirm-delete data-confirm-title="Hapus produk?" data-confirm-message="Produk &quot;{{ $barang->nama_barang }}&quot; akan dihapus dari master data. Tindakan ini tidak dapat dibatalkan." data-confirm-details="{{ json_encode([['Kategori', $barang->kategori_barang], ['Jenis', $barang->jenis], ['Stok', (string) ($barang->jenis === 'DRS' ? ($barang->drs?->stok_segel ?? 0).' segel · '.($barang->drs?->stok_kosong ?? 0).' kosong · '.(($barang->drs?->stok_segel ?? 0) + ($barang->drs?->stok_kosong ?? 0)).' kemasan' : ($barang->umum?->stok ?? 0))]]) }}">@csrf @method('DELETE')<button class="icon-action is-danger" type="submit" title="Hapus produk" aria-label="Hapus {{ $barang->nama_barang }}">@include('partials.icon', ['name' => 'trash'])</button></form></div>@else<span class="tag-pill">Hanya pemilik</span>@endif</td>
            </tr>
        @empty
            <tr><td colspan="{{ $jenisTerpilih === 'DRS' ? 9 : 7 }}" class="table-empty">Belum ada produk {{ $jenisTerpilih === 'DRS' ? 'DRS' : 'umum' }}{{ $kategoriTerpilih !== '' ? ' pada kategori ini' : '' }}.</td></tr>
        @endforelse
    </tbody></table></div>
</section>
@endsection
