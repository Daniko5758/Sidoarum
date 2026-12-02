{{-- Ringkasan stok barang DRS (hanya tampilan; data dari DrsController::index). --}}
<article class="panel-card drs-stok-panel">
    <div class="panel-heading">
        <div><h2>Stok DRS</h2><p class="panel-help">Segel siap jual dan kemasan kosong per barang.</p></div>
        <span class="catalog-count">{{ $barangs->count() }} barang</span>
    </div>
    @if($barangs->isEmpty())
        <div class="empty-list compact"><span class="empty-icon">@include('partials.ph', ['name' => 'drop', 'weight' => 'duotone'])</span><strong>Belum ada barang DRS</strong><small>Tambahkan barang DRS dari menu Produk.</small></div>
    @else
        <div class="drs-stok-list">
            @foreach($barangs as $barang)
                @php($segel = (int) ($barang->drs?->stok_segel ?? 0))
                @php($kosong = (int) ($barang->drs?->stok_kosong ?? 0))
                @php($total = max(1, $segel + $kosong))
                <div class="drs-stok-item">
                    <div class="drs-stok-head"><strong>{{ $barang->nama_barang }}</strong><small>{{ $barang->kategori_barang }}</small></div>
                    <div class="drs-stok-bar" role="img" aria-label="Segel {{ $segel }}, kosong {{ $kosong }}"><u class="is-segel" style="width: {{ round($segel / $total * 100) }}%"></u><u class="is-kosong" style="width: {{ round($kosong / $total * 100) }}%"></u></div>
                    <div class="drs-stok-legend"><span><i class="dot-segel"></i>Segel <b>{{ $segel }}</b><em>{{ round($segel / $total * 100) }}%</em></span><span><i class="dot-kosong"></i>Kosong <b>{{ $kosong }}</b><em>{{ round($kosong / $total * 100) }}%</em></span></div>
                </div>
            @endforeach
        </div>
    @endif
</article>
