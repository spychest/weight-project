(() => {
    'use strict';

    const page = document.querySelector('[data-account-page]');
    if (!page) {
        return;
    }

    const tabs = [...page.querySelectorAll('[data-account-tab]')];
    const panels = [...page.querySelectorAll('[data-account-panel]')];
    const sectionTabs = {
        'appearance-settings': 'preferences', 'notification-settings': 'preferences',
        'achievement-settings': 'preferences', 'discovery-settings': 'preferences', 'community-settings': 'preferences',
        'application-settings': 'preferences', 'email-settings': 'security',
        'password-settings': 'security', 'profile-data': 'data', 'restore-data': 'data',
        'danger-zone': 'general', 'about-weight-project': 'application',
    };

    page.querySelector('[data-account-tabs]').setAttribute('role', 'tablist');
    tabs.forEach((tab) => {
        tab.setAttribute('role', 'tab');
        tab.setAttribute('aria-controls', `account-panel-${tab.dataset.accountTab}`);
        tab.removeAttribute('aria-current');
    });
    panels.forEach((panel) => {
        panel.setAttribute('role', 'tabpanel');
        panel.setAttribute('aria-labelledby', `account-tab-${panel.dataset.accountPanel}`);
        panel.tabIndex = 0;
    });

    const selectTab = (name) => {
        tabs.forEach((tab) => {
            const selected = tab.dataset.accountTab === name;
            tab.setAttribute('aria-selected', String(selected));
            tab.tabIndex = selected ? 0 : -1;
        });
        panels.forEach((panel) => { panel.hidden = panel.dataset.accountPanel !== name; });
    };

    const selectFromLocation = (fallback = 'general') => {
        const url = new URL(window.location.href);
        const tab = url.searchParams.get('tab') || sectionTabs[url.hash.slice(1)] || fallback;
        selectTab(tabs.some((candidate) => candidate.dataset.accountTab === tab) ? tab : fallback);
    };

    selectFromLocation(page.dataset.activeTab);
    window.addEventListener('popstate', () => selectFromLocation());
    window.addEventListener('hashchange', () => selectFromLocation());

    const activate = (tab) => {
        if (window.location.href !== tab.href) {
            window.history.pushState(null, '', tab.href);
        }
        selectTab(tab.dataset.accountTab);
    };
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', (event) => {
            if (event.button === 0 && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
                event.preventDefault();
                activate(tab);
            }
        });
        tab.addEventListener('keydown', (event) => {
            const nextIndex = {
                ArrowLeft: (index + tabs.length - 1) % tabs.length,
                ArrowRight: (index + 1) % tabs.length,
                Home: 0,
                End: tabs.length - 1,
            }[event.key];
            if (nextIndex !== undefined) {
                event.preventDefault();
                tabs[nextIndex].focus();
                activate(tabs[nextIndex]);
            }
            if (event.key === ' ') {
                event.preventDefault();
                activate(tab);
            }
        });
    });

    const feedback = page.querySelector('[data-account-feedback]');
    let feedbackTimeout;
    const announce = (message, failed) => {
        window.clearTimeout(feedbackTimeout);
        feedback.textContent = message;
        feedback.className = failed ? 'account-setting-warning' : 'account-success-message';
        feedbackTimeout = failed ? undefined : window.setTimeout(() => { feedback.textContent = ''; }, 4500);
    };

    const savePreference = async (form, data) => {
        const response = await fetch(form.action, {method: 'POST', body: data, headers: {Accept: 'application/json'}});
        if (response.redirected || !response.headers.get('Content-Type')?.includes('application/json')) {
            throw new Error('Enregistrement impossible. Actualise la page puis réessaie.');
        }
        const result = await response.json();
        if (!response.ok) {
            throw new Error(result.message || 'Enregistrement impossible. Vérifie ta connexion puis réessaie.');
        }
        return result;
    };

    page.addEventListener('account:save-feedback', (event) => announce(event.detail.message, event.detail.failed));
    page.querySelectorAll('form[data-account-autosave]:not([data-account-autosave="reminders"])').forEach((form) => {
        const field = form.querySelector('input[type="checkbox"], select');
        const preference = form.dataset.accountAutosave;
        const isCheckbox = field.type === 'checkbox';
        const isCommunitySwitch = field.hasAttribute('data-community-switch');
        const fieldValue = () => isCheckbox ? field.checked : field.value;
        let confirmed = fieldValue();
        let saving = false;
        const save = async (event) => {
            event.preventDefault();
            if (saving || fieldValue() === confirmed) {
                return;
            }
            if (isCommunitySwitch && !field.checked
                && !window.confirm('Désactiver l’espace communautaire ? Ton profil et tes contributions seront masqués.')) {
                field.checked = confirmed;
                return;
            }
            saving = true;
            const data = new FormData(form);
            if (isCommunitySwitch && !field.checked) {
                data.set('confirmDisable', '1');
            }
            field.disabled = true;
            try {
                const result = await savePreference(form, data);
                if (preference === 'theme') {
                    confirmed = result.darkModeEnabled;
                    document.documentElement.classList.toggle('dark-mode', confirmed);
                    window.dispatchEvent(new CustomEvent('achievement:refresh', {detail: {}}));
                } else if (preference === 'achievements') {
                    confirmed = result.mode;
                    document.querySelectorAll('[data-achievement-navigation]').forEach((link) => { link.hidden = confirmed === 'hidden'; });
                    window.dispatchEvent(new CustomEvent('achievement:refresh', {detail: {mode: confirmed}}));
                } else {
                    confirmed = result.value;
                    if (isCommunitySwitch) {
                        page.querySelector('[data-community-secondary]').hidden = !confirmed;
                        document.querySelectorAll('[data-community-navigation]').forEach((link) => { link.hidden = !confirmed; });
                    }
                }
                announce(result.message, false);
            } catch (error) {
                announce(error.message || 'Enregistrement impossible.', true);
            } finally {
                if (isCheckbox) {
                    field.checked = confirmed;
                } else {
                    field.value = confirmed;
                }
                saving = false;
                field.disabled = false;
            }
        };
        field.addEventListener('change', save);
        form.addEventListener('submit', save);
        form.querySelector('[data-account-save-fallback]').hidden = true;
    });
})();
