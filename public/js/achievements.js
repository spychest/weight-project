(() => {
    'use strict';

    const toastRegion = document.querySelector('[data-achievement-toasts]');
    if (!toastRegion) {
        return;
    }

    let toastTimer;
    let activeToastRequest;
    const toastQueue = [];
    const post = (url, parameters) => fetch(url, {
        method: 'POST',
        body: new URLSearchParams(parameters),
        credentials: 'same-origin',
    });

    const showNextToast = () => {
        if (toastTimer || toastQueue.length === 0) {
            return;
        }
        const toast = document.createElement('div');
        toast.className = 'achievement-toast';
        const illustration = document.createElement('img');
        illustration.src = toastQueue[0].illustration;
        illustration.alt = '';
        const text = document.createElement('div');
        const label = document.createElement('strong');
        label.textContent = toastQueue.length > 3 ? 'Succès débloqués' : 'Succès débloqué';
        const titles = document.createElement('div');
        const batch = toastQueue.splice(0, toastQueue.length > 3 ? toastQueue.length : 1);
        titles.textContent = batch.map((achievement) => achievement.title).join(' · ');
        text.append(label, titles);
        for (const achievement of batch) {
            if (achievement.shareUrl) {
                const link = document.createElement('a');
                link.href = achievement.shareUrl;
                link.textContent = batch.length === 1 ? 'Partager' : 'Partager « ' + achievement.title + ' »';
                link.className = 'dashboard-button dashboard-button-secondary';
                text.append(link);
            }
        }
        toast.append(illustration, text);
        toastRegion.replaceChildren(toast);
        const dismiss = () => {
            if (toast.contains(document.activeElement)) {
                toast.addEventListener('focusout', () => window.setTimeout(dismiss, 0), {once: true});
                return;
            }
            toastRegion.replaceChildren();
            toastTimer = undefined;
            showNextToast();
        };
        toastTimer = window.setTimeout(dismiss, Math.min(14000, 5400 + titles.textContent.length * 22));
    };

    const loadToasts = async (afterAction = false) => {
        if (!toastRegion.dataset.toastUrl) {
            return;
        }
        if (activeToastRequest) {
            await activeToastRequest;
            if (afterAction) {
                await loadToasts();
            }
            return;
        }
        activeToastRequest = post(toastRegion.dataset.toastUrl, {_token: toastRegion.dataset.toastToken})
            .then(async (response) => {
                if (response.ok && toastRegion.dataset.toastUrl) {
                    toastQueue.push(...await response.json());
                    showNextToast();
                }
            })
            .catch(() => {})
            .finally(() => { activeToastRequest = undefined; });
        await activeToastRequest;
    };

    const reportAction = async (parameters) => {
        try {
            const response = await post(toastRegion.dataset.eventUrl, parameters);
            if (response.ok) {
                await loadToasts(true);
            }
        } catch {
            // Clipboard and installation are independent of achievements.
        }
    };

    const reportInstallation = () => reportAction({event: 'pwa-installed', _token: toastRegion.dataset.pwaToken});
    window.addEventListener('achievement:browser-action', (event) => reportAction(event.detail));
    window.addEventListener('achievement:pwa-installed', reportInstallation);
    if (window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true) {
        reportAction({event: 'pwa-detected', _token: toastRegion.dataset.pwaToken});
    } else {
        loadToasts();
    }
    window.addEventListener('focus', () => loadToasts());
    window.addEventListener('achievement:refresh', (event) => {
        if (event.detail?.mode === 'enabled') {
            toastRegion.dataset.toastUrl = toastRegion.dataset.toastEndpoint;
        } else if (event.detail?.mode) {
            delete toastRegion.dataset.toastUrl;
            toastQueue.length = 0;
            toastRegion.replaceChildren();
        }
        loadToasts(true);
    });
    const checkAfterDownload = () => {
        if (toastRegion.dataset.toastUrl) {
            [750, 2500, 6000].forEach((delay) => window.setTimeout(() => loadToasts(), delay));
        }
    };
    document.addEventListener('click', (event) => {
        if (event.target.closest('a[data-achievement-export]')) {
            checkAfterDownload();
        }
    });
    document.addEventListener('submit', (event) => {
        if (event.target.matches('form[data-achievement-export]')) {
            checkAfterDownload();
        }
    });
})();
