// Teks dan hitungan murni pemandu foto training VR (tanpa DOM; diuji di tests/js/vr-pemandu-teks.test.js).

/** Persentase foto terhadap target, dijepit 0-100. */
export const persen = (foto, target) => (target > 0 ? Math.max(0, Math.min(100, Math.round((foto / target) * 100))) : 0);

/** Langkah tercapai bila jumlah foto sudah sebanyak target. */
export const tercapai = (foto, target) => target > 0 && foto >= target;

const kata = (langkah) => (langkah.jenis === 'tambahan' ? 'Sesi tambahan' : 'Sesi');

const NAMA_SPLIT = { LATIH: 'Latihan', VALIDASI: 'Pengecekan', UJI: 'Uji akhir' };
const ARTI_SPLIT = {
    LATIH: 'foto untuk mengajari sistem mengenali barang',
    VALIDASI: 'foto untuk mengatur ketelitian sistem',
    UJI: 'foto untuk menguji hasil akhir',
};

/** Nama jenis foto yang mudah dibaca: LATIH → "Latihan". */
export const namaSplit = (split) => NAMA_SPLIT[split] || split;

/** Satu kalimat pendek tentang gunanya jenis foto itu. */
export const artiSplit = (split) => ARTI_SPLIT[split] || '';

/** Label sesi: "Sesi 2 dari 6" untuk enam sesi tetap, "Sesi tambahan 1 dari 2" untuk sesi hasil pemeriksaan data. */
export const labelLangkah = (langkah) => `${kata(langkah)} ${langkah.nomor} dari ${langkah.total}`;

/**
 * Pertanyaan konfirmasi saat barang dipilih. `tetap` (bawaan true) = enam langkah tetap berlaku untuk barang itu;
 * `tambahan` = jumlah sesi tambahan dari pemeriksaan data yang belum selesai.
 */
export const pesanKonfirmasi = ({ nama, aktif, selesai, total, tetap = true, tambahan = 0 }) => {
    if (!tetap) {
        return `Barang ${nama} perlu ${tambahan} sesi foto tambahan hasil pemeriksaan data. Lanjutkan?`;
    }
    if (selesai >= total && total > 0) {
        return `Semua langkah untuk ${nama} sudah selesai. Sistem akan memeriksa datanya. Lanjutkan?`;
    }
    const dasar = selesai > 0
        ? `Pengambilan data ${nama} dilanjutkan dari sesi ${selesai + 1} dari ${total}. Lanjutkan?`
        : `Apakah Anda yakin mau mengambil data latih untuk barang ${nama}?`;

    return aktif ? dasar : `${dasar} Pindai Visual untuk barang ini akan diaktifkan.`;
};

/** Baris rincian modal petunjuk: sisa foto lalu pasangan [label, isi] dari konfigurasi langkah. */
export const rincianPetunjuk = (langkah, sudah) => [
    ['Foto yang diambil', `${Math.max(0, langkah.target - sudah)} lagi (dari ${langkah.target})`],
    ...langkah.kondisi,
];

/** Kalimat pembuka modal petunjuk: apa yang difoto dan untuk apa. */
export const pesanPetunjuk = (langkah) => `${langkah.judul}. Ini ${artiSplit(langkah.split)}. Ikuti kondisi di bawah, lalu ambil fotonya.`;

/**
 * Pesan modal saat satu sesi selesai. Sesi terakhir mengarah ke barang lain yang masih punya sesi tambahan (`lain`,
 * dari server) atau, bila tidak ada, ke pemeriksaan data; selain itu menyebut sesi berikutnya.
 */
export const pesanLangkahSelesai = (langkah, lain = []) => {
    const terakhir = langkah.nomor >= langkah.total;
    const kataIni = kata(langkah);
    const ini = `${langkah.target} foto ${namaSplit(langkah.split).toLowerCase()} sudah masuk.`;
    const next = langkah.berikutnya;
    let message;
    if (terakhir && lain.length > 0) {
        const sisa = lain.length === 1 ? `Masih ada 1 barang lain yang perlu foto tambahan: ${lain[0].nama}.` : `Masih ada ${lain.length} barang lain yang perlu foto tambahan, mulai dari ${lain[0].nama}.`;

        return {
            title: `${kataIni} ${langkah.nomor} selesai`,
            message: `${ini} Semua sesi untuk barang ini sudah terkumpul. ${sisa}`,
            confirmLabel: `Lanjut ke ${lain[0].nama}`,
        };
    }
    if (terakhir) {
        message = `${ini} Semua foto untuk barang ini sudah terkumpul. Sistem akan memeriksa datanya lagi, sekitar 2 menit.`;
    } else if (next) {
        message = `${ini} Berikutnya ${kataIni.toLowerCase()} ${langkah.nomor + 1} dari ${langkah.total}: ${next.judul}, ${next.target} foto ${namaSplit(next.split).toLowerCase()}. Sistem sudah menyiapkan sesinya.`;
    } else {
        message = `${ini} Berikutnya ${kataIni.toLowerCase()} ${langkah.nomor + 1} dari ${langkah.total}.`;
    }

    return {
        title: `${kataIni} ${langkah.nomor} selesai`,
        message,
        confirmLabel: terakhir ? 'Periksa data' : `Lanjut ke ${kataIni.toLowerCase()} ${langkah.nomor + 1}`,
    };
};

/** Rincian modal bila ada langkah yang masih kurang: [[judul, "kurang N foto"], ...]. */
export const rincianKekurangan = (kekurangan) => kekurangan.map((k) => [`Sesi ${k.nomor} (${namaSplit(k.split)})`, `kurang ${k.kurang} foto`]);

const TAHAP_CEK = {
    ekspor_dataset: 'Menyiapkan data',
    training: 'Latihan percobaan',
    evaluasi: 'Menghitung akurasi per barang',
    kalibrasi: 'Mengatur tingkat yakin sistem',
    selesai: 'Selesai',
};

/** Teks status proses pemeriksaan data untuk panel progres. */
export const teksTahapCek = (tahap, progres) => `${TAHAP_CEK[tahap] || 'Memproses'} (${Math.max(0, Math.min(100, Math.round(progres || 0)))}%)`;

/**
 * Sesi tambahan per barang untuk modal hasil: [{title, meta, lines: [["Sesi 1 · Latih", "10 foto"], ...], sesi, foto}].
 * Urutan barang dan sesi mengikuti urutan `tindakan` dari server.
 */
export const grupTindakan = (hasil) => {
    const peta = new Map();
    (hasil.tindakan || []).forEach((t) => {
        const g = peta.get(t.kelas) || { kelas: t.kelas, title: t.nama, lines: [], sesi: 0, foto: 0 };
        g.sesi += 1;
        g.foto += Number(t.foto) || 0;
        g.lines.push([`Sesi ${g.sesi} · ${namaSplit(t.split)}`, `${Number(t.foto) || 0} foto`]);
        peta.set(t.kelas, g);
    });

    return [...peta.values()].map((g) => ({ ...g, meta: `Total ${g.foto} foto · ${g.sesi} sesi`, aksi: 'Ambil', nilai: g.kelas }));
};

/**
 * Isi modal hasil pemeriksaan data, dalam bahasa awam. `tindakan` = ada sesi tambahan yang bisa langsung diambil.
 * Kembalian: { tindakan, lolos, title, message, groups, summary, wide, confirmLabel, cancelLabel, items, kelas }.
 */
export const modalHasilCek = (hasil) => {
    const grup = grupTindakan(hasil);

    if (hasil.lolos_semua) {
        return {
            tindakan: false,
            lolos: true,
            title: 'Data sudah bagus',
            message: 'Foto yang ada sudah cukup baik, jadi latih ulang diperkirakan berhasil. Latih ulang tidak dijalankan otomatis; Anda yang memutuskan kapan melatih.',
            groups: [],
            summary: '',
            wide: false,
            confirmLabel: 'Buka halaman Latih ulang',
            cancelLabel: 'Nanti saja',
            items: [],
            kelas: null,
        };
    }
    if (grup.length) {
        const sesi = grup.reduce((n, g) => n + g.sesi, 0);
        const foto = grup.reduce((n, g) => n + g.foto, 0);

        return {
            tindakan: true,
            lolos: false,
            title: 'Perlu foto tambahan',
            message: grup.length === 1
                ? 'Agar hasil latih ulang lebih baik, ambil foto tambahan untuk barang berikut. Sistem mengatur sesi dan jenis fotonya sendiri. Anda cukup memotret sesuai petunjuk.'
                : `Agar hasil latih ulang lebih baik, ambil foto tambahan untuk ${grup.length} barang berikut. Sistem mengatur sesi dan jenis fotonya sendiri. Tekan Proses untuk mengerjakan semuanya berurutan, atau Ambil untuk satu barang saja.`,
            groups: grup.length === 1 ? grup.map(({ aksi, nilai, ...g }) => g) : grup,
            summary: `Total ${grup.length} barang · ${sesi} sesi · ${foto} foto`,
            wide: true,
            confirmLabel: 'Proses',
            cancelLabel: 'Nanti saja',
            items: [],
            kelas: grup[0].kelas,
        };
    }

    return {
        tindakan: false,
        lolos: false,
        title: 'Data belum lolos pemeriksaan',
        message: 'Sistem belum bisa menyusun foto tambahan otomatis untuk masalah ini. Gunakan Mode lanjutan untuk menambah foto.',
        groups: [],
        summary: '',
        wide: false,
        confirmLabel: 'Mengerti',
        cancelLabel: 'Tutup',
        items: (hasil.masalah_global || []).slice(),
        kelas: null,
    };
};
