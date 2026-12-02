<?php

// Konfigurasi fitur Visual Recognition (spec VR bagian 7). Nilai model (ambang, margin) ada di model_meta.json, bukan di sini.
return [
    // Lewat .env
    'frame_ttl_detik' => (int) env('VR_FRAME_TTL_SECONDS', 10),
    'feedback_ttl_hari' => (int) env('VR_FEEDBACK_TTL_DAYS', 30),
    'foto_min_per_sku' => (int) env('VR_FOTO_MIN_PER_SKU', 60),
    'sesi_min_per_sku' => (int) env('VR_SESI_MIN_PER_SKU', 4),
    'python' => env('VR_PYTHON'),

    // Konstanta
    'foto_ukuran' => 320,
    'frame_ukuran' => 224,
    'foto_maks_kb' => 500,
    'frame_maks_kb' => 100,
    'sesi_ttl_menit' => 10,
    'poll_ms' => 150,
    'kirim_fps' => 5,
    'jpeg_kualitas' => 0.9,
    // Rasio potongan tengah kotak panduan. Sebelum ada model aktif dipakai nilai Spike A (0,7);
    // setelah ada model, nilainya mengikuti crop_ratio di model_meta.json.
    'crop_ratio' => 0.7,
    'foto_per_halaman' => 40,
    // Umpan balik (spec VR 11). Kedua batas ini usulan (spec hanya menulis "batasi"; ml/CLAUDE.md: referensi kNN ±50 per kelas).
    'feedback_maks_per_kelas' => 30,
    'referensi_maks_per_kelas' => 60,
    'embedding_dim' => 1024,
    // Pemandu pengambilan foto barang baru (halaman Foto Training VR). Urutan = urutan langkah; tiap langkah = satu sesi
    // dengan split yang sudah ditentukan. Total 70 foto (di atas minimum foto_min_per_sku) dalam 6 sesi (di atas sesi_min_per_sku).
    // `kondisi` = pasangan [label, isi] yang ditampilkan di modal petunjuk; kondisi memakai latar, cahaya, dan posisi, bukan hari.
    // Pemeriksaan data (uji coba pipeline asli sebelum latih ulang): batas Top-1 uji per barang, usulan (bisa diubah lewat .env).
    // Barang di bawah batas ini diberi sesi tambahan; kalibrasi tidak sah dan kebocoran data > 30% juga membuat data belum lolos.
    'cek_top1_barang' => (float) env('VR_CEK_TOP1_BARANG', 0.85),
    'cek_foto_latih' => 10,
    'cek_foto_validasi' => 15,
    'cek_foto_uji' => 15,
    // Petunjuk sesi tambahan hasil pemeriksaan: pasangan [label, isi], dipilih menurut penyebab.
    'kondisi_tambahan' => [
        'ditolak' => [
            ['Kemasan', 'Utuh di dalam kotak, tampak depan, jangan tertutup tangan'],
            ['Cahaya', 'Pakai cahaya yang belum dipakai sebelumnya (lebih redup, lampu lain, atau dekat jendela)'],
            ['Latar', 'Pindah ke latar yang belum dipakai'],
            ['Variasi', 'Ubah jarak dan kemiringan sedikit tiap foto'],
        ],
        'tertukar' => [
            ['Pembeda', 'Arahkan bagian yang membedakan dari barang mirip (tulisan, warna, ukuran) menghadap kamera'],
            ['Kemasan', 'Utuh di dalam kotak, tampak depan'],
            ['Cahaya', 'Cukup terang supaya tulisan terbaca'],
            ['Variasi', 'Ubah jarak dan latar sedikit tiap foto'],
        ],
        'validasi' => [
            ['Tujuan', 'Foto ini tidak dipelajari sistem; dipakai mengatur tingkat yakin sistem, jadi harus cukup sulit'],
            ['Latar dan cahaya', 'Berbeda dari semua sesi sebelumnya'],
            ['Kemasan', 'Agak miring, sedikit lebih jauh, atau sebagian kecil tertutup tangan'],
        ],
        'uji' => [
            ['Tujuan', 'Foto ini hanya dipakai menilai hasil latihan; jangan meniru kondisi sesi latihan'],
            ['Latar dan cahaya', 'Yang belum pernah dipakai di sesi mana pun untuk barang ini'],
            ['Posisi HP', 'Ubah sudut dan tinggi HP'],
        ],
    ],
    'langkah' => [
        ['split' => 'LATIH', 'foto' => 10, 'judul' => 'Cahaya terang di meja kasir', 'kondisi' => [
            ['Cahaya', 'Terang dan merata'],
            ['Latar', 'Meja kasir'],
            ['Posisi', 'Kemasan tegak, tampak depan, utuh di dalam kotak'],
            ['Variasi', 'Geser jarak dan posisi sedikit tiap foto'],
        ]],
        ['split' => 'LATIH', 'foto' => 10, 'judul' => 'Cahaya redup atau berwarna lain', 'kondisi' => [
            ['Cahaya', 'Lebih redup, atau lampu dengan warna lain (kuning atau putih)'],
            ['Latar', 'Boleh tetap meja kasir'],
            ['Posisi', 'Kemasan tegak, tampak depan'],
            ['Variasi', 'Geser jarak dan posisi sedikit tiap foto'],
        ]],
        ['split' => 'LATIH', 'foto' => 10, 'judul' => 'Latar dan posisi HP berbeda', 'kondisi' => [
            ['Latar', 'Pindah ke latar lain (rak, kain polos, meja lain)'],
            ['Posisi HP', 'Ubah tinggi dan sudut HP dari langkah sebelumnya'],
            ['Cahaya', 'Bebas, asal produk terlihat jelas'],
            ['Posisi', 'Kemasan tampak depan'],
        ]],
        ['split' => 'LATIH', 'foto' => 10, 'judul' => 'Kemasan miring dan jarak berbeda', 'kondisi' => [
            ['Kemasan', 'Miringkan atau putar sedikit, tetap tampak depan'],
            ['Jarak', 'Ambil lebih dekat dan lebih jauh, kemasan tetap utuh di dalam kotak'],
            ['Latar', 'Bebas, boleh berbeda dari langkah sebelumnya'],
        ]],
        ['split' => 'VALIDASI', 'foto' => 15, 'judul' => 'Kondisi baru untuk mengatur tingkat yakin sistem', 'kondisi' => [
            ['Latar', 'Berbeda dari keempat langkah sebelumnya'],
            ['Cahaya', 'Berbeda dari keempat langkah sebelumnya'],
            ['Kemasan', 'Agak miring atau sedikit lebih jauh'],
            ['Tujuan', 'Foto ini tidak dipelajari sistem. Dipakai mengatur tingkat yakin sistem, jadi buat sedikit lebih sulit dari foto latihan'],
        ]],
        ['split' => 'UJI', 'foto' => 15, 'judul' => 'Kondisi paling berbeda untuk uji akhir', 'kondisi' => [
            ['Latar', 'Yang belum pernah dipakai di langkah 1 sampai 5'],
            ['Cahaya', 'Yang belum pernah dipakai di langkah 1 sampai 5'],
            ['Posisi HP', 'Ubah sudut dan tinggi HP'],
            ['Tujuan', 'Foto ini tidak dipelajari dan tidak dipakai untuk mengatur sistem. Dipakai menilai hasil latihan, jadi jangan meniru kondisi langkah sebelumnya'],
        ]],
    ],
    // Folder model yang dibaca browser (satu-satunya folder VR yang publik). Tes mengarahkannya ke folder sementara.
    // VR_* di bawah hanya untuk memisahkan lingkungan uji (.env.blackbox); kosong = lokasi bawaan. Isi dengan path absolut.
    'models_path' => env('VR_MODELS_PATH') ?: public_path('models'),
    'models_url' => env('VR_MODELS_URL') ?: '/models', // alamat browser untuk folder models_path
    'storage_dir' => env('VR_STORAGE_DIR'), // akar disk 'local' (lihat config/filesystems.php)
    'ml_output_path' => env('VR_ML_OUTPUT'), // kosong = <ml_path>/output
    'ml_data_path' => env('VR_ML_DATA'), // kosong = <ml_path>/data
    'kelas_bukan_produk' => 'BUKAN_PRODUK',
    'ml_path' => base_path('ml'),
];
