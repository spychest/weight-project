(() => {
    const profile = document.querySelector('[data-community-profile]');
    if (!profile) {
        return;
    }

    const prepareAvatars = (container) => {
        container.querySelectorAll('[data-community-avatar]').forEach((avatar) => {
            const fallback = avatar.parentElement.querySelector('[data-community-avatar-fallback]');
            const updateAvatar = () => {
                const loaded = avatar.complete && avatar.naturalWidth > 0;
                avatar.toggleAttribute('data-loaded', loaded);
                fallback.style.display = loaded ? 'none' : '';
                if (avatar.loading !== 'lazy') {
                    avatar.hidden = !loaded;
                }
            };
            avatar.addEventListener('load', updateAvatar);
            avatar.addEventListener('error', updateAvatar);
            updateAvatar();
        });
    };
    prepareAvatars(profile);
    profile.addEventListener('community:reactions-loaded', (event) => prepareAvatars(event.detail));

    const closeMenusOutside = (target) => {
        profile.querySelectorAll('[data-community-menu][open]').forEach((menu) => {
            if (!menu.contains(target)) {
                menu.open = false;
            }
        });
    };
    document.addEventListener('click', (event) => closeMenusOutside(event.target));
    document.addEventListener('focusin', (event) => closeMenusOutside(event.target));
    profile.addEventListener('keydown', (event) => {
        const menu = event.target.closest('[data-community-menu][open]');
        if (event.key === 'Escape' && menu) {
            event.preventDefault();
            menu.open = false;
            menu.querySelector('summary').focus();
        }
    });

    const publications = profile.querySelector('[data-community-publications]');
    if (!publications) {
        return;
    }
    const status = profile.querySelector('[data-community-profile-status]');
    let loading = false;
    const filters = profile.querySelector('[data-community-filters]');
    filters?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (loading) {
            return;
        }

        const form = event.target;
        const parameters = new URLSearchParams(new FormData(form));
        const types = parameters.getAll('types[]');
        const url = new URL(form.action);
        url.search = parameters.toString();
        const fragmentUrl = new URL(url);
        fragmentUrl.searchParams.set('fragment', '1');
        loading = true;
        publications.setAttribute('aria-busy', 'true');
        status.textContent = 'Chargement des publications…';

        try {
            const response = await fetch(fragmentUrl, {cache: 'no-store'});
            if (response.status === 404 || response.status === 403 || response.redirected) {
                window.location.assign(url);
                return;
            }
            if (!response.ok) {
                throw new Error();
            }
            const fragment = document.createElement('template');
            fragment.innerHTML = await response.text();
            prepareAvatars(fragment.content);
            publications.replaceChildren(fragment.content);
            filters.querySelectorAll('form').forEach((filterForm) => {
                const button = filterForm.querySelector('button');
                const selected = types.includes(button.value);
                button.setAttribute('aria-pressed', String(selected));
                filterForm.querySelectorAll('input[name="types[]"]').forEach((input) => input.remove());
                const nextTypes = selected ? types.filter((type) => type !== button.value) : [...types, button.value];
                nextTypes.forEach((type) => {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = 'types[]';
                    input.value = type;
                    filterForm.append(input);
                });
            });
            const refresh = profile.querySelector('[data-community-refresh]');
            const refreshUrl = new URL(refresh.href);
            refreshUrl.searchParams.set('selection', types.join(','));
            refresh.href = refreshUrl;
            window.history.replaceState(null, '', url);
            status.textContent = 'Filtres appliqués.';
        } catch {
            status.textContent = navigator.onLine
                ? 'Chargement impossible. Utilise le même filtre pour réessayer.'
                : 'La communauté est indisponible hors ligne. Reconnecte-toi pour réessayer.';
        } finally {
            loading = false;
            publications.removeAttribute('aria-busy');
        }
    });

    profile.addEventListener('click', async (event) => {
        const link = event.target.closest('[data-community-load-more], [data-community-refresh]');
        if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
            return;
        }
        event.preventDefault();
        if (loading) {
            return;
        }

        loading = true;
        const refresh = link.hasAttribute('data-community-refresh');
        link.setAttribute('aria-disabled', 'true');
        publications.setAttribute('aria-busy', 'true');
        status.textContent = 'Chargement des publications…';
        const url = new URL(link.href);
        url.searchParams.set('fragment', '1');
        try {
            const response = await fetch(url, {cache: 'no-store'});
            if (response.status === 404 || response.status === 403 || response.redirected) {
                window.location.assign(link.href);
                return;
            }
            if (!response.ok) {
                throw new Error();
            }
            const fragment = document.createElement('template');
            fragment.innerHTML = await response.text();
            const firstPublication = fragment.content.querySelector('[data-community-publication]');
            prepareAvatars(fragment.content);
            if (refresh) {
                publications.replaceChildren(fragment.content);
                window.history.replaceState(null, '', link.href);
                const heading = profile.querySelector('[data-community-heading]');
                heading.focus({preventScroll: true});
                heading.scrollIntoView();
            } else if (firstPublication) {
                link.replaceWith(fragment.content);
                firstPublication.focus();
            } else {
                status.tabIndex = -1;
                status.focus();
                link.remove();
            }
            status.textContent = firstPublication || refresh ? 'Publications actualisées.' : 'Aucune autre publication à afficher.';
        } catch {
            status.textContent = navigator.onLine
                ? 'Chargement impossible. Utilise le même bouton pour réessayer.'
                : 'La communauté est indisponible hors ligne. Reconnecte-toi pour réessayer.';
        } finally {
            loading = false;
            link.removeAttribute('aria-disabled');
            publications.removeAttribute('aria-busy');
        }
    });
})();
