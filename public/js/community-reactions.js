(() => {
    'use strict';

    const dialog = document.querySelector('[data-reaction-dialog]');
    if (!dialog) return;

    const dialogContent = dialog.querySelector('[data-dialog-reactions]');
    const dialogStatus = dialog.querySelector('[data-dialog-status]');
    const retry = dialog.querySelector('[data-reaction-retry]');
    let activeRead;
    let detailUrl;
    let opener;
    const busyCards = new WeakSet();
    const prepareAvatars = (content) => dialog.dispatchEvent(new CustomEvent('community:reactions-loaded', {
        bubbles: true,
        detail: content,
    }));

    const message = (error) => error.message === 'unavailable'
        ? 'Cette publication n’est plus accessible.'
        : 'Chargement impossible. Réessaie dans un instant.';

    const fragment = async (url, options = {}) => {
        const response = await fetch(url, {cache: 'no-store', ...options});
        if (response.redirected || response.status === 404 || response.status === 403) throw new Error('unavailable');
        if (!response.ok) throw new Error('request');
        const template = document.createElement('template');
        template.innerHTML = await response.text();
        return template.content;
    };

    const loadDetails = async () => {
        activeRead?.abort();
        const request = new AbortController();
        activeRead = request;
        dialogContent.replaceChildren();
        retry.hidden = true;
        dialogStatus.textContent = 'Chargement des réactions…';
        try {
            const content = await fragment(detailUrl, {signal: request.signal});
            if (request.signal.aborted) return;
            prepareAvatars(content);
            dialogContent.replaceChildren(content);
            dialogStatus.textContent = '';
        } catch (error) {
            if (request.signal.aborted) return;
            dialogStatus.textContent = message(error);
            retry.hidden = error.message === 'unavailable';
        }
    };

    retry.addEventListener('click', loadDetails);
    dialog.addEventListener('close', () => {
        activeRead?.abort();
        opener?.focus();
    });

    document.addEventListener('click', async (event) => {
        const update = event.target.closest('[data-reaction-type]:enabled');
        if (update) {
            const card = update.closest('[data-community-reactions]');
            if (busyCards.has(card)) return;
            busyCards.add(card);
            card.setAttribute('aria-busy', 'true');
            const status = card.querySelector('[data-reaction-status]');
            status.textContent = 'Enregistrement…';
            try {
                const content = await fragment(update.dataset.reactionUrl, {
                    method: 'POST',
                    body: new URLSearchParams({
                        _token: update.dataset.reactionToken,
                        type: update.dataset.reactionType,
                        enabled: update.getAttribute('aria-pressed') === 'true' ? '0' : '1',
                    }),
                });
                card.replaceChildren(content);
                card.querySelector(`[data-reaction-type="${update.dataset.reactionType}"]`).focus({preventScroll: true});
                card.querySelector('[data-reaction-status]').textContent = 'Réaction enregistrée.';
            } catch (error) {
                status.textContent = message(error);
            } finally {
                busyCards.delete(card);
                card.removeAttribute('aria-busy');
            }
            return;
        }

        const summary = event.target.closest('[data-reaction-details]');
        if (summary) {
            opener = summary;
            detailUrl = summary.dataset.reactionDetails;
            dialog.showModal();
            await loadDetails();
            return;
        }

        const more = event.target.closest('[data-reaction-more]');
        if (!more || more.getAttribute('aria-disabled') === 'true') return;
        const request = activeRead;
        more.setAttribute('aria-disabled', 'true');
        dialogStatus.textContent = 'Chargement des participants…';
        try {
            const content = await fragment(more.dataset.reactionMore, {signal: request.signal});
            if (request.signal.aborted) return;
            prepareAvatars(content);
            const nextFocus = content.querySelector('a, button') ?? dialog.querySelector('button[autofocus]');
            more.closest('li').replaceWith(content);
            nextFocus.focus();
            dialogStatus.textContent = 'Liste mise à jour.';
        } catch (error) {
            if (!request.signal.aborted) dialogStatus.textContent = message(error);
        } finally {
            more.removeAttribute('aria-disabled');
        }
    });
})();
