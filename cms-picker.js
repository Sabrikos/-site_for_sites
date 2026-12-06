(() => {
    'use strict';

    const section = document.querySelector('body.home-page .cms-section');
    if (!section || section.dataset.cmsPickerInitialized) return;
    const grid = section.querySelector('.cms-grid');
    const items = Array.from(grid.querySelectorAll(':scope > .cms-card')).map(card => ({
        card,
        heading: card.querySelector('h3'),
        name: card.querySelector('h3').textContent.trim(),
        description: card.querySelector('p').textContent.trim(),
    }));
    const phone = matchMedia('(max-width: 600px)');
    const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)');
    const originalRole = grid.getAttribute('role');
    const originalLabel = grid.getAttribute('aria-label');
    let active = Math.max(0, items.findIndex(item => item.name === 'WordPress'));
    let entries = [];
    let details, copy, title, paragraph, animation;
    let generation = 0;
    section.dataset.cmsPickerInitialized = 'true';

    function stopFade() {
        generation++;
        animation?.cancel();
        animation = null;
    }

    function write(index) {
        title.textContent = items[index].name;
        paragraph.textContent = items[index].description;
    }

    function show(index, animate = true) {
        if (!entries.length || (animate && index === active)) return;
        active = index;
        entries.forEach((entry, i) => {
            entry.card.classList.toggle('is-cms-selected', i === index);
            entry.button.setAttribute('aria-pressed', String(i === index));
        });
        const opacity = getComputedStyle(copy).opacity;
        stopFade();
        const current = generation;
        copy.style.opacity = opacity;
        if (!animate || reducedMotion.matches || !copy.animate) {
            write(index);
            copy.style.opacity = '1';
            return;
        }
        // Cancelled transitions continue from their visible opacity, never stale text.
        const outgoing = copy.animate([{ opacity }, { opacity: 0 }], {
            duration: 120, easing: 'ease-out', fill: 'forwards',
        });
        animation = outgoing;
        outgoing.finished.then(() => {
            if (current !== generation) return;
            copy.style.opacity = '0';
            outgoing.cancel();
            write(index);
            const incoming = copy.animate([{ opacity: 0 }, { opacity: 1 }], {
                duration: 180, easing: 'ease-out', fill: 'forwards',
            });
            animation = incoming;
            incoming.finished.then(() => {
                if (current !== generation) return;
                copy.style.opacity = '1';
                incoming.cancel();
                animation = null;
            }).catch(() => { /* A newer selection or breakpoint cancelled this fade. */ });
        }).catch(() => { /* A newer selection or breakpoint cancelled this fade. */ });
    }

    function makeCopy(item) {
        const node = document.createElement('div');
        node.className = 'cms-picker__copy';
        const heading = document.createElement('h3');
        const text = document.createElement('p');
        heading.textContent = item.name;
        text.textContent = item.description;
        node.append(heading, text);
        return node;
    }

    function enable() {
        if (entries.length) return;
        details = document.createElement('div');
        details.className = 'cms-picker__details';
        details.id = 'cms-platform-description';
        details.setAttribute('role', 'region');
        details.setAttribute('aria-labelledby', 'cms-selection-title');
        const measure = document.createElement('div');
        measure.className = 'cms-picker__measure';
        measure.setAttribute('aria-hidden', 'true');
        measure.inert = true;
        // All texts share one grid cell: its intrinsic maximum reserves enough height.
        items.forEach(item => measure.append(makeCopy(item)));
        copy = makeCopy(items[active]);
        copy.classList.add('cms-picker__content');
        copy.setAttribute('aria-live', 'polite');
        copy.setAttribute('aria-atomic', 'true');
        title = copy.querySelector('h3');
        title.id = 'cms-selection-title';
        paragraph = copy.querySelector('p');
        details.append(measure, copy);
        grid.after(details);
        grid.setAttribute('role', 'group');
        grid.setAttribute('aria-label', 'Платформы');
        entries = items.map((item, i) => {
            const originalId = item.heading.getAttribute('id');
            item.heading.id ||= `cms-platform-title-${i + 1}`;
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'cms-picker__button';
            button.setAttribute('aria-labelledby', item.heading.id);
            button.setAttribute('aria-controls', details.id);
            button.addEventListener('click', () => show(i));
            item.card.append(button);
            return { ...item, button, originalId };
        });
        section.classList.add('is-cms-picker');
        show(active, false);
    }

    function restoreAttribute(node, name, value) {
        if (value === null) node.removeAttribute(name);
        else node.setAttribute(name, value);
    }

    function disable() {
        stopFade();
        section.classList.remove('is-cms-picker');
        for (const entry of entries) {
            const focused = document.activeElement === entry.button;
            entry.button.remove();
            entry.card.classList.remove('is-cms-selected');
            restoreAttribute(entry.heading, 'id', entry.originalId);
            if (focused) {
                entry.heading.tabIndex = -1;
                entry.heading.focus({ preventScroll: true });
                entry.heading.addEventListener('blur', () => entry.heading.removeAttribute('tabindex'), { once: true });
            }
        }
        details?.remove();
        entries = [];
        details = copy = title = paragraph = null;
        restoreAttribute(grid, 'role', originalRole);
        restoreAttribute(grid, 'aria-label', originalLabel);
    }

    function sync() { if (phone.matches) enable(); else disable(); }
    phone.addEventListener('change', sync);
    reducedMotion.addEventListener('change', () => { if (entries.length) show(active, false); });
    sync();
})();
