(() => {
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
