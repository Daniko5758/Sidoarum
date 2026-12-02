@extends('layouts.app')

@section('content')
<div class="page-heading">
    <div><h1>Kategori Produk</h1></div>
    <a class="secondary-button" href="{{ route('barang.index') }}">Kembali ke Produk</a>
</div>

<section class="panel-card data-panel category-list-panel">
    <div class="panel-heading"><div><h2>Daftar kategori</h2><p class="panel-help">Kategori yang masih dipakai barang tidak dapat dihapus.</p></div><div class="panel-heading-actions"><span class="catalog-count">{{ $kategoris->count() }} kategori</span><button class="primary-button compact-button" type="button" data-open-category-modal>Tambah kategori</button></div></div>
    <div class="table-wrap"><table class="table-even"><thead><tr><th>Nama kategori</th><th>Jumlah barang</th><th class="actions">Aksi</th></tr></thead><tbody>
        @forelse($kategoris as $kategori)
            <tr>
                <td><strong>{{ $kategori->nama_kategori }}</strong></td>
                <td><span class="tag-pill">{{ $kategori->barang_count }} barang</span></td>
                <td><div class="table-actions"><a class="icon-action" href="{{ route('barang.kategori.edit', $kategori) }}" title="Edit kategori" aria-label="Edit kategori {{ $kategori->nama_kategori }}">@include('partials.icon', ['name' => 'edit'])</a><form method="POST" action="{{ route('barang.kategori.destroy', $kategori) }}" data-confirm-delete data-confirm-title="Hapus kategori?" data-confirm-message="Kategori &quot;{{ $kategori->nama_kategori }}&quot; akan dihapus jika tidak sedang digunakan oleh barang.">@csrf @method('DELETE')<button class="icon-action is-danger" type="submit" title="{{ $kategori->barang_count > 0 ? 'Kategori masih digunakan oleh barang' : 'Hapus kategori' }}" aria-label="Hapus kategori {{ $kategori->nama_kategori }}">@include('partials.icon', ['name' => 'trash'])</button></form></div></td>
            </tr>
        @empty
            <tr><td colspan="3" class="table-empty">Belum ada kategori. Tambahkan kategori untuk digunakan pada master barang.</td></tr>
        @endforelse
    </tbody></table></div>
</section>

<div class="pos-modal category-modal" data-category-modal @if(!$errors->has('nama_kategori')) hidden @endif aria-hidden="{{ $errors->has('nama_kategori') ? 'false' : 'true' }}">
    <div class="pos-modal-backdrop" data-category-modal-close></div>
    <section class="pos-modal-dialog category-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="category-modal-title">
        <button class="pos-modal-close" type="button" aria-label="Tutup modal tambah kategori" title="Tutup" data-category-modal-close><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
        <h2 id="category-modal-title">Tambah kategori</h2>
        <p class="pos-modal-note">Buat kategori baru untuk digunakan saat menambah produk.</p>
        <form class="category-modal-form" method="POST" action="{{ route('barang.kategori.store') }}">
            @csrf
            <label for="nama_kategori">Nama kategori<input id="nama_kategori" name="nama_kategori" value="{{ old('nama_kategori') }}" placeholder="Contoh: Sembako" required></label>
            <div class="pos-modal-actions"><button class="secondary-button" type="button" data-category-modal-close>Batal</button><button class="primary-button with-arrow" type="submit">Simpan kategori</button></div>
        </form>
    </section>
</div>
@endsection

@push('scripts')
<script>
(() => {
    const modal = document.querySelector('[data-category-modal]');
    const openButton = document.querySelector('[data-open-category-modal]');
    if (!modal || !openButton) return;
    const input = modal.querySelector('#nama_kategori');
    const setOpen = (open) => {
        modal.hidden = !open;
        modal.setAttribute('aria-hidden', String(!open));
        if (open) window.setTimeout(() => input?.focus(), 0);
    };
    openButton.addEventListener('click', () => setOpen(true));
    modal.addEventListener('click', (event) => {
        if (event.target.closest('[data-category-modal-close]')) setOpen(false);
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !modal.hidden) setOpen(false);
    });
    if (!modal.hidden) input?.focus();
})();
</script>
@endpush
