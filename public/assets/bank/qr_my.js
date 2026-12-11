import { bindAmountPreview } from '../core/form_input_helpers.js?v=1';
import { normalizeDigits, parseValidAmount, buildQrState } from './qr_my_payload.js?v=1';
import { renderQrToElement, printQrSheet } from './qr_my_print.js?v=1';

const myNoEl = document.getElementById('my-account-no');
const btnCopyAcc = document.getElementById('btn-copy-acc');
const qrAmountEl = document.getElementById('qr-amount');
const qrCommaPreview = document.getElementById('qr-amount-comma-preview');
const qrMemoEl = document.getElementById('qr-memo');
const qrCatchcopyEl = document.getElementById('qr-catchcopy');
const btnGenerateQr = document.getElementById('btn-generate-qr');
const btnResetQr = document.getElementById('btn-reset-qr');
const qrErrorEl = document.getElementById('my-qr-error');
const qrResultArea = document.getElementById('qr-result-area');
const qrBox = document.getElementById('my-qr-box');
const qrPreview = document.getElementById('my-qr-preview');
const btnPrintQr = document.getElementById('btn-print-qr');

let confirmedState = null;

const updateCommaPreview = bindAmountPreview(qrAmountEl, qrCommaPreview);

qrAmountEl?.addEventListener('blur', () => {
    const normalized = normalizeDigits(qrAmountEl.value);
    if (normalized !== '' && parseValidAmount(normalized) !== null) {
        qrAmountEl.value = normalized;
    }
    updateCommaPreview();
});

btnCopyAcc?.addEventListener('click', async () => {
    const txt = (myNoEl?.textContent ?? '').trim();
    if (!txt || !navigator.clipboard?.writeText) return;
    try {
        await navigator.clipboard.writeText(txt);
        btnCopyAcc.textContent = 'コピー済';
        setTimeout(() => { btnCopyAcc.textContent = 'コピー'; }, 2000);
    } catch {
        // コピー失敗時は何もしない
    }
});

const getCurrentState = () => buildQrState({
    acc: (myNoEl?.textContent ?? '').trim(),
    rawAmt: normalizeDigits(qrAmountEl?.value ?? ''),
    rawMemo: qrMemoEl?.value ?? '',
    rawCatchcopy: qrCatchcopyEl?.value ?? '',
});

btnGenerateQr?.addEventListener('click', () => {
    const state = getCurrentState();
    if (!state.valid) {
        confirmedState = null;
        if (qrErrorEl) {
            qrErrorEl.textContent = state.error;
            qrErrorEl.removeAttribute('hidden');
        }
        qrResultArea?.setAttribute('hidden', '');
        return;
    }

    if (qrAmountEl && state.amt > 0) {
        qrAmountEl.value = String(state.amt);
        updateCommaPreview();
    }

    confirmedState = state;
    if (qrErrorEl) {
        qrErrorEl.textContent = '';
        qrErrorEl.setAttribute('hidden', '');
    }
    qrResultArea?.removeAttribute('hidden');
    if (qrPreview) qrPreview.textContent = state.previewText;
    renderQrToElement(qrBox, state.qrText, 240);
});

btnResetQr?.addEventListener('click', () => {
    confirmedState = null;
    if (qrAmountEl) qrAmountEl.value = '';
    updateCommaPreview();
    if (qrMemoEl) qrMemoEl.value = '';
    if (qrCatchcopyEl) qrCatchcopyEl.value = '';
    if (qrErrorEl) {
        qrErrorEl.textContent = '';
        qrErrorEl.setAttribute('hidden', '');
    }
    qrResultArea?.setAttribute('hidden', '');
    if (qrBox) qrBox.innerHTML = '';
    if (qrPreview) qrPreview.textContent = '';
    qrAmountEl?.focus();
});

btnPrintQr?.addEventListener('click', () => {
    const state = confirmedState ?? getCurrentState();
    if (!state.valid) {
        alert(state.error ?? '先にQRコードを作成してください。');
        return;
    }
    printQrSheet(state, qrCatchcopyEl?.value ?? '');
});
