@extends('layouts.app')

@section('content')
<div class="page-heading"><div><h1>Laporan Penjualan</h1></div><div class="page-heading-actions"><a class="dark-button" href="{{ route('laporan.analisis', ['mulai' => $mulai, 'sampai' => $sampai]) }}">Analisis barang</a></div></div>
@include('laporan._filter', ['rute' => 'laporan.penjualan'])
<section class="report-summary"><article class="kpi-card"><span class="report-label">Nilai penjualan</span><strong>Rp {{ number_format($total, 0, ',', '.') }}</strong></article><article class="kpi-card"><span class="report-label">Laba</span><strong>Rp {{ number_format($laba, 0, ',', '.') }}</strong></article><article class="kpi-card"><span class="report-label">Transaksi</span><strong>{{ $transaksiCount }}</strong></article><article class="kpi-card"><span class="report-label">Item terjual</span><strong>{{ $kuantitas }}</strong></article></section>
<section class="panel-card data-panel"><div class="panel-heading"><div><h2>Daftar transaksi penjualan</h2></div><span class="tag-pill period-pill">{{ \Illuminate\Support\Carbon::parse($mulai)->translatedFormat('d M Y') }} – {{ \Illuminate\Support\Carbon::parse($sampai)->translatedFormat('d M Y') }}</span></div><div class="table-wrap"><table class="table-even"><thead><tr><th>Tanggal</th><th>No. transaksi</th><th>Kasir</th><th class="num">Total bayar</th><th class="num">Laba</th><th class="actions">Aksi</th></tr></thead><tbody>@forelse($transactions as $transaction)<tr><td class="cell-date">{{ $transaction->tanggal_transaksi->copy()->setTimezone('Asia/Jakarta')->format('d/m/Y H:i') }}</td><td class="cell-code">{{ $transaction->id_transaksi }}</td><td>{{ $transaction->pengguna->nama }}</td><td class="num">Rp {{ number_format((float) $transaction->total_bayar, 0, ',', '.') }}</td><td class="num">Rp {{ number_format((float) $transaction->laba, 0, ',', '.') }}</td><td><div class="table-actions"><button class="icon-action report-detail-button" type="button" title="Lihat detail transaksi" aria-label="Lihat detail transaksi {{ $transaction->id_transaksi }}" data-report-detail="{{ $transaction->id_transaksi }}">@include('partials.icon', ['name' => 'eye'])</button></div></td></tr>@empty<tr><td colspan="6" class="table-empty">Belum ada penjualan pada periode ini.</td></tr>@endforelse</tbody></table></div></section>

@foreach($transactions as $transaction)
    <template data-report-detail-template="{{ $transaction->id_transaksi }}">
        <div class="report-detail-table table-wrap">
            <table>
                <thead><tr><th>Barang</th><th class="num">Qty</th><th class="num">Harga satuan</th><th class="num">Subtotal</th><th class="num">Laba</th></tr></thead>
                <tbody>
                    @foreach($transaction->detail as $detail)
                        <tr><td><strong>{{ $detail->barang->nama_barang }}</strong></td><td class="num">{{ $detail->kuantitas }}</td><td class="num">Rp {{ number_format((float) $detail->harga_satuan, 0, ',', '.') }}</td><td class="num">Rp {{ number_format((float) $detail->subtotal, 0, ',', '.') }}</td><td class="num">Rp {{ number_format((float) $detail->laba, 0, ',', '.') }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="report-detail-summary"><span>Subtotal barang</span><strong>Rp {{ number_format((float) $transaction->detail->sum('subtotal'), 0, ',', '.') }}</strong></div>
        <div class="report-detail-summary"><span>Laba transaksi</span><strong>Rp {{ number_format((float) $transaction->laba, 0, ',', '.') }}</strong></div>
        <div class="report-detail-summary total"><span>Total bayar</span><strong>Rp {{ number_format((float) $transaction->total_bayar, 0, ',', '.') }}</strong></div>
    </template>
@endforeach

<div class="pos-modal" data-report-detail-modal hidden aria-hidden="true">
    <div class="pos-modal-backdrop" data-report-detail-close></div>
    <section class="pos-modal-dialog report-detail-dialog" role="dialog" aria-modal="true" aria-labelledby="report-detail-title">
        <button class="pos-modal-close" type="button" aria-label="Tutup detail transaksi" data-report-detail-close><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
        <h2 id="report-detail-title" data-report-detail-title></h2>
        <p class="pos-modal-note" data-report-detail-meta></p>
        <div data-report-detail-content></div>
    </section>
</div>

<script>
(() => {
    const modal = document.querySelector('[data-report-detail-modal]');
    const title = modal?.querySelector('[data-report-detail-title]');
    const meta = modal?.querySelector('[data-report-detail-meta]');
    const content = modal?.querySelector('[data-report-detail-content]');
    if (!modal || !title || !meta || !content) return;

    const closeModal = () => {
        modal.hidden = true;
        modal.setAttribute('aria-hidden', 'true');
    };

    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-report-detail]');
        if (button) {
            const transactionId = button.dataset.reportDetail;
            const template = document.querySelector(`[data-report-detail-template="${CSS.escape(transactionId)}"]`);
            if (!template) return;
            title.textContent = transactionId;
            meta.textContent = `Tanggal ${button.closest('tr').querySelector('td').textContent.trim()} · Kasir ${button.closest('tr').querySelectorAll('td')[2].textContent.trim()}`;
            content.innerHTML = template.innerHTML;
            modal.hidden = false;
            modal.setAttribute('aria-hidden', 'false');
            return;
        }
        if (event.target.closest('[data-report-detail-close]')) closeModal();
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !modal.hidden) closeModal();
    });
})();
</script>
@endsection
