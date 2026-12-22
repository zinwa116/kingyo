import { bindAmountPreview } from '../core/form_input_helpers.js';
import { normalizeDigits, parseValidAmount, buildQrState } from './qr_my_payload.js';
import { renderQrToElement, printQrSheet } from './qr_my_print.js';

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

const resolveSignEndpoint = () => {
    const base = (document.body?.dataset?.basePath ?? '').replace(/\/+$/, '');
    return `${base}/qr-sign`;
};

const fetchSignedQrText = async (state) => {
    const csrfToken = document.querySelector('input[name="csrf_token"]')?.value
        ?? document.body?.dataset?.csrfToken
        ?? '';
    const body = new URLSearchParams();
    body.set('csrf_token', csrfToken);
    body.set('amt', String(state.amt));
    body.set('memo', state.memo);

    const res = await fetch(resolveSignEndpoint(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
        body: body.toString(),
        credentials: 'same-origin',
    });
    const data = await res.json();
    if (!res.ok || !data?.ok || typeof data.qr_text !== 'string') {
        throw new Error(data?.error ?? 'QRコードの署名発行に失敗しました。');
    }
    return data.qr_text;
};

const showQrError = (message) => {
    confirmedState = null;
    if (qrErrorEl) {
        qrErrorEl.textContent = message;
        qrErrorEl.removeAttribute('hidden');
    }
    qrResultArea?.setAttribute('hidden', '');
};

const buildSignedState = async () => {
    const state = buildQrState({
        acc: (myNoEl?.textContent ?? '').trim(),
        rawAmt: normalizeDigits(qrAmountEl?.value ?? ''),
        rawMemo: qrMemoEl?.value ?? '',
        rawCatchcopy: qrCatchcopyEl?.value ?? '',
    });
    if (!state.valid) return state;
    if (state.amt === 0 && state.memo === '') return state;

    const signedText = await fetchSignedQrText(state);
    return { ...state, qrText: signedText };
};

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

btnGenerateQr?.addEventListener('click', async () => {
    btnGenerateQr.disabled = true;
    try {
        const state = await buildSignedState();
        if (!state.valid) {
            showQrError(state.error);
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
    } catch (err) {
        showQrError(err instanceof Error ? err.message : 'QRコードの作成に失敗しました。');
    } finally {
        btnGenerateQr.disabled = false;
    }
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

btnPrintQr?.addEventListener('click', async () => {
    if (confirmedState && confirmedState.valid) {
        printQrSheet(confirmedState, qrCatchcopyEl?.value ?? '');
        return;
    }
    try {
        const state = await buildSignedState();
        if (!state.valid) {
            alert(state.error ?? '先にQRコードを作成してください。');
            return;
        }
        confirmedState = state;
        printQrSheet(state, qrCatchcopyEl?.value ?? '');
    } catch (err) {
        alert(err instanceof Error ? err.message : 'QRコードの作成に失敗しました。');
    }
});
