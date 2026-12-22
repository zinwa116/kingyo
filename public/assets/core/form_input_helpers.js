export const currencyUnit = () => document.body?.dataset?.currency || '円';

export const toHalfWidthDigits = (str) =>
    String(str ?? '').replace(/[０-９]/g, (ch) => String.fromCharCode(ch.charCodeAt(0) - 0xFEE0));

const normalizeNumericInput = (input) => {
    const allowNegative = Number(input.getAttribute('min') ?? 0) < 0;
    let converted = toHalfWidthDigits(input.value ?? '');
    if (allowNegative) {
        converted = converted.replace(/[ー－―‐]/g, '-').replace(/(?!^)-/g, '').replace(/[^0-9-]/g, '');
    } else {
        converted = converted.replace(/[^0-9]/g, '');
    }
    if (input.value !== converted) {
        input.value = converted;
    }
};

document.querySelectorAll('input[type="number"], input[inputmode="numeric"]').forEach((input) => {
    if (input.type === 'number') {
        input.type = 'text';
        if (!input.getAttribute('inputmode')) {
            input.setAttribute('inputmode', 'numeric');
        }
    }

    input.addEventListener('input', (e) => {
        if (e.isComposing) return;
        normalizeNumericInput(input);
    });

    input.addEventListener('compositionend', () => {
        normalizeNumericInput(input);
        input.dispatchEvent(new Event('input', { bubbles: true }));
    });
});

export const bindAmountPreview = (input, previewEl) => {
    if (!input || !previewEl) return () => {};
    const update = () => {
        const raw = toHalfWidthDigits(input.value ?? '').replace(/[^0-9]/g, '');
        const val = raw !== '' ? Math.floor(Number(raw)) : NaN;
        const isValid = Number.isFinite(val) && val >= 1 && val <= 1000000000000;
        previewEl.textContent = isValid ? `確認表示：${val.toLocaleString('ja-JP')} ${currencyUnit()}` : '';
    };
    input.addEventListener('input', update);
    input.addEventListener('change', update);
    update();
    return update;
};

document.querySelectorAll('input[name="amount"]').forEach((input) => {
    const scope = input.closest('form') ?? input.parentElement;
    const preview = scope?.querySelector('.amount-preview, .amount-comma-preview');
    if (preview) bindAmountPreview(input, preview);
});

document.querySelectorAll('input[name="password_confirm"], input[name="new_password_confirm"]').forEach((confInput) => {
    const form = confInput.closest('form');
    const origInput = form?.querySelector('input[name="password"], input[name="new_password"]');
    const msgEl = form?.querySelector('.pw-match-msg');
    if (!origInput || !msgEl) return;

    const checkMatch = () => {
        if (confInput.value === '') {
            msgEl.textContent = '';
            msgEl.className = 'pw-match-msg hint';
            return;
        }
        const isMatch = origInput.value === confInput.value;
        msgEl.textContent = isMatch ? '✓ パスワードが一致しています' : '※ 上のパスワードと一致していません';
        msgEl.className = isMatch ? 'pw-match-msg hint ok' : 'pw-match-msg hint err';
    };

    origInput.addEventListener('input', checkMatch);
    confInput.addEventListener('input', checkMatch);
});
