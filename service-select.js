(() => {
    const select = document.getElementById('project_type');
    if (!select) return;
    const comment = document.getElementById('project_theme');
    const wrapper = document.createElement('div');
    wrapper.className = 'service-select';
    select.before(wrapper);
    wrapper.append(select);
    const trigger = document.createElement('button');
    trigger.type = 'button';
    trigger.className = 'service-select__trigger';
    trigger.id = 'service-select-trigger';
    trigger.setAttribute('aria-haspopup', 'listbox');
    trigger.setAttribute('aria-expanded', 'false');
    trigger.setAttribute('aria-controls', 'service-select-options');
    if (select.getAttribute('aria-describedby')) trigger.setAttribute('aria-describedby', select.getAttribute('aria-describedby'));
    const label = document.querySelector('label[for="project_type"]');
    if (label) { label.id = 'service-select-label'; label.htmlFor = trigger.id; }
    trigger.setAttribute('aria-labelledby', 'service-select-label service-select-trigger');
    const list = document.createElement('div');
    list.id = 'service-select-options';
    list.className = 'service-select__options';
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-labelledby', 'service-select-label');
    list.hidden = true;
    const options = Array.from(select.options);
    const rows = options.map(option => {
        const row = document.createElement('div');
        row.className = 'service-select__option';
        row.setAttribute('role', 'option');
        row.tabIndex = -1;
        row.textContent = option.value === '' ? 'Не выбирать услугу' : option.textContent.trim();
        row.addEventListener('click', () => choose(option.value));
        list.append(row);
        return row;
    });
    function sync() {
        if (comment) {
            select.required = comment.value.trim() === '';
            comment.required = select.value === '';
        }
        trigger.setAttribute('aria-required', String(select.required));
        trigger.textContent = select.selectedOptions[0]?.textContent.trim() || 'Выберите услугу';
        rows.forEach((row, index) => row.setAttribute('aria-selected', String(options[index].value === select.value)));
        if (select.value || !select.required) trigger.removeAttribute('aria-invalid');
    }
    const phone = matchMedia('(max-width: 1100px) and (pointer: coarse)');
    let layoutFrame = 0;
    function placeList() {
        layoutFrame = 0;
        if (list.hidden) return;
        list.classList.toggle('service-select__options--viewport', phone.matches);
        if (!phone.matches) {
            if (list.parentElement !== wrapper) wrapper.append(list);
            list.removeAttribute('style');
            return;
        }
        // A transformed/animated form must not become the fixed list's containing block.
        if (list.parentElement !== document.body) document.body.append(list);
        const viewport = window.visualViewport;
        const edge = 8;
        const top = Math.max((viewport?.offsetTop || 0) + edge,
            (document.querySelector('.main-header')?.getBoundingClientRect().bottom || 0) + edge);
        const bottom = (viewport?.offsetTop || 0) + (viewport?.height || innerHeight) - edge;
        const left = (viewport?.offsetLeft || 0) + edge;
        const right = (viewport?.offsetLeft || 0) + (viewport?.width || innerWidth) - edge;
        const rect = trigger.getBoundingClientRect();
        if (rect.bottom <= top || rect.top >= bottom) { close(); return; }
        const below = Math.max(0, bottom - rect.bottom - edge);
        const above = Math.max(0, rect.top - top - edge);
        const upward = below < Math.min(280, list.scrollHeight) && above > below;
        const height = Math.max(1, Math.min(280, upward ? above : below));
        const width = Math.min(rect.width, Math.max(1, right - left));
        list.style.width = width + 'px';
        list.style.left = Math.max(left, Math.min(rect.left, right - width)) + 'px';
        list.style.maxHeight = height + 'px';
        list.style.top = (upward
            ? Math.max(top, rect.top - edge - Math.min(height, list.scrollHeight + 2))
            : rect.bottom + edge) + 'px';
    }
    function schedulePlacement(event) {
        if (list.hidden || event?.target === list || layoutFrame) return;
        layoutFrame = requestAnimationFrame(placeList);
    }
    function watchPlacement(watch) {
        const method = watch ? 'addEventListener' : 'removeEventListener';
        window[method]('resize', schedulePlacement);
        window[method]('scroll', schedulePlacement, true);
        window.visualViewport?.[method]('resize', schedulePlacement);
        window.visualViewport?.[method]('scroll', schedulePlacement);
    }
    phone.addEventListener('change', () => {
        if (!list.hidden) { placeList(); watchPlacement(phone.matches); }
    });
    function close(restoreFocus = false) {
        list.hidden = true;
        watchPlacement(false);
        cancelAnimationFrame(layoutFrame);
        layoutFrame = 0;
        list.classList.remove('service-select__options--viewport');
        list.removeAttribute('style');
        if (list.parentElement !== wrapper) wrapper.append(list);
        trigger.setAttribute('aria-expanded', 'false');
        if (restoreFocus) trigger.focus();
    }
    function open(last = false) {
        list.hidden = false;
        trigger.setAttribute('aria-expanded', 'true');
        placeList();
        watchPlacement(phone.matches);
        const selected = options.findIndex(option => option.value === select.value);
        const row = rows[last ? rows.length - 1 : Math.max(0, selected)];
        row?.focus({ preventScroll: phone.matches });
        if (phone.matches && row) list.scrollTop = Math.max(0, row.offsetTop - list.clientHeight + row.offsetHeight);
    }
    function choose(value) {
        select.value = value;
        select.dispatchEvent(new Event('change', { bubbles: true }));
        close(true);
    }
    trigger.addEventListener('click', () => list.hidden ? open() : close());
    trigger.addEventListener('keydown', event => {
        if (['ArrowDown', 'ArrowUp'].includes(event.key)) { event.preventDefault(); open(event.key === 'ArrowUp'); }
    });
    list.addEventListener('keydown', event => {
        const index = rows.indexOf(document.activeElement);
        if (event.key === 'Escape') { event.preventDefault(); close(true); }
        else if (event.key === 'Tab') close(true);
        else if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); if (index >= 0) choose(options[index].value); }
        else if (['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) {
            event.preventDefault();
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? rows.length - 1 : (index + (event.key === 'ArrowDown' ? 1 : -1) + rows.length) % rows.length;
            rows[next]?.focus();
        } else if (event.key.length === 1) {
            rows.find(row => row.textContent.toLocaleLowerCase().startsWith(event.key.toLocaleLowerCase()))?.focus();
        }
    });
    document.addEventListener('pointerdown', event => { if (!wrapper.contains(event.target) && !list.contains(event.target)) close(); });
    // A short grace period lets the pointer cross the gap between trigger and list.
    let leaveTimer;
    wrapper.addEventListener('pointerenter', () => clearTimeout(leaveTimer));
    wrapper.addEventListener('pointerleave', event => {
        if (event.pointerType !== 'mouse') return;
        clearTimeout(leaveTimer);
        leaveTimer = setTimeout(() => {
            if (!wrapper.matches(':hover')) close(list.contains(document.activeElement));
        }, 180);
    });
    wrapper.addEventListener('focusout', () => setTimeout(() => { if (!wrapper.contains(document.activeElement) && !list.contains(document.activeElement)) close(); }, 0));
    list.addEventListener('focusout', () => {
        if (list.parentElement === wrapper) return;
        setTimeout(() => { if (!wrapper.contains(document.activeElement) && !list.contains(document.activeElement)) close(); }, 0);
    });
    select.addEventListener('change', sync);
    comment?.addEventListener('input', sync);
    document.querySelectorAll('[data-lead-service]').forEach(link => {
        link.addEventListener('click', () => {
            const value = link.dataset.leadService;
            if (options.some(option => option.value === value)) {
                select.value = value;
                select.dispatchEvent(new Event('change', {bubbles: true}));
                close();
            }
        });
    });
    select.addEventListener('invalid', () => { trigger.setAttribute('aria-invalid', 'true'); });
    select.addEventListener('focus', () => trigger.focus());
    select.form?.addEventListener('reset', () => setTimeout(sync, 0));
    select.classList.add('service-select__native');
    select.tabIndex = -1;
    wrapper.append(trigger, list);
    sync();
})();
