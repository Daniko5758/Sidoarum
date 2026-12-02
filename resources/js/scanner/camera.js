// Kamera HP (kamera belakang). Kamera laptop tidak dipakai untuk scan apa pun (spec VR keputusan 3).

export function kameraTersedia() {
    return Boolean(window.isSecureContext && navigator.mediaDevices?.getUserMedia);
}

/** Perangkat sentuh (HP). Di laptop halaman foto training tidak menampilkan kamera (asumsi A10). */
export function perangkatSentuh() {
    return Boolean(window.matchMedia?.('(pointer: coarse)').matches);
}

export function pesanGalatKamera(error) {
    if (!window.isSecureContext) return 'Kamera HP hanya bisa dipakai lewat alamat https://<IP-LAN>:8443.';
    if (!navigator.mediaDevices?.getUserMedia) return 'Browser ini tidak mendukung kamera.';
    switch (error?.name) {
        case 'NotAllowedError':
        case 'SecurityError':
            return 'Izin kamera ditolak. Izinkan akses kamera dari pengaturan browser HP.';
        case 'NotFoundError':
        case 'OverconstrainedError':
            return 'Kamera tidak ditemukan di perangkat ini.';
        case 'NotReadableError':
        case 'AbortError':
            return 'Kamera tidak bisa dibuka. Tutup aplikasi lain yang memakai kamera lalu coba lagi.';
        default:
            return 'Kamera gagal dibuka. Coba muat ulang halaman.';
    }
}

/** Buka kamera belakang ke elemen video. Mengembalikan { stream, settings, stop }. */
export async function bukaKamera(video) {
    if (!kameraTersedia()) throw Object.assign(new Error('Kamera tidak tersedia.'), { name: 'NotSupportedError' });
    const stream = await navigator.mediaDevices.getUserMedia({
        audio: false,
        video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } },
    });
    video.srcObject = stream;
    video.muted = true;
    video.setAttribute('playsinline', '');
    const lepas = () => {
        stream.getTracks().forEach((t) => t.stop());
        if (video.srcObject === stream) video.srcObject = null;
    };
    try {
        await video.play();
    } catch (error) {
        lepas(); // play() gagal: tanpa ini kamera tetap menyala karena pemanggil tidak pernah menerima `stop`
        throw error;
    }
    const track = stream.getVideoTracks()[0];

    return { stream, settings: track?.getSettings?.() ?? {}, stop: lepas };
}
