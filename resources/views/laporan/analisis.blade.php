@extends('layouts.app')

@php
    $label = ['FAST' => 'Fast moving', 'MEDIUM' => 'Medium', 'SLOW' => 'Slow moving', 'TIDAK_TERJUAL' => 'Tidak terjual'];
    $warna = ['FAST' => 'success', 'MEDIUM' => 'info', 'SLOW' => 'warning', 'TIDAK_TERJUAL' => 'danger'];
@endphp

@section('content')
<div class="page-heading"><div><h1>Analisis Barang</h1></div><div class="page-heading-actions"><a class="dark-button" href="{{ route('laporan.penjualan', ['mulai' => $mulai, 'sampai' => $sampai]) }}">Kembali ke laporan</a></div></div>
@include('laporan._filter', ['rute' => 'laporan.analisis'])
<section class="report-summary">
    <article class="kpi-card"><span class="report-label">Fast moving</span><strong>{{ $jumlahFast }}</strong></article>
    <article class="kpi-card"><span class="report-label">Slow moving</span><strong>{{ $jumlahSlow }}</strong></article>
    <article class="kpi-card"><span class="report-label">Tidak terjual</span><strong>{{ $jumlahTidakTerjual }}</strong></article>
</section>
<section class="panel-card data-panel">
    <div class="panel-heading">
        <div><h2>Perputaran barang</h2><p class="panel-help">Barang umum, diurutkan dari yang paling banyak terjual. Sepertiga teratas = Fast, sepertiga terbawah = Slow, sisanya Medium. Barang DRS tidak dihitung.</p></div>
        <span class="tag-pill period-pill">{{ \Illuminate\Support\Carbon::parse($mulai)->translatedFormat('d M Y') }} – {{ \Illuminate\Support\Carbon::parse($sampai)->translatedFormat('d M Y') }}</span>
    </div>
    @unless($dataCukup)
        <p class="panel-help">Data belum cukup: pembagian Fast, Medium, dan Slow baru muncul bila minimal 3 barang terjual pada periode ini.</p>
    @endunless
    <div class="table-wrap">
        <table>
            <thead><tr><th class="num">#</th><th>Barang</th><th>Status</th><th class="num">Terjual</th><th class="num">Nilai penjualan</th><th class="num">Kontribusi</th><th class="num">Transaksi</th><th class="num">Stok</th></tr></thead>
            <tbody>
                @forelse($baris as $b)
                    <tr>
                        <td class="num">{{ $b['peringkat'] ?? '–' }}</td>
                        <td><strong>{{ $b['barang']->nama_barang }}</strong><small class="cell-sub">{{ $b['barang']->kategori_barang }}</small></td>
                        <td>@if($b['status'])<span class="badge {{ $warna[$b['status']] }}">{{ $label[$b['status']] }}</span>@else–@endif</td>
                        <td class="num">{{ $b['terjual'] }}</td>
                        <td class="num">Rp {{ number_format($b['nilai'], 0, ',', '.') }}</td>
                        <td class="num">{{ number_format($b['kontribusi'], 1, ',', '.') }}%</td>
                        <td class="num">{{ $b['frekuensi'] }}</td>
                        <td class="num">{{ $b['stok'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="table-empty">Belum ada barang umum.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
