(() => {
    'use strict';

    const stack = document.getElementById('technologies');
    if (!stack || stack.dataset.accordionInitialized) return;
    const cards = Array.from(stack.querySelectorAll('.technology-group'));
    const phone = matchMedia('(max-width: 600px)');
    const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)');
    let active = 0;
    let entries = [];
    let visibilityFrame = 0;
    stack.dataset.accordionInitialized = 'true';

    function stopTracking() {
        cancelAnimationFrame(visibilityFrame);
        visibilityFrame = 0;
    }

    function keepVisible(entry, headerTop) {
        const start = performance.now();
        function track(now) {
            const top = entry.button.getBoundingClientRect().top;
            if (top < headerTop) window.scrollBy({ top: top - headerTop, behavior: 'instant' });
            visibilityFrame = !reducedMotion.matches && now - start < 340
                ? requestAnimationFrame(track) : 0;
        }
        // Track only a potentially obscured header, only for this transition.
        track(start);
    }

    function select(index) {
        stopTracking();
        const opening = active !== index;
        const headerTop = Math.max(window.visualViewport?.offsetTop || 0,
            document.querySelector('.main-header')?.getBoundingClientRect().bottom || 0) + 12;
        let finalTop = entries[index].button.getBoundingClientRect().top;
        for (let i = 0; i < index; i++) finalTop -= entries[i].panel.getBoundingClientRect().height;
        active = active === index ? -1 : index;
        for (const [i, entry] of entries.entries()) {
            const open = active === i;
            entry.card.classList.toggle('is-stack-open', open);
            entry.button.setAttribute('aria-expanded', String(open));
            entry.panel.setAttribute('aria-hidden', String(!open));
            entry.panel.inert = !open;
        }
        // Closing content above must not take the newly opened header under the sticky nav.
        if (opening && finalTop < headerTop) {
            keepVisible(entries[index], headerTop);
        }
    }

    function enable() {
        if (entries.length) return;
        entries = cards.map((card, i) => {
            const intro = card.querySelector('.studio-stack__intro');
            const heading = intro.querySelector('h3');
            const description = intro.querySelector('p');
            const list = card.querySelector('.technology-list');
            const titleParent = heading.parentElement;
            const originalId = heading.getAttribute('id');
            heading.id ||= `stack-category-${i + 1}`;

            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'stack-accordion__toggle';
            button.id = `stack-toggle-${i + 1}`;
            button.setAttribute('aria-labelledby', heading.id);
            button.setAttribute('aria-controls', `stack-panel-${i + 1}`);

            const panel = document.createElement('div');
            panel.className = 'stack-accordion__panel';
            panel.id = `stack-panel-${i + 1}`;
            panel.setAttribute('role', 'region');
            panel.setAttribute('aria-labelledby', heading.id);
            const clip = document.createElement('div');
            clip.className = 'stack-accordion__clip';
            const content = document.createElement('div');
            content.className = 'stack-accordion__content';
            content.append(description, list);
            clip.append(content);
            panel.append(clip);
            intro.append(button);
            card.append(panel);
            button.addEventListener('click', () => select(i));
            button.addEventListener('keydown', event => {
                const direction = event.key === 'ArrowDown' ? 1 : event.key === 'ArrowUp' ? -1 : 0;
                if (!direction && event.key !== 'Home' && event.key !== 'End') return;
                event.preventDefault();
                const next = event.key === 'Home' ? 0 : event.key === 'End' ? entries.length - 1
                    : (i + direction + entries.length) % entries.length;
                entries[next].button.focus();
            });
            const open = i === active;
            card.classList.toggle('is-stack-open', open);
            button.setAttribute('aria-expanded', String(open));
            panel.setAttribute('aria-hidden', String(!open));
            panel.inert = !open;
            return { card, intro, heading, description, list, titleParent, originalId, button, panel };
        });
        stack.classList.add('is-stack-accordion');
        for (const type of ['wheel', 'touchstart', 'resize']) window.addEventListener(type, stopTracking, { passive: true });
    }

    function disable() {
        stopTracking();
        for (const type of ['wheel', 'touchstart', 'resize']) window.removeEventListener(type, stopTracking);
        stack.classList.remove('is-stack-accordion');
        for (const entry of entries) {
            const hadFocus = entry.button === document.activeElement;
            entry.titleParent.append(entry.description);
            entry.card.append(entry.list);
            entry.button.remove();
            entry.panel.remove();
            entry.card.classList.remove('is-stack-open');
            if (entry.originalId === null) entry.heading.removeAttribute('id');
            else entry.heading.id = entry.originalId;
            if (hadFocus) {
                // Keep keyboard focus at the same category across the breakpoint.
                entry.heading.tabIndex = -1;
                entry.heading.focus({ preventScroll: true });
                entry.heading.addEventListener('blur', () => entry.heading.removeAttribute('tabindex'), { once: true });
            }
        }
        entries = [];
    }

    function sync() { if (phone.matches) enable(); else disable(); }
    phone.addEventListener('change', sync);
    sync();
})();
