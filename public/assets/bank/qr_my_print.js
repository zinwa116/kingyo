import { sanitizeText } from './qr_my_payload.js';

const currencyUnit = () => document.body?.dataset?.currency || '円';

export const renderQrToElement = (container, text, size) => {
    if (!container) return;
    container.innerHTML = '';

    if (typeof window.QRCode !== 'function') {
        container.textContent = `QRライブラリ未読込（データ：${text}）`;
        return;
    }

    const level = window.QRCode.CorrectLevel?.L ?? 1;
    try {
        new window.QRCode(container, {
            text,
            width: size,
            height: size,
            colorDark: '#0f172a',
            colorLight: '#ffffff',
            correctLevel: level,
        });
    } catch (e) {
        container.textContent = `QR生成エラー：${e?.message ?? '生成に失敗しました'}`;
    }
};

const updatePrintElements = (state, latestCatchcopy) => {
    const printMemoEl = document.getElementById('print-memo');
    const printAmountEl = document.getElementById('print-amount');
    const printCatchcopyEl = document.getElementById('print-catchcopy');

    if (printMemoEl) {
        printMemoEl.textContent = state.memo;
        printMemoEl.classList.toggle('hidden', state.memo === '');
    }

    if (printAmountEl) {
        const scanEn = printAmountEl.querySelector('.print-scan-en');
        const scanJa = printAmountEl.querySelector('.print-scan-ja');
        const fixedEl = printAmountEl.querySelector('.print-fixed-amount');
        const isFixed = state.isFixed && state.amt > 0;

        scanEn?.classList.toggle('hidden', isFixed);
        scanJa?.classList.toggle('hidden', isFixed);
        if (fixedEl) {
            fixedEl.textContent = isFixed ? `${state.amt.toLocaleString()}${currencyUnit()}` : '';
            fixedEl.classList.toggle('hidden', !isFixed);
        }
    }

    if (printCatchcopyEl) {
        printCatchcopyEl.textContent = latestCatchcopy;
        printCatchcopyEl.classList.toggle('hidden', latestCatchcopy === '');
    }
};

export const printQrSheet = (state, rawCatchcopy) => {
    const latestCatchcopy = sanitizeText(rawCatchcopy, 40);
    updatePrintElements(state, latestCatchcopy);

    const printQrBox = document.getElementById('print-qr-box');
    renderQrToElement(printQrBox, state.qrText, 360);

    requestAnimationFrame(() => {
        requestAnimationFrame(() => {
            window.print();
        });
    });
};
