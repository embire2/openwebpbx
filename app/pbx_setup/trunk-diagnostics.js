(() => {
    'use strict';
    const panel = document.querySelector('[data-trunk-diagnostics]');
    if (!panel) return;
    const field = name => panel.querySelector('[data-trunk-' + name + ']');
    const form = field('check');
    const token = field('token');
    const check = panel.querySelector('[data-provider-check]');
    const pause = field('pause');
    const notice = field('notice');
    const badge = field('status');
    const sync = field('sync');
    const events = field('events');
    const interval = 5000;
    const tones = {ok: 'success', warning: 'warning', error: 'error', neutral: 'neutral'};
    const labels = {ok: 'OK', warning: 'Warning', error: 'Error', neutral: 'Info'};
    let paused = false, stopped = false, pending = false, failures = 0;
    let poll, cooldown, checkedAt = '', previousLog = '', previousDetails = '';
    const validTime = value => typeof value === 'string' && Number.isFinite(Date.parse(value));
    const utc = value => new Date(value).toISOString().slice(0, 19).replace('T', ' ');
    function element(tag, value) {
        const item = document.createElement(tag);
        item.textContent = value;
        return item;
    }
    function setSync() {
        const state = stopped ? 'Stopped' : paused ? 'Paused' : failures ? 'Reconnecting' : checkedAt ? 'Live' : 'Connecting';
        sync.classList.toggle('live', state === 'Live');
        sync.textContent = state + (checkedAt ? ' · Updated ' + utc(checkedAt) + ' UTC' : '');
    }
    function showNotice(message) {
        notice.hidden = !message;
        if (notice.textContent !== message) notice.textContent = message;
    }
    function stop() {
        stopped = true;
        clearTimeout(poll);
        clearTimeout(cooldown);
        check.disabled = pause.disabled = true;
        showNotice('Access or trunk settings changed. Reopen this trunk to resume live updates.');
        badge.textContent = 'Status unavailable';
        badge.className = 'trunk-status muted';
        field('message').textContent = '';
        field('advice').hidden = field('details').hidden = field('log').hidden = true;
        field('next').textContent = '';
        field('details').replaceChildren();
        events.replaceChildren();
        setSync();
    }
    function render(data) {
        if (!validTime(data.checked_at) || !Object.hasOwn(tones, data.tone) ||
            typeof data.status !== 'string' || typeof data.message !== 'string' ||
            typeof data.next_step !== 'string' || !Array.isArray(data.details) || !Array.isArray(data.events)) {
            throw new Error('Invalid diagnostics');
        }
        const log = JSON.stringify(data.events);
        if (log !== previousLog) {
            const rows = data.events.map(event => {
                if (!validTime(event.at) || !Object.hasOwn(tones, event.tone) || typeof event.message !== 'string') {
                    throw new Error('Invalid event');
                }
                const row = document.createElement('li');
                const time = element('time', utc(event.at));
                time.dateTime = event.at;
                const severity = element('strong', labels[event.tone]);
                severity.className = tones[event.tone];
                row.append(time, severity, element('span', event.message));
                return row;
            });
            events.replaceChildren(...rows);
            events.hidden = rows.length === 0;
            field('empty').hidden = rows.length > 0;
            previousLog = log;
        }
        const details = JSON.stringify(data.details);
        if (details !== previousDetails) {
            const facts = data.details.map(fact => {
                const pair = document.createElement('div');
                pair.append(element('dt', fact.label), element('dd', fact.value));
                return pair;
            });
            field('details').replaceChildren(...facts);
            field('details').hidden = !facts.length;
            previousDetails = details;
        }
        if (badge.textContent !== data.status) badge.textContent = data.status;
        badge.className = 'trunk-status ' + tones[data.tone];
        field('message').textContent = data.message;
        field('advice').hidden = !data.next_step;
        field('next').textContent = data.next_step;
        field('log').hidden = false;
        checkedAt = data.checked_at;
        showNotice('');
    }
    function schedule() {
        clearTimeout(poll);
        if (!stopped && !paused && !pending && !document.hidden) {
            poll = setTimeout(() => refresh(false), Math.min(interval * 2 ** failures, 60000));
        }
    }
    async function refresh(manual) {
        if (pending || stopped || document.hidden || (!manual && paused)) return;
        clearTimeout(poll);
        pending = true;
        check.disabled = true;
        if (manual) {
            check.textContent = 'Checking…';
            check.setAttribute('aria-busy', 'true');
        }
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), manual ? 20000 : 10000);
        try {
            // Only the dedicated diagnostics form is sent, never the adjacent provider editor.
            const body = new URLSearchParams(new FormData(form));
            body.set('action', manual ? 'check' : 'status');
            const response = await fetch(form.action, {
                method: 'POST', mode: 'same-origin', credentials: 'same-origin', cache: 'no-store',
                redirect: 'manual', headers: {Accept: 'application/json'}, body, signal: controller.signal
            });
            if ([401, 403, 404, 409].includes(response.status) || response.type === 'opaqueredirect') return stop();
            // An expired PBX session can return the sign-in page with HTTP 200.
            if (response.headers?.get('Content-Type')?.includes('text/html')) return stop();
            const data = await response.json();
            if (data.token && /^[0-9a-f]{64}$/.test(data.token.name) && /^[0-9a-f]{64}$/.test(data.token.hash)) {
                token.name = data.token.name;
                token.value = data.token.hash;
            }
            if (!response.ok) throw new Error('Check unavailable');
            if (data.domain_uuid !== body.get('domain_uuid') || data.gateway_uuid !== body.get('gateway_uuid')) return stop();
            render(data);
            failures = 0;
        } catch (_) {
            failures++;
            badge.textContent = 'Status unavailable';
            badge.className = 'trunk-status muted';
            showNotice('Unable to refresh. Earlier results may be out of date.' + (paused ? '' : ' Retrying automatically.'));
        } finally {
            clearTimeout(timeout);
            pending = false;
            if (manual && !stopped) {
                // The server measures the cooldown from the end of the network check.
                cooldown = setTimeout(() => {
                    cooldown = null;
                    check.textContent = 'Check now';
                    check.disabled = pending || stopped;
                }, 15000);
            }
            check.textContent = cooldown && !stopped ? 'Check again shortly' : 'Check now';
            check.removeAttribute('aria-busy');
            check.disabled = stopped || Boolean(cooldown);
            setSync();
            schedule();
        }
    }
    form.addEventListener('submit', event => {
        event.preventDefault();
        if (!check.disabled) refresh(true);
    });
    pause.addEventListener('click', () => {
        paused = !paused;
        pause.textContent = paused ? 'Resume live updates' : 'Pause live updates';
        setSync();
        if (paused) clearTimeout(poll);
        else refresh(false);
    });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) clearTimeout(poll);
        else refresh(false);
    });
    window.addEventListener('pagehide', () => clearTimeout(poll));
    window.addEventListener('pageshow', event => { if (event.persisted) refresh(false); });
    form.hidden = false;
    setSync();
    refresh(false);
})();
