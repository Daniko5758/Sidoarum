// Web Worker inferensi ONNX Runtime Web (spec VR 10.6 dan 10.7). 1 thread, WASM dari aset sendiri (tanpa CDN).
// Pesan masuk: {type:'init', id, model: Uint8Array} dan {type:'run', id, buffer: ArrayBuffer (Float32 1x3x224x224)}.
// Pesan keluar: {type:'ready'|'result'|'error', id, ...}. Buffer masukan dipindahkan, bukan disalin.
import * as ort from 'onnxruntime-web/wasm';

// Vite menyalin berkas runtime ke public/build/assets dengan nama bertanda isi (tanpa CDN).
const wasmUrl = new URL('../../../node_modules/onnxruntime-web/dist/ort-wasm-simd-threaded.wasm', import.meta.url).href;
const mjsUrl = new URL('../../../node_modules/onnxruntime-web/dist/ort-wasm-simd-threaded.mjs', import.meta.url).href;

let sesi = null;

self.onmessage = async (e) => {
    const m = e.data;
    try {
        if (m.type === 'init') {
            ort.env.wasm.wasmPaths = { mjs: mjsUrl, wasm: wasmUrl };
            ort.env.wasm.numThreads = 1;
            const t0 = performance.now();
            sesi = await ort.InferenceSession.create(m.model, { executionProviders: ['wasm'], graphOptimizationLevel: 'all' });
            self.postMessage({ type: 'ready', id: m.id, ms: performance.now() - t0 });
        } else if (m.type === 'run') {
            if (!sesi) throw new Error('Pindai Visual mengalami gangguan. Tutup lalu buka lagi Pindai Visual.');
            const t0 = performance.now();
            const out = await sesi.run({ input: new ort.Tensor('float32', new Float32Array(m.buffer), [1, 3, 224, 224]) });
            const ms = performance.now() - t0;
            self.postMessage({ type: 'result', id: m.id, ms, logits: new Float32Array(out.logits.data), embedding: new Float32Array(out.embedding.data) });
        }
    } catch (err) {
        self.postMessage({ type: 'error', id: m.id, message: String((err && err.stack) || err) });
    }
};
