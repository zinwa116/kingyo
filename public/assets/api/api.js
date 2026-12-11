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
