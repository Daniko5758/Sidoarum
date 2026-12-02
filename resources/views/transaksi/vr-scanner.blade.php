<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Kamera Pindai Visual | Sidoarum Mart</title>
    @include('partials.theme-init')
    @include('partials.favicon')
    @vite(['resources/css/app.css', 'resources/js/app.js', 'resources/js/vr-hp.js'])
</head>
<body class="phone-scanner-page">
    <main class="phone-scanner-card" data-vr-hp
          data-kirim-path="{{ $kirimPath }}"
          data-ukuran="{{ $frameUkuran }}"
          data-rasio="{{ $cropRatio }}"
          data-fps="{{ $kirimFps }}"
          data-kualitas="{{ $jpegKualitas }}">
        <p class="eyebrow">Scanner POS</p>
        <h1>Kamera Pindai Visual dari HP</h1>
        <p class="pos-modal-note vr-pesan" data-vr-status role="status" aria-live="polite">Ketuk Mulai kirim untuk menyalakan kamera belakang.</p>
        <div class="vr-kamera-frame" data-vr-frame>
            <video data-vr-video autoplay muted playsinline></video>
            <span class="vr-kotak" data-vr-kotak aria-hidden="true"></span>
        </div>
        <p class="phone-scanner-result" data-vr-statistik>Pastikan HP memakai jaringan yang sama dengan laptop.</p>
        <button class="primary-button" type="button" data-vr-mulai>Mulai kirim</button>
    </main>
</body>
</html>
