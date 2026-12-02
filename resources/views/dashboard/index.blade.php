@extends('layouts.app')

@section('content')
    <div class="page-heading">
        <div><h1>Dashboard</h1></div>
        <a class="secondary-button" href="{{ route('barang.create') }}"><span>+</span> Tambah produk</a>
    </div>

    <section class="kpi-grid">
        <article class="kpi-card"><div class="kpi-top"><span>Total penjualan</span><span class="kpi-icon blue">↗</span></div><strong>Rp 0</strong><small>Belum ada transaksi hari ini</small></article>
        <article class="kpi-card"><div class="kpi-top"><span>Jumlah transaksi</span><span class="kpi-icon green">▤</span></div><strong>0</strong><small>Transaksi tercatat hari ini</small></article>
        <article class="kpi-card"><div class="kpi-top"><span>Produk terjual</span><span class="kpi-icon blue">▦</span></div><strong>0</strong><small>Item keluar hari ini</small></article>
        <article class="kpi-card"><div class="kpi-top"><span>Stok hampir habis</span><span class="kpi-icon orange">!</span></div><strong>0</strong><small>Produk perlu diperiksa</small></article>
    </section>

    <section class="dashboard-grid">
        <article class="panel-card sales-panel">
            <div class="panel-heading"><div><h2>Penjualan</h2></div><button class="select-button">Minggu ini <span>⌄</span></button></div>
            <div class="empty-chart"><div class="chart-line"></div><div class="chart-message"><span class="chart-mark">↗</span><strong>Belum ada data penjualan</strong><small>Grafik akan muncul setelah transaksi pertama tercatat.</small></div><div class="chart-axis"><span>Sen</span><span>Sel</span><span>Rab</span><span>Kam</span><span>Jum</span><span>Sab</span><span>Min</span></div></div>
        </article>
        <article class="panel-card">
            <div class="panel-heading"><div><h2>Stok hampir habis</h2></div><a class="text-link" href="#">Lihat semua</a></div>
            <div class="empty-list"><span class="empty-icon">✓</span><strong>Semua stok aman</strong><small>Belum ada produk di bawah batas minimum.</small></div>
        </article>
    </section>

    <section class="dashboard-grid lower-grid">
        <article class="panel-card">
            <div class="panel-heading"><div><h2>Produk terlaris</h2></div><a class="text-link" href="#">Lihat produk</a></div>
            <div class="empty-list compact"><span class="empty-icon blue-soft">▦</span><strong>Belum ada produk</strong><small>Tambahkan master barang untuk mulai mengisi katalog.</small></div>
        </article>
        <article class="panel-card quick-panel">
            <div class="panel-heading"><div><h2>Mulai bekerja</h2></div></div>
            <div class="quick-actions"><a href="{{ route('barang.create') }}" class="quick-action"><span class="quick-icon blue-bg">+</span><span><strong>Tambah produk</strong><small>Isi master barang baru</small></span><b>→</b></a><a href="{{ route('transaksi.create') }}" class="quick-action"><span class="quick-icon green-bg">▤</span><span><strong>Buka transaksi</strong><small>Mulai penjualan baru</small></span><b>→</b></a><a href="{{ route('restock.create') }}" class="quick-action"><span class="quick-icon orange-bg">+</span><span><strong>Tambah stok</strong><small>Restock barang</small></span><b>→</b></a></div>
        </article>
    </section>
@endsection
