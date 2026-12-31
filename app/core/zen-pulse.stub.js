/**
 * Zen Pulse Engine v2 (Livewire-3-Grade Realtime + SPA Navigation)
 * Zero-dependency: Smart DOM Morphing, Hover-Prefetched SPA (`zen-navigate`),
 * AbortController coalescing, `zen-loading`, `zen-poll`, `zen-model`, HMAC signed state & CSRF.
 */
(function () {
    'use strict';

    class ZenPulseEngine {
        constructor() {
            const base = (typeof window.ZEN_BASE_URL !== 'undefined' && window.ZEN_BASE_URL)
                ? window.ZEN_BASE_URL.replace(/\/+$/, '')
                : window.location.origin;
            this.endpoint = base + '/_zen/pulse';
            this.controllers = new Map();   // AbortController per component ID
            this.debounceTimers = new Map();
            this.pollTimers = new Map();
            this.prefetchCache = new Map(); // URL -> { html, ts }

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', () => this.boot());
            } else {
                this.boot();
            }
        }

        boot() {
            this.bindEvents();
            this.initPollers();
            window.addEventListener('popstate', () => {
                this.navigate(window.location.href, false);
            });
        }

        getCsrfToken() {
            const meta = document.querySelector('meta[name="csrf-token"]');
            return meta ? meta.getAttribute('content') : '';
        }

        findComponentRoot(el) {
            return el.closest('[zen-id], [zen-component]');
        }

        // =====================================================================
        // Smart DOM Morphing (Diff & Patch only changed nodes/attrs/values)
        // =====================================================================
        morphChildren(fromParent, toParent) {
            const fromNodes = Array.from(fromParent.childNodes);
            const toNodes = Array.from(toParent.childNodes);
            const max = Math.max(fromNodes.length, toNodes.length);

            for (let i = 0; i < max; i++) {
                const oldNode = fromNodes[i];
                const newNode = toNodes[i];

                if (!newNode) {
                    if (oldNode) oldNode.remove();
                    continue;
                }
                if (!oldNode) {
                    fromParent.appendChild(newNode.cloneNode(true));
                    continue;
                }
                this.morphNode(oldNode, newNode);
            }
        }

        morphNode(oldNode, newNode) {
            if (oldNode.nodeType !== newNode.nodeType || oldNode.nodeName !== newNode.nodeName) {
                oldNode.replaceWith(newNode.cloneNode(true));
                return;
            }

            if (oldNode.nodeType === Node.TEXT_NODE || oldNode.nodeType === Node.COMMENT_NODE) {
                if (oldNode.nodeValue !== newNode.nodeValue) {
                    oldNode.nodeValue = newNode.nodeValue;
                }
                return;
            }

            // Sync attributes
            for (const attr of Array.from(oldNode.attributes)) {
                if (!newNode.hasAttribute(attr.name)) {
                    oldNode.removeAttribute(attr.name);
                }
            }
            for (const attr of Array.from(newNode.attributes)) {
                if (oldNode.getAttribute(attr.name) !== attr.value) {
                    oldNode.setAttribute(attr.name, attr.value);
                }
            }

            // Preserve active input focus & cursor while syncing non-focused inputs
            if (oldNode.tagName === 'INPUT' || oldNode.tagName === 'TEXTAREA' || oldNode.tagName === 'SELECT') {
                const isFocused = document.activeElement === oldNode;
                if (oldNode.type === 'checkbox' || oldNode.type === 'radio') {
                    oldNode.checked = newNode.hasAttribute('checked');
                } else if (!isFocused && oldNode.value !== newNode.value) {
                    oldNode.value = newNode.value;
                }
                if (oldNode.tagName !== 'SELECT') return;
            }

            this.morphChildren(oldNode, newNode);
        }

        // =====================================================================
        // SPA Single-Page Navigation (`zen-navigate` + Hover Prefetching)
        // =====================================================================
        isSameOrigin(url) {
            try {
                const parsed = new URL(url, window.location.origin);
                return parsed.origin === window.location.origin;
            } catch (e) {
                return false;
            }
        }

        setProgress(pct) {
            let bar = document.getElementById('zen-progress');
            if (!bar) {
                bar = document.createElement('div');
                bar.id = 'zen-progress';
                document.body.appendChild(bar);
            }
            if (pct === 0) {
                bar.style.opacity = '0';
                bar.style.width = '0%';
            } else if (pct >= 100) {
                bar.style.width = '100%';
                setTimeout(() => { bar.style.opacity = '0'; bar.style.width = '0%'; }, 180);
            } else {
                bar.style.opacity = '1';
                bar.style.width = pct + '%';
            }
        }

        async prefetch(url) {
            if (!this.isSameOrigin(url)) return;
            const cached = this.prefetchCache.get(url);
            if (cached && Date.now() - cached.ts < 15000) return;

            try {
                const res = await fetch(url, {
                    headers: { 'X-Zen-Navigate': 'true', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                });
                if (res.ok) {
                    this.prefetchCache.set(url, { html: await res.text(), ts: Date.now() });
                }
            } catch (_) {}
        }

        async navigate(url, pushState = true) {
            if (!this.isSameOrigin(url)) {
                window.location.href = url;
                return;
            }

            this.setProgress(35);
            try {
                let html;
                const cached = this.prefetchCache.get(url);
                if (cached && Date.now() - cached.ts < 15000) {
                    html = cached.html;
                    this.prefetchCache.delete(url);
                } else {
                    const res = await fetch(url, {
                        headers: { 'X-Zen-Navigate': 'true', 'X-Requested-With': 'XMLHttpRequest' },
                        credentials: 'same-origin',
                    });
                    if (!res.ok) {
                        window.location.href = url;
                        return;
                    }
                    html = await res.text();
                }

                this.setProgress(80);
                const doc = new DOMParser().parseFromString(html, 'text/html');
                const newTitle = doc.querySelector('title');
                if (newTitle && newTitle.textContent) {
                    document.title = newTitle.textContent;
                }

                const newMain = doc.querySelector('main#zen-main') || doc.querySelector('main');
                const curMain = document.querySelector('main#zen-main') || document.querySelector('main');

                if (newMain && curMain) {
                    this.morphChildren(curMain, newMain);
                } else if (doc.body) {
                    this.morphChildren(document.body, doc.body);
                }

                if (pushState) {
                    history.pushState({ zenSpa: true }, '', url);
                }
                window.scrollTo({ top: 0, behavior: 'instant' });
                this.initPollers();
                this.setProgress(100);
            } catch (err) {
                this.setProgress(0);
                window.location.href = url;
            }
        }

        // =====================================================================
        // Event Delegation (Click, Model, Submit, Navigate, Hover Prefetch)
        // =====================================================================
        bindEvents() {
            // Hover prefetch for SPA links
            document.addEventListener('mouseenter', (e) => {
                const link = e.target && e.target.closest ? e.target.closest('a[zen-navigate]') : null;
                if (link && link.href) {
                    this.prefetch(link.href);
                }
            }, true);

            // Click delegation: zen-click, zen-dispatch & zen-navigate
            document.addEventListener('click', (e) => {
                const dispatchEl = e.target.closest('[zen-dispatch]');
                if (dispatchEl) {
                    e.preventDefault();
                    const { action: eventName, args } = this.parseAction(dispatchEl.getAttribute('zen-dispatch'));
                    this.dispatch(eventName, ...args);
                    return;
                }

                const clickEl = e.target.closest('[zen-click]');
                if (clickEl) {
                    e.preventDefault();
                    const root = this.findComponentRoot(clickEl);
                    if (root) this.callAction(root, clickEl.getAttribute('zen-click'));
                    return;
                }

                const navLink = e.target.closest('a[zen-navigate]');
                if (navLink && navLink.href && !e.metaKey && !e.ctrlKey && !e.shiftKey && !e.altKey && navLink.target !== '_blank') {
                    e.preventDefault();
                    this.navigate(navLink.href, true);
                }
            });

            // Reactive input binding: zen-model / zen-model.live / zen-model.debounce.150ms
            document.addEventListener('input', (e) => {
                const modelEl = e.target.closest('[zen-model]');
                if (!modelEl) return;
                const root = this.findComponentRoot(modelEl);
                if (!root) return;

                const propName = modelEl.getAttribute('zen-model');
                const val = modelEl.type === 'checkbox' ? modelEl.checked : modelEl.value;
                const delayAttr = modelEl.getAttribute('zen-debounce');
                const delay = delayAttr ? parseInt(delayAttr, 10) : 120;

                const key = (root.getAttribute('zen-id') || '') + ':' + propName;
                clearTimeout(this.debounceTimers.get(key));
                this.debounceTimers.set(key, setTimeout(() => {
                    this.updateProperty(root, propName, val);
                }, delay));
            });

            // Form submission: zen-submit
            document.addEventListener('submit', (e) => {
                const formEl = e.target.closest('[zen-submit]');
                if (!formEl) return;
                e.preventDefault();
                const root = this.findComponentRoot(formEl);
                if (root) this.callAction(root, formEl.getAttribute('zen-submit'));
            });
        }

        // =====================================================================
        // Realtime Polling (`zen-poll="2s"` or `zen-poll="500ms"` + visibility pause)
        // =====================================================================
        initPollers() {
            for (const timer of this.pollTimers.values()) {
                clearInterval(timer);
            }
            this.pollTimers.clear();

            document.querySelectorAll('[zen-poll]').forEach((el) => {
                const root = this.findComponentRoot(el) || el;
                const spec = (el.getAttribute('zen-poll') || '3s').trim();
                const action = el.getAttribute('zen-poll-action') || '';
                const ms = spec.endsWith('ms') ? parseInt(spec, 10) : (parseFloat(spec) * 1000);
                const interval = Math.max(500, isNaN(ms) ? 3000 : ms);

                const id = root.getAttribute('zen-id') || Math.random().toString(36);
                const timer = setInterval(() => {
                    if (document.hidden || !document.body.contains(root)) return;
                    if (action) {
                        this.callAction(root, action, true);
                    } else {
                        const data = this.getComponentData(root);
                        this.send(root, data, true);
                    }
                }, interval);
                this.pollTimers.set(id, timer);
            });
        }

        getComponentData(componentEl) {
            const id = componentEl.getAttribute('zen-id') || '';
            const component = componentEl.getAttribute('zen-component') || '';
            const checksum = componentEl.getAttribute('zen-checksum') || '';
            let stateRaw = componentEl.getAttribute('zen-state') || '{}';
            let state = {};
            try {
                state = JSON.parse(stateRaw);
            } catch (err) {
                console.error('ZenPulse state parse error:', err);
            }
            return { id, component, state, checksum };
        }

        parseAction(actionStr) {
            const match = actionStr.match(/^([a-zA-Z0-9_]+)(?:\((.*)\))?$/);
            if (!match) return { action: actionStr, args: [] };
            let args = [];
            if (match[2]) {
                try { args = JSON.parse('[' + match[2] + ']'); }
                catch (e) { args = [match[2].replace(/^['"]|['"]$/g, '')]; }
            }
            return { action: match[1], args };
        }

        toggleLoading(componentEl, isLoading) {
            componentEl.querySelectorAll('[zen-loading]').forEach((el) => {
                el.style.display = isLoading ? 'inline-flex' : 'none';
            });
        }

        callAction(componentEl, actionStr, silent = false) {
            const { id, component, state, checksum } = this.getComponentData(componentEl);
            const { action, args } = this.parseAction(actionStr);
            return this.send(componentEl, { id, component, state, checksum, action, args }, silent);
        }

        /**
         * Broadcast an event + data payload to all mounted Zen Pulse components listening to it
         * (plus emit a native browser CustomEvent `zen:<event>` for external JS listeners!).
         */
        dispatch(eventName, ...payload) {
            return this.deliverEvent({ name: eventName, target: null, payload });
        }

        dispatchTo(targetComponent, eventName, ...payload) {
            return this.deliverEvent({ name: eventName, target: targetComponent, payload });
        }

        deliverEvent(evt, sourceId = null) {
            const eventName = evt.name;
            const target = evt.target ? String(evt.target).toLowerCase() : null;
            const payload = Array.isArray(evt.payload) ? evt.payload : (evt.payload !== undefined ? [evt.payload] : []);

            // Emit standard DOM CustomEvent for JS interop
            window.dispatchEvent(new CustomEvent('zen:' + eventName, { detail: payload.length === 1 ? payload[0] : payload }));

            // Deliver to every listening Zen Pulse component on the page in parallel!
            const targets = document.querySelectorAll('[zen-id][zen-listeners]');
            const promises = [];
            targets.forEach((el) => {
                const elId = el.getAttribute('zen-id');
                if (sourceId && elId === sourceId) return;
                const elComp = (el.getAttribute('zen-component') || '').toLowerCase();
                if (target && elComp !== target) return;

                let list = [];
                try { list = JSON.parse(el.getAttribute('zen-listeners') || '[]'); } catch (_) {}
                if (Array.isArray(list) && list.includes(eventName)) {
                    const data = this.getComponentData(el);
                    promises.push(this.send(el, { ...data, event: eventName, payload }, true));
                }
            });
            return Promise.all(promises);
        }

        updateProperty(componentEl, property, value) {
            const { id, component, state, checksum } = this.getComponentData(componentEl);
            return this.send(componentEl, { id, component, state, checksum, property, value }, false);
        }

        async send(componentEl, payload, silent = false) {
            const compId = payload.id || 'default';
            // Cancel stale in-flight request for this component (zero queue lag!)
            if (this.controllers.has(compId)) {
                this.controllers.get(compId).abort();
            }
            const controller = new AbortController();
            this.controllers.set(compId, controller);

            if (!silent) this.toggleLoading(componentEl, true);

            try {
                const headers = {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                };
                const csrf = this.getCsrfToken();
                if (csrf) headers['X-CSRF-TOKEN'] = csrf;

                const response = await fetch(this.endpoint, {
                    method: 'POST',
                    headers,
                    body: JSON.stringify(payload),
                    signal: controller.signal,
                    credentials: 'same-origin',
                });

                if (!response.ok) {
                    const errBody = await response.json().catch(() => ({}));
                    throw new Error(errBody.error || ('HTTP ' + response.status));
                }

                const result = await response.json();
                if (result.html !== undefined) {
                    const template = document.createElement('template');
                    template.innerHTML = result.html.trim();
                    this.morphChildren(componentEl, template.content);

                    componentEl.setAttribute('zen-state', JSON.stringify(result.state || {}));
                    if (result.checksum) {
                        componentEl.setAttribute('zen-checksum', result.checksum);
                    }
                    // Broadcast any cross-component events emitted by the server!
                    if (Array.isArray(result.events) && result.events.length > 0) {
                        for (const evt of result.events) {
                            this.deliverEvent(evt, result.id || payload.id);
                        }
                    }
                }
            } catch (error) {
                if (error.name !== 'AbortError') {
                    console.error('ZenPulse error:', error);
                }
            } finally {
                if (this.controllers.get(compId) === controller) {
                    this.controllers.delete(compId);
                    if (!silent) this.toggleLoading(componentEl, false);
                }
            }
        }
    }

    window.ZenPulse = new ZenPulseEngine();
})();
