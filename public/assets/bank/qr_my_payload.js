const currencyUnit = () => document.body?.dataset?.currency || '円';

export const normalizeDigits = (raw) =>
    String(raw ?? '')
        .replace(/[０-９]/g, (ch) => String.fromCharCode(ch.charCodeAt(0) - 0xFEE0))
        .replace(/[,，、\s　]/g, '');

export const parseValidAmount = (raw) => {
    const s = normalizeDigits(raw);
    const n = Number(s);
    return /^[1-9][0-9]{0,12}$/.test(s) && Number.isSafeInteger(n) && n >= 1 && n <= 1_000_000_000_000 ? n : null;
};

export const sanitizeText = (raw, maxLen) =>
    String(raw ?? '').replace(/[\x00-\x1F\x7F]/g, '').trim().slice(0, maxLen);

const toAsciiSafeJson = (obj) =>
    JSON.stringify(obj).replace(/[^\x20-\x7E]/g, (ch) => `\\u${ch.charCodeAt(0).toString(16).padStart(4, '0')}`);

export const buildQrState = ({ acc, rawAmt, rawMemo, rawCatchcopy }) => {
    const unit = currencyUnit();
    const amt = parseValidAmount(rawAmt);
    const memo = sanitizeText(rawMemo, 50);
    const catchcopy = sanitizeText(rawCatchcopy, 40);

    if (!acc) {
        return { valid: false, error: '口座番号が取得できません。ページを再読み込みしてください。' };
    }
    if (rawAmt !== '' && amt === null) {
        return { valid: false, error: `金額は1${unit}以上の整数で入力してください（空欄ならお会計時入力になります）。` };
    }

    const hasAmt = amt !== null && amt > 0;
    const hasMemo = memo !== '';

    if (!hasAmt && !hasMemo) {
        return {
            valid: true,
            acc,
            amt: 0,
            memo: '',
            catchcopy,
            isFixed: false,
            qrText: acc,
            previewText: `受取口座：${acc} ／ 金額：お会計時に入力`,
        };
    }

    const qrText = toAsciiSafeJson({
        v: 1,
        to: acc,
        amt: hasAmt ? amt : 0,
        memo,
        fix: hasAmt ? 1 : 0,
    });

    const parts = [
        `受取口座：${acc}`,
        hasAmt ? `定価：${amt.toLocaleString()}${unit}（最低金額ロック）` : '金額：お会計時に入力',
        ...(hasMemo ? [`メモ：${memo}`] : []),
    ];

    return {
        valid: true,
        acc,
        amt: hasAmt ? amt : 0,
        memo,
        catchcopy,
        isFixed: hasAmt,
        qrText,
        previewText: parts.join(' ／ '),
    };
};

