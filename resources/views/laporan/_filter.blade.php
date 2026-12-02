{{-- Filter periode laporan penjualan dan analisis barang: tombol cepat (dari hari ini) + tanggal bebas yang dimuat otomatis saat diubah. Butuh: $rute, $mulai, $sampai, $preset. --}}
<form class="panel-card report-filter" method="GET" action="{{ route($rute) }}" data-report-filter>
    <div class="period-presets" role="group" aria-label="Periode cepat">
        @foreach($preset as $item)
            <a class="{{ $item['aktif'] ? 'primary-button' : 'secondary-button' }} period-preset" href="{{ route($rute, ['mulai' => $item['mulai'], 'sampai' => $item['sampai']]) }}" @if($item['aktif']) aria-current="true" @endif>{{ $item['label'] }}</a>
        @endforeach
    </div>
    <label for="mulai">Mulai<input id="mulai" type="date" name="mulai" value="{{ $mulai }}"></label>
    <label for="sampai">Sampai<input id="sampai" type="date" name="sampai" value="{{ $sampai }}"></label>
    <noscript><button class="primary-button" type="submit">Tampilkan laporan</button></noscript>
</form>
<script>
(() => {
    const form = document.querySelector('[data-report-filter]');
    const mulai = form?.querySelector('#mulai');
    const sampai = form?.querySelector('#sampai');
    if (!form || !mulai || !sampai) return;
    // Muat ulang otomatis bila kedua tanggal terisi. Tanggal yang saling terbalik disamakan dulu supaya tidak memunculkan galat.
    const muat = (diubah) => {
        if (!mulai.value || !sampai.value) return;
        if (mulai.value > sampai.value) (diubah === mulai ? sampai : mulai).value = diubah.value;
        form.submit();
    };
    mulai.addEventListener('change', () => muat(mulai));
    sampai.addEventListener('change', () => muat(sampai));
})();
</script>
