import { sanitizeText, setMinPriceLock, setItemDisplayMode, syncCombinedMemo } from './payment_lock.js';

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
        memo: sanitizeText(parsed.memo, 60),
        minAmt,
        payload: trimmed,
    };
};

export const applyScannedPayload = (raw, onSuccess) => {
    const toInput = document.getElementById('to_account_id');
    const amountInput = document.getElementById('amount');
    const qrPayloadInput = document.getElementById('qr_payload');
    const status = document.getElementById('qr-scan-status');
    const trimmed = String(raw ?? '').trim();

    if (!toInput || !trimmed) return false;

    const result = parseQrRaw(trimmed);
    if (result.error) {
        if (status) status.textContent = result.error;
        return false;
    }

    toInput.value = result.acc;
    if (qrPayloadInput) qrPayloadInput.value = result.payload;
    if (amountInput) amountInput.value = result.amtStr;
    setMinPriceLock(result.minAmt);
    setItemDisplayMode(result.memo !== '', result.memo);
    syncCombinedMemo();

    toInput.dispatchEvent(new Event('input'));
    onSuccess?.();
    return true;
};
