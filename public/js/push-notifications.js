(() => {
    'use strict';

    const settings = document.querySelector('[data-push-notification-settings]');
    if (!settings) {
        return;
    }

    const form = settings.querySelector('form');
    const enabledCheckbox = form?.querySelector('input[type="checkbox"]');
    const frequencySelect = form?.querySelector('select');
    const status = settings.querySelector('[data-push-notification-status]');
    const testNotificationButton = settings.querySelector('[data-push-notification-test]');
    const publicKey = settings.dataset.publicKey || '';
    const subscriptionUrl = settings.dataset.subscriptionUrl || '';
    const csrfToken = settings.dataset.csrfToken || '';

    const updateFrequencyAvailability = () => {
        if (frequencySelect && enabledCheckbox) {
            frequencySelect.disabled = !enabledCheckbox.checked;
        }
    };

    const decodePublicKey = (encodedKey) => {
        const padding = '='.repeat((4 - (encodedKey.length % 4)) % 4);
        const base64 = (encodedKey + padding).replace(/-/g, '+').replace(/_/g, '/');
        return Uint8Array.from(window.atob(base64), (character) => character.charCodeAt(0));
    };

    const saveSubscription = async (subscription) => {
        const subscriptionPayload = subscription.toJSON();
        subscriptionPayload.contentEncoding = 'aes128gcm';
        subscriptionPayload.csrfToken = csrfToken;
        const response = await fetch(subscriptionUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(subscriptionPayload)
        });
        if (!response.ok) {
            throw new Error('L’abonnement aux notifications n’a pas pu être enregistré.');
        }
    };

    const enableNotifications = async (localCleanup) => {
        if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
            throw new Error('Les notifications ne sont pas compatibles avec ce navigateur.');
        }

        const permission = await Notification.requestPermission();
        if (permission !== 'granted') {
            throw new Error('L’autorisation de notification n’a pas été accordée.');
        }

        await localCleanup;
        const registration = await navigator.serviceWorker.getRegistration();
        if (!registration?.pushManager) {
            throw new Error('L’application n’est pas encore prête pour les rappels. Actualise la page puis réessaie.');
        }
        let subscription = await registration.pushManager.getSubscription();
        if (!subscription) {
            subscription = await registration.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: decodePublicKey(publicKey)
            });
        }
        await saveSubscription(subscription);
    };

    const disableNotifications = async () => {
        if (!('serviceWorker' in navigator)) {
            return;
        }

        const registration = await navigator.serviceWorker.getRegistration();
        const subscription = await registration?.pushManager?.getSubscription();
        await subscription?.unsubscribe();
    };

    enabledCheckbox?.addEventListener('change', updateFrequencyAvailability);
    updateFrequencyAvailability();

    testNotificationButton?.addEventListener('click', async () => {
        if (!('serviceWorker' in navigator) || !('Notification' in window)) {
            if (status) {
                status.textContent = 'Les notifications ne sont pas compatibles avec ce navigateur.';
            }
            return;
        }

        try {
            const permission = Notification.permission === 'granted'
                ? 'granted'
                : await Notification.requestPermission();
            if (permission !== 'granted') {
                if (status) {
                    status.textContent = 'Les notifications sont bloquées dans les paramètres du navigateur.';
                }
                return;
            }

            const registration = await navigator.serviceWorker.getRegistration();
            if (!registration?.active) {
                throw new Error();
            }
            await registration.showNotification('Notification de test', {
                body: 'Les notifications de Mon suivi bien-être fonctionnent sur cet appareil.',
                tag: `tracking-test-${Date.now()}`
            });
            if (status) {
                status.textContent = 'Notification de test déclenchée. Vérifie le centre de notifications de ton appareil.';
            }
        } catch {
            if (status) {
                status.textContent = 'Impossible d’afficher la notification de test. Actualise la page puis réessaie.';
            }
        }
    });

    if (!form || !enabledCheckbox || !frequencySelect) {
        return;
    }

    let confirmedEnabled = enabledCheckbox.checked;
    let confirmedFrequency = frequencySelect.value;
    let saving = false;
    const announce = (message, failed = false) => {
        settings.dispatchEvent(new CustomEvent('account:save-feedback', {bubbles: true, detail: {message, failed}}));
    };
    let localCleanup = Promise.resolve();
    const save = async (event) => {
        event.preventDefault();
        if (saving || (confirmedEnabled === enabledCheckbox.checked && confirmedFrequency === frequencySelect.value)) {
            return;
        }

        saving = true;
        const requestedEnabled = enabledCheckbox.checked;
        const data = new FormData(form);
        data.set(frequencySelect.name, frequencySelect.value);
        enabledCheckbox.disabled = true;
        frequencySelect.disabled = true;

        try {
            if (requestedEnabled && !confirmedEnabled) {
                if (status) {
                    status.textContent = 'Demande d’autorisation en cours…';
                }
                await enableNotifications(localCleanup);
            }
            const response = await fetch(form.action, {method: 'POST', body: data, headers: {Accept: 'application/json'}});
            if (response.redirected || !response.headers.get('Content-Type')?.includes('application/json')) {
                throw new Error('Enregistrement impossible. Actualise la page puis réessaie.');
            }
            const result = await response.json();
            if (!response.ok) {
                throw new Error(result.message || 'Impossible de modifier les rappels.');
            }
            confirmedEnabled = result.notificationsEnabled;
            confirmedFrequency = result.notificationFrequency;
            if (!confirmedEnabled) {
                // The server removed the subscriptions. Local cleanup is best effort.
                localCleanup = disableNotifications().catch(() => {});
            }
            announce(result.message);
            window.dispatchEvent(new CustomEvent('achievement:refresh'));
        } catch (error) {
            announce(error instanceof Error ? error.message : 'Impossible de modifier les notifications.', true);
        } finally {
            enabledCheckbox.checked = confirmedEnabled;
            enabledCheckbox.disabled = false;
            frequencySelect.value = confirmedFrequency;
            if (status) {
                status.textContent = confirmedEnabled ? 'Rappels actifs sur les appareils autorisés.' : 'Rappels désactivés.';
            }
            updateFrequencyAvailability();
            saving = false;
        }
    };
    enabledCheckbox.addEventListener('change', save);
    frequencySelect.addEventListener('change', save);
    form.addEventListener('submit', save);
    form.querySelector('[data-account-save-fallback]').hidden = true;
})();
