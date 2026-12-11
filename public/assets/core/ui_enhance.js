'use strict';

document.addEventListener('DOMContentLoaded', function () {
    document.addEventListener('click', function (e) {
        var openDetails = document.querySelectorAll('details.nav-menu[open], details.help-tip[open]');
        for (var i = 0; i < openDetails.length; i++) {
            if (!openDetails[i].contains(e.target)) {
                openDetails[i].removeAttribute('open');
            }
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            var openDetails = document.querySelectorAll('details.nav-menu[open], details.help-tip[open]');
            for (var i = 0; i < openDetails.length; i++) {
                openDetails[i].removeAttribute('open');
            }
        }
    });

    var numInputs = document.querySelectorAll('input[type="number"]');
    for (var j = 0; j < numInputs.length; j++) {
        if (!numInputs[j].hasAttribute('inputmode')) {
            numInputs[j].setAttribute('inputmode', 'numeric');
        }
    }

    var pwInputs = document.querySelectorAll('input[type="password"]');
    for (var k = 0; k < pwInputs.length; k++) {
        (function (input) {
            var wrap = document.createElement('div');
            wrap.className = 'pw-field-wrap';
            input.parentNode.insertBefore(wrap, input);
            wrap.appendChild(input);

            var toggleBtn = document.createElement('button');
            toggleBtn.type = 'button';
            toggleBtn.className = 'pw-toggle-btn';
            toggleBtn.textContent = '表示';
            toggleBtn.setAttribute('aria-label', 'パスワードの表示切り替え');

            toggleBtn.addEventListener('click', function () {
                var isHidden = input.type === 'password';
                input.type = isHidden ? 'text' : 'password';
                toggleBtn.textContent = isHidden ? '隠す' : '表示';
            });
            wrap.appendChild(toggleBtn);
        })(pwInputs[k]);
    }

    var alertBox = document.querySelector('.error, .notice');
    if (alertBox && typeof alertBox.scrollIntoView === 'function') {
        alertBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
});
