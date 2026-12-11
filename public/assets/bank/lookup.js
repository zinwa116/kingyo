(function () {
    'use strict';

    var toInput = document.getElementById('to_account_id');
    var amountInput = document.getElementById('amount');
    var preview = document.getElementById('recipient-name-preview');
    var timer = null;
    var activeController = null;
    var reqSeq = 0;

    function resolveBasePath() {
        var form = toInput ? toInput.closest('form') : null;
        var action = form ? (form.getAttribute('action') || '') : '';
        if (action.endsWith('/home')) {
            return action.slice(0, -5);
        }
        return window.location.pathname.replace(/\/home\/?$/, '');
    }

    function clearPreview() {
        if (!preview) {
            return;
        }
        preview.textContent = '';
        preview.className = 'recipient-preview';
    }

    function abortInFlight() {
        if (activeController) {
            try {
                activeController.abort();
            } catch (e) {}
            activeController = null;
        }
    }

    function lookupRecipient(idStr) {
        if (!preview) {
            return;
        }
        var trimmed = String(idStr || '').trim();
        abortInFlight();

        if (!/^[1-9][0-9]{0,17}$/.test(trimmed)) {
            reqSeq += 1;
            clearPreview();
            return;
        }

        var currentSeq = ++reqSeq;
        var controller = (typeof AbortController === 'function') ? new AbortController() : null;
        activeController = controller;
        var url = resolveBasePath() + '/lookup_recipient?id=' + encodeURIComponent(trimmed);
        var opts = { credentials: 'same-origin' };
        if (controller) {
            opts.signal = controller.signal;
        }

        fetch(url, opts)
            .then(function (r) {
                return r.text().then(function (txt) {
                    var data = null;
                    try {
                        data = JSON.parse(txt);
                    } catch (e) {}
                    return { ok: r.ok, status: r.status, data: data };
                });
            })
            .then(function (res) {
                if (currentSeq !== reqSeq || (toInput && toInput.value.trim() !== trimmed)) {
                    return;
                }
                activeController = null;
                var d = res.data;
                if (res.ok && d && d.ok) {
                    preview.textContent = '受取人：' + d.nickname + ' 様';
                    preview.className = 'recipient-preview ok';
                } else if (res.status === 401 || res.status === 403) {
                    preview.textContent = 'ログイン状態を確認してください。';
                    preview.className = 'recipient-preview err';
                } else {
                    preview.textContent = (d && d.error) ? d.error : '該当する口座が見つかりません。';
                    preview.className = 'recipient-preview err';
                }
            })
            .catch(function (err) {
                if ((err && err.name === 'AbortError') || currentSeq !== reqSeq) {
                    return;
                }
                activeController = null;
                preview.textContent = '口座照会中に通信エラーが発生しました。';
                preview.className = 'recipient-preview err';
            });
    }

    if (toInput) {
        toInput.addEventListener('input', function () {
            clearTimeout(timer);
            var val = toInput.value;
            if (!/^[1-9][0-9]{0,17}$/.test(val.trim())) {
                abortInFlight();
                reqSeq += 1;
                clearPreview();
                return;
            }
            timer = setTimeout(function () {
                lookupRecipient(toInput.value);
            }, 300);
        });
    }

    document.addEventListener('click', function (e) {
        var btn = e.target && e.target.closest ? e.target.closest('.btn-resend') : null;
        if (!btn || !toInput) {
            return;
        }
        clearTimeout(timer);
        var cpId = (btn.getAttribute('data-cp-id') || '').trim();
        toInput.value = cpId;
        lookupRecipient(cpId);
        toInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
        if (amountInput) {
            amountInput.focus();
        }
    });
})();
