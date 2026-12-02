@extends('layouts.app')

@section('content')
@php($editing = filled($pengguna))
<div class="page-heading"><div><h1>Pengguna</h1></div>@if(!$editing)<button class="primary-button" type="button" data-user-form-open>Tambah pengguna</button>@endif</div>
<section class="dashboard-grid master-grid pengguna-page-grid">
    <section class="panel-card data-panel pengguna-data-panel"><div class="panel-heading"><h2>Daftar pengguna ({{ $penggunas->count() }})</h2></div><div class="table-wrap"><table class="table-even"><thead><tr><th>Nama</th><th>Role</th><th class="actions">Aksi</th></tr></thead><tbody>
        @forelse($penggunas as $p)
            <tr><td><div class="cell-person"><span class="row-avatar" aria-hidden="true">{{ mb_substr($p->nama, 0, 1) }}</span><span><strong>{{ $p->nama }}</strong><small>{{ $p->username }}</small></span></div></td><td><span class="badge {{ $p->role === 'PEMILIK' ? 'info' : 'umum' }}">{{ $p->role }}</span></td><td><div class="table-actions"><button class="icon-action" type="button" title="Lihat detail" aria-label="Lihat detail {{ $p->nama }}" data-user-detail-open="user-detail-{{ $p->id_pengguna }}">@include('partials.icon', ['name' => 'eye'])</button><a class="icon-action" href="{{ route('pengguna.edit', $p) }}" title="Edit pengguna" aria-label="Edit {{ $p->nama }}">@include('partials.icon', ['name' => 'edit'])</a><form method="POST" action="{{ route('pengguna.destroy', $p) }}" data-confirm-delete data-confirm-title="Hapus pengguna?" data-confirm-message="Pengguna &quot;{{ $p->nama }}&quot; akan dihapus dari sistem.">@csrf @method('DELETE')<button class="icon-action is-danger" type="submit" title="Hapus pengguna" aria-label="Hapus {{ $p->nama }}">@include('partials.icon', ['name' => 'trash'])</button></form></div></td></tr>
        @empty<tr><td colspan="3" class="table-empty">Belum ada pengguna.</td></tr>@endforelse
    </tbody></table></div></section>
</section>

<div class="pos-modal pengguna-form-modal" data-user-form-modal @if(!$editing && !$errors->any()) hidden @endif aria-hidden="{{ $editing || $errors->any() ? 'false' : 'true' }}">
    <div class="pos-modal-backdrop" data-user-form-close></div>
    <section class="pos-modal-dialog pengguna-form-dialog" role="dialog" aria-modal="true" aria-labelledby="user-form-title">
        <button class="pos-modal-close" type="button" aria-label="Tutup form pengguna" title="Tutup" data-user-form-close><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
        <h2 id="user-form-title">{{ $editing ? 'Edit pengguna' : 'Tambah pengguna' }}</h2>
        <form method="POST" action="{{ $editing ? route('pengguna.update', $pengguna) : route('pengguna.store') }}" class="form-panel pengguna-form">
            @csrf
            @if($editing) @method('PUT') @endif
            <label for="nama">Nama<input id="nama" name="nama" value="{{ old('nama', $pengguna?->nama) }}" required></label>
            <label for="username">Username<input id="username" name="username" value="{{ old('username', $pengguna?->username) }}" required></label>
            <label for="password">Password <span class="field-hint">{{ $editing ? 'kosongkan jika tidak diubah' : 'minimal 6 karakter' }}</span><input id="password" type="password" name="password" {{ $editing ? '' : 'required' }} minlength="6"></label>
            <label for="role">Role<select id="role" name="role" required><option value="PEMILIK" @selected(old('role', $pengguna?->role) === 'PEMILIK')>PEMILIK</option><option value="KASIR" @selected(old('role', $pengguna?->role) === 'KASIR')>KASIR</option></select></label>
            <div class="form-actions"><button class="primary-button with-arrow" type="submit">{{ $editing ? 'Simpan perubahan' : 'Simpan pengguna' }}</button>@if($editing)<a class="secondary-button" href="{{ route('pengguna.index') }}">Batal</a>@else<button class="secondary-button" type="button" data-user-form-close>Batal</button>@endif</div>
        </form>
    </section>
</div>

@foreach($penggunas as $p)
    <div class="pos-modal pengguna-detail-modal" id="user-detail-{{ $p->id_pengguna }}" data-user-detail-modal hidden aria-hidden="true">
        <div class="pos-modal-backdrop" data-user-detail-close></div>
        <section class="pos-modal-dialog pengguna-detail-dialog" role="dialog" aria-modal="true" aria-labelledby="user-detail-title-{{ $p->id_pengguna }}">
            <button class="pos-modal-close" type="button" aria-label="Tutup detail pengguna" title="Tutup" data-user-detail-close><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
            <h2 id="user-detail-title-{{ $p->id_pengguna }}">{{ $p->nama }}</h2>
            <div class="pengguna-detail-grid">
                <div><span>Username</span><strong>{{ $p->username }}</strong></div>
                <div><span>Role</span><strong>{{ $p->role }}</strong></div>
            </div>
            <div class="pos-modal-actions pengguna-detail-actions"><button class="secondary-button" type="button" data-user-detail-close>Tutup</button></div>
        </section>
    </div>
@endforeach

<script>
    (() => {
        let activeUserModal = null;
        const closeUserModal = (modal) => {
            modal.hidden = true;
            modal.setAttribute('aria-hidden', 'true');
            if (activeUserModal === modal) activeUserModal = null;
        };
        document.querySelectorAll('[data-user-detail-open]').forEach((button) => {
            button.addEventListener('click', () => {
                const modal = document.getElementById(button.dataset.userDetailOpen);
                if (!modal) return;
                modal.hidden = false;
                modal.setAttribute('aria-hidden', 'false');
                activeUserModal = modal;
                modal.querySelector('[data-user-detail-close]:not(.pos-modal-backdrop)')?.focus();
            });
        });
        document.querySelectorAll('[data-user-detail-modal]').forEach((modal) => {
            modal.addEventListener('click', (event) => {
                if (event.target.closest('[data-user-detail-close]')) closeUserModal(modal);
            });
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && activeUserModal) closeUserModal(activeUserModal);
        });

        const userFormModal = document.querySelector('[data-user-form-modal]');
        const closeUserForm = () => {
            if (!userFormModal) return;
            userFormModal.hidden = true;
            userFormModal.setAttribute('aria-hidden', 'true');
        };
        const openUserForm = () => {
            if (!userFormModal) return;
            userFormModal.hidden = false;
            userFormModal.setAttribute('aria-hidden', 'false');
            userFormModal.querySelector('input:not([type="hidden"])')?.focus();
        };
        document.querySelector('[data-user-form-open]')?.addEventListener('click', openUserForm);
        userFormModal?.querySelectorAll('[data-user-form-close]').forEach((element) => element.addEventListener('click', closeUserForm));
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && userFormModal && !userFormModal.hidden) closeUserForm();
        });
    })();
</script>
@endsection
