import './form_input_helpers.js?v=1';

const currencyUnit = () => document.body?.dataset?.currency || '円';

document.querySelectorAll('form').forEach((form) => {
    form.addEventListener('submit', (e) => {
        const confirmMsg = form.getAttribute('data-confirm');
        if (confirmMsg) {
            const amtEl = form.querySelector('input[name="amount"]');
            const amtText = amtEl?.value ? `${Number(amtEl.value).toLocaleString('ja-JP')} ${currencyUnit()}` : '';
            const toEl = form.querySelector('input[name="to_account_id"]');
            const recEl = document.getElementById('recipient-name-preview');
            const recName = recEl?.classList.contains('ok') ? recEl.textContent.trim() : '';
            const toText = toEl?.value ? `口座番号：${toEl.value}` : '';
            const recLabel = recName !== '' ? `${recName}（${toText}）` : toText;
            const fullMsg = confirmMsg.replace('{AMOUNT}', amtText).replace('{RECIPIENT}', recLabel);

            if (!window.confirm(fullMsg)) {
                e.preventDefault();
                return;
            }
        }

        const btn = form.querySelector('button[type="submit"], button:not([type])');
        if (btn && !btn.disabled) {
            btn.disabled = true;
            btn.textContent = '送信中...';
        }
    });
});

