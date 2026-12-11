import { resetPaymentLocks } from './payment_lock.js?v=1';

const toInput = document.getElementById('to_account_id');
const amountInput = document.getElementById('amount');
const preview = document.getElementById('recipient-name-preview');
const btnCloseReceipt = document.getElementById('btn-close-receipt');
const receiptCard = document.getElementById('digital-receipt-card');

let timer = null;
let activeController = null;
let reqSeq = 0;

btnCloseReceipt?.addEventListener('click', () => receiptCard?.remove());

const resolveBasePath = () => {
    const action = toInput?.closest('form')?.getAttribute('action') ?? '';
    return action.endsWith('/home')
        ? action.slice(0, -5)
        : window.location.pathname.replace(/\/(home|receive|passbook)\/?$/, '');
};

const setPreview = (text = '', state = '') => {
    if (!preview) return;
    preview.textContent = text;
    preview.className = state ? `recipient-preview ${state}` : 'recipient-preview';
    toInput?.classList.toggle('mb-0', text !== '');
};

const abortInFlight = () => {
    activeController?.abort();
    activeController = null;
};

const lookupRecipient = async (idStr) => {
    if (!preview) return;
    const trimmed = String(idStr ?? '').trim();
    abortInFlight();

    if (!/^[1-9][0-9]{0,17}$/.test(trimmed)) {
        reqSeq += 1;
        setPreview();
        return;
    }

    const currentSeq = ++reqSeq;
    const controller = new AbortController();
    activeController = controller;
    const url = `${resolveBasePath()}/lookup_recipient?id=${encodeURIComponent(trimmed)}`;

    try {
        const res = await fetch(url, { credentials: 'same-origin', signal: controller.signal });
        const data = await res.json().catch(() => null);

        if (currentSeq !== reqSeq || (toInput && toInput.value.trim() !== trimmed)) return;
        activeController = null;

        if (res.ok && data?.ok) {
            setPreview(`受取人：${data.nickname} 様`, 'ok');
        } else if (res.status === 401 || res.status === 403) {
            setPreview('ログイン状態を確認してください。', 'err');
        } else {
            setPreview(data?.error ?? '該当する口座が見つかりません。', 'err');
        }
    } catch (err) {
        if (err?.name === 'AbortError' || currentSeq !== reqSeq) return;
        activeController = null;
        setPreview('口座照会中に通信エラーが発生しました。', 'err');
    }
};

if (toInput) {
    toInput.addEventListener('input', () => {
        clearTimeout(timer);
        if (!/^[1-9][0-9]{0,17}$/.test(toInput.value.trim())) {
            abortInFlight();
            reqSeq += 1;
            setPreview();
            return;
        }
        timer = setTimeout(() => lookupRecipient(toInput.value), 300);
    });

    const initialVal = toInput.value.trim();
    if (/^[1-9][0-9]{0,17}$/.test(initialVal)) {
        lookupRecipient(initialVal);
        amountInput?.focus();
    }
}

document.addEventListener('click', (e) => {
    const btn = e.target instanceof Element ? e.target.closest('.btn-resend') : null;
    if (!btn || !toInput || btn.tagName === 'A') return;

    clearTimeout(timer);
    const cpId = (btn.getAttribute('data-cp-id') ?? '').trim();
    toInput.value = cpId;
    resetPaymentLocks();
    lookupRecipient(cpId);
    toInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
    amountInput?.focus();
});
