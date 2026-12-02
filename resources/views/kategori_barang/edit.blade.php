@extends('layouts.app')

@section('content')
<div class="page-heading">
    <div><h1>Edit Kategori</h1></div>
    <a class="secondary-button" href="{{ route('barang.kategori.index') }}">Kembali</a>
</div>

<form method="POST" action="{{ route('barang.kategori.update', $kategori) }}" class="panel-card form-panel category-edit-form">
    @csrf
    @method('PUT')
    <p class="panel-help">Perubahan nama akan diterapkan ke barang yang menggunakan kategori ini.</p>
    <label for="nama_kategori">Nama kategori<input id="nama_kategori" name="nama_kategori" value="{{ old('nama_kategori', $kategori->nama_kategori) }}" required></label>
    <div class="form-actions"><button class="primary-button with-arrow" type="submit">Simpan perubahan</button></div>
</form>
@endsection
