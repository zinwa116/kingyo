import { lookupDisburseRecipient, focusAfterQrScan } from './disburse_lookup.js';

const toInputEl = document.getElementById('to_account_id');
const amountInputEl = document.getElementById('amount');
const memoInputEl = document.getElementById('disburse_memo');
const qrPayloadInputEl = document.getElementById('qr_payload');

let lockedMinAmount = 0;

const sanitizeMemo = (raw) =>
    String(raw ?? '').replace(/[\x00-\x1F\x7F]/g, '').trim().slice(0, 100);

const parsePositiveIntStr = (raw) => {
    const s = String(raw ?? '').trim();
    const n = Number(s);
    return /^[1-9][0-9]{0,12}$/.test(s) && Number.isSafeInteger(n) && n >= 1 && n <= 1_000_000_000_000 ? s : '';
};

const clearQrLock = () => {
    lockedMinAmount = 0;
    if (qrPayloadInputEl) qrPayloadInputEl.value = '';
    if (amountInputEl) amountInputEl.min = '1';
    if (memoInputEl) memoInputEl.readOnly = false;
};

toInputEl?.addEventListener('input', (e) => {
    if (e.isTrusted && qrPayloadInputEl && qrPayloadInputEl.value !== '') {
        clearQrLock();
    }
});

amountInputEl?.addEventListener('blur', () => {
    if (!amountInputEl || lockedMinAmount <= 0) return;
    const raw = amountInputEl.value.trim();
    if (raw === '') return;
    const val = Math.floor(Number(raw));
    if (!Number.isFinite(val) || val < lockedMinAmount) {
        amountInputEl.value = String(lockedMinAmount);
        amountInputEl.dispatchEvent(new Event('input'));
    }
});

const parseQrRaw = (trimmed) => {
    if (!trimmed.startsWith('{')) {
        if (!/^[1-9][0-9]{0,17}$/.test(trimmed)) {
            return { error: 'QRコードの口座番号が不正です。' };
        }
        return { acc: trimmed, amtStr: '', memo: '', minAmt: 0, payload: trimmed };
    }

    let parsed = null;
    try {
        parsed = JSON.parse(trimmed);
    } catch {
        return { error: 'QRコードのJSON形式が不正です。' };
    }

    if (!parsed || typeof parsed !== 'object' || parsed.v !== 1) {
        return { error: '未対応のQRコード形式です。' };
    }

    if (typeof parsed.sig !== 'string' || !/^[0-9a-f]{64}$/.test(parsed.sig)) {
        return { error: '署名のない不正なQRコードです。最新の受取QRを使用してください。' };
    }

    const acc = String(parsed.to ?? '').trim();
    if (!/^[1-9][0-9]{0,17}$/.test(acc)) {
        return { error: 'QRコードの口座番号が不正です。' };
    }

    let amtStr = '';
    let minAmt = 0;
    if (parsed.amt !== undefined && parsed.amt !== null && Number(parsed.amt) > 0 && String(parsed.amt).trim() !== '') {
        amtStr = parsePositiveIntStr(parsed.amt);
        if (!amtStr) {
            return { error: 'QRコードの金額データが不正です。' };
        }
        if (parsed.fix === 1) {
            minAmt = Number(amtStr);
        }
    }

    return {
        acc,
        amtStr,
        memo: sanitizeMemo(parsed.memo),
        minAmt,
        payload: trimmed,
    };
};

export const applyDisburseQrPayload = (raw, onSuccess) => {
    const status = document.getElementById('qr-scan-status');
    const trimmed = String(raw ?? '').trim();

    if (!toInputEl || !trimmed) return false;

    const result = parseQrRaw(trimmed);
    if (result.error) {
        if (status) status.textContent = result.error;
        return false;
    }

    clearQrLock();
    toInputEl.value = result.acc;
    if (qrPayloadInputEl) qrPayloadInputEl.value = result.payload;

    lockedMinAmount = result.minAmt;
    if (amountInputEl) {
        amountInputEl.min = lockedMinAmount > 0 ? String(lockedMinAmount) : '1';
        amountInputEl.value = result.amtStr;
        amountInputEl.dispatchEvent(new Event('input'));
    }

    if (memoInputEl) {
        memoInputEl.value = result.memo;
        memoInputEl.readOnly = result.memo !== '';
    }

    lookupDisburseRecipient(result.acc);
    focusAfterQrScan(result.amtStr !== '');
    onSuccess?.();
    return true;
};
