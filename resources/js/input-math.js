// Hitungan murni untuk input angka (resources/js/ui-inputs.js dan ui.js). Tanpa DOM supaya bisa diuji (tests/js/input-math.test.js).

export const decimalsOf = (value) => (String(value).split('.')[1] || '').length;

/** Nilai berikutnya untuk tombol −/+ dan panah atas/bawah. `value` boleh NaN (kolom kosong). */
export const nextStepValue = ({ value, dir, min, max, step }) => {
    let next = Number.isNaN(value) ? (Number.isFinite(min) ? min : 0) : value + dir * step;
    next = Math.min(max, Math.max(min, next));
    return Number(next.toFixed(Math.max(decimalsOf(step), decimalsOf(value))));
};

/**
 * Rapikan teks bilangan bulat saat mengetik: tanpa nol di depan dan tanpa desimal, tidak melebihi `max`.
 * Mengembalikan teks baru, atau null bila tidak perlu diubah (kosong, bukan angka, atau `step` bukan bilangan bulat).
 */
export const tidyIntegerText = (raw, { max, step, min = -Infinity }) => {
    if (raw === '' || !Number.isInteger(step)) return null;
    let n = Number(raw);
    if (!Number.isFinite(n)) return null;
    n = Math.trunc(n);
    if (n > max && max >= min) n = max;
    return String(n) === raw ? null : String(n);
};

/**
 * Nilai akhir saat isian selesai diubah: di bawah min jadi min, di atas max jadi max.
 * Kolom ringkas (compact) yang dikosongkan kembali ke nilai sahih terakhir (`valid`) atau min.
 * Mengembalikan teks baru, atau null bila tidak perlu diubah.
 */
export const settleText = (raw, { min, max, compact = false, valid }) => {
    let target = null;
    if (raw === '') {
        if (compact) target = valid ?? (Number.isFinite(min) ? String(min) : null);
    } else {
        const n = Number(raw);
        if (Number.isFinite(n)) {
            // max < min (mis. stok 0 pada kolom min 1): batas tidak masuk akal, nilai dibiarkan; server yang menolak.
            const clamped = max < min ? n : Math.min(max, Math.max(min, n));
            if (clamped !== n) target = String(clamped);
        }
    }
    return target !== null && target !== raw ? target : null;
};

/**
 * Tombol yang diblokir pada kolom bilangan bulat: e E + . , dan - bila min ≥ 0.
 * Kombinasi dengan Ctrl/Cmd/Alt (mis. Ctrl+E, zoom Ctrl++) tidak disentuh.
 */
export const blocksKey = ({ key, ctrlKey = false, metaKey = false, altKey = false }, { min, step }) => {
    if (ctrlKey || metaKey || altKey || !Number.isInteger(step)) return false;
    return ['e', 'E', '+', '.', ','].includes(key) || (key === '-' && min >= 0);
};

/** Pesan galat untuk stepMismatch: kolom bilangan bulat dan kolom desimal (mis. step 0.01) berbeda. */
export const stepMismatchText = (label, step) => {
    const s = Number(step);
    if (!(s > 0) || Number.isInteger(s)) return `${label} harus bilangan bulat`;
    return `${label} harus kelipatan ${String(step).replace('.', ',')}`;
};
