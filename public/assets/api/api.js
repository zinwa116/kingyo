const copyBtn = document.getElementById('btn-copy-api-key');
const keyEl = document.getElementById('issued-api-key-val');

if (copyBtn && keyEl) {
    copyBtn.addEventListener('click', async () => {
        const text = (keyEl.textContent ?? '').trim();
        if (!text || !navigator.clipboard?.writeText) {
            return;
        }

        try {
            await navigator.clipboard.writeText(text);
            const orig = copyBtn.textContent;
            copyBtn.textContent = 'コピーしました！';
            setTimeout(() => {
                copyBtn.textContent = orig;
            }, 2000);
        } catch {
            // クリップボード書き込み失敗時は何もしない
        }
    });
}

const merchantInput = document.getElementById('api_merchant_id');
const merchantPreview = document.getElementById('merchant-name-preview');

let timer = null;
let activeController = null;
let reqSeq = 0;

const resolveBasePath = () => {
    const action = merchantInput?.closest('form')?.getAttribute('action') ?? '';
    return action.endsWith('/api_mgmt')
        ? action.slice(0, -9)
        : window.location.pathname.replace(/\/(api_mgmt|api\/mgmt)\/?$/, '');
};

const setPreview = (text = '', state = '') => {
    if (!merchantPreview) return;
    merchantPreview.textContent = text;
    if (text === '') {
        merchantPreview.setAttribute('hidden', '');
        merchantInput?.classList.remove('mb-0');
        return;
    }
    merchantPreview.className = state ? `text-sub ${state}` : 'text-sub';
    merchantPreview.removeAttribute('hidden');
    merchantInput?.classList.add('mb-0');
};

const abortInFlight = () => {
    activeController?.abort();
    activeController = null;
};

const lookupMerchantRecipient = async (idStr) => {
    if (!merchantPreview) return;
    const trimmed = String(idStr ?? '').trim();
    abortInFlight();

    if (!/^[1-9][0-9]{0,17}$/.test(trimmed)) {
        reqSeq += 1;
        setPreview();
        return;
    }
    if (trimmed === '1') {
        reqSeq += 1;
        setPreview('中央発券金庫（口座番号 1）は加盟店口座に指定できません。', 'err');
        return;
    }

    const currentSeq = ++reqSeq;
    const controller = new AbortController();
    activeController = controller;
    const url = `${resolveBasePath()}/lookup_recipient?id=${encodeURIComponent(trimmed)}&context=admin`;

    try {
        const res = await fetch(url, { credentials: 'same-origin', signal: controller.signal });
        const data = await res.json().catch(() => null);

        if (currentSeq !== reqSeq || (merchantInput && merchantInput.value.trim() !== trimmed)) return;
        activeController = null;

        if (res.ok && data?.ok) {
            const suffix = typeof data.honorific === 'string' ? data.honorific : ' 様';
            setPreview(`受取先：${data.nickname}${suffix}`, 'ok');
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

if (merchantInput) {
    merchantInput.addEventListener('input', () => {
        clearTimeout(timer);
        if (!/^[1-9][0-9]{0,17}$/.test(merchantInput.value.trim())) {
            abortInFlight();
            reqSeq += 1;
            setPreview();
            return;
        }
        timer = setTimeout(() => lookupMerchantRecipient(merchantInput.value), 300);
    });
}
