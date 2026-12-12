(() => {
    const shareButton = document.querySelector('[data-discord-share-button]');
    const shareDialog = document.querySelector('[data-discord-share-dialog]');

    if (!shareButton || !(shareDialog instanceof HTMLDialogElement)) {
        return;
    }

    const messageSections = [...shareDialog.querySelectorAll('[data-discord-share-message]')];
    const shareButtonLabel = shareButton.querySelector('[data-discord-share-label]');
    const statusElement = shareDialog.querySelector('[data-discord-share-status]');
    let feedbackTimeout;

    const notifySuccessfulCopy = () => {
        window.dispatchEvent(new CustomEvent('achievement:browser-action', {
            detail: {
                event: 'discord-copy',
                recipeId: shareButton.dataset.recipeId,
                _token: shareButton.dataset.achievementToken,
            },
        }));
    };

    const copyText = async (text) => {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(text);
            return;
        }

        const fallbackTextArea = document.createElement('textarea');
        fallbackTextArea.value = text;
        fallbackTextArea.setAttribute('readonly', '');
        fallbackTextArea.style.position = 'fixed';
        fallbackTextArea.style.opacity = '0';
        document.body.append(fallbackTextArea);
        fallbackTextArea.select();
        const copySucceeded = document.execCommand('copy');
        fallbackTextArea.remove();

        if (!copySucceeded) {
            throw new Error('La copie dans le presse-papiers a échoué.');
        }
    };

    const displayButtonFeedback = (message) => {
        if (!shareButtonLabel) {
            return;
        }

        window.clearTimeout(feedbackTimeout);
        const defaultLabel = 'Copier pour Discord';
        shareButtonLabel.textContent = message;
        feedbackTimeout = window.setTimeout(() => {
            shareButtonLabel.textContent = defaultLabel;
        }, 2400);
    };

    shareButton.addEventListener('click', async () => {
        if (messageSections.length > 1) {
            shareDialog.showModal();
            return;
        }

        const content = messageSections[0]?.querySelector('[data-discord-share-content]')?.value;
        if (!content) {
            return;
        }

        try {
            await copyText(content);
            notifySuccessfulCopy();
            displayButtonFeedback('✓ Copié pour Discord');
        } catch (error) {
            displayButtonFeedback('Copie impossible');
        }
    });

    shareDialog.addEventListener('click', async (event) => {
        const closeButton = event.target.closest('[data-discord-share-close]');
        if (closeButton) {
            shareDialog.close();
            return;
        }

        const copyButton = event.target.closest('[data-discord-copy-message]');
        if (!copyButton) {
            return;
        }

        const messageSection = copyButton.closest('[data-discord-share-message]');
        const content = messageSection?.querySelector('[data-discord-share-content]')?.value;
        if (!content) {
            return;
        }

        try {
            await copyText(content);
            notifySuccessfulCopy();
            messageSections.forEach((section) => section.classList.remove('is-copied'));
            messageSection.classList.add('is-copied');
            copyButton.textContent = '✓ Copié';
            statusElement.textContent = `${messageSection.querySelector('strong').textContent} copié. Tu peux maintenant le coller dans Discord.`;
        } catch (error) {
            statusElement.textContent = 'La copie a échoué. Sélectionne le texte du message et copie-le manuellement.';
        }
    });

    shareDialog.addEventListener('click', (event) => {
        if (event.target === shareDialog) {
            shareDialog.close();
        }
    });
})();
