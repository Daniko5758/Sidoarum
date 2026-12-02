// Mesin status mode VR (spec VR 10.2 dan 10.7). Fungsi murni: step(state, event, meta) -> { state, efek }.
//
// SIAP --(frame bukan kosong)--> MENGAMATI --(aturan 9.6 terpenuhi stable_frames kali)--> KARTU
// KARTU --[setuju]--> (efek tambah; tetap KARTU sampai tambah_selesai) --ok--> MENUNGGU_KOSONG
// KARTU --[tolak]--> PANEL_LABEL --(pilih_label)--> KARTU (produk pilihan) | --(lewati)--> MENUNGGU_KOSONG
// MENUNGGU_KOSONG / MENGAMATI --(empty_frames frame kosong)--> SIAP
//
// Beda dari spike: KARTU tidak pindah sendiri setelah beberapa detik; hanya berubah lewat setuju/tolak.
// Tambahan atas daftar event di spec: `tambah_selesai {ok}`, karena spec 10.3 mensyaratkan status tetap KARTU
// bila penambahan ke keranjang gagal.

export const STATUS = Object.freeze({
    SIAP: 'SIAP',
    MENGAMATI: 'MENGAMATI',
    KARTU: 'KARTU',
    PANEL_LABEL: 'PANEL_LABEL',
    MENUNGGU_KOSONG: 'MENUNGGU_KOSONG',
});

export function awal() {
    return { status: STATUS.SIAP, stabil: 0, idTerakhir: null, kosong: 0, idKartu: null, menambah: false, ditolak: null };
}

const NOL = { stabil: 0, idTerakhir: null };
const tanpaEfek = (state) => ({ state, efek: [] });

/** event: {tipe: 'frame', hasil} | {tipe: 'setuju'} | {tipe: 'tambah_selesai', ok} | {tipe: 'tolak'} | {tipe: 'pilih_label', id} | {tipe: 'lewati'} | {tipe: 'reset'} */
export function step(state, event, meta = {}) {
    const butuh = meta.stable_frames || 5;
    const butuhKosong = meta.empty_frames || 3;

    switch (event.tipe) {
        case 'reset':
            return tanpaEfek(awal());

        case 'frame': {
            const f = event.hasil;
            if (state.status === STATUS.KARTU || state.status === STATUS.PANEL_LABEL) return tanpaEfek(state); // frame dibuang
            const kosong = f.empty ? state.kosong + 1 : 0;
            if (state.status === STATUS.SIAP) {
                return tanpaEfek(f.empty ? { ...state, kosong } : { ...state, status: STATUS.MENGAMATI, ...NOL, kosong: 0 });
            }
            if (state.status === STATUS.MENUNGGU_KOSONG) {
                return tanpaEfek(kosong >= butuhKosong ? { ...awal() } : { ...state, kosong });
            }
            // MENGAMATI
            if (kosong >= butuhKosong) return tanpaEfek({ ...awal() });
            if (!f.pass) return tanpaEfek({ ...state, ...NOL, kosong });
            const stabil = f.id === state.idTerakhir ? state.stabil + 1 : 1;
            if (stabil >= butuh) {
                return {
                    state: { ...state, status: STATUS.KARTU, stabil, idTerakhir: f.id, kosong: 0, idKartu: f.id, menambah: false },
                    efek: [{ tipe: 'kartu', id: f.id }],
                };
            }
            return tanpaEfek({ ...state, stabil, idTerakhir: f.id, kosong: 0 });
        }

        case 'setuju':
            if (state.status !== STATUS.KARTU || state.menambah) return tanpaEfek(state); // ketukan ganda diabaikan
            return { state: { ...state, menambah: true }, efek: [{ tipe: 'tambah', id: state.idKartu }] };

        case 'tambah_selesai':
            if (state.status !== STATUS.KARTU || !state.menambah) return tanpaEfek(state);
            return event.ok
                ? tanpaEfek({ ...awal(), status: STATUS.MENUNGGU_KOSONG })
                : tanpaEfek({ ...state, menambah: false });

        case 'tolak':
            if (state.status !== STATUS.KARTU || state.menambah) return tanpaEfek(state);
            return { state: { ...state, status: STATUS.PANEL_LABEL, ditolak: state.idKartu }, efek: [{ tipe: 'panel', ditolak: state.idKartu }] };

        case 'pilih_label':
            if (state.status !== STATUS.PANEL_LABEL) return tanpaEfek(state);
            return {
                state: { ...state, status: STATUS.KARTU, idKartu: event.id, menambah: false },
                efek: [{ tipe: 'kartu', id: event.id }],
            };

        case 'lewati':
            if (state.status !== STATUS.PANEL_LABEL) return tanpaEfek(state);
            return tanpaEfek({ ...awal(), status: STATUS.MENUNGGU_KOSONG, ditolak: state.ditolak });

        default:
            return tanpaEfek(state);
    }
}
