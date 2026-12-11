'use strict';

document.addEventListener('DOMContentLoaded', function () {
    function toHalfWidthDigits(str) {
        return str.replace(/[０-９]/g, function (ch) {
            return String.fromCharCode(ch.charCodeAt(0) - 0xFEE0);
        });
    }

    var numInputs = document.querySelectorAll('input[type="number"], input[inputmode="numeric"]');
    for (var n = 0; n < numInputs.length; n++) {
        numInputs[n].addEventListener('input', function () {
            var converted = toHalfWidthDigits(this.value || '');
            if (this.value !== converted) {
                this.value = converted;
            }
        });
    }

    var amtInputs = document.querySelectorAll('input[name="amount"]');
    for (var i = 0; i < amtInputs.length; i++) {
        (function (input) {
            var preview = document.createElement('div');
            preview.className = 'amount-preview';
            input.parentNode.insertBefore(preview, input.nextSibling);
            function updatePreview() {
                var raw = (input.value || '').replace(/[^0-9]/g, '');
                preview.textContent = (raw === '' || Number(raw) <= 0) ? '' : ('確認表示：' + Number(raw).toLocaleString('ja-JP') + ' 円');
            }
            input.addEventListener('input', updatePreview);
            updatePreview();
        })(amtInputs[i]);
    }

    var confirmInputs = document.querySelectorAll('input[name="password_confirm"], input[name="new_password_confirm"]');
    for (var c = 0; c < confirmInputs.length; c++) {
        (function (confInput) {
            var form = confInput.closest('form');
            var origInput = form ? form.querySelector('input[name="password"], input[name="new_password"]') : null;
            if (!origInput) {
                return;
            }
            var wrap = confInput.closest('.pw-field-wrap') || confInput;
            var msgEl = document.createElement('div');
            msgEl.className = 'pw-match-msg';
            wrap.parentNode.insertBefore(msgEl, wrap.nextSibling);
            function checkMatch() {
                if (confInput.value === '') {
                    msgEl.textContent = '';
                    msgEl.className = 'pw-match-msg';
                    return;
                }
                var isMatch = origInput.value === confInput.value;
                msgEl.textContent = isMatch ? '✓ パスワードが一致しています' : '※ 上のパスワードと一致していません';
                msgEl.className = isMatch ? 'pw-match-msg ok' : 'pw-match-msg err';
            }
            origInput.addEventListener('input', checkMatch);
            confInput.addEventListener('input', checkMatch);
        })(confirmInputs[c]);
    }

    var forms = document.querySelectorAll('form');
    for (var j = 0; j < forms.length; j++) {
        forms[j].addEventListener('submit', function (e) {
            var confirmMsg = this.getAttribute('data-confirm');
            if (confirmMsg) {
                var amtEl = this.querySelector('input[name="amount"]');
                var amtText = (amtEl && amtEl.value) ? Number(amtEl.value).toLocaleString('ja-JP') + ' 円' : '';
                var toEl = this.querySelector('input[name="to_account_id"]');
                var recEl = document.getElementById('recipient-name-preview');
                var recName = (recEl && recEl.classList.contains('ok')) ? recEl.textContent.trim() : '';
                var toText = (toEl && toEl.value) ? ('口座番号：' + toEl.value) : '';
                var recLabel = recName !== '' ? (recName + '（' + toText + '）') : toText;
                var fullMsg = confirmMsg.replace('{AMOUNT}', amtText).replace('{RECIPIENT}', recLabel);
                if (!window.confirm(fullMsg)) {
                    e.preventDefault();
                    return;
                }
            }
            var btn = this.querySelector('button[type="submit"], button:not([type])');
            if (btn && !btn.disabled) {
                btn.disabled = true;
                btn.textContent = '送信中...';
            }
        });
    }
});
