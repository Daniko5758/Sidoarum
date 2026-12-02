@extends('layouts.app')

@section('content')
@php($jam = (int) now('Asia/Jakarta')->format('G'))
@php($sapaan = $jam < 11 ? 'pagi' : ($jam < 15 ? 'siang' : ($jam < 18 ? 'sore' : 'malam')))
<div class="page-heading dashboard-page-heading">
    <div>
        <h1>Selamat {{ $sapaan }}, <em>{{ \Illuminate\Support\Str::of(auth()->user()->nama)->explode(' ')->first() }}.</em></h1>
        </div>
    <div class="page-heading-actions">
        <a class="secondary-button" href="{{ route('restock.create') }}">Tambah stok</a>
        <a class="primary-button with-arrow" href="{{ route('transaksi.create') }}">Transaksi baru</a>
    </div>
</div>

<section class="kpi-grid dashboard-kpi-grid">
    <article class="kpi-card" data-tone="sky">
        <div class="kpi-top"><span>Total penjualan</span><span class="kpi-icon">@include('partials.ph', ['name' => 'trend-up', 'weight' => 'duotone'])</span></div>
        <strong class="kpi-value">Rp {{ number_format($totalPenjualan, 0, ',', '.') }}</strong>
        <small class="kpi-note">Penjualan hari ini</small>
    </article>
    <article class="kpi-card" data-tone="mint">
        <div class="kpi-top"><span>Jumlah transaksi</span><span class="kpi-icon">@include('partials.ph', ['name' => 'receipt', 'weight' => 'duotone'])</span></div>
        <strong class="kpi-value">{{ $jumlahTransaksi }}</strong>
        <small class="kpi-note">Transaksi penjualan hari ini</small>
    </article>
    <article class="kpi-card" data-tone="coral">
        <div class="kpi-top"><span>Stok perlu perhatian</span><span class="kpi-icon">@include('partials.ph', ['name' => 'warning-circle', 'weight' => 'duotone'])</span></div>
        <strong class="kpi-value">{{ $stokMinimum->count() }} Produk</strong>
        <small class="kpi-note">Stok di bawah batas minimum</small>
    </article>
</section>

<section class="dashboard-grid dashboard-main-grid">
    <article class="panel-card sales-panel">
        <div class="panel-heading"><div><h2>Penjualan hari ini</h2></div></div>
        <div class="daily-chart">
            <div class="daily-chart-grid"></div>
            <div class="daily-chart-bars">
                @php($maxGrafik = max(1, (float) $grafikPenjualan->max('total')))
                <span class="daily-chart-zero">Rp 0</span>
                @foreach($grafikPenjualan as $bar)
                    <div class="daily-bar-column"><div class="daily-bar" style="height: {{ max(2, ($bar['total'] / $maxGrafik) * 100) }}%" title="{{ $bar['label'] }}: Rp {{ number_format($bar['total'], 0, ',', '.') }}"></div><small>{{ $bar['label'] }}</small></div>
                @endforeach
            </div>
            @if($jumlahTransaksi === 0)
                <div class="daily-chart-empty"><strong>Belum ada transaksi hari ini</strong><small>Grafik akan terisi setelah transaksi berhasil disimpan.</small></div>
            @endif
        </div>
    </article>
    <article class="panel-card">
        <div class="panel-heading"><div><h2>Stok minimum</h2></div><a class="text-link" href="{{ route('restock.create') }}">Tambah stok ›</a></div>
        @if($stokMinimum->isEmpty())
            <div class="empty-list"><span class="empty-icon">@include('partials.ph', ['name' => 'check', 'weight' => 'bold'])</span><strong>Semua stok aman</strong><small>Belum ada produk di bawah batas minimum.</small></div>
        @else
            <div class="stock-alert-list">
                @foreach($stokMinimum as $barang)
                    @php($stokNow = (int) ($barang->jenis === 'UMUM' ? $barang->umum?->stok : $barang->drs?->stok_segel))
                    @php($persen = $barang->batas_minimum > 0 ? min(100, (int) round($stokNow / $barang->batas_minimum * 100)) : 0)
                    <div class="stock-alert-item"><span><strong>{{ $barang->nama_barang }}</strong><small>{{ $barang->jenis }} · batas {{ $barang->batas_minimum }}</small><i class="stock-meter" aria-hidden="true"><u style="width: {{ max(4, $persen) }}%"></u></i></span><b>{{ $stokNow }}</b></div>
                @endforeach
            </div>
        @endif
    </article>
</section>
@endsection
