<?php

namespace App\Services;

use App\Models\Pengguna;
use App\Models\VrFeedback;
use App\Models\VrFoto;
use App\Models\VrSesi;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Umpan balik ✗ dan review PEMILIK (spec VR bagian 11).
 * Crop disimpan di storage/app/private/vr/feedback (tidak pernah di public/). Embedding model untuk foto itu
 * disimpan sebagai berkas JSON pendamping (satu nama dasar dengan fotonya), bukan kolom baru, agar tanpa migrasi.
 */
class VrFeedbackService
{
    public const MENUNGGU = 'MENUNGGU';
    public const TERVERIFIKASI = 'TERVERIFIKASI';
    public const DITOLAK = 'DITOLAK';

    public function __construct(private readonly VrService $vr)
    {
    }

    private function disk()
    {
        return Storage::disk(VrService::DISK);
    }

    /**
     * Simpan crop 224x224 dari ✗ (status MENUNGGU). $data: id_barang_prediksi?, skor?, margin?, id_barang_benar?,
     * sumber_label?, versi_model, embedding? (array float). "Lewati" = tanpa id_barang_benar.
     */
    public function simpan(Pengguna $pengguna, UploadedFile $file, array $data): VrFeedback
    {
        $isi = (string) file_get_contents($file->getRealPath());
        $ukuran = (int) config('vr.frame_ukuran');
        if (strlen($isi) > (int) config('vr.frame_maks_kb') * 1024) {
            throw ValidationException::withMessages(['file' => 'Ukuran crop melebihi '.config('vr.frame_maks_kb').' KB.']);
        }
        $info = @getimagesizefromstring($isi);
        if ($info === false || ($info[2] ?? null) !== IMAGETYPE_JPEG || $info[0] !== $ukuran || $info[1] !== $ukuran) {
            throw ValidationException::withMessages(['file' => "Crop harus JPEG {$ukuran}×{$ukuran} piksel."]);
        }
        // Label dari kasir harus barang VR aktif. BUKAN_PRODUK sah sebagai kelas tetapi tidak bisa disimpan di
        // vr_feedback.id_barang_benar (kunci asing ke barang); pemilik memilihnya saat koreksi di halaman review.
        if (! empty($data['id_barang_benar']) && ($data['id_barang_benar'] === $this->vr->kelasBukanProduk() || ! $this->vr->kelasValid($data['id_barang_benar']))) {
            throw ValidationException::withMessages(['id_barang_benar' => 'Label bukan barang VR aktif.']);
        }
        $embedding = $data['embedding'] ?? null;
        // Embedding harus larik (list) angka sepanjang embedding_dim; larik asosiatif atau isi bukan angka akan merusak reference.json.
        if ($embedding !== null && (
            ! is_array($embedding)
            || ! array_is_list($embedding)
            || count($embedding) !== (int) config('vr.embedding_dim')
            || array_filter($embedding, fn ($v): bool => ! is_int($v) && ! is_float($v)) !== []
        )) {
            throw ValidationException::withMessages(['embedding' => 'Embedding tidak valid.']);
        }

        $nama = (string) Str::uuid();
        $path = "vr/feedback/{$nama}.jpg";
        if (! $this->disk()->put($path, $isi)) {
            throw ValidationException::withMessages(['file' => 'Crop gagal disimpan. Periksa ruang disk laptop.']);
        }
        if ($embedding !== null) {
            $this->disk()->put("vr/feedback/{$nama}.json", json_encode(array_map('floatval', $embedding)));
        }

        try {
            return VrFeedback::create([
                'path' => $path,
                'id_barang_prediksi' => $data['id_barang_prediksi'] ?? null,
                'skor' => $data['skor'] ?? null,
                'margin' => $data['margin'] ?? null,
                'id_barang_benar' => $data['id_barang_benar'] ?? null,
                'sumber_label' => ! empty($data['id_barang_benar']) ? ($data['sumber_label'] ?? null) : null,
                'status' => self::MENUNGGU,
                'id_pengguna' => $pengguna->id_pengguna,
                'versi_model' => $data['versi_model'],
                'sumber_kamera' => 'HP',
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $this->disk()->delete([$path, "vr/feedback/{$nama}.json"]);
            throw $e;
        }
    }

    private function pathEmbedding(string $pathFoto): string
    {
        return preg_replace('/\.jpg$/', '.json', $pathFoto);
    }

    /** Hapus MENUNGGU yang lewat VR_FEEDBACK_TTL_DAYS beserta berkasnya. Mengembalikan jumlah yang dihapus. */
    public function bersihkanKedaluwarsa(): int
    {
        $batas = now()->subDays((int) config('vr.feedback_ttl_hari'));
        $daftar = VrFeedback::where('status', self::MENUNGGU)->where('created_at', '<', $batas)->get();
        foreach ($daftar as $f) {
            $this->disk()->delete([$f->path, $this->pathEmbedding($f->path)]);
            $f->delete();
        }

        return $daftar->count();
    }

    /** Jumlah foto koreksi (sesi sumber `feedback`) yang sudah ada untuk satu kelas. */
    public function jumlahKoreksi(string $kelas): int
    {
        return VrFoto::whereIn('id_sesi', VrSesi::where('sumber', 'feedback')->where('kelas', $kelas)->select('id'))->count();
    }

    /**
     * Setujui (label usulan) atau koreksi (label dari pemilik): foto masuk dataset sebagai sesi feedback-<tanggal>,
     * split LATIH (tidak pernah UJI). Mengembalikan [feedback, vektorDitambah].
     *
     * @return array{0: VrFeedback, 1: bool}
     */
    public function verifikasi(VrFeedback $feedback, Pengguna $pemilik, ?string $idBenar): array
    {
        if ($feedback->status !== self::MENUNGGU) {
            throw ValidationException::withMessages(['status' => 'Foto ini sudah diperiksa.']);
        }
        $idBenar = $idBenar ?: $feedback->id_barang_benar;
        if (! $idBenar) {
            throw ValidationException::withMessages(['id_barang_benar' => 'Pilih barang yang benar sebelum menyetujui.']);
        }
        if (! $this->vr->kelasValid($idBenar)) {
            throw ValidationException::withMessages(['id_barang_benar' => 'Barang yang dipilih tidak memakai Pindai Visual.']);
        }
        if (! $this->disk()->exists($feedback->path)) {
            throw ValidationException::withMessages(['status' => 'Berkas foto tidak ditemukan.']);
        }
        if ($this->jumlahKoreksi($idBenar) >= (int) config('vr.feedback_maks_per_kelas')) {
            throw ValidationException::withMessages(['id_barang_benar' => 'Batas foto koreksi untuk barang ini ('.config('vr.feedback_maks_per_kelas').') sudah tercapai.']);
        }

        $pathLama = $feedback->path;
        $pathEmbedding = $this->pathEmbedding($pathLama);
        $embedding = $this->disk()->exists($pathEmbedding) ? json_decode((string) $this->disk()->get($pathEmbedding), true) : null;
        $ukuran = (int) config('vr.frame_ukuran');
        $byte = (int) $this->disk()->size($pathLama);

        $pathBaru = null;
        try {
            DB::transaction(function () use ($feedback, $pemilik, $idBenar, $pathLama, $ukuran, $byte, &$pathBaru): void {
                // Kunci baris dan cek ulang: dua ketukan Setujui hampir bersamaan tidak boleh memasukkan foto dua kali.
                if (VrFeedback::lockForUpdate()->findOrFail($feedback->id)->status !== self::MENUNGGU) {
                    throw ValidationException::withMessages(['status' => 'Foto ini sudah diperiksa.']);
                }
                $sesi = VrSesi::firstOrCreate(
                    ['kelas' => $idBenar, 'sumber' => 'feedback', 'catatan' => 'feedback-'.now('Asia/Jakarta')->format('Ymd')],
                    ['id_pengguna' => $pemilik->id_pengguna, 'split' => 'LATIH', 'split_terkunci' => false],
                );
                $pathBaru = "vr/dataset/{$idBenar}/{$sesi->id}/".Str::uuid().'.jpg';
                if (! $this->disk()->move($pathLama, $pathBaru)) {
                    throw ValidationException::withMessages(['status' => 'Foto gagal disimpan. Coba lagi.']);
                }
                VrFoto::create(['id_sesi' => $sesi->id, 'kelas' => $idBenar, 'path' => $pathBaru, 'lebar' => $ukuran, 'tinggi' => $ukuran, 'ukuran_byte' => $byte, 'created_at' => now()]);
                $feedback->update([
                    'status' => self::TERVERIFIKASI,
                    // id_barang_benar berkunci asing ke barang: BUKAN_PRODUK tidak bisa disimpan di sini (kelasnya tercatat di vr_sesi dan vr_foto).
                    'id_barang_benar' => $idBenar === $this->vr->kelasBukanProduk() ? null : $idBenar,
                    'path' => $pathBaru,
                    'direview_oleh' => $pemilik->id_pengguna,
                    'direview_at' => now(),
                ]);
            });
        } catch (\Throwable $e) {
            if ($pathBaru !== null && $this->disk()->exists($pathBaru) && ! $this->disk()->exists($pathLama)) {
                $this->disk()->move($pathBaru, $pathLama); // kembalikan berkas bila transaksi gagal
            }
            throw $e;
        }

        $vektor = false;
        if (is_array($embedding)) {
            try {
                $vektor = $this->tambahVektor((string) $feedback->versi_model, $idBenar, $embedding);
            } catch (\Throwable $e) {
                Log::warning('Vektor kNN umpan balik gagal ditambahkan: '.$e->getMessage());
            }
        }
        $this->disk()->delete($pathEmbedding);

        return [$feedback->refresh(), $vektor];
    }

    public function buang(VrFeedback $feedback, Pengguna $pemilik): VrFeedback
    {
        if ($feedback->status !== self::MENUNGGU) {
            throw ValidationException::withMessages(['status' => 'Foto ini sudah diperiksa.']);
        }
        $this->disk()->delete([$feedback->path, $this->pathEmbedding($feedback->path)]);
        $feedback->update(['status' => self::DITOLAK, 'direview_oleh' => $pemilik->id_pengguna, 'direview_at' => now()]);

        return $feedback;
    }

    /**
     * Tambah vektor embedding (L2, 6 desimal) ke public/models/reference.json untuk $kelas, hanya bila
     * $versiModel = versi model yang berjalan (spec 11 butir 6) dan kelas belum penuh. Menaikkan `reference_rev`
     * di model_meta.json agar browser mengunduh ulang reference.json (cache memakai ?v=<versi>.<rev>).
     */
    public function tambahVektor(string $versiModel, string $kelas, array $embedding): bool
    {
        $pathMeta = rtrim((string) config('vr.models_path'), '/\\').DIRECTORY_SEPARATOR.'model_meta.json';
        $pathRef = rtrim((string) config('vr.models_path'), '/\\').DIRECTORY_SEPARATOR.'reference.json';
        if (! is_file($pathMeta) || ! is_file($pathRef) || count($embedding) !== (int) config('vr.embedding_dim')) {
            return false;
        }

        $kunci = fopen(storage_path('framework/vr-referensi.lock'), 'c');
        if (! $kunci || ! flock($kunci, LOCK_EX)) {
            return false;
        }
        try {
            $meta = json_decode((string) file_get_contents($pathMeta), true);
            if (! is_array($meta) || ($meta['version'] ?? null) !== $versiModel) {
                return false;
            }
            $ref = json_decode((string) file_get_contents($pathRef), true);
            if (! is_array($ref) || ($ref['model_version'] ?? null) !== $versiModel || ! in_array($kelas, $ref['classes'] ?? [], true)) {
                return false;
            }
            if (count(array_keys($ref['labels'], $kelas, true)) >= (int) config('vr.referensi_maks_per_kelas')) {
                return false;
            }

            $norma = sqrt(array_sum(array_map(fn ($v): float => (float) $v * (float) $v, $embedding))) ?: 1.0;
            $ref['vectors'][] = array_map(fn ($v): float => round((float) $v / $norma, 6), $embedding);
            $ref['labels'][] = $kelas;
            $meta['reference_rev'] = (int) ($meta['reference_rev'] ?? 0) + 1;

            $this->tulisAtomik($pathRef, json_encode($ref));
            $this->tulisAtomik($pathMeta, json_encode($meta, JSON_PRETTY_PRINT));

            return true;
        } finally {
            flock($kunci, LOCK_UN);
            fclose($kunci);
        }
    }

    private function tulisAtomik(string $path, string $isi): void
    {
        $sementara = $path.'.tmp';
        if (file_put_contents($sementara, $isi) === false || ! rename($sementara, $path)) {
            @unlink($sementara);
            throw new \RuntimeException("Gagal menulis {$path}");
        }
    }
}
