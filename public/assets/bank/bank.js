(function () {
    'use strict';

    var btnToggle = document.getElementById('btn-toggle-qr');
    var balanceArea = document.getElementById('balance-area');
    var qrArea = document.getElementById('qr-area');
    var qrBox = document.getElementById('my-qr-box');
    var myNoEl = document.getElementById('my-account-no');
    var btnCopyAcc = document.getElementById('btn-copy-acc');
    var qrDrawn = false;

    function showCopiedFeedback(btn) {
        btn.textContent = 'コピー済';
        setTimeout(function () {
            btn.textContent = 'コピー';
        }, 2000);
    }

    function fallbackCopyText(text, btn) {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        try {
            if (document.execCommand('copy')) {
                showCopiedFeedback(btn);
            }
        } catch (e) {}
        document.body.removeChild(ta);
    }

    if (btnCopyAcc && myNoEl) {
        btnCopyAcc.addEventListener('click', function () {
            var accText = myNoEl.textContent.trim();
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(accText).then(function () {
                    showCopiedFeedback(btnCopyAcc);
                }).catch(function () {
                    fallbackCopyText(accText, btnCopyAcc);
                });
            } else {
                fallbackCopyText(accText, btnCopyAcc);
            }
        });
    }

    if (btnToggle && balanceArea && qrArea) {
        btnToggle.addEventListener('click', function () {
            var showQr = qrArea.hasAttribute('hidden');
            balanceArea.toggleAttribute('hidden', showQr);
            qrArea.toggleAttribute('hidden', !showQr);
            btnToggle.setAttribute('aria-expanded', showQr ? 'true' : 'false');
            btnToggle.textContent = showQr ? '残高を表示する（QRコードを隠す）' : '受取用QRコードを表示（残高を隠す）';
            if (showQr && !qrDrawn && qrBox && myNoEl && typeof window.QRCode === 'function') {
                new window.QRCode(qrBox, { text: myNoEl.textContent.trim(), width: 180, height: 180 });
                qrDrawn = true;
            }
        });
    }

    var toInput = document.getElementById('to_account_id');
    var btnScan = document.getElementById('btn-scan-qr');
    var btnClose = document.getElementById('btn-close-scan');
    var panel = document.getElementById('scan-qr-panel');
    var video = document.getElementById('qr-video');
    var status = document.getElementById('qr-scan-status');
    var stream = null;
    var scanning = false;
    var canvas = null;
    var ctx = null;

    function stopScan() {
        scanning = false;
        if (stream) {
            stream.getTracks().forEach(function (t) { t.stop(); });
            stream = null;
        }
        if (video) {
            video.srcObject = null;
        }
        if (panel) {
            panel.setAttribute('hidden', '');
        }
        if (btnScan) {
            btnScan.setAttribute('aria-expanded', 'false');
        }
    }

    function applyScannedPayload(raw) {
        var trimmed = String(raw || '').trim();
        if (/^[1-9][0-9]{0,17}$/.test(trimmed) && toInput) {
            toInput.value = trimmed;
            toInput.dispatchEvent(new Event('input'));
            stopScan();
            return true;
        }
        return false;
    }

    function scanLoopJsQr() {
        if (!scanning || !video) {
            return;
        }
        if (video.readyState === video.HAVE_ENOUGH_DATA && video.videoWidth > 0 && video.videoHeight > 0) {
            if (!canvas) {
                canvas = document.createElement('canvas');
                ctx = canvas.getContext('2d', { willReadFrequently: true });
            }
            canvas.width = video.videoWidth;
            canvas.height = video.videoHeight;
            if (ctx) {
                ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
                var imgData = ctx.getImageData(0, 0, canvas.width, canvas.height);
                var code = window.jsQR(imgData.data, imgData.width, imgData.height, { inversionAttempts: 'dontInvert' });
                if (code && applyScannedPayload(code.data)) {
                    return;
                }
            }
        }
        requestAnimationFrame(scanLoopJsQr);
    }

    function scanLoopNative(detector) {
        if (!scanning || !video) {
            return;
        }
        detector.detect(video).then(function (codes) {
            if (codes && codes.length > 0 && applyScannedPayload(codes[0].rawValue)) {
                return;
            }
            requestAnimationFrame(function () { scanLoopNative(detector); });
        }).catch(function () {
            requestAnimationFrame(function () { scanLoopNative(detector); });
        });
    }

    if (btnScan && panel && video) {
        btnScan.addEventListener('click', function () {
            var hasNative = ('BarcodeDetector' in window);
            var hasJsQr = (typeof window.jsQR === 'function');
            panel.removeAttribute('hidden');
            btnScan.setAttribute('aria-expanded', 'true');
            if ((!hasNative && !hasJsQr) || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                if (status) { status.textContent = 'お使いのブラウザはカメラQR読取に未対応です。番号を直接入力してください。'; }
                return;
            }
            if (status) { status.textContent = 'カメラを起動しています...'; }
            navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } }).then(function (s) {
                if (panel.hasAttribute('hidden')) {
                    s.getTracks().forEach(function (t) { t.stop(); });
                    return;
                }
                stream = s;
                video.srcObject = s;
                var playPromise = video.play();
                if (playPromise && typeof playPromise.catch === 'function') {
                    playPromise.catch(function () {});
                }
                scanning = true;
                if (status) { status.textContent = 'QRコードをカメラに映してください'; }
                if (hasNative) {
                    scanLoopNative(new window.BarcodeDetector({ formats: ['qr_code'] }));
                } else {
                    scanLoopJsQr();
                }
            }).catch(function () {
                if (status) { status.textContent = 'カメラの使用が許可されませんでした。'; }
            });
        });
    }

    if (btnClose) {
        btnClose.addEventListener('click', stopScan);
    }

    window.addEventListener('pagehide', stopScan);
    document.addEventListener('visibilitychange', function () {
        if (document.hidden && scanning) {
            stopScan();
        }
    });
})();
