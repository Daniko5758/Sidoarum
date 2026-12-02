// Potongan kotak panduan dan JPEG untuk foto training (spec VR 8.2, 9.3).
// Dipakai bersama halaman kamera HP mode kasir nanti. Gambar yang dihasilkan TIDAK dicerminkan.

/**
 * Hitung potongan persegi di tengah frame video.
 * sisi = sisi terpendek × rasio (dibulatkan ke bawah), titik tengah sama dengan tengah frame.
 */
export function hitungCrop(lebar, tinggi, rasio) {
    if (!(lebar > 0) || !(tinggi > 0)) throw new RangeError('Ukuran frame tidak valid.');
    if (!(rasio > 0) || rasio > 1) throw new RangeError('Rasio potongan harus di antara 0 dan 1.');
    // + 1e-9: 720 * 0.7 = 503.99999999999994 pada floating point, seharusnya 504.
    const sisi = Math.max(1, Math.floor(Math.min(lebar, tinggi) * rasio + 1e-9));
    return {
        sx: Math.floor((lebar - sisi) / 2),
        sy: Math.floor((tinggi - sisi) / 2),
        sisi,
    };
}

/**
 * Ukuran kotak panduan dalam persen terhadap frame video yang ditampilkan utuh,
 * supaya kotak di layar sama persis dengan area yang disimpan.
 */
export function kotakPanduanPersen(lebar, tinggi, rasio) {
    const { sx, sy, sisi } = hitungCrop(lebar, tinggi, rasio);
    return {
        kiri: (sx / lebar) * 100,
        atas: (sy / tinggi) * 100,
        lebar: (sisi / lebar) * 100,
        tinggi: (sisi / tinggi) * 100,
    };
}

export const MEAN = [0.485, 0.456, 0.406];
export const STD = [0.229, 0.224, 0.225];

/**
 * Data piksel RGBA (mis. ImageData.data, urutan R,G,B,A) -> tensor NCHW float32 (1×3×H×W):
 * skala [0,1], lalu (nilai − mean) / std per kanal (spec VR 9.3 langkah 3–5). Alfa diabaikan.
 */
export function pikselKeTensor(data, lebar, tinggi, mean = MEAN, std = STD) {
    const n = lebar * tinggi;
    if (data.length < n * 4) throw new RangeError('Data piksel lebih pendek dari lebar × tinggi × 4.');
    const out = new Float32Array(3 * n);
    for (let i = 0; i < n; i += 1) {
        for (let c = 0; c < 3; c += 1) {
            out[c * n + i] = (data[i * 4 + c] / 255 - mean[c]) / std[c];
        }
    }
    return out;
}

/** Ambil satu frame dari elemen video, potong kotak panduan, kecilkan ke ukuran×ukuran, JPEG. */
export function ambilFotoJpeg(video, { ukuran, rasio, kualitas }) {
    const lebar = video.videoWidth;
    const tinggi = video.videoHeight;
    const { sx, sy, sisi } = hitungCrop(lebar, tinggi, rasio);

    const kanvas = document.createElement('canvas');
    kanvas.width = ukuran;
    kanvas.height = ukuran;
    const ctx = kanvas.getContext('2d');
    ctx.imageSmoothingEnabled = true;
    ctx.imageSmoothingQuality = 'high';
    // Tanpa transform/scale(-1, 1): gambar tersimpan tidak dicerminkan.
    ctx.drawImage(video, sx, sy, sisi, sisi, 0, 0, ukuran, ukuran);

    return new Promise((resolve, reject) => {
        kanvas.toBlob((blob) => (blob ? resolve(blob) : reject(new Error('Foto gagal dibuat.'))), 'image/jpeg', kualitas);
    });
}
