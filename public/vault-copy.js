'use strict';

const vaultCopy = document.querySelector('[data-vault-copy]');
if (vaultCopy) {
    const feedback = vaultCopy.querySelector('[data-copy-status]');
    vaultCopy.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-copy-field]');
        if (!button || vaultCopy.closest('[hidden]')) return;
        const field = button.parentElement.querySelector('[data-copy-value]');
        if (!field) return;
        const text = field.textContent;
        feedback.hidden = true;
        try {
            await navigator.clipboard.writeText(text);
            feedback.textContent = vaultCopy.dataset.copied;
        } catch {
            if (vaultCopy.closest('[hidden]')) return;
            const selection = window.getSelection();
            const range = document.createRange();
            range.selectNodeContents(field);
            selection?.removeAllRanges();
            selection?.addRange(range);
            let copied = false;
            try {
                copied = Boolean(selection && document.execCommand('copy'));
            } catch {
                // Keep the text selected for manual copying.
            }
            if (copied) {
                selection.removeAllRanges();
                feedback.textContent = vaultCopy.dataset.copied;
            } else {
                feedback.textContent = vaultCopy.dataset.copyFailed;
            }
        }
        feedback.hidden = false;
    });
}
