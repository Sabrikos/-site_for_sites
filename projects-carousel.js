(() => {
    'use strict';

    const section = document.getElementById('projects');
    if (!section || section.dataset.carouselInitialized) return;
    const grid = section.querySelector('.projects-grid');
    const cards = Array.from(grid.querySelectorAll('.portfolio-card'));
    if (!cards.length) return;
    const phone = matchMedia('(max-width: 600px)');
    let active = Math.floor(cards.length / 2);
    let enabled = false;
    let width = 0;
    let readFrame = 0;
    let resizeFrame = 0;
    section.dataset.carouselInitialized = 'true';

    function center() {
        if (!enabled) return;
        const card = cards[active];
        grid.scrollTo({ left: card.offsetLeft + card.offsetWidth / 2 - grid.clientWidth / 2, behavior: 'instant' });
    }

    function readActive() {
        readFrame = 0;
        if (!enabled || resizeFrame) return;
        const middle = grid.scrollLeft + grid.clientWidth / 2;
        let closest = Infinity;
        for (let i = 0; i < cards.length; i++) {
            const distance = Math.abs(cards[i].offsetLeft + cards[i].offsetWidth / 2 - middle);
            if (distance < closest) { closest = distance; active = i; }
        }
    }

    function onScroll() {
        if (enabled && !readFrame && !resizeFrame) readFrame = requestAnimationFrame(readActive);
    }

    function onResize() {
        if (!enabled || grid.clientWidth === width) return;
        width = grid.clientWidth;
        cancelAnimationFrame(readFrame);
        readFrame = 0;
        cancelAnimationFrame(resizeFrame);
        resizeFrame = requestAnimationFrame(() => { center(); resizeFrame = 0; });
    }

    function onFocus(event) {
        // Keyboard focus reveals a full card; a pointer tap keeps its native link action.
        if (!event.target.matches(':focus-visible')) return;
        const index = cards.indexOf(event.target.closest('.portfolio-card'));
        if (index < 0) return;
        active = index;
        center();
    }

    function enable() {
        if (enabled) return;
        enabled = true;
        width = grid.clientWidth;
        grid.addEventListener('scroll', onScroll, { passive: true });
        grid.addEventListener('focusin', onFocus);
        window.addEventListener('resize', onResize, { passive: true });
        // All cards have reserved image geometry, so no image-load recenter is needed.
        center();
    }

    function disable() {
        if (!enabled) return;
        enabled = false;
        cancelAnimationFrame(readFrame);
        cancelAnimationFrame(resizeFrame);
        readFrame = resizeFrame = 0;
        grid.removeEventListener('scroll', onScroll);
        grid.removeEventListener('focusin', onFocus);
        window.removeEventListener('resize', onResize);
        grid.scrollTo({ left: 0, behavior: 'instant' });
    }

    function sync() { if (phone.matches) enable(); else disable(); }
    phone.addEventListener('change', sync);
    sync();
})();
