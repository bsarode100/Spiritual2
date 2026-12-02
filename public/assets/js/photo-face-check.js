// Client-side face detection using MediaPipe Tasks Vision (CPU WASM).
// Runs locally in the user's browser before upload and fails open if the CDN
// is unreachable so legitimate members are never blocked from completing profiles.

const MEDIAPIPE_VERSION = '0.10.0';
const ESM_URL = `https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@${MEDIAPIPE_VERSION}`;
const WASM_ROOT = `${ESM_URL}/wasm`;
const MODEL_URL = 'https://storage.googleapis.com/mediapipe-models/face_detector/blaze_face_short_range/float16/1/blaze_face_short_range.tflite';

const MAX_DIM = 640;
const MIN_SCORE = 0.55;
const MIN_BOX_RATIO = 0.055;
const MAX_WAIT_MS = 6500;
const MAX_FILE_BYTES = 4 * 1024 * 1024;
const ALLOWED_MIME = new Set(['image/jpeg', 'image/png', 'image/webp']);

let detectorPromise = null;

async function getDetector() {
    if (detectorPromise) return detectorPromise;
    detectorPromise = (async () => {
        const mod = await import(/* @vite-ignore */ ESM_URL);
        const { FaceDetector, FilesetResolver } = mod;
        const vision = await FilesetResolver.forVisionTasks(WASM_ROOT);
        return await FaceDetector.createFromOptions(vision, {
            baseOptions: {
                modelAssetPath: MODEL_URL,
                delegate: 'CPU',
            },
            runningMode: 'IMAGE',
            minDetectionConfidence: 0.5,
        });
    })();
    return detectorPromise;
}

function withTimeout(promise, ms) {
    return Promise.race([
        promise,
        new Promise((_, reject) => {
            window.setTimeout(() => reject(new Error('timeout')), ms);
        }),
    ]);
}

async function fileToScaledCanvas(file) {
    let source = null;
    let width = 0;
    let height = 0;
    let cleanup = null;

    if (typeof createImageBitmap === 'function') {
        try {
            source = await createImageBitmap(file, { imageOrientation: 'from-image' });
            width = source.width;
            height = source.height;
            cleanup = () => source.close();
        } catch {
            source = null;
        }
    }

    if (!source) {
        const objectUrl = URL.createObjectURL(file);
        source = await new Promise((resolve, reject) => {
            const img = new Image();
            img.onload = () => resolve(img);
            img.onerror = () => reject(new Error('image_decode_failed'));
            img.src = objectUrl;
        });
        width = source.naturalWidth || source.width;
        height = source.naturalHeight || source.height;
        cleanup = () => URL.revokeObjectURL(objectUrl);
    }

    try {
        const scale = Math.min(1, MAX_DIM / Math.max(width || 1, height || 1));
        const targetW = Math.max(1, Math.round((width || 1) * scale));
        const targetH = Math.max(1, Math.round((height || 1) * scale));
        const canvas = document.createElement('canvas');
        canvas.width = targetW;
        canvas.height = targetH;
        const ctx = canvas.getContext('2d', { willReadFrequently: false });
        ctx.drawImage(source, 0, 0, targetW, targetH);
        return canvas;
    } finally {
        if (cleanup) cleanup();
    }
}

function setStatus(statusEl, state, message) {
    if (!statusEl) return;
    statusEl.className = 'face-check-status' + (state ? ` is-${state}` : '');
    if (!message) {
        statusEl.textContent = '';
        statusEl.style.display = 'none';
        return;
    }
    statusEl.textContent = message;
    statusEl.style.display = 'block';
}

function setSubmitBusy(form, busy) {
    if (!form) return;
    const buttons = form.querySelectorAll('button[type="submit"], button:not([type])');
    buttons.forEach((btn) => {
        if (busy) {
            if (!btn.dataset.origText) {
                btn.dataset.origText = btn.textContent;
            }
            btn.disabled = true;
        } else {
            btn.disabled = false;
        }
    });
}

function hasValidHumanFace(detections, canvasWidth, canvasHeight) {
    if (!Array.isArray(detections) || detections.length === 0) return false;
    return detections.some((det) => {
        const score = det?.categories?.[0]?.score ?? 0;
        const box = det?.boundingBox;
        if (!box || score < MIN_SCORE) return false;
        const wRatio = (box.width || 0) / Math.max(1, canvasWidth);
        const hRatio = (box.height || 0) / Math.max(1, canvasHeight);
        return wRatio >= MIN_BOX_RATIO && hRatio >= MIN_BOX_RATIO;
    });
}

function clearRejectedSelection(input) {
    try {
        input.value = '';
    } catch {
        // Ignore browser restriction on clearing file inputs
    }
    if (typeof window.removePhotoPreview === 'function' && input.id === 'photoFileInput') {
        window.removePhotoPreview();
    }
}

function attachFaceCheck(input) {
    const form = input.closest('form');
    const statusSelector = input.getAttribute('data-face-status');
    const statusEl = statusSelector
        ? document.querySelector(statusSelector)
        : form?.querySelector('.face-check-status');

    let scanToken = 0;

    // Warm up the detector once the user shows intent to pick a photo
    const dropzone = input.closest('.photo-upload-dropzone');
    const warmUpTarget = dropzone || input;
    warmUpTarget.addEventListener('pointerdown', () => {
        getDetector().catch(() => {});
    }, { once: true, passive: true });

    if (form) {
        form.addEventListener('submit', (e) => {
            if (input.dataset.faceState === 'scanning') {
                e.preventDefault();
                setStatus(statusEl, 'scanning', 'Checking your photo for a clear human face…');
            }
        });
    }

    input.addEventListener('change', async () => {
        const myToken = ++scanToken;
        const file = input.files && input.files[0] ? input.files[0] : null;
        if (!file) {
            input.dataset.faceState = 'idle';
            setSubmitBusy(form, false);
            setStatus(statusEl, '', '');
            return;
        }

        if (file.type && !ALLOWED_MIME.has(file.type)) {
            input.dataset.faceState = 'rejected';
            clearRejectedSelection(input);
            setSubmitBusy(form, false);
            setStatus(statusEl, 'fail', 'Please select a JPG, PNG, or WEBP image.');
            return;
        }

        if (file.size > MAX_FILE_BYTES) {
            input.dataset.faceState = 'rejected';
            clearRejectedSelection(input);
            setSubmitBusy(form, false);
            setStatus(statusEl, 'fail', 'Photo exceeds the 4 MB limit. Please choose a smaller file.');
            return;
        }

        input.dataset.faceState = 'scanning';
        setSubmitBusy(form, true);
        setStatus(statusEl, 'scanning', 'Checking photo for a clear face…');

        try {
            const [detector, canvas] = await withTimeout(
                Promise.all([getDetector(), fileToScaledCanvas(file)]),
                MAX_WAIT_MS
            );

            if (myToken !== scanToken) return;

            const result = detector.detect(canvas);
            const passed = hasValidHumanFace(result?.detections, canvas.width, canvas.height);

            if (!passed) {
                input.dataset.faceState = 'rejected';
                clearRejectedSelection(input);
                setSubmitBusy(form, false);
                setStatus(
                    statusEl,
                    'fail',
                    'No clear human face detected. Please upload a clear front-facing photo of yourself (deities, idols, celebrities, objects, or very blurry photos are not allowed).'
                );
                return;
            }

            input.dataset.faceState = 'passed';
            setSubmitBusy(form, false);
            setStatus(statusEl, 'pass', '✓ Clear face detected — ready to upload.');
        } catch {
            if (myToken !== scanToken) return;
            // Fail open on slow network / offline / unsupported WebView
            input.dataset.faceState = 'passed';
            setSubmitBusy(form, false);
            setStatus(statusEl, 'pass', 'Photo ready to upload.');
        }
    });
}

document.querySelectorAll('input[type="file"][data-face-check="true"]').forEach(attachFaceCheck);
