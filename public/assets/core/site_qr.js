'use strict';

document.addEventListener('DOMContentLoaded', function () {
    var logoTargets = document.querySelectorAll('.site-logo-link, .auth-logo');
    var modal = document.getElementById('site-qr-modal');
    var qrBox = document.getElementById('site-qr-box');
    var urlBox = document.getElementById('site-qr-url');
    var copyBtn = document.getElementById('btn-copy-site-qr');
    var closeBtn = document.getElementById('btn-close-site-qr');

    if (!modal || !qrBox || !urlBox || !closeBtn || logoTargets.length === 0) {
        return;
    }

    var siteUrl = window.location.origin + window.location.pathname.replace(/\/[^\/]*$/, '/');

    function openSiteQr(e) {
        e.preventDefault();
        urlBox.textContent = siteUrl;
        qrBox.innerHTML = '';
        if (typeof window.QRCode === 'function') {
            new window.QRCode(qrBox, { text: siteUrl, width: 190, height: 190, colorDark: '#1e293b', colorLight: '#ffffff' });
        }
        if (copyBtn) {
            copyBtn.textContent = 'URLをコピーする';
        }
        modal.removeAttribute('hidden');
    }

    function closeSiteQr() {
        modal.setAttribute('hidden', '');
    }

    function copySiteUrl() {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(siteUrl).then(function () {
                copyBtn.textContent = 'コピーしました';
                setTimeout(function () {
                    copyBtn.textContent = 'URLをコピーする';
                }, 2000);
            });
        }
    }

    for (var i = 0; i < logoTargets.length; i++) {
        logoTargets[i].style.cursor = 'pointer';
        logoTargets[i].addEventListener('click', openSiteQr);
    }

    if (copyBtn) {
        copyBtn.addEventListener('click', copySiteUrl);
    }
    closeBtn.addEventListener('click', closeSiteQr);
    modal.addEventListener('click', function (e) {
        if (e.target === modal) {
            closeSiteQr();
        }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !modal.hasAttribute('hidden')) {
            closeSiteQr();
        }
    });
});
