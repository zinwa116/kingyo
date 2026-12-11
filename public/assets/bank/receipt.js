const initReceiptCard = () => {
    const btnClose = document.getElementById('btn-close-receipt');
    const card = document.getElementById('digital-receipt-card');
    btnClose?.addEventListener('click', () => {
        card?.remove();
    });
};

initReceiptCard();
