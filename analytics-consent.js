(() => {
    'use strict';
    const source = document.currentScript;
    function mount() {
    if (document.getElementById('analytics-preferences')) return;
    const counterId = 114096795;
    const storageKey = 'vegaAnalyticsConsent';
    const choiceDuration = 3 * 24 * 60 * 60 * 1000;
    const consentVersion = source?.dataset.consentVersion;
    const assetBase = new URL('.', source?.src || document.baseURI);
    const endpoint = new URL('api/analytics-consent.php', assetBase).href;
    const privacyUrl = new URL('privacy.php#analytics-cookies', assetBase).href;
    const production = ['vegastud1o.ru', 'www.vegastud1o.ru'].includes(location.hostname);
    let serverState = null;
    let running = false;
    let busy = false;
    let generation = 0;
    let expiryTimer;
    let refreshPromise;
    let panelAnimation;
    let panelOpen = false;
    let panelRevision = 0;
    let returnFocus;

    function storedChoice() {
        try {
            const value = JSON.parse(localStorage.getItem(storageKey));
            if (!value || !['accepted', 'rejected'].includes(value.choice) ||
                !Number.isFinite(value.chosenAt) || !Number.isFinite(value.expiresAt) ||
                value.chosenAt > Date.now() || value.expiresAt <= Date.now() ||
                value.expiresAt <= value.chosenAt || value.expiresAt > value.chosenAt + choiceDuration ||
                (consentVersion && value.version !== consentVersion)) return null;
            return value;
        } catch (error) { return null; }
    }

    function saveChoice(value) {
        try {
            if (value) localStorage.setItem(storageKey, JSON.stringify(value));
            else localStorage.removeItem(storageKey);
        } catch (error) { /* Blocked storage keeps analytics disabled. */ }
    }

    function clearAnalyticsStorage() {
        const ownedKey = (key) => /^_ym(?:_|114096795(?:_|$))/.test(key) ||
            /^ytm_(?:tf|tag)_114096795_/.test(key);
        for (const name of ['localStorage', 'sessionStorage']) {
            try {
                const storage = window[name];
                Object.keys(storage).filter(ownedKey).forEach((key) => storage.removeItem(key));
            } catch (error) { /* Browser settings can disable storage. */ }
        }
        const paths = new Set(['/']);
        let path = '';
        for (const part of location.pathname.split('/').filter(Boolean)) {
            path += '/' + part;
            paths.add(path);
            paths.add(path + '/');
        }
        const domains = new Set(['', location.hostname, '.' + location.hostname]);
        if (production) {
            domains.add('vegastud1o.ru');
            domains.add('.vegastud1o.ru');
        }
        for (const cookie of document.cookie.split(';')) {
            const name = cookie.trim().split('=')[0];
            if (!ownedKey(name)) continue;
            for (const cookiePath of paths) {
                for (const domain of domains) {
                    document.cookie = name + '=; Max-Age=0; path=' + cookiePath +
                        (domain ? '; domain=' + domain : '') +
                        (location.protocol === 'https:' ? '; Secure' : '') + '; SameSite=Lax';
                }
            }
        }
    }

    function stopCounter() {
        window['disableYaCounter' + counterId] = true;
        if (typeof window.ym === 'function') {
            window.ym(counterId, 'destruct');
            if (Array.isArray(window.ym.a)) {
                window.ym.a = window.ym.a.filter((args) => args[0] !== counterId);
            }
        }
        document.getElementById('vega-metrica-script')?.remove();
        const wasRunning = running;
        running = false;
        clearAnalyticsStorage();
        return wasRunning;
    }

    function startCounter() {
        if (!production || running) return;
        running = true;
        window['disableYaCounter' + counterId] = false;
        window.ym = window.ym || function () {
            (window.ym.a = window.ym.a || []).push(arguments);
        };
        window.ym.l = Date.now();
        window.ym(counterId, 'init', {
            ssr: true, webvisor: false, clickmap: false, trackLinks: false,
            trackHash: false, ecommerce: false, disableYtm: true, sendTitle: false,
            accurateTrackBounce: true, url: location.origin + location.pathname, referrer: ''
        });
        const script = document.createElement('script');
        script.id = 'vega-metrica-script';
        script.async = true;
        script.src = 'https://mc.yandex.ru/metrika/tag.js?id=' + counterId;
        document.head.appendChild(script);
    }

    async function request(options = {}) {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 8000);
        try {
            const response = await fetch(endpoint, {
                credentials: 'same-origin', cache: 'no-store', ...options, signal: controller.signal
            });
            const result = await response.json();
            if (!response.ok) throw new Error('Consent request failed');
            return result;
        } finally { clearTimeout(timeout); }
    }

    const panel = document.createElement('section');
    panel.id = 'analytics-preferences';
    panel.className = 'analytics-consent';
    panel.hidden = true;
    panel.setAttribute('aria-labelledby', 'analytics-heading');
    panel.innerHTML = `
        <div class="analytics-consent__copy">
            <h2 id="analytics-heading">Cookie и аналитика</h2>
            <p>С вашего разрешения Яндекс Метрика поможет улучшать сайт. Без согласия аналитика не работает.</p>
            <details class="analytics-consent__details">
                <summary>Подробнее о данных и сроках</summary>
                <p class="analytics-consent__text">Согласие или отказ сохраняются на 3 дня. Выбор можно изменить в подвале сайта.</p>
                <a href="${privacyUrl}" target="_blank" rel="noopener noreferrer">Политика обработки данных</a>
                · <a href="https://yandex.ru/legal/confidential/" target="_blank" rel="noopener noreferrer">Условия Яндекса</a>
            </details>
        </div>
        <div class="analytics-consent__actions">
            <button type="button" data-choice="accepted" disabled>Согласиться</button>
            <button type="button" data-choice="rejected">Отклонить</button>
        </div>
        <p class="analytics-consent__status" role="status"></p>`;
    const status = panel.querySelector('.analytics-consent__status');
    const accept = panel.querySelector('[data-choice="accepted"]');
    const reject = panel.querySelector('[data-choice="rejected"]');

    function showPanel(show) {
        document.querySelectorAll('[data-analytics-settings]').forEach(link =>
            link.setAttribute('aria-expanded', String(show)));
        if (show === panelOpen) return panelAnimation?.finished.catch(() => {}) || Promise.resolve();
        panelOpen = show;
        const interrupted = panelAnimation ? getComputedStyle(panel) : null;
        const from = interrupted ? {opacity: interrupted.opacity, transform: interrupted.transform} : null;
        panelAnimation?.cancel();
        panelAnimation = null;
        const reduced = matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (show) panel.hidden = false;
        if (reduced || typeof panel.animate !== 'function') {
            panel.hidden = !show;
            return Promise.resolve();
        }
        const animation = panel.animate(show ? [
            from || {opacity: 0, transform: 'translateY(20px)'}, {opacity: 1, transform: 'translateY(0)'}
        ] : [
            from || {opacity: 1, transform: 'translateY(0)'}, {opacity: 0, transform: 'translateY(20px)'}
        ], {duration: show ? 240 : 180, easing: 'cubic-bezier(.2,.7,.2,1)'});
        panelAnimation = animation;
        return animation.finished.then(() => {
            if (panelAnimation !== animation) return;
            panelAnimation = null;
            if (!show) panel.hidden = true;
        }, () => {});
    }

    function scheduleExpiry(local) {
        clearTimeout(expiryTimer);
        if (!local) return;
        expiryTimer = setTimeout(() => {
            const current = storedChoice();
            if (current) return scheduleExpiry(current);
            saveChoice(null);
            const reload = stopCounter();
            serverState = null;
            accept.disabled = true;
            showPanel(true);
            if (reload) location.reload();
            else refresh();
        }, Math.max(0, Math.min(local.expiresAt - Date.now(), 2147483647)));
    }

    function applyState(state) {
        serverState = state;
        panel.querySelector('.analytics-consent__text').textContent = state.text;
        accept.disabled = busy || (!!consentVersion && state.version !== consentVersion);
        let local = storedChoice();
        const accepted = local?.choice === 'accepted' && !local.pending &&
            state.choice === 'accepted' && local.receipt && local.receipt === state.receipt &&
            local.version === state.version && state.expiresAt > Date.now();
        if (accepted) {
            // Neither a GET nor a revisit can renew the original three-day deadline.
            if (state.expiresAt < local.expiresAt) {
                local = {...local, expiresAt: state.expiresAt};
                saveChoice(local);
            }
            startCounter();
        } else {
            const reload = stopCounter();
            if (local?.choice === 'accepted') { saveChoice(null); local = null; }
            if (reload) location.reload();
        }
        scheduleExpiry(local);
        // A background response must never dismiss an already open panel.
        if (!local) showPanel(true);
    }

    function confirmedChoice(state, decision) {
        return {...decision, pending: false, receipt: state.receipt, version: state.version,
            expiresAt: Math.min(decision.expiresAt, state.expiresAt)};
    }

    async function refresh() {
        if (busy) return;
        if (refreshPromise) return refreshPromise;
        const currentGeneration = ++generation;
        refreshPromise = (async () => {
            try {
                let state = await request();
                if (currentGeneration !== generation) return;
                const pending = storedChoice();
                if (pending?.choice === 'rejected' && pending.pending && pending.requestId) {
                    state = await request({method: 'POST',
                        headers: {'Content-Type': 'application/json', 'X-CSRF-Token': state.csrf},
                        body: JSON.stringify({choice: 'rejected', requestId: pending.requestId,
                            version: state.version, expectedReceipt: state.receipt})});
                    if (currentGeneration === generation && state.choice === 'rejected' && state.expiresAt > Date.now()) {
                        saveChoice(confirmedChoice(state, pending));
                    }
                }
                if (currentGeneration === generation) applyState(state);
            } catch (error) {
                if (currentGeneration !== generation) return;
                stopCounter();
                status.textContent = 'Аналитика выключена. Не удалось получить настройки. Попробуйте позже.';
                accept.disabled = true;
                // A failed API call cannot undo a saved rejection or show a saved preference briefly.
            }
        })().finally(() => {
            refreshPromise = null;
            // An explicit choice in another tab invalidates this GET: verify the latest receipt once.
            if (currentGeneration !== generation && !busy) refresh();
        });
        return refreshPromise;
    }

    document.addEventListener('click', event => {
        const link = event.target.closest('[data-analytics-settings]');
        if (!link) return;
        event.preventDefault();
        ++panelRevision;
        returnFocus = link;
        showPanel(true);
        panel.querySelector('button:not(:disabled)')?.focus({preventScroll: true});
        refresh();
    });
    panel.addEventListener('click', async event => {
        const button = event.target.closest('[data-choice]');
        if (!button || button.disabled || busy) return;
        const currentGeneration = ++generation;
        const decisionPanelRevision = panelRevision;
        busy = true;
        const nextChoice = button.dataset.choice;
        const chosenAt = Date.now();
        const decision = {choice: nextChoice, chosenAt, expiresAt: chosenAt + choiceDuration,
            version: consentVersion || serverState?.version, requestId: crypto.randomUUID(), pending: true};
        const reload = nextChoice === 'rejected' ? stopCounter() : false;
        accept.disabled = true;
        reject.disabled = true;
        status.textContent = 'Сохраняем выбор…';
        let closing = Promise.resolve();
        if (nextChoice === 'rejected') {
            // Rejection is effective immediately, even while the server is unavailable.
            saveChoice(decision);
            scheduleExpiry(decision);
            closing = showPanel(false);
        }
        try {
            serverState = serverState || await request();
            const state = await request({method: 'POST',
                headers: {'Content-Type': 'application/json', 'X-CSRF-Token': serverState.csrf},
                body: JSON.stringify({choice: nextChoice, requestId: decision.requestId,
                    version: serverState.version, expectedReceipt: serverState.receipt})});
            if (currentGeneration !== generation) return;
            if (state.choice !== nextChoice || state.receipt !== decision.requestId || state.expiresAt <= Date.now()) {
                throw new Error('Decision was superseded');
            }
            saveChoice(confirmedChoice(state, decision));
            applyState(state);
            status.textContent = '';
            if (decisionPanelRevision === panelRevision) {
                closing = showPanel(false);
                await closing;
                returnFocus?.focus({preventScroll: true});
            }
        } catch (error) {
            if (currentGeneration !== generation) return;
            stopCounter();
            status.textContent = 'Аналитика выключена. Записать выбор на сервере не удалось. Повторите попытку позже.';
            serverState = null;
            if (nextChoice === 'accepted') showPanel(true);
        } finally {
            busy = false;
            accept.disabled = !serverState || (!!consentVersion && serverState.version !== consentVersion);
            reject.disabled = false;
            if (currentGeneration !== generation) refresh();
            if (reload && decisionPanelRevision === panelRevision) { await closing; location.reload(); }
        }
    });
    window.addEventListener('storage', event => {
        if (event.key !== storageKey && event.key !== null) return;
        ++generation;
        const local = storedChoice();
        stopCounter();
        scheduleExpiry(local);
        showPanel(!local);
        refresh();
    });
    function revalidate() {
        if (busy) return;
        if (!storedChoice()) { stopCounter(); showPanel(true); }
        refresh();
    }
    window.addEventListener('pageshow', event => { if (event.persisted) revalidate(); });
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') revalidate();
    });
    // Decide visibility synchronously, before insertion/paint. Server state cannot cause a flash.
    const local = storedChoice();
    document.body.append(panel);
    showPanel(!local);
    scheduleExpiry(local);
    refresh();
    }

    function ready() {
        if (!document.body) {
            const observer = new MutationObserver(() => {
                if (document.body) { observer.disconnect(); ready(); }
            });
            observer.observe(document.documentElement, {childList: true});
            return;
        }
        const stylesheet = [...document.querySelectorAll('link[rel="stylesheet"]')].find(link =>
            new URL(link.href).pathname === new URL('analytics-consent.css', source?.src || document.baseURI).pathname);
        if (stylesheet && !stylesheet.sheet) {
            stylesheet.addEventListener('load', mount, {once: true});
            return;
        }
        mount();
    }
    ready();
})();
