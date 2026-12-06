(() => {
    'use strict';
    const main = document.querySelector('main.tariffs-page');
    if (!main || main.dataset.mobileTariffsInitialized) return;
    if (typeof window.HTMLDialogElement?.prototype.showModal !== 'function') return;
    main.dataset.mobileTariffsInitialized = 'true';
    const phone = matchMedia('(max-width: 600px), (max-width: 1100px) and (max-height: 500px) and (pointer: coarse)');
    const reduced = matchMedia('(prefers-reduced-motion: reduce)');
    const cards = Array.from(main.querySelectorAll('.landing-offer'));
    const cart = main.querySelector('#cart');
    const trigger = document.querySelector('.main-header .cart-menu-link');
    if (!cart || !trigger) return;
    const triggerAttrs = ['aria-controls', 'aria-expanded', 'aria-haspopup'].map(key => [key, trigger.getAttribute(key)]);
    const cartTitle = cart.querySelector('h2');
    const titleId = cartTitle.getAttribute('id');
    const cartMarker = document.createComment('desktop tariff cart');
    cart.before(cartMarker);
    const selectedBefore = new WeakMap();
    let enabled = false;
    let entries;
    let sheet;
    let clearPosition;
    let closeButton;
    let sheetAnimation;
    let sheetRevision = 0;
    let locked = false;
    let savedY = 0;
    let opener;
    let toast;
    let toastCount;
    let toastTimer;
    let toastAnimation;
    let toastRevision = 0;

    function markerFor(node) {
        const marker = document.createComment('desktop tariff content');
        node.before(marker);
        return { node, marker };
    }

    function createEntry(card) {
        const title = card.querySelector('h2');
        const price = card.querySelector('.landing-offer__price');
        const description = card.querySelector('.landing-offer__title-row p');
        const badges = card.querySelector('.landing-offer__badges');
        const body = card.querySelector('.landing-offer__body, .other-offer__body');
        const image = card.querySelector('.landing-offer__visual, .tariffs-alien');
        const positions = [title, price, description, badges, body, image].map(markerFor);
        const content = document.createElement('div');
        content.className = 'tariff-mobile-content';
        const preview = document.createElement('div');
        preview.className = 'tariff-mobile-preview';
        const picture = document.createElement('div');
        picture.className = 'tariff-mobile-picture';
        const heading = document.createElement('div');
        heading.className = 'tariff-mobile-heading';
        preview.append(picture, heading);
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'tariff-details-toggle';
        button.id = 'tariff-details-toggle-' + card.id;
        button.setAttribute('aria-controls', 'tariff-details-' + card.id);
        button.innerHTML = '<span>Что входит в разработку</span><span class="tariff-details-arrow" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="m6 9 6 6 6-6"/></svg></span>';
        const panel = document.createElement('div');
        panel.className = 'tariff-details';
        panel.id = 'tariff-details-' + card.id;
        panel.setAttribute('role', 'region');
        panel.setAttribute('aria-labelledby', button.id);
        const clip = document.createElement('div');
        clip.className = 'tariff-details-clip';
        panel.append(clip);
        const entry = { card, positions, title, price, description, badges, body, image, content, preview, picture, heading, button, panel, clip, open: false };
        button.addEventListener('click', () => setExpanded(entry, !entry.open));
        return entry;
    }

    function setExpanded(entry, open) {
        entry.open = open;
        entry.button.firstElementChild.textContent = open ? 'Свернуть подробности' : 'Что входит в разработку';
        entry.button.setAttribute('aria-expanded', String(open));
        entry.panel.classList.toggle('is-open', open);
        entry.panel.setAttribute('aria-hidden', String(!open));
        if (!open && entry.panel.contains(document.activeElement)) entry.button.focus({ preventScroll: true });
        entry.panel.inert = !open;
    }

    function createSheet() {
        sheet = document.createElement('dialog');
        sheet.className = 'tariff-cart-sheet';
        sheet.id = 'tariff-cart-sheet';
        sheet.setAttribute('aria-labelledby', 'tariff-sheet-title');
        closeButton = document.createElement('button');
        closeButton.type = 'button';
        closeButton.className = 'tariff-sheet-close';
        closeButton.setAttribute('aria-label', 'Закрыть корзину');
        closeButton.innerHTML = '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>';
        sheet.append(closeButton);
        closeButton.addEventListener('click', () => closeSheet());
        sheet.addEventListener('cancel', event => { event.preventDefault(); closeSheet(); });
        sheet.addEventListener('click', event => { if (event.target === sheet) closeSheet(); });
        sheet.addEventListener('close', () => { if (!sheet.open) unlock(); });
        sheet.addEventListener('keydown', event => {
            if (event.key !== 'Tab') return;
            const controls = Array.from(sheet.querySelectorAll('button:not(:disabled)'));
            const first = controls[0], last = controls[controls.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus({ preventScroll: true });
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus({ preventScroll: true });
            }
        });
        // The cart's existing renderer replaces rows after removal; keep focus in the modal.
        sheet.addEventListener('click', event => {
            if (!event.target.closest('.cart-remove')) return;
            (cart.querySelector('.cart-remove') || closeButton).focus({ preventScroll: true });
        });
        cart.querySelector('#checkoutButton').addEventListener('click', () => { if (enabled) closeSheet(true, false); });
    }

    function lock() {
        if (locked) return;
        locked = true;
        savedY = scrollY;
        document.body.classList.add('tariff-cart-is-open');
        document.documentElement.classList.add('tariff-cart-lock');
    }

    function unlock() {
        if (!locked) return;
        locked = false;
        document.body.classList.remove('tariff-cart-is-open');
        document.documentElement.classList.remove('tariff-cart-lock');
        window.scrollTo({ top: savedY, behavior: 'instant' });
        trigger.setAttribute('aria-expanded', 'false');
    }

    function openSheet(source = trigger) {
        if (!enabled) return;
        const menu = document.querySelector('.mobile-menu-toggle');
        if (menu?.getAttribute('aria-expanded') === 'true') menu.click();
        hideToast(true);
        opener = source;
        const wasOpen = sheet.open;
        const start = wasOpen ? getComputedStyle(sheet).transform : 'translateY(100%)';
        ++sheetRevision;
        sheetAnimation?.cancel();
        sheet.classList.remove('is-closing');
        lock();
        if (!wasOpen) sheet.showModal();
        trigger.setAttribute('aria-expanded', 'true');
        closeButton.focus({ preventScroll: true });
        if (!reduced.matches) {
            sheetAnimation = sheet.animate([{ transform: start }, { transform: 'translateY(0)' }], { duration: 320, easing: 'cubic-bezier(.22,1,.36,1)' });
        }
    }

    function closeSheet(immediate = false, focus = true) {
        if (!sheet?.open) return;
        const revision = ++sheetRevision;
        const start = getComputedStyle(sheet).transform;
        sheetAnimation?.cancel();
        const finish = () => {
            if (revision !== sheetRevision) return;
            sheet.close();
            sheet.classList.remove('is-closing');
            sheetAnimation?.cancel();
            unlock();
            if (focus && opener?.isConnected) opener.focus({ preventScroll: true });
        };
        if (immediate || reduced.matches) { finish(); return; }
        sheet.classList.add('is-closing');
        sheetAnimation = sheet.animate([{ transform: start }, { transform: 'translateY(100%)' }], { duration: 320, easing: 'ease-in', fill: 'forwards' });
        sheetAnimation.finished.then(finish).catch(() => {});
    }

    function createToast() {
        toast = document.createElement('div');
        toast.className = 'tariff-added-toast';
        toast.hidden = true;
        toast.innerHTML = '<svg class="tariff-toast-check" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="m7.5 12 3 3 6-6"/></svg><div class="tariff-toast-copy" role="status" aria-atomic="true"><strong>Услуга добавлена</strong> <span></span></div><button type="button" class="tariff-toast-go">Перейти <span aria-hidden="true">↗</span></button>';
        toastCount = toast.querySelector('.tariff-toast-copy > span');
        toast.querySelector('button').addEventListener('click', () => openSheet(trigger));
        toast.addEventListener('focusin', () => clearTimeout(toastTimer));
        toast.addEventListener('focusout', () => { toastTimer = setTimeout(() => hideToast(), 2500); });
        toast.addEventListener('pointerenter', event => { if (event.pointerType === 'mouse') clearTimeout(toastTimer); });
        toast.addEventListener('pointerleave', event => { if (event.pointerType === 'mouse') toastTimer = setTimeout(() => hideToast(), 2500); });
    }

    function updateToastCount() {
        const count = window.VegaCart.read().length;
        const word = count % 10 === 1 && count % 100 !== 11 ? 'услуга' : count % 10 >= 2 && count % 10 <= 4 && (count % 100 < 12 || count % 100 > 14) ? 'услуги' : 'услуг';
        toastCount.textContent = 'В корзине ' + count + ' ' + word;
        return count;
    }

    function hideToast(immediate = false) {
        clearTimeout(toastTimer);
        if (!toast || toast.hidden) return;
        const revision = ++toastRevision;
        const opacity = getComputedStyle(toast).opacity;
        toastAnimation?.cancel();
        if (immediate || reduced.matches) { toast.hidden = true; return; }
        toastAnimation = toast.animate([{ opacity }, { opacity: 0 }], { duration: 160, fill: 'forwards' });
        toastAnimation.finished.then(() => { if (revision === toastRevision) { toast.hidden = true; toastAnimation.cancel(); } }).catch(() => {});
    }

    function showToast() {
        if (!enabled || !updateToastCount()) return;
        ++toastRevision;
        clearTimeout(toastTimer);
        toastAnimation?.cancel();
        const hidden = toast.hidden;
        toast.hidden = false;
        if (hidden && !reduced.matches) toastAnimation = toast.animate([{ opacity: 0, transform: 'translateY(-8px)' }, { opacity: 1, transform: 'translateY(0)' }], { duration: 220, easing: 'ease-out' });
        toastTimer = setTimeout(() => hideToast(), 4000);
    }

    for (const button of main.querySelectorAll('.tariff-button')) {
        button.addEventListener('click', () => { if (enabled) selectedBefore.set(button, button.getAttribute('aria-pressed') === 'true'); }, true);
        // Registered after the original cart handler: no new storage or add/remove logic.
        button.addEventListener('click', () => {
            if (!enabled || selectedBefore.get(button) || button.getAttribute('aria-pressed') !== 'true') return;
            if (window.VegaCart.contains(button.dataset.id)) showToast();
        });
    }
    window.addEventListener('vega:cart-changed', () => { if (enabled && toast && !toast.hidden && !updateToastCount()) hideToast(); });
    trigger.addEventListener('click', event => {
        if (!enabled || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button > 0) return;
        event.preventDefault();
        openSheet();
    });
    window.addEventListener('pageshow', event => { if (event.persisted) closeSheet(true, false); });

    function sync() {
        if (phone.matches === enabled) return;
        enabled = phone.matches;
        if (enabled) {
            entries ||= cards.map(createEntry);
            if (!sheet) createSheet();
            if (!toast) createToast();
            clearPosition ||= markerFor(cart.querySelector('#clearCartButton'));
            clearPosition.node.remove();
            main.classList.add('is-mobile-tariffs');
            document.body.classList.add('is-mobile-tariffs-page');
            for (const entry of entries) {
                entry.picture.append(entry.image);
                entry.heading.append(entry.title, entry.price);
                entry.clip.append(entry.body);
                entry.content.append(entry.preview, entry.description, entry.badges, entry.button, entry.panel);
                entry.card.prepend(entry.content);
                setExpanded(entry, entry.open);
            }
            cartTitle.id = 'tariff-sheet-title';
            sheet.prepend(cart);
            main.append(sheet);
            document.body.append(toast);
            trigger.setAttribute('aria-controls', sheet.id);
            trigger.setAttribute('aria-haspopup', 'dialog');
            trigger.setAttribute('aria-expanded', 'false');
        } else {
            closeSheet(true, false);
            hideToast(true);
            for (const entry of entries) {
                entry.positions.forEach(({ node, marker }) => marker.after(node));
                entry.content.remove();
            }
            clearPosition.marker.after(clearPosition.node);
            cartMarker.after(cart);
            if (titleId === null) cartTitle.removeAttribute('id'); else cartTitle.id = titleId;
            sheet.remove();
            toast.remove();
            main.classList.remove('is-mobile-tariffs');
            document.body.classList.remove('is-mobile-tariffs-page');
            triggerAttrs.forEach(([key, value]) => { if (value === null) trigger.removeAttribute(key); else trigger.setAttribute(key, value); });
        }
    }
    phone.addEventListener('change', sync);
    sync();
})();
