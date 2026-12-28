(() => {
    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('[data-private-navigation-avatar]').forEach((avatar) => {
            const showAvatar = () => {
                if (avatar.complete && avatar.naturalWidth > 0) {
                    avatar.hidden = false;
                    avatar.nextElementSibling.style.display = 'none';
                }
            };
            avatar.addEventListener('load', showAvatar);
            showAvatar();
        });
    });

    window.addEventListener('pagehide', (event) => {
        if (event.persisted) {
            document.documentElement.hidden = true;
        }
    });

    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            window.location.reload();
        }
    });
})();
