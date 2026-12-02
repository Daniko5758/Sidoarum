import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js', 'resources/js/vr-foto-training.js', 'resources/js/vr-hp.js', 'resources/js/vr.js'],
            refresh: true,
        }),
        tailwindcss(),
    ],
    // Worker VR memakai modul ES (ONNX Runtime Web memuat runtime WASM lewat import dinamis).
    worker: { format: 'es' },
});
