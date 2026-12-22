const modal = document.getElementById('site-qr-modal');
const qrBox = document.getElementById('site-qr-box');
const urlBox = document.getElementById('site-qr-url');
const copyBtn = document.getElementById('btn-copy-site-qr');

if (modal && qrBox && urlBox) {
    const siteUrl = `${window.location.origin}${window.location.pathname.replace(/\/[^\/]*$/, '/')}`;

    const renderSiteQr = () => {
        if (window.location.hash !== '#site-qr-modal') {
            return;
        }
        urlBox.textContent = siteUrl;
        qrBox.innerHTML = '';

        if (typeof window.QRCode === 'function') {
            const level = window.QRCode.CorrectLevel?.L ?? 1;
            new window.QRCode(qrBox, {
                text: siteUrl,
                width: 240,
                height: 240,
                colorDark: '#0f172a',
                colorLight: '#ffffff',
                correctLevel: level,
            });
        }

        if (copyBtn) {
            copyBtn.textContent = 'URLをコピーする';
        }
    };

    const copySiteUrl = async () => {
        if (!navigator.clipboard?.writeText || !copyBtn) {
            return;
        }
        try {
            await navigator.clipboard.writeText(siteUrl);
            copyBtn.textContent = 'コピーしました';
            setTimeout(() => {
                copyBtn.textContent = 'URLをコピーする';
            }, 2000);
        } catch {
            // クリップボード書き込み失敗時は何もしない
        }
    };

    window.addEventListener('hashchange', renderSiteQr);
    renderSiteQr();
    copyBtn?.addEventListener('click', copySiteUrl);
}
