import './home_widgets.js?v=1';
import { applyScannedPayload } from './qr_scan_payload.js?v=1';

const btnScan = document.getElementById('btn-scan-qr');
const btnClose = document.getElementById('btn-close-scan');
const panel = document.getElementById('scan-qr-panel');
const video = document.getElementById('qr-video');
const status = document.getElementById('qr-scan-status');
const qrTextInput = document.getElementById('qr-text-input');
const btnApplyQrText = document.getElementById('btn-apply-qr-text');

let stream = null;
let scanning = false;
let canvas = null;
let ctx = null;

const stopScan = () => {
    scanning = false;
    stream?.getTracks().forEach((track) => track.stop());
    stream = null;
    if (video) video.srcObject = null;
    panel?.setAttribute('hidden', '');
    btnScan?.setAttribute('aria-expanded', 'false');
};

const scanLoopJsQr = () => {
    if (!scanning || !video) return;
    if (video.readyState === video.HAVE_ENOUGH_DATA && video.videoWidth > 0) {
        if (!canvas) {
            canvas = document.createElement('canvas');
            ctx = canvas.getContext('2d', { willReadFrequently: true });
        }
        canvas.width = video.videoWidth;
        canvas.height = video.videoHeight;
        if (ctx) {
            ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
            const img = ctx.getImageData(0, 0, canvas.width, canvas.height);
            const code = window.jsQR(img.data, img.width, img.height, { inversionAttempts: 'dontInvert' });
            if (code && applyScannedPayload(code.data, stopScan)) return;
        }
    }
    requestAnimationFrame(scanLoopJsQr);
};

const scanLoopNative = async (detector) => {
    if (!scanning || !video) return;
    try {
        const codes = await detector.detect(video);
        if (codes?.length > 0 && applyScannedPayload(codes[0].rawValue, stopScan)) return;
    } catch {
        // フレーム検出エラー時は次フレームへ継続
    }
    requestAnimationFrame(() => scanLoopNative(detector));
};

if (btnScan && panel && video) {
    btnScan.addEventListener('click', async () => {
        const hasNative = 'BarcodeDetector' in window;
        const hasJsQr = typeof window.jsQR === 'function';
        panel.removeAttribute('hidden');
        btnScan.setAttribute('aria-expanded', 'true');

        if ((!hasNative && !hasJsQr) || !navigator.mediaDevices?.getUserMedia) {
            if (status) status.textContent = 'カメラ未対応のため、下の入力欄からQR文字列を貼り付けてください。';
            return;
        }

        if (status) status.textContent = 'カメラを起動しています...';
        try {
            const s = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
            if (panel.hasAttribute('hidden')) {
                s.getTracks().forEach((track) => track.stop());
                return;
            }
            stream = s;
            video.srcObject = s;
            await video.play().catch(() => {});
            scanning = true;
            if (status) status.textContent = 'QRコードをカメラに映してください';
            if (hasNative) scanLoopNative(new window.BarcodeDetector({ formats: ['qr_code'] }));
            else scanLoopJsQr();
        } catch {
            if (status) status.textContent = 'カメラが使用できないため、下の入力欄からQR文字列を貼り付けてください。';
        }
    });
}

btnApplyQrText?.addEventListener('click', () => applyScannedPayload(qrTextInput?.value, stopScan));
btnClose?.addEventListener('click', stopScan);
window.addEventListener('pagehide', stopScan);
document.addEventListener('visibilitychange', () => {
    if (document.hidden && scanning) stopScan();
});

