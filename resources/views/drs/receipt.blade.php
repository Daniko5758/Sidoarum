<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Struk {{ $transaksi->id_transaksi }} | Sidoarum Mart</title>
    @include('partials.favicon')
    <style>
        @page { size: 58mm auto; margin: 0; }
        :root { font-family: Arial, sans-serif; color: #242424; }
        * { box-sizing: border-box; }
        body { min-height: 100vh; margin: 0; display: flex; align-items: center; justify-content: center; background: #f4f5f7; }
        .receipt-page { width: 58mm; max-width: 58mm; margin: 0; padding: 3mm; background: #fff; }
        .receipt-header { padding-bottom: 3mm; border-bottom: 1px dashed #a9afb8; text-align: center; }
        .receipt-header h1 { margin: 0; font-size: 16px; }
        .receipt-header p, .receipt-meta, .receipt-footer, .receipt-customer { margin: 2px 0 0; color: #6b7280; font-size: 9px; }
        .receipt-meta { display: flex; justify-content: space-between; gap: 4px; margin: 3mm 0; }
        .receipt-customer { margin: -1.5mm 0 3mm; }
        table { width: 100%; table-layout: fixed; border-collapse: collapse; font-size: 9px; }
        th, td { padding: 1.8mm 0; text-align: left; vertical-align: top; overflow-wrap: anywhere; }
        th:first-child, td:first-child { width: 58%; padding-right: 2mm; }
        th:nth-child(2), td:nth-child(2) { width: 12%; text-align: center; }
        th:last-child, td:last-child { width: 30%; text-align: right; }
        thead { border-bottom: 1px solid #cecac8; }
        .receipt-total { display: flex; justify-content: space-between; gap: 4px; margin-top: 2mm; padding-top: 3mm; border-top: 1px dashed #a9afb8; font-size: 11px; font-weight: 700; }
        .receipt-footer { margin-top: 5mm; text-align: center; }
        .receipt-actions { display: flex; justify-content: center; gap: 4px; margin-top: 5mm; }
        button { min-height: 32px; padding: 0 10px; border: 1px solid #242424; border-radius: 999px; background: #242424; color: #fff; cursor: pointer; font-size: 10px; }
        button.secondary { border-color: #cecac8; background: #fff; color: #242424; }
        @media print { body { width: 58mm; min-height: 100vh; background: #fff; } .receipt-page { width: 58mm; max-width: 58mm; margin: 0 auto; padding: 3mm; } .receipt-actions { display: none; } }
    </style>
</head>
<body>
    @php($isRefund = $transaksi->jenis_transaksi === 'REFUND')
    <main class="receipt-page">
        <header class="receipt-header"><h1>Sidoarum Mart</h1><p>{{ $isRefund ? 'Struk Refund Deposit' : ($transaksi->detail->contains('jenis_detail', 'TUKAR_DRS') ? 'Struk Tukar Kemasan' : 'Struk Deposit DRS') }}</p></header>
        <div class="receipt-meta"><span>{{ $transaksi->id_transaksi }}</span><span>{{ $transaksi->tanggal_transaksi?->format('d/m/Y H:i') }}</span></div>
        <p class="receipt-customer">Kasir: {{ $transaksi->pengguna?->nama ?? '-' }}@if($transaksi->pelanggan) · Pelanggan: {{ $transaksi->pelanggan->nama_pelanggan }}@endif</p>
        <table>
            <thead><tr><th>Barang</th><th>Qty</th><th>{{ $isRefund ? 'Refund' : 'Total' }}</th></tr></thead>
            <tbody>
                @foreach($transaksi->detail as $detail)
                    <tr>
                        <td>{{ $detail->barang?->nama_barang ?? $detail->id_barang }}<br><small>
                            @if($isRefund)
                                Nilai deposit historis
                            @else
                                Rp {{ number_format((float) $detail->harga_satuan, 0, ',', '.') }} / item
                                @if($detail->jenis_detail === 'DEPOSIT_DRS')
                                    <br>+ deposit Rp {{ number_format((float) $detail->nilai_deposit_satuan, 0, ',', '.') }} / item
                                @endif
                            @endif
                        </small></td>
                        <td>{{ $detail->kuantitas }}</td>
                        <td>Rp {{ number_format((float) $detail->subtotal, 0, ',', '.') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <div class="receipt-total"><span>{{ $isRefund ? 'Total refund' : 'Total bayar' }}</span><span>Rp {{ number_format((float) $transaksi->total_bayar, 0, ',', '.') }}</span></div>
        <p class="receipt-footer">Terima kasih telah bertransaksi.</p>
        <div class="receipt-actions"><button type="button" onclick="window.print()">Cetak struk</button><button class="secondary" type="button" onclick="window.close()">Tutup</button></div>
    </main>
</body>
</html>
