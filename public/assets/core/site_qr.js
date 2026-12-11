const modal = document.getElementById('site-qr-modal');
const qrBox = document.getElementById('site-qr-box');
const urlBox = document.getElementById('site-qr-url');
const copyBtn = document.getElementById('btn-copy-site-qr');
const closeBtn = document.getElementById('btn-close-site-qr');

if (modal && qrBox && urlBox && closeBtn) {
    const siteUrl = `${window.location.origin}${window.location.pathname.replace(/\/[^\/]*$/, '/')}`;

    const openSiteQr = (e) => {
        e?.preventDefault();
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
        modal.removeAttribute('hidden');
    };

    const closeSiteQr = () => {
        modal.setAttribute('hidden', '');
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

    document.addEventListener('click', (e) => {
        if (e.target instanceof Element && e.target.closest('.site-logo-link, .auth-logo')) {
            openSiteQr(e);
        }
    });

    copyBtn?.addEventListener('click', copySiteUrl);
    closeBtn.addEventListener('click', closeSiteQr);

    modal.addEventListener('click', (e) => {
        if (e.target === modal) {
            closeSiteQr();
        }
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && !modal.hasAttribute('hidden')) {
            closeSiteQr();
        }
    });
}
