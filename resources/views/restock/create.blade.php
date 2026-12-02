@extends('layouts.app')

@section('content')
<div class="page-heading"><div><h1>Tambah Stok</h1></div></div>
@php
$perluRestock = $barangs->map(function ($barang) {
    $stok = (int) ($barang->jenis === 'DRS' ? ($barang->drs?->stok_segel ?? 0) : ($barang->umum?->stok ?? 0));
    $batas = (int) $barang->batas_minimum;

    return ['id' => $barang->id_barang, 'nama' => $barang->nama_barang, 'jenis' => $barang->jenis, 'stok' => $stok, 'batas' => $batas, 'persen' => $batas > 0 ? min(100, (int) round($stok / $batas * 100)) : 0];
})->filter(fn ($item) => $item['stok'] <= $item['batas'])->sortBy('persen')->take(6)->values();
@endphp
<div class="restock-layout">
<form method="POST" action="{{ route('restock.store') }}" class="panel-card form-panel restock-form" data-restock-form>@csrf
    <h2>Form restock</h2><p class="panel-help">Pilih barang, isi jumlah yang masuk, lalu simpan. Stok bertambah setelah disimpan.</p>
    <label for="id_barang">Barang<select id="id_barang" name="id_barang" required><option value="">Pilih barang</option>@foreach(['UMUM' => 'Barang umum', 'DRS' => 'Barang DRS'] as $jenis => $judulGrup)<optgroup label="{{ $judulGrup }}">@foreach($barangs->where('jenis', $jenis) as $barang)@php($segelDrs = (int) ($barang->drs?->stok_segel ?? 0))@php($kosongDrs = (int) ($barang->drs?->stok_kosong ?? 0))@php($kemasanDrs = $segelDrs + $kosongDrs)<option value="{{ $barang->id_barang }}" data-jenis="{{ $barang->jenis }}" data-badge="{{ $barang->jenis }}" data-stok="{{ $barang->umum?->stok ?? 0 }}" data-segel="{{ $segelDrs }}" data-kosong="{{ $kosongDrs }}" data-kemasan="{{ $kemasanDrs }}" data-meta="{{ $barang->kategori_barang }} · {{ $barang->jenis === 'DRS' ? 'Segel '.$segelDrs.' · Kosong '.$kosongDrs.' · Kemasan '.$kemasanDrs : 'Stok '.($barang->umum?->stok ?? 0) }}" @selected(old('id_barang') === $barang->id_barang)>{{ $barang->nama_barang }}</option>@endforeach</optgroup>@endforeach</select></label>
    <label for="jumlah">Jumlah masuk<input id="jumlah" type="number" name="jumlah" value="{{ old('jumlah', 1) }}" min="1" required></label>
    <div class="restock-chips" role="group" aria-label="Tambah jumlah cepat"><span>Tambah cepat</span><button class="tag-pill" type="button" data-restock-add="5">+5</button><button class="tag-pill" type="button" data-restock-add="10">+10</button><button class="tag-pill" type="button" data-restock-add="20">+20</button><button class="tag-pill" type="button" data-restock-add="50">+50</button></div>
    <label id="kondisi-drs-field" for="kondisi_drs" hidden>Jenis restock DRS<select id="kondisi_drs" name="kondisi_drs"><option value="">Pilih jenis restock</option><option value="isi_ulang" data-meta="Tukar kemasan kosong ke supplier (Segel +, Kosong −, Kemasan tetap)" @selected(old('kondisi_drs') === 'isi_ulang')>Restock isi ulang</option><option value="kemasan" data-meta="Beli isi dan kemasan baru dari supplier (Segel +, Kemasan +, Kosong tetap)" @selected(old('kondisi_drs') === 'kemasan')>Restock kemasan</option></select></label>
    <div class="form-actions"><button class="primary-button with-arrow" type="submit">Simpan restock</button></div>
</form>
    <aside class="restock-aside">
        <article class="panel-card restock-preview is-empty" data-restock-preview>
            <div class="restock-preview-head">
                <span class="restock-preview-icon">@include('partials.ph', ['name' => 'package', 'weight' => 'duotone'])</span>
                <div><small>Pratinjau stok</small><strong data-prev-nama>Pilih barang untuk melihat stok</strong></div>
            </div>
            <div class="restock-flow">
                <div><small>Sekarang</small><b data-prev-now>–</b></div>
                <span class="restock-flow-arrow" aria-hidden="true">@include('partials.ph', ['name' => 'arrow-right', 'weight' => 'bold'])</span>
                <div class="is-after"><small>Sesudah</small><b data-prev-after>–</b></div>
            </div>
            <div class="restock-meter" aria-hidden="true"><u class="is-now" data-prev-bar-now></u><u class="is-add" data-prev-bar-add></u></div>
            <p class="restock-hint" data-prev-hint>Stok bertambah setelah restock disimpan.</p>
        </article>
        <article class="panel-card restock-low">
            <div class="panel-heading">
                <div><h2>Perlu restock</h2><p class="panel-help">Stok di bawah atau sama dengan batas minimum.</p></div>
                <span class="catalog-count">{{ $perluRestock->count() }} barang</span>
            </div>
            @if($perluRestock->isEmpty())
                <div class="empty-list compact"><span class="empty-icon">@include('partials.ph', ['name' => 'check', 'weight' => 'bold'])</span><strong>Semua stok aman</strong><small>Belum ada barang di bawah batas minimum.</small></div>
            @else
                <div class="restock-low-list">
                    @foreach($perluRestock as $item)
                        <div class="restock-low-item">
                            <span><strong>{{ $item['nama'] }}</strong><small>{{ $item['jenis'] }} &middot; stok {{ $item['stok'] }} / batas {{ $item['batas'] }}</small><i class="stock-meter" aria-hidden="true"><u style="width: {{ max(4, $item['persen']) }}%"></u></i></span>
                            <button class="text-button compact-button" type="button" data-restock-pick="{{ $item['id'] }}">Pilih</button>
                        </div>
                    @endforeach
                </div>
            @endif
        </article>
    </aside>
</div>
<script>
    const restockForm = document.querySelector('[data-restock-form]');
    const restockSubmit = restockForm?.querySelector('button[type="submit"]');
    const barangSelect = document.querySelector('#id_barang');
    const jumlahInput = document.querySelector('#jumlah');
    const kondisiField = document.querySelector('#kondisi-drs-field');
    const kondisiSelect = document.querySelector('#kondisi_drs');
    const syncBatasJumlah = () => {
        const option = barangSelect.selectedOptions[0];
        const isIsiUlang = option?.dataset.jenis === 'DRS' && kondisiSelect.value === 'isi_ulang';
        if (isIsiUlang) {
            const kosong = Number(option.dataset.kosong) || 0;
            if (kosong < 1) {
                jumlahInput.min = '0';
                jumlahInput.max = '0';
                jumlahInput.value = '0';
                jumlahInput.readOnly = true;
                if (restockSubmit) restockSubmit.disabled = true;
            } else {
                jumlahInput.readOnly = false;
                jumlahInput.min = '1';
                jumlahInput.max = String(kosong);
                if (Number(jumlahInput.value) < 1) jumlahInput.value = '1';
                if (Number(jumlahInput.value) > kosong) jumlahInput.value = String(kosong);
                if (restockSubmit) restockSubmit.disabled = false;
            }
        } else {
            jumlahInput.readOnly = false;
            jumlahInput.min = '1';
            jumlahInput.removeAttribute('max');
            if (Number(jumlahInput.value) < 1) jumlahInput.value = '1';
            if (restockSubmit) restockSubmit.disabled = false;
        }
        document.querySelectorAll('[data-restock-add]').forEach((button) => {
            button.disabled = Boolean(isIsiUlang && (Number(option?.dataset.kosong) || 0) < 1);
        });
    };
    const syncKondisiDrs = () => {
        const isDrs = barangSelect.selectedOptions[0]?.dataset.jenis === 'DRS';
        kondisiField.hidden = !isDrs;
        kondisiSelect.disabled = !isDrs;
        kondisiSelect.required = isDrs;
        syncBatasJumlah();
    };
    barangSelect.addEventListener('change', syncKondisiDrs);
    kondisiSelect.addEventListener('change', syncBatasJumlah);
    syncKondisiDrs();

    // Nilai hanya untuk tampilan; stok sebenarnya dihitung ulang server saat disimpan.
    const restockDetails = () => {
        const option = barangSelect.selectedOptions[0];
        const jumlah = Number(jumlahInput.value) || 0;
        const rows = [['Barang', option.textContent.trim()], ['Jumlah masuk', `${jumlah} unit`]];
        if (option.dataset.jenis === 'DRS') {
            const isIsiUlang = kondisiSelect.value === 'isi_ulang';
            const segel = Number(option.dataset.segel) || 0;
            const kosong = Number(option.dataset.kosong) || 0;
            const kemasan = Number(option.dataset.kemasan) || (segel + kosong);
            rows.push(
                ['Jenis restock', isIsiUlang ? 'Restock isi ulang' : 'Restock kemasan'],
                ['Stok segel', `${segel} → ${segel + jumlah} unit`],
                ['Stok kosong', `${kosong} → ${isIsiUlang ? kosong - jumlah : kosong} unit`],
                ['Stok kemasan', `${kemasan} → ${isIsiUlang ? kemasan : kemasan + jumlah} unit`],
            );
        } else {
            const sekarang = Number(option.dataset.stok) || 0;
            rows.push(['Stok sekarang', `${sekarang} unit`], ['Stok sesudah', `${sekarang + jumlah} unit`]);
        }
        return rows;
    };

    restockForm.addEventListener('submit', (event) => {
        if (restockForm.dataset.confirmed === 'true') return;
        event.preventDefault();
        const option = barangSelect.selectedOptions[0];
        const isIsiUlang = option?.dataset.jenis === 'DRS' && kondisiSelect.value === 'isi_ulang';
        const kosong = Number(option?.dataset.kosong) || 0;
        const jumlah = Number(jumlahInput.value) || 0;
        if (isIsiUlang && (kosong < 1 || jumlah > kosong || jumlah < 1)) {
            window.notify?.({
                type: 'error',
                title: 'Stok kemasan kosong tidak mencukupi',
                message: kosong < 1
                    ? 'Stok kemasan kosong saat ini 0. Tidak dapat melakukan Restock isi ulang; pilih Restock kemasan.'
                    : `Stok kemasan kosong tidak mencukupi untuk isi ulang (tersedia: ${kosong}).`,
            });
            return;
        }
        if (!window.validateForm(restockForm)) return;
        window.openConfirmModal({
            tone: 'primary',
            icon: 'restock',
            title: 'Simpan restock?',
            message: 'Periksa kembali data di bawah. Stok bertambah setelah restock disimpan.',
            details: restockDetails(),
            confirmLabel: 'Simpan restock',
            keepOpen: true,
        }).then((confirmed) => {
            if (!confirmed) return;
            restockForm.dataset.confirmed = 'true';
            HTMLFormElement.prototype.submit.call(restockForm);
        });
    });

    // Pratinjau stok dan tombol cepat. Hanya tampilan; stok sebenarnya dihitung ulang server saat disimpan.
    const prev = {
        nama: document.querySelector('[data-prev-nama]'), now: document.querySelector('[data-prev-now]'), after: document.querySelector('[data-prev-after]'),
        barNow: document.querySelector('[data-prev-bar-now]'), barAdd: document.querySelector('[data-prev-bar-add]'), hint: document.querySelector('[data-prev-hint]'),
    };
    const syncPreview = () => {
        const option = barangSelect.selectedOptions[0];
        if (!option || !option.value) {
            prev.nama.textContent = 'Pilih barang untuk melihat stok';
            prev.now.textContent = prev.after.textContent = '–'; document.querySelector('[data-restock-preview]').classList.add('is-empty');
            prev.barNow.style.width = prev.barAdd.style.width = '0%';
            prev.hint.textContent = 'Stok bertambah setelah restock disimpan.';
            return;
        }
        const jumlah = Math.max(0, Number(jumlahInput.value) || 0);
        document.querySelector('[data-restock-preview]').classList.remove('is-empty');
        const isDrs = option.dataset.jenis === 'DRS';
        const sekarang = Number(option.dataset[isDrs ? 'segel' : 'stok']) || 0;
        const sesudah = sekarang + jumlah;
        prev.nama.textContent = option.textContent.trim();
        prev.now.textContent = sekarang.toLocaleString('id-ID');
        prev.after.textContent = sesudah.toLocaleString('id-ID');
        const total = Math.max(1, sesudah);
        prev.barNow.style.width = `${(sekarang / total) * 100}%`;
        prev.barAdd.style.width = `${(jumlah / total) * 100}%`;
        if (isDrs) {
            const kosong = Number(option.dataset.kosong) || 0;
            const kemasan = Number(option.dataset.kemasan) || (sekarang + kosong);
            if (kondisiSelect.value === 'isi_ulang') {
                prev.hint.textContent = kosong < 1
                    ? 'Stok kemasan kosong saat ini 0. Pilih Restock kemasan atau tunggu pengembalian kemasan kosong.'
                    : `Segel ${sekarang} → ${sesudah} · Kosong ${kosong} → ${Math.max(0, kosong - jumlah)} · Kemasan tetap ${kemasan}.`;
            } else {
                prev.hint.textContent = `Segel ${sekarang} → ${sesudah} · Kosong tetap ${kosong} · Kemasan ${kemasan} → ${kemasan + jumlah}.`;
            }
        } else {
            prev.hint.textContent = `Menambah ${jumlah} unit ke stok barang.`;
        }
    };
    ['change', 'input'].forEach((name) => { barangSelect.addEventListener(name, syncPreview); jumlahInput.addEventListener(name, syncPreview); });
    kondisiSelect.addEventListener('change', syncPreview);
    syncPreview();

    const fire = (element) => { element.dispatchEvent(new Event('input', { bubbles: true })); element.dispatchEvent(new Event('change', { bubbles: true })); };
    document.querySelectorAll('[data-restock-add]').forEach((button) => button.addEventListener('click', () => {
        if (button.disabled || jumlahInput.readOnly) return;
        const next = (Number(jumlahInput.value) || 0) + Number(button.dataset.restockAdd);
        const max = jumlahInput.max !== '' ? Number(jumlahInput.max) : Infinity;
        jumlahInput.value = String(Number.isFinite(max) ? Math.min(max, next) : next);
        fire(jumlahInput);
    }));
    document.querySelectorAll('[data-restock-pick]').forEach((button) => button.addEventListener('click', () => {
        barangSelect.value = button.dataset.restockPick;
        fire(barangSelect);
        document.querySelector('.main-content')?.scrollTo?.({ top: 0 });
        jumlahInput.focus();
    }));
</script>
@endsection
