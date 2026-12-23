const closeOpenDetails = (target = null) => {
    document.querySelectorAll('details.menu[open], details.nav-menu[open], details.help-tip[open]').forEach((el) => {
        if (!target || !el.contains(target)) {
            el.removeAttribute('open');
        }
    });
};

document.addEventListener('pointerdown', (e) => {
    if (e.target instanceof Node) {
        closeOpenDetails(e.target);
    }
});

document.addEventListener('click', (e) => {
    if (e.target instanceof Node) {
        closeOpenDetails(e.target);
    }
});

document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
        closeOpenDetails();
    }
});

document.querySelectorAll('input[type="number"]').forEach((input) => {
    if (!input.hasAttribute('inputmode')) {
        input.setAttribute('inputmode', 'numeric');
    }
});

document.querySelectorAll('.pw-field-wrap').forEach((wrap) => {
    const input = wrap.querySelector('input[type="password"]');
    const toggleBtn = wrap.querySelector('.pw-toggle-btn');
    if (!input || !toggleBtn) return;

    toggleBtn.addEventListener('click', () => {
        const isHidden = input.type === 'password';
        input.type = isHidden ? 'text' : 'password';
        toggleBtn.textContent = isHidden ? '隠す' : '表示';
    });
});

document.querySelector('.error, .notice')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
