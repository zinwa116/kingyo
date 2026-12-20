const toInput = document.getElementById('to_account_id');
const amountInput = document.getElementById('amount');
const preview = document.getElementById('recipient-name-preview');

let timer = null;
let activeController = null;
let reqSeq = 0;

const resolveBasePath = () => {
    const action = toInput?.closest('form')?.getAttribute('action') ?? '';
    return action.endsWith('/office')
        ? action.slice(0, -7)
        : window.location.pathname.replace(/\/(office|ledger)\/?$/, '');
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

export const lookupDisburseRecipient = async (idStr) => {
    if (!preview) return;
    const trimmed = String(idStr ?? '').trim();
    abortInFlight();

    if (!/^[1-9][0-9]{0,17}$/.test(trimmed)) {
        reqSeq += 1;
        setPreview();
        return;
    }
    if (trimmed === '1') {
        reqSeq += 1;
        setPreview('中央発券金庫（口座番号 1）には配布できません。', 'err');
        return;
    }

    const currentSeq = ++reqSeq;
    const controller = new AbortController();
    activeController = controller;
    const url = `${resolveBasePath()}/lookup_recipient?id=${encodeURIComponent(trimmed)}&context=admin`;

    try {
        const res = await fetch(url, { credentials: 'same-origin', signal: controller.signal });
        const data = await res.json().catch(() => null);

        if (currentSeq !== reqSeq || (toInput && toInput.value.trim() !== trimmed)) return;
        activeController = null;

        if (res.ok && data?.ok) {
            const suffix = typeof data.honorific === 'string' ? data.honorific : ' 様';
            setPreview(`配布先：${data.nickname}${suffix}`, 'ok');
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
        timer = setTimeout(() => lookupDisburseRecipient(toInput.value), 300);
    });
}

export const focusAfterQrScan = (hasAmount) => {
    if (!hasAmount) {
        amountInput?.focus();
    }
};
