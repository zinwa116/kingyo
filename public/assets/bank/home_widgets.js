const playChimeSound = () => {
    const AudioCtx = window.AudioContext ?? window.webkitAudioContext;
    if (!AudioCtx) return false;

    try {
        const ctx = new AudioCtx();
        if (ctx.state === 'suspended') {
            ctx.resume().catch(() => {});
        }
        if (ctx.state !== 'running') {
            ctx.close().catch(() => {});
            return false;
        }
        const now = ctx.currentTime;
        const notes = [
            { freq: 1318.51, start: 0.0, duration: 0.22 },
            { freq: 1760.0, start: 0.11, duration: 0.45 },
        ];

        for (const note of notes) {
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.type = 'sine';
            osc.frequency.setValueAtTime(note.freq, now + note.start);

            gain.gain.setValueAtTime(0.0001, now + note.start);
            gain.gain.exponentialRampToValueAtTime(0.22, now + note.start + 0.02);
            gain.gain.exponentialRampToValueAtTime(0.0001, now + note.start + note.duration);

            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start(now + note.start);
            osc.stop(now + note.start + note.duration + 0.02);
        }
        return true;
    } catch {
        return false;
    }
};

const receiptCard = document.getElementById('digital-receipt-card');
if (receiptCard && !playChimeSound()) {
    document.addEventListener('pointerdown', () => { playChimeSound(); }, { once: true });
}

const btnToggleBal = document.getElementById('btn-toggle-balance');
const balTextEl = document.getElementById('home-balance-text');

btnToggleBal?.addEventListener('click', () => {
    if (!balTextEl) return;
    const isShown = btnToggleBal.getAttribute('aria-pressed') === 'true';
    balTextEl.textContent = isShown ? '***' : (balTextEl.getAttribute('data-real-balance') ?? '0');
    btnToggleBal.textContent = isShown ? '表示する' : '隠す';
    btnToggleBal.setAttribute('aria-pressed', String(!isShown));
});
