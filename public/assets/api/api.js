(function () {
    'use strict';

    function initApiKeyCopy() {
        var copyBtn = document.getElementById('btn-copy-api-key');
        var keyEl = document.getElementById('issued-api-key-val');
        if (!copyBtn || !keyEl) {
            return;
        }

        var defaultLabel = copyBtn.textContent.trim() || 'キーをコピー';
        var resetTimer = null;

        function showFeedback(label) {
            copyBtn.textContent = label;
            if (resetTimer) {
                clearTimeout(resetTimer);
            }
            resetTimer = setTimeout(function () {
                copyBtn.textContent = defaultLabel;
                resetTimer = null;
            }, 2000);
        }

        function selectKeyElement() {
            if (window.getSelection && document.createRange) {
                var range = document.createRange();
                range.selectNodeContents(keyEl);
                var sel = window.getSelection();
                if (sel) {
                    sel.removeAllRanges();
                    sel.addRange(range);
                }
            }
        }

        function fallbackCopy(text) {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.setAttribute('readonly', '');
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            var ok = false;
            try {
                ok = document.execCommand('copy');
            } catch (e) {}
            document.body.removeChild(ta);
            if (ok) {
                showFeedback('コピーしました');
            } else {
                selectKeyElement();
                showFeedback('手動でコピーしてください');
            }
        }

        copyBtn.addEventListener('click', function () {
            var keyText = keyEl.textContent.trim();
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(keyText).then(function () {
                    showFeedback('コピーしました');
                }).catch(function () {
                    fallbackCopy(keyText);
                });
            } else {
                fallbackCopy(keyText);
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initApiKeyCopy);
    } else {
        initApiKeyCopy();
    }
})();
