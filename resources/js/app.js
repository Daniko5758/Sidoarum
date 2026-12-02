import './bootstrap';
import './ui';
import './ui-inputs';
import './ui-motion';

// Transisi halaman login dimuat hanya di halaman itu (potongan terpisah).
if (document.body?.classList.contains('login-shell')) import('./login');
import { BrowserMultiFormatReader } from '@zxing/browser';
import { BarcodeFormat, QRCodeWriter } from '@zxing/library';

window.BarcodeMultiFormatReader = BrowserMultiFormatReader;
window.createBarcodePairingQr = (value) => {
    const matrix = new QRCodeWriter().encode(value, BarcodeFormat.QR_CODE, 256, 256, new Map());
    const cells = [];
    for (let y = 0; y < matrix.getHeight(); y += 1) {
        for (let x = 0; x < matrix.getWidth(); x += 1) {
            if (matrix.get(x, y)) cells.push(`M${x} ${y}h1v1h-1z`);
        }
    }
    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${matrix.getWidth()} ${matrix.getHeight()}" role="img" aria-label="QR tautan scanner HP" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="#fff"/><path d="${cells.join('')}" fill="#171717"/></svg>`;
};
window.createBarcodeScanner = (video, onResult) => {
    let reader = null;
    let controls = null;

    return {
        start: async () => {
            reader = new BrowserMultiFormatReader();
            controls = await reader.decodeFromConstraints({
                audio: false,
                video: {
                    facingMode: { ideal: 'environment' },
                    width: { ideal: 1920 },
                    height: { ideal: 1080 },
                },
            }, video, (result) => {
                if (result) onResult(result.getText());
            });

            const track = video?.srcObject?.getVideoTracks?.()?.[0];
            const capabilities = track?.getCapabilities?.() ?? {};
            const advanced = [];
            if (Array.isArray(capabilities.focusMode) && capabilities.focusMode.includes('continuous')) {
                advanced.push({ focusMode: 'continuous' });
            }
            if (capabilities.zoom) {
                const min = typeof capabilities.zoom.min === 'number' ? capabilities.zoom.min : 1;
                const max = typeof capabilities.zoom.max === 'number' ? capabilities.zoom.max : 1.5;
                advanced.push({ zoom: Math.min(Math.max(1.5, min), max) });
            }
            if (advanced.length && track?.applyConstraints) {
                await track.applyConstraints({ advanced }).catch(() => {});
            }
        },
        stop: () => {
            controls?.stop();
            controls = null;
            reader = null;
            video?.srcObject?.getTracks().forEach((track) => track.stop());
            if (video) video.srcObject = null;
        },
    };
};

const formatRupiah = (value) => {
    const digits = String(value ?? '').replace(/\D/g, '');
    return digits ? Number(digits).toLocaleString('id-ID') : '';
};

const normalizeRupiah = (value) => String(value ?? '').replace(/\D/g, '');

const formatMoneyInput = (input) => {
    const valueBefore = input.value;
    const cursorBefore = input.selectionStart ?? valueBefore.length;
    const digitsBeforeCursor = valueBefore.slice(0, cursorBefore).replace(/\D/g, '').length;
    const formatted = formatRupiah(valueBefore);
    input.value = formatted;

    if (document.activeElement !== input || typeof input.setSelectionRange !== 'function') return;

    let digitCount = 0;
    let cursor = formatted.length;
    for (let index = 0; index < formatted.length; index += 1) {
        if (/\d/.test(formatted[index])) digitCount += 1;
        if (digitCount >= digitsBeforeCursor) {
            cursor = index + 1;
            break;
        }
    }
    input.setSelectionRange(cursor, cursor);
};

const normalizeRupiahForm = (form) => {
    form.querySelectorAll('[data-money-input]').forEach((input) => {
        input.value = normalizeRupiah(input.value);
    });
};

window.formatRupiah = formatRupiah;
window.parseRupiah = (value) => Number(normalizeRupiah(value) || 0);
window.normalizeRupiahForm = normalizeRupiahForm;

const initializeMoneyInputs = () => {
    document.querySelectorAll('[data-money-input]').forEach((input) => formatMoneyInput(input));
};

document.addEventListener('input', (event) => {
    if (event.target.matches('[data-money-input]')) formatMoneyInput(event.target);
});

document.addEventListener('submit', (event) => {
    if (event.target.matches('[data-checkout-form]')) return;
    normalizeRupiahForm(event.target);
});

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initializeMoneyInputs, { once: true });
} else {
    initializeMoneyInputs();
}
