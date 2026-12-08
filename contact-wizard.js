(() => {
    'use strict';

    const section = document.getElementById('application');
    const form = section?.querySelector('form[data-single-submit]');
    const contacts = document.getElementById('contact-links');
    if (!form || !contacts || form.dataset.wizardInitialized) return;
    form.dataset.wizardInitialized = 'true';
    const phone = matchMedia('(max-width: 600px)');
    const desktop = matchMedia('(min-width: 901px)');
    const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)');
    const name = form.elements.customer_name;
    const number = form.elements.customer_phone;
    const service = form.elements.project_type;
    const comment = form.elements.project_theme;
    const urgency = form.elements.project_urgency;
    const consent = form.querySelector('.form-consent');
    const submit = form.querySelector('button[type="submit"]');
    const next = form.querySelector('.contact-next');
    const items = section.querySelector('.contact-items');
    const preferences = form.querySelector('.contact-preferences');
    const telegram = form.elements.telegram_username;
    const noValidate = form.noValidate;
    let active = 0;
    let enabled = false;
    let mode = '';
    let ui;

    function closeService() {
        const trigger = form.querySelector('.service-select__trigger');
        if (trigger?.getAttribute('aria-expanded') === 'true') trigger.click();
    }

    function createUI() {
        const fields = [name, number, service, comment, urgency].map(field => field.closest('.form-group'));
        const entries = [...fields, preferences, consent, submit, next].filter(Boolean).map(node => {
            const marker = document.createComment('mobile contact field');
            node.before(marker);
            return { node, marker };
        });
        const contactMarker = document.createComment('desktop contacts');
        items.before(contactMarker);
        const progress = document.createElement('div');
        progress.className = 'contact-progress';
        progress.innerHTML = '<div class="contact-progress__labels" role="status" aria-atomic="true"><span></span><span></span></div><div class="contact-progress__bar" aria-hidden="true"><span></span><span></span></div>';
        const steps = document.createElement('div');
        steps.className = 'contact-steps';
        const panels = ['Расскажите о задаче', 'Как с вами связаться?'].map((title, index) => {
            const panel = document.createElement('div');
            panel.className = 'contact-step';
            panel.setAttribute('role', 'group');
            panel.setAttribute('aria-labelledby', 'contact-step-title-' + index);
            const heading = document.createElement('h3');
            heading.id = 'contact-step-title-' + index;
            heading.tabIndex = -1;
            heading.textContent = title;
            panel.append(heading);
            steps.append(panel);
            return panel;
        });
        const error = document.createElement('p');
        error.className = 'contact-step-error';
        error.setAttribute('role', 'alert');
        error.hidden = true;
        next.addEventListener('click', () => { if (validate(0)) show(1, true); });
        const back = document.createElement('button');
        back.type = 'button';
        back.className = 'contact-back';
        back.innerHTML = '<span aria-hidden="true">←</span> Назад';
        back.addEventListener('click', () => show(0, true));
        const contactRow = document.createElement('div');
        contactRow.className = 'contact-person-row';
        const arrows = Array.from(items.querySelectorAll('strong a'), link => {
            const arrow = document.createElement('span');
            arrow.className = 'contact-link-arrow';
            arrow.setAttribute('aria-hidden', 'true');
            arrow.textContent = '↗';
            return { link, arrow };
        });
        const emailLabel = items.querySelector('a[href^="mailto:"]').closest('.contact-item').querySelector(':scope > div > span');
        return { entries, fields, contactMarker, progress, steps, panels, error, next, back, contactRow, arrows, emailLabel, emailText: emailLabel.textContent };
    }

    function show(index, focus = false) {
        closeService();
        active = index;
        ui.panels.forEach((panel, i) => {
            panel.classList.toggle('is-current', i === active);
            panel.inert = i !== active;
            panel.setAttribute('aria-hidden', String(i !== active));
        });
        const labels = ui.progress.querySelector('.contact-progress__labels').children;
        labels[0].textContent = 'Шаг ' + (active + 1) + ' из 2';
        labels[1].textContent = active === 0 ? 'О проекте' : 'Контакты';
        ui.progress.classList.toggle('is-last-step', active === 1);
        if (!focus) return;
        (mode === 'desktop' ? ui.progress.querySelector('[role="status"]') : ui.panels[active].querySelector('h3')).focus({ preventScroll: true });
        const top = ui.progress.getBoundingClientRect().top;
        const edge = Math.max(window.visualViewport?.offsetTop || 0,
            document.querySelector('.main-header')?.getBoundingClientRect().bottom || 0) + 12;
        if (top < edge) window.scrollTo({ top: scrollY + top - edge, behavior: reducedMotion.matches ? 'instant' : 'smooth' });
    }

    function validate(index) {
        if (index === 1) {
            // Same name/phone rules as OrderService::validateCustomer; the server remains authoritative.
            const length = Array.from(name.value.trim()).length;
            name.setCustomValidity(length < 2 || length > 150 ? 'Введите имя от 2 до 150 символов.' : '');
            number.setCustomValidity(/^[0-9+()\-\s]{7,30}$/u.test(number.value.trim()) ? '' : 'Введите корректный номер телефона.');
            if (!telegram.disabled) {
                telegram.setCustomValidity(/^@?[A-Za-z][A-Za-z0-9_]{4,31}$/.test(telegram.value.trim()) ? '' : 'Укажите имя пользователя Telegram: от 5 до 32 латинских букв, цифр или знаков подчёркивания, начиная с буквы.');
            }
        }
        const fields = index === 0 ? [service, comment, urgency] : [name, number, form.elements.spaceweb_consent];
        if (index === 1 && !telegram.disabled) fields.splice(2, 0, telegram);
        const invalid = fields.find(field => !field.validity.valid);
        if (!invalid) return true;
        if (active !== index) show(index, true);
        if (invalid === service) {
            service.checkValidity();
            ui.error.textContent = 'Выберите услугу или расскажите о проекте.';
            ui.error.hidden = false;
            form.querySelector('.service-select__trigger')?.focus();
        } else invalid.reportValidity();
        return false;
    }

    function onSubmit(event) {
        if (!enabled) return;
        if (active === 0) {
            event.preventDefault();
            if (validate(0)) show(1, true);
            return;
        }
        if (!validate(0) || !validate(1)) event.preventDefault();
    }

    function onKey(event) {
        if (!enabled || active !== 0 || event.key !== 'Enter' || event.isComposing ||
            event.target.matches('textarea, select, button, [role="option"], a')) return;
        event.preventDefault();
        if (validate(0)) show(1, true);
    }

    function clearError(event) {
        if (!enabled) return;
        if (event.target === name || event.target === number) event.target.setCustomValidity('');
        if (event.target === telegram) telegram.setCustomValidity('');
        ui.error.hidden = true;
    }

    function syncContactMethod() {
        if (!preferences) return;
        const hasPreferences = mode === 'desktop' || mode === 'mobile';
        const isTelegram = hasPreferences && form.elements.contact_method.value === 'telegram';
        preferences.disabled = !hasPreferences;
        preferences.hidden = !hasPreferences;
        telegram.disabled = !isTelegram;
        telegram.required = isTelegram;
        telegram.setCustomValidity('');
        const field = preferences.querySelector('.contact-telegram-field');
        field.classList.toggle('is-open', isTelegram);
        field.inert = !isTelegram;
        field.setAttribute('aria-hidden', String(!isTelegram));
    }

    function sync() {
        const nextMode = phone.matches ? 'mobile' : desktop.matches ? 'desktop' : 'none';
        if (nextMode === mode) return;
        closeService();
        mode = nextMode;
        enabled = mode !== 'none';
        if (ui) {
            ui.entries.forEach(({ node, marker }) => marker.after(node));
            ui.progress.remove();
            ui.steps.remove();
            ui.contactRow.remove();
            ui.contactMarker.after(items);
            ui.arrows.forEach(({ arrow }) => arrow.remove());
            ui.emailLabel.textContent = ui.emailText;
        }
        section.classList.remove('is-contact-wizard', 'is-contact-desktop-wizard');
        contacts.classList.remove('is-ready');
        syncContactMethod();
        if (enabled) {
            ui ||= createUI();
            form.noValidate = true;
            form.insertBefore(ui.progress, ui.entries[0].marker);
            form.insertBefore(ui.steps, ui.entries[0].marker);
            ui.panels[0].append(...ui.fields.slice(2), ui.error, ui.next);
            if (mode === 'desktop') {
                ui.progress.querySelector('[role="status"]').tabIndex = -1;
                ui.contactRow.append(...ui.fields.slice(0, 2));
                ui.panels[1].append(ui.back, ui.contactRow, preferences, consent, submit);
            } else {
                ui.panels[1].append(...ui.fields.slice(0, 2), preferences, consent, submit, ui.back);
            }
            next.hidden = false;
            if (mode === 'mobile') {
                contacts.append(items);
                ui.arrows.forEach(({ link, arrow }) => link.append(arrow));
                ui.emailLabel.textContent = 'Электронная почта';
                section.classList.add('is-contact-wizard');
                contacts.classList.add('is-ready');
            } else section.classList.add('is-contact-desktop-wizard');
            if (section.querySelector('.errors') && [service, comment].every(field => field.validity.valid)) active = 1;
            show(active);
        } else {
            next.hidden = true;
            form.noValidate = noValidate;
            name.setCustomValidity('');
            number.setCustomValidity('');
            section.classList.remove('is-contact-wizard');
            contacts.classList.remove('is-ready');
        }
    }

    // Capture runs before single-submit.js; an intermediate step never locks the submit button.
    form.addEventListener('submit', onSubmit, true);
    form.addEventListener('keydown', onKey);
    form.addEventListener('input', clearError);
    form.addEventListener('change', clearError);
    preferences?.addEventListener('change', syncContactMethod);
    phone.addEventListener('change', sync);
    desktop.addEventListener('change', sync);
    sync();
})();
