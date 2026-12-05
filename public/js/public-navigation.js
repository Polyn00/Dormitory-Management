(() => {
    const nav = document.querySelector('.site-nav');
    const current = nav?.querySelector('[aria-current="page"]');
    const indicator = nav?.querySelector('.site-nav-indicator');
    if (!current || !indicator) return;

    const links = new Map(Array.from(nav.querySelectorAll('[data-public-page]'), link => [link.dataset.publicPage, link]));
    const storageKey = 'dormEase.publicNavigation:' + new URL(current.closest('header').querySelector('.brand').href).pathname;
    const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)');
    const text = document.createRange();
    let animation;

    function position(link) {
        const origin = nav.getBoundingClientRect();
        text.selectNodeContents(link);
        const label = text.getBoundingClientRect();
        return {
            transform: `translate(${label.left - origin.left - nav.clientLeft}px, ${label.bottom - origin.top - nav.clientTop + 3}px)`,
            width: `${label.width}px`,
        };
    }

    function place() {
        animation?.cancel();
        Object.assign(indicator.style, position(current));
        indicator.hidden = false;
    }

    function enterPage() {
        let previous;
        try {
            previous = links.get(sessionStorage.getItem(storageKey));
            sessionStorage.setItem(storageKey, current.dataset.publicPage);
        } catch {
            // The current page indicator also works when browser storage is unavailable.
        }

        place();
        if (previous && previous !== current && !reducedMotion.matches) {
            animation = indicator.animate([position(previous), position(current)], {
                duration: 325,
                easing: 'cubic-bezier(.22, .61, .36, 1)',
            });
        }
    }

    enterPage();
    window.addEventListener('pageshow', event => { if (event.persisted) enterPage(); });
    window.addEventListener('resize', place);
    reducedMotion.addEventListener('change', place);
})();
