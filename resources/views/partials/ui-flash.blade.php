{{-- Pesan dari server untuk modal notifikasi (resources/js/ui.js, Docs/DESIGN.md 22). Tidak ada banner di halaman. --}}
@php($uiFlash = array_filter([
    'status' => session('status'),
    'error' => session('error'),
    'deleted' => session('deleted_status') && !request()->routeIs('transaksi.*') ? session('deleted_status') : null,
    'errors' => isset($errors) && $errors->any() ? $errors->getBag('default')->getMessages() : null,
]))
@if($uiFlash)
    <script type="application/json" id="ui-flash">@json($uiFlash)</script>
@endif
