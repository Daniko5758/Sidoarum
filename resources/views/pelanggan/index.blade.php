@extends('layouts.app')

@section('content')
@php($editing = filled($pelanggan))
<div class="page-heading"><div><h1>Pelanggan DRS</h1></div>@if(!$editing)<button class="primary-button" type="button" data-customer-form-open="create">Tambah pelanggan</button>@endif</div>
<section class="dashboard-grid master-grid pelanggan-page-grid">
    <section class="panel-card data-panel pelanggan-data-panel"><div class="panel-heading"><h2>Daftar pelanggan ({{ $pelanggans->count() }})</h2></div><div class="table-wrap"><table class="table-even"><thead><tr><th>Nama</th><th>No. HP</th><th>Aset aktif</th><th class="num">Transaksi</th><th class="actions">Aksi</th></tr></thead><tbody>
        @forelse($pelanggans as $p)
            @php($jumlahAsetAktif = (int) $p->asetDepositAktif->sum('kuantitas_aktif'))
            <tr><td><div class="cell-person"><span class="row-avatar" aria-hidden="true">{{ mb_substr($p->nama_pelanggan, 0, 1) }}</span><span><strong>{{ $p->nama_pelanggan }}</strong></span></div></td><td class="cell-code">{{ $p->no_hp }}</td><td><span class="tag-pill">{{ $jumlahAsetAktif }} unit</span></td><td class="num">{{ $p->transaksi_count }}</td><td><div class="table-actions"><button class="icon-action" type="button" title="Lihat detail" aria-label="Lihat detail {{ $p->nama_pelanggan }}" data-customer-detail-open="customer-detail-{{ $p->id_pelanggan }}">@include('partials.icon', ['name' => 'eye'])</button><a class="icon-action" href="{{ route('pelanggan.edit', $p) }}" title="Edit pelanggan" aria-label="Edit {{ $p->nama_pelanggan }}">@include('partials.icon', ['name' => 'edit'])</a>@if(auth()->user()->role === 'PEMILIK')<form method="POST" action="{{ route('pelanggan.destroy', $p) }}" data-confirm-delete data-confirm-title="Hapus pelanggan?" data-confirm-message="Pelanggan &quot;{{ $p->nama_pelanggan }}&quot; akan dihapus dari sistem.">@csrf @method('DELETE')<button class="icon-action is-danger" type="submit" title="Hapus pelanggan" aria-label="Hapus {{ $p->nama_pelanggan }}">@include('partials.icon', ['name' => 'trash'])</button></form>@endif</div></td></tr>
        @empty<tr><td colspan="5" class="table-empty">Belum ada pelanggan.</td></tr>@endforelse
    </tbody></table></div></section>
</section>
<div class="pos-modal customer-form-modal" id="customer-form-modal" data-customer-form-modal @if(!$editing && !$errors->any()) hidden @endif aria-hidden="{{ $editing || $errors->any() ? 'false' : 'true' }}">
    <div class="pos-modal-backdrop" data-customer-form-close></div>
    <section class="pos-modal-dialog customer-form-dialog" role="dialog" aria-modal="true" aria-labelledby="customer-form-title">
        <button class="pos-modal-close" type="button" aria-label="Tutup form pelanggan" title="Tutup" data-customer-form-close><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
        <h2 id="customer-form-title">{{ $editing ? 'Edit pelanggan' : 'Tambah pelanggan' }}</h2>
        <form method="POST" action="{{ $editing ? route('pelanggan.update', $pelanggan) : route('pelanggan.store') }}" class="form-panel customer-form">
            @csrf
            @if($editing) @method('PUT') @endif
            <label for="nama_pelanggan">Nama Pelanggan<input id="nama_pelanggan" name="nama_pelanggan" value="{{ old('nama_pelanggan', $pelanggan?->nama_pelanggan) }}" required></label>
            <label for="no_hp">No. HP<input id="no_hp" name="no_hp" value="{{ old('no_hp', $pelanggan?->no_hp) }}" required></label>
            <div class="form-actions"><button class="primary-button with-arrow" type="submit">{{ $editing ? 'Simpan perubahan' : 'Simpan pelanggan' }}</button><button class="secondary-button" type="button" data-customer-form-close>Batal</button></div>
        </form>
    </section>
</div>
@foreach($pelanggans as $p)
    @php($jumlahAsetAktif = (int) $p->asetDepositAktif->sum('kuantitas_aktif'))
    @php($nilaiAsetAktif = (float) $p->asetDepositAktif->sum(fn ($aset) => $aset->kuantitas_aktif * (float) $aset->nilai_deposit_satuan))
    <div class="pos-modal customer-detail-modal" id="customer-detail-{{ $p->id_pelanggan }}" data-customer-detail-modal hidden aria-hidden="true">
        <div class="pos-modal-backdrop" data-customer-detail-close></div>
        <section class="pos-modal-dialog customer-detail-dialog" role="dialog" aria-modal="true" aria-labelledby="customer-detail-title-{{ $p->id_pelanggan }}">
            <button class="pos-modal-close" type="button" aria-label="Tutup detail pelanggan" title="Tutup" data-customer-detail-close><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
            <h2 id="customer-detail-title-{{ $p->id_pelanggan }}">{{ $p->nama_pelanggan }}</h2>
            <div class="customer-detail-grid">
                <div><span>No. HP</span><strong>{{ $p->no_hp }}</strong></div>
                <div><span>Total transaksi</span><strong>{{ $p->transaksi_count }}</strong></div>
                <div><span>Aset deposit aktif</span><strong>{{ $jumlahAsetAktif }} unit</strong></div>
                <div class="is-glow"><span>Nilai deposit aktif</span><strong>Rp {{ number_format($nilaiAsetAktif, 0, ',', '.') }}</strong></div>
            </div>
            <div class="customer-assets-heading"><h3>Aset deposit aktif</h3><span>{{ $p->asetDepositAktif->count() }} jenis</span></div>
            @if($p->asetDepositAktif->isEmpty())
                <div class="empty-list compact customer-empty-state"><strong>Tidak ada aset deposit aktif</strong><small>Pelanggan belum memiliki deposit yang dapat direfund.</small></div>
            @else
                <div class="table-wrap customer-detail-table-wrap"><table class="customer-detail-table"><thead><tr><th>Barang</th><th class="num">Jumlah</th><th class="num">Nilai/unit</th><th>Tanggal deposit</th><th>No. transaksi</th></tr></thead><tbody>
                    @foreach($p->asetDepositAktif as $aset)
                        <tr><td><strong>{{ $aset->master?->nama_barang ?? 'Barang tidak ditemukan' }}</strong></td><td class="num">{{ $aset->kuantitas_aktif }} unit</td><td class="num">Rp {{ number_format((float) $aset->nilai_deposit_satuan, 0, ',', '.') }}</td><td class="cell-date">{{ $aset->tanggal_deposit?->format('d/m/Y H:i') }}</td><td class="cell-code">{{ $aset->detailTransaksi?->transaksi?->id_transaksi ?? '-' }}</td></tr>
                    @endforeach
                </tbody></table></div>
            @endif
            <div class="pos-modal-actions customer-detail-actions"><button class="secondary-button" type="button" data-customer-detail-close>Tutup</button></div>
        </section>
    </div>
@endforeach
<script>
    (() => {
        let activeCustomerModal = null;
        const closeCustomerModal = (modal) => {
            modal.hidden = true;
            modal.setAttribute('aria-hidden', 'true');
            if (activeCustomerModal === modal) activeCustomerModal = null;
        };
        document.querySelectorAll('[data-customer-detail-open]').forEach((button) => {
            button.addEventListener('click', () => {
                const modal = document.getElementById(button.dataset.customerDetailOpen);
                if (!modal) return;
                modal.hidden = false;
                modal.setAttribute('aria-hidden', 'false');
                activeCustomerModal = modal;
                modal.querySelector('[data-customer-detail-close]:not(.pos-modal-backdrop)')?.focus();
            });
        });
        document.querySelectorAll('[data-customer-detail-modal]').forEach((modal) => {
            modal.addEventListener('click', (event) => {
                if (event.target.closest('[data-customer-detail-close]')) closeCustomerModal(modal);
            });
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && activeCustomerModal) closeCustomerModal(activeCustomerModal);
        });

        const customerFormModal = document.querySelector('[data-customer-form-modal]');
        const closeCustomerForm = () => {
            if (!customerFormModal) return;
            customerFormModal.hidden = true;
            customerFormModal.setAttribute('aria-hidden', 'true');
        };
        const openCustomerForm = () => {
            if (!customerFormModal) return;
            customerFormModal.hidden = false;
            customerFormModal.setAttribute('aria-hidden', 'false');
            customerFormModal.querySelector('input:not([type="hidden"])')?.focus();
        };
        document.querySelectorAll('[data-customer-form-open]').forEach((button) => button.addEventListener('click', openCustomerForm));
        customerFormModal?.querySelectorAll('[data-customer-form-close]').forEach((element) => element.addEventListener('click', closeCustomerForm));
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && customerFormModal && !customerFormModal.hidden) closeCustomerForm();
        });
    })();
</script>
@endsection
