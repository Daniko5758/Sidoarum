// Penjaga permintaan langkah pemandu: hanya satu permintaan ke server pada satu waktu, tetapi penjaga dilepas begitu
// jawaban server tiba, sebelum jawaban itu diproses. Memproses jawaban bisa membuka modal dan meminta langkah barang
// berikutnya (mis. "Lanjut ke barang kedua"); bila penjaga masih terpasang saat itu, permintaan berikutnya diam-diam
// dibuang dan layar tertinggal di barang lama.
export function buatPeminta({ ambil, terapkan }) {
    let sedangMeminta = false;

    return async function mintaLangkah() {
        if (sedangMeminta) return false;
        sedangMeminta = true;
        let data;
        try {
            data = await ambil();
        } finally {
            sedangMeminta = false;
        }
        await terapkan(data);

        return true;
    };
}
