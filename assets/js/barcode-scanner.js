/**
 * Domo - Lettore Codici a Barre EAN da Fotocamera 100% Locale (Zero CDN Esterni).
 *
 * Strategia CSP-safe ('self' only) e funzionante anche offline:
 * 1. Usa la Web BarcodeDetector API nativa quando supportata dal browser.
 * 2. Fallback automatico sul decoder locale assets/js/vendor/barcode-ean-decoder.min.js
 *    (zero richieste esterne, decodifica EAN-13 / EAN-8 da frame canvas).
 * 3. Inserimento manuale EAN sempre disponibile nel medesimo modale.
 */
(function () {
    'use strict';

    let activeStream = null;
    let scanRaf = null;
    let currentCallback = null;
    let localDecoderPromise = null;
    let scanCanvas = null;

    function loadLocalDecoder() {
        if (window.DomoLocalEanDecoder) {
            return Promise.resolve(window.DomoLocalEanDecoder);
        }
        if (localDecoderPromise) {
            return localDecoderPromise;
        }
        localDecoderPromise = new Promise((resolve, reject) => {
            const s = document.createElement('script');
            s.src = window.Domo ? window.Domo.url('assets/js/vendor/barcode-ean-decoder.min.js') : './assets/js/vendor/barcode-ean-decoder.min.js';
            s.async = true;
            s.onload = () => resolve(window.DomoLocalEanDecoder);
            s.onerror = () => reject(new Error('Impossibile caricare il decoder EAN locale.'));
            document.head.appendChild(s);
        });
        return localDecoderPromise;
    }

    function ensureModal() {
        let backdrop = document.getElementById('domoBarcodeModal');
        if (backdrop) return backdrop;

        backdrop = document.createElement('div');
        backdrop.id = 'domoBarcodeModal';
        backdrop.className = 'modal-backdrop';
        backdrop.hidden = true;
        backdrop.innerHTML = `
            <div class="modal" role="dialog" aria-modal="true" aria-labelledby="barcodeModalTitle">
                <div class="modal-header">
                    <h3 id="barcodeModalTitle">Scansiona codice a barre (EAN)</h3>
                    <button type="button" class="icon-btn" id="barcodeCloseBtn" aria-label="Chiudi">&times;</button>
                </div>
                <div class="stack-md">
                    <div class="scanner-stage" id="barcodeStage">
                        <video id="barcodeVideo" playsinline muted hidden></video>
                        <div class="scanner-guide" aria-hidden="true"></div>
                    </div>
                    <p class="muted" id="barcodeStatus" style="font-size:0.86rem;">Avvio fotocamera...</p>
                    <form id="barcodeManualForm" class="toolbar-group" style="width:100%;">
                        <input id="barcodeManualInput" type="text" inputmode="numeric" pattern="[0-9]*"
                               placeholder="Oppure digita EAN (es. 8001234567890)"
                               class="input-inline" style="flex:1;">
                        <button type="submit" class="btn btn-primary">Cerca EAN</button>
                    </form>
                </div>
            </div>
        `;
        document.body.appendChild(backdrop);

        backdrop.querySelector('#barcodeCloseBtn').addEventListener('click', close);
        backdrop.addEventListener('click', (ev) => {
            if (ev.target === backdrop) close();
        });
        backdrop.querySelector('#barcodeManualForm').addEventListener('submit', (ev) => {
            ev.preventDefault();
            const val = (backdrop.querySelector('#barcodeManualInput').value || '').replace(/\D+/g, '');
            if (val.length < 6) {
                window.Domo && window.Domo.toast('Inserisci almeno 6 cifre EAN.', 'warning');
                return;
            }
            handleResult(val);
        });

        return backdrop;
    }

    function setStatus(msg) {
        const el = document.getElementById('barcodeStatus');
        if (el) el.textContent = msg;
    }

    function stopCamera() {
        if (scanRaf) {
            cancelAnimationFrame(scanRaf);
            scanRaf = null;
        }
        if (activeStream) {
            activeStream.getTracks().forEach((t) => t.stop());
            activeStream = null;
        }
        const video = document.getElementById('barcodeVideo');
        if (video) {
            video.srcObject = null;
            video.hidden = true;
        }
    }

    function handleResult(rawCode) {
        const clean = String(rawCode || '').replace(/\D+/g, '');
        if (clean.length < 6) return;
        if (navigator.vibrate) {
            try { navigator.vibrate(60); } catch (e) {}
        }
        const cb = currentCallback;
        close();
        if (typeof cb === 'function') {
            cb(clean);
        }
    }

    async function startCameraStream() {
        const video = document.getElementById('barcodeVideo');
        activeStream = await navigator.mediaDevices.getUserMedia({
            video: {
                facingMode: { ideal: 'environment' },
                width: { ideal: 1280 },
                height: { ideal: 720 },
            },
            audio: false,
        });
        video.srcObject = activeStream;
        video.hidden = false;
        await video.play();
        return video;
    }

    async function startNativeDetector() {
        const video = await startCameraStream();
        const detector = new window.BarcodeDetector({
            formats: ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128'],
        });
        setStatus('Inquadra il codice a barre dentro il riquadro (motore nativo).');

        const tick = async () => {
            if (!activeStream) return;
            try {
                if (video.readyState >= 2) {
                    const codes = await detector.detect(video);
                    if (codes && codes.length > 0 && codes[0].rawValue) {
                        handleResult(codes[0].rawValue);
                        return;
                    }
                }
            } catch (e) {}
            scanRaf = requestAnimationFrame(tick);
        };
        scanRaf = requestAnimationFrame(tick);
    }

    async function startLocalCanvasFallback() {
        const decoder = await loadLocalDecoder();
        const video = await startCameraStream();
        if (!scanCanvas) {
            scanCanvas = document.createElement('canvas');
        }
        const ctx = scanCanvas.getContext('2d', { willReadFrequently: true });
        setStatus('Inquadra il codice a barre EAN ben illuminato dentro il riquadro (decoder locale).');

        let lastScanTs = 0;
        const tick = (ts) => {
            if (!activeStream) return;
            if (video.readyState >= 2 && ts - lastScanTs > 140) {
                lastScanTs = ts;
                const vw = video.videoWidth || 640;
                const vh = video.videoHeight || 480;
                const targetW = Math.min(640, vw);
                const targetH = Math.round((vh / vw) * targetW);
                if (scanCanvas.width !== targetW || scanCanvas.height !== targetH) {
                    scanCanvas.width = targetW;
                    scanCanvas.height = targetH;
                }
                try {
                    ctx.drawImage(video, 0, 0, targetW, targetH);
                    const code = decoder.decodeCanvas(scanCanvas);
                    if (code) {
                        handleResult(code);
                        return;
                    }
                } catch (e) {}
            }
            scanRaf = requestAnimationFrame(tick);
        };
        scanRaf = requestAnimationFrame(tick);
    }

    async function open(options = {}) {
        currentCallback = options.onDetected || null;
        const backdrop = ensureModal();
        const manualInput = backdrop.querySelector('#barcodeManualInput');
        if (manualInput) manualInput.value = '';
        backdrop.hidden = false;

        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            setStatus('Fotocamera non disponibile in questo browser (usa HTTPS su smartphone o inserisci l\'EAN qui sotto).');
            return;
        }

        try {
            if ('BarcodeDetector' in window) {
                await startNativeDetector();
            } else {
                await startLocalCanvasFallback();
            }
        } catch (err) {
            setStatus('Impossibile avviare la fotocamera: ' + (err && err.message ? err.message : 'permesso negato') + '. Puoi digitare l\'EAN manualmente.');
        }
    }

    function close() {
        stopCamera();
        const backdrop = document.getElementById('domoBarcodeModal');
        if (backdrop) backdrop.hidden = true;
        currentCallback = null;
    }

    window.DomoBarcodeScanner = {
        open,
        close,
    };
})();
