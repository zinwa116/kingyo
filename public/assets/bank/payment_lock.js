import { currencyUnit, bindAmountPreview } from '../core/form_input_helpers.js?v=1';

const form = document.querySelector('.transfer-form');
const amountInput = document.getElementById('amount');
const amountCommaPreview = document.getElementById('amount-comma-preview');
const memoHiddenInput = document.getElementById('memo');
const itemNameInput = document.getElementById('item_name');
const itemDisplayWrap = document.getElementById('item-name-display-wrap');
const itemInputWrap = document.getElementById('item-name-input-wrap');
const itemFixedLabel = document.getElementById('item-name-label');
const supportMsgInput = document.getElementById('support_message');
const fixedBadge = document.getElementById('fixed-price-badge');
const minPriceText = document.getElementById('min-price-text');
const minPriceHint = document.getElementById('min-price-hint');
const tipButtons = document.querySelectorAll('.btn-tip');

let lockedMinAmount = 0;
let activeTipAmount = 0;
let baseBeforeTip = null;

const refreshAmountUi = bindAmountPreview(amountInput, amountCommaPreview);

export const sanitizeText = (raw, maxLen) =>
    String(raw ?? '').replace(/[\x00-\x1F\x7F]/g, '').trim().slice(0, maxLen);

const clearTipSelection = () => {
    activeTipAmount = 0;
    baseBeforeTip = null;
    tipButtons.forEach((b) => {
        b.classList.remove('is-selected');
        b.setAttribute('aria-pressed', 'false');
    });
};

export const updateAmountPreview = () => {
    refreshAmountUi();
    if (!amountInput) return;
    const val = Math.floor(Number(amountInput.value.trim() || '0'));
    const isValid = Number.isFinite(val) && val >= 1 && val <= 1000000000000;
    amountCommaPreview?.classList.toggle('mb-0', isValid && lockedMinAmount > 0);
    amountInput.classList.toggle('mb-0', isValid || lockedMinAmount > 0);
};

export const setItemDisplayMode = (isFixedItem, itemText) => {
    if (itemNameInput) itemNameInput.value = itemText;
    const locked = isFixedItem && itemText !== '';
    if (itemFixedLabel) itemFixedLabel.textContent = locked ? itemText : '';
    itemDisplayWrap?.toggleAttribute('hidden', !locked);
    itemInputWrap?.toggleAttribute('hidden', locked);
};

export const setMinPriceLock = (minAmt) => {
    clearTipSelection();
    lockedMinAmount = minAmt > 0 ? minAmt : 0;
    if (amountInput) {
        amountInput.readOnly = false;
        amountInput.min = lockedMinAmount > 0 ? String(lockedMinAmount) : '1';
    }
    fixedBadge?.toggleAttribute('hidden', lockedMinAmount <= 0);
    if (minPriceText) minPriceText.textContent = lockedMinAmount > 0 ? lockedMinAmount.toLocaleString() : '0';
    minPriceHint?.toggleAttribute('hidden', lockedMinAmount <= 0);
    updateAmountPreview();
};

export const syncCombinedMemo = () => {
    if (!memoHiddenInput) return;
    const itemPart = itemNameInput ? sanitizeText(itemNameInput.value, 60) : '';
    const msgPart = supportMsgInput ? sanitizeText(supportMsgInput.value, 60) : '';
    memoHiddenInput.value = [itemPart, msgPart].filter(Boolean).join(' / ').slice(0, 100);
};

export const resetPaymentLocks = () => {
    setMinPriceLock(0);
    setItemDisplayMode(false, '');
    syncCombinedMemo();
};

const enforceMinAmount = () => {
    if (!amountInput || lockedMinAmount <= 0) return;
    const raw = amountInput.value.trim();
    if (raw === '') return;
    const val = Math.floor(Number(raw));
    if (!Number.isFinite(val) || val < lockedMinAmount) amountInput.value = String(lockedMinAmount);
    updateAmountPreview();
};

amountInput?.addEventListener('input', (e) => {
    if (e.isTrusted) clearTipSelection();
    updateAmountPreview();
});
amountInput?.addEventListener('change', enforceMinAmount);
amountInput?.addEventListener('blur', enforceMinAmount);
itemNameInput?.addEventListener('input', syncCombinedMemo);
supportMsgInput?.addEventListener('input', syncCombinedMemo);

tipButtons.forEach((btn) => {
    btn.addEventListener('click', () => {
        if (!amountInput) return;
        const tipVal = Number(btn.getAttribute('data-tip') ?? '0');
        if (tipVal <= 0) return;
        if (activeTipAmount === tipVal) {
            const restored = baseBeforeTip ?? (lockedMinAmount > 0 ? lockedMinAmount : 0);
            clearTipSelection();
            amountInput.value = restored > 0 ? String(restored) : '';
        } else {
            if (activeTipAmount === 0) {
                const rawCurrent = Math.floor(Number(amountInput.value || '0')) || 0;
                baseBeforeTip = Math.max(rawCurrent, lockedMinAmount);
            }
            activeTipAmount = tipVal;
            tipButtons.forEach((b) => {
                const selected = b === btn;
                b.classList.toggle('is-selected', selected);
                b.setAttribute('aria-pressed', String(selected));
            });
            amountInput.value = String((baseBeforeTip ?? 0) + tipVal);
        }
        updateAmountPreview();
    });
});

form?.addEventListener('submit', (e) => {
    enforceMinAmount();
    syncCombinedMemo();
    if (lockedMinAmount > 0 && amountInput && Math.floor(Number(amountInput.value || '0')) < lockedMinAmount) {
        e.preventDefault();
        amountInput.value = String(lockedMinAmount);
        updateAmountPreview();
        alert(`定価（${lockedMinAmount.toLocaleString()}${currencyUnit()}）未満には設定できません。`);
    }
}, true);
