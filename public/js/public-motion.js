(() => {
    const content = document.querySelector('.site-header + main');
    if (!content) return;

    const motionPreference = matchMedia('(prefers-reduced-motion: reduce)');
    if (motionPreference.matches) return;

    // Use a short entry animation when a browser cannot carry a snapshot across pages.
    let hasSnapshot = false;
    window.addEventListener('pagereveal', event => { hasSnapshot = Boolean(event.viewTransition); }, { once: true });

    function enterWithoutSnapshot() {
        if (hasSnapshot || motionPreference.matches || content.querySelector('.hero')) return;
        if (performance.getEntriesByType('navigation')[0]?.type !== 'navigate' || !document.referrer) return;

        const previous = new URL(document.referrer);
        const publicLinks = document.querySelectorAll('.site-header .brand, .site-nav a');
        const pagePath = url => url.pathname.replace(/\/index\.php$/, '/');
        const cameFromPublicPage = Array.from(publicLinks, link => new URL(link.href)).some(url =>
            url.origin === previous.origin && pagePath(url) === pagePath(previous));
        if (cameFromPublicPage && pagePath(previous) !== pagePath(location)) {
            content.classList.add('public-content-enter');
        }
    }

    requestAnimationFrame(enterWithoutSnapshot);

    if (!('IntersectionObserver' in window)) return;

    const revealTargets = content.querySelectorAll([
        '.services-intro', '.service-card', '.services-cta', '.public-page-hero',
        '.public-room-card', '.public-info-card', '.public-action-band',
        '.contact-information-card', '.public-contact-panel', '.room-amenities',
    ].join(', '));

    const observer = new IntersectionObserver(entries => {
        const groupPositions = new Map();
        for (const { target, isIntersecting } of entries) {
            if (!isIntersecting) continue;
            observer.unobserve(target);
            if (motionPreference.matches || target.matches(':focus-within')
                || target.querySelector(':target') || target.matches(':target')) continue;

            const group = target.parentElement;
            const position = groupPositions.get(group) ?? 0;
            groupPositions.set(group, position + 1);
            target.style.setProperty('--public-reveal-delay', `${Math.min(position, 2) * 40}ms`);
            target.classList.add('public-scroll-enter');
        }
    }, { threshold: 0.05 });

    for (const target of revealTargets) {
        // Content already visible on arrival is covered by the page or hero animation.
        if (target.getBoundingClientRect().top >= window.innerHeight) observer.observe(target);
    }
})();
