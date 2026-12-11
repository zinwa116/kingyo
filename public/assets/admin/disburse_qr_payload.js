import { lookupDisburseRecipient, focusAfterQrScan } from './disburse_lookup.js?v=1';

const sanitizeMemo = (raw) =>
    String(raw ?? '').replace(/[\x00-\x1F\x7F]/g, '').trim().slice(0, 100);

const parsePositiveIntStr = (raw) => {
    const s = String(raw ?? '').trim();
    const n = Number(s);
    return /^[1-9][0-9]{0,12}$/.test(s) && Number.isSafeInteger(n) && n >= 1 && n <= 1_000_000_000_000 ? s : '';
};

const parseQrRaw = (trimmed) => {
    if (!trimmed.startsWith('{')) {
        if (!/^[1-9][0-9]{0,17}$/.test(trimmed)) {
            return { error: 'QRコードの口座番号が不正です。' };
        }
        return { acc: trimmed, amtStr: '', memo: '' };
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

    const acc = String(parsed.to ?? '').trim();
    if (!/^[1-9][0-9]{0,17}$/.test(acc)) {
        return { error: 'QRコードの口座番号が不正です。' };
    }

    let amtStr = '';
    if (parsed.amt !== undefined && parsed.amt !== null && Number(parsed.amt) > 0 && String(parsed.amt).trim() !== '') {
        amtStr = parsePositiveIntStr(parsed.amt);
        if (!amtStr) {
            return { error: 'QRコードの金額データが不正です。' };
        }
    }

    return { acc, amtStr, memo: sanitizeMemo(parsed.memo) };
};

export const applyDisburseQrPayload = (raw, onSuccess) => {
    const toInput = document.getElementById('to_account_id');
    const amountInput = document.getElementById('amount');
    const memoInput = document.getElementById('disburse_memo');
    const status = document.getElementById('qr-scan-status');
    const qrTextInput = document.getElementById('qr-text-input');
    const trimmed = String(raw ?? '').trim();

    if (!toInput || !trimmed) return false;

    const result = parseQrRaw(trimmed);
    if (result.error) {
        if (status) status.textContent = result.error;
        return false;
    }

    toInput.value = result.acc;
    if (amountInput) {
        amountInput.value = result.amtStr;
        amountInput.dispatchEvent(new Event('input'));
    }
    if (memoInput && result.memo !== '') {
        memoInput.value = result.memo;
    }

    lookupDisburseRecipient(result.acc);
    focusAfterQrScan(result.amtStr !== '');
    if (qrTextInput) qrTextInput.value = '';
    onSuccess?.();
    return true;
};
