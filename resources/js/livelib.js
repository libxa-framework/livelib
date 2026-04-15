/**
 * LiveLib.js — Reactive client for LibxaFrame
 *
 * Fixes in this version:
 *  - File uploads: wait for /livelib/upload response BEFORE sending the
 *    update_property request — previously the token was sent before storage
 *    confirmed, causing "must be a file" validation errors.
 *  - ll:redirect event handled (PHP redirect() helper).
 *  - ll:validation-error surfaces per-field errors without crashing.
 *  - Morph preserves focused element value so typing doesn't lose characters.
 *  - Debounce is per component+property (not per component) so two different
 *    inputs can update independently.
 *  - Loading state is properly cleaned up even when an error is thrown.
 *  - CSRF token is read from <meta name="csrf-token"> if not passed to init().
 */
(function () {
    'use strict';

    class LiveLib {
        constructor() {
            this.endpoint  = '/livelib/message';
            this.token     = '';
            /** @type {Map<string, {el: Element, component: string, state: object, checksum: string}>} */
            this.components = new Map();
            this.loading    = new Set();
            /** @type {Map<string, ReturnType<typeof setTimeout>>} */
            this.debounces  = new Map();
            /** @type {Map<string, number>} */
            this.lastProcessedRequestId = new Map();
            this.requestCount = 0;
        }

        // ── Bootstrap ───────────────────────────────────────────────────

        init(endpoint, token) {
            this.endpoint = endpoint || this.endpoint;
            this.token    = token
                || document.querySelector('meta[name="csrf-token"]')?.content
                || '';

            this._scanAndMount();
            this._setupGlobalListeners();
        }

        // ── Mount ────────────────────────────────────────────────────────

        _scanAndMount() {
            document.querySelectorAll('[data-ll-component]').forEach(el => {
                const id = el.dataset.llId;
                if (id && !this.components.has(id)) {
                    this._mount(el);
                }
            });
        }

        _mount(el) {
            const id        = el.dataset.llId;
            const component = el.dataset.llComponent;
            let   state     = {};
            try { state = JSON.parse(el.dataset.llState || '{}'); } catch (_) {}
            const checksum  = el.dataset.llChecksum || '';

            this.components.set(id, { el, component, state, checksum });
            this._bindEvents(el, id);
        }

        // ── Event binding ────────────────────────────────────────────────

        _bindEvents(root, id) {
            // lib:click
            root.querySelectorAll('[lib\\:click]').forEach(el => {
                el.onclick = e => {
                    e.preventDefault();
                    this._call(id, el.getAttribute('lib:click'));
                };
            });

            // lib:model + lib:model.lazy  (text, select, textarea — NOT file)
            // NOTE: [lib\:model] does NOT match [lib:model.lazy] — they are
            // different attribute names, so we query both and deduplicate.
            const modelEls = new Set([
                ...root.querySelectorAll('[lib\\:model]:not(input[type="file"])'),
                ...root.querySelectorAll('[lib\\:model\\.lazy]:not(input[type="file"])'),
            ]);

            modelEls.forEach(el => {
                const isLazy = el.hasAttribute('lib:model.lazy');
                const prop   = isLazy
                    ? el.getAttribute('lib:model.lazy')
                    : el.getAttribute('lib:model');
                const evt    = isLazy ? 'change' : 'input';

                el.addEventListener(evt, e => {
                    this._debounceUpdate(id, prop, e.target.value);
                });
            });

            // lib:model on file inputs — full upload flow
            root.querySelectorAll('input[type="file"][lib\\:model]').forEach(el => {
                el.onchange = e => {
                    const file = e.target.files?.[0];
                    if (!file) return;
                    const prop = el.getAttribute('lib:model');
                    this._uploadFile(id, prop, file);
                };
            });

            // form lib:submit
            root.querySelectorAll('form[lib\\:submit]').forEach(el => {
                el.onsubmit = e => {
                    e.preventDefault();
                    this._call(id, el.getAttribute('lib:submit'));
                };
            });

            // lib:keydown.enter
            root.querySelectorAll('[lib\\:keydown\\.enter]').forEach(el => {
                el.onkeydown = e => {
                    if (e.key !== 'Enter') return;
                    e.preventDefault();
                    this._call(id, el.getAttribute('lib:keydown.enter'));
                };
            });

            // lib:keydown.escape
            root.querySelectorAll('[lib\\:keydown\\.escape]').forEach(el => {
                el.onkeydown = e => {
                    if (e.key !== 'Escape') return;
                    e.preventDefault();
                    this._call(id, el.getAttribute('lib:keydown.escape'));
                };
            });

            // lib:input (explicit input event binding separate from model)
            root.querySelectorAll('[lib\\:input]').forEach(el => {
                el.oninput = e => {
                    this._call(id, el.getAttribute('lib:input'));
                };
            });

            // lib:change
            root.querySelectorAll('[lib\\:change]').forEach(el => {
                el.onchange = e => {
                    this._call(id, el.getAttribute('lib:change'));
                };
            });
        }

        // ── Debounced model update ────────────────────────────────────────

        _debounceUpdate(id, prop, value) {
            const key = `${id}::${prop}`;
            clearTimeout(this.debounces.get(key));
            this.debounces.set(key, setTimeout(() => {
                this.debounces.delete(key);
                this._sendUpdateProperty(id, prop, value);
            }, 150));
        }

        _sendUpdateProperty(id, prop, value) {
            const requestId = ++this.requestCount;
            this._startLoading(id);
            this._send({ 
                type: 'update_property', 
                id, 
                property: prop, 
                value,
                requestId 
            });
        }

        // ── Action parsing + calling ──────────────────────────────────────

        _parseAction(action) {
            if (!action) return { method: null, params: [] };
            const m = action.match(/^([^(]+)(?:\(([^)]*)\))?$/);
            if (!m)   return { method: action, params: [] };

            const method    = m[1].trim();
            const rawParams = (m[2] || '').trim();
            if (!rawParams) return { method, params: [] };

            const params = rawParams.split(',').map(p => {
                p = p.trim();
                if (/^['"]/.test(p)) return p.slice(1, -1);
                if (p === 'true')    return true;
                if (p === 'false')   return false;
                if (p === 'null')    return null;
                if (!isNaN(p))       return Number(p);
                return p;
            });

            return { method, params };
        }

        _call(id, action) {
            const { method, params } = this._parseAction(action);
            if (!method) return;

            // Magic: $set('prop', value) — shorthand for update_property
            if (method === '$set' && params.length >= 2) {
                this._debounceUpdate(id, params[0], params[1]);
                return;
            }

            // CRITICAL: Since we are about to call a direct method, any 
            // pending debounced property updates for this component are 
            // now obsolete. Cancel them to prevent older state from 
            // overwriting our results later.
            [...this.debounces.keys()].forEach(key => {
                if (key.startsWith(id + '::')) {
                    clearTimeout(this.debounces.get(key));
                    this.debounces.delete(key);
                }
            });

            // Gather current input values (both lib:model and lib:model.lazy)
            // to send alongside the call so server always has the latest DOM values.
            const inputs = {};
            const comp   = this.components.get(id);
            if (comp) {
                const inputEls = new Set([
                    ...comp.el.querySelectorAll('[lib\\:model]:not(input[type="file"])'),
                    ...comp.el.querySelectorAll('[lib\\:model\\.lazy]:not(input[type="file"])'),
                ]);
                inputEls.forEach(el => {
                    const isLazy = el.hasAttribute('lib:model.lazy');
                    const p = isLazy
                        ? el.getAttribute('lib:model.lazy')
                        : el.getAttribute('lib:model');
                    if (p) inputs[p] = el.value;
                });
            }

            const requestId = ++this.requestCount;
            this._startLoading(id);
            this._send({ 
                type: 'call', 
                id, 
                method, 
                params, 
                inputs,
                requestId 
            });
        }

        // ── File upload ──────────────────────────────────────────────────
        //
        // CRITICAL FIX: We MUST await the upload response before sending the
        // update_property request. The old code called updateState() while the
        // upload was still in flight, so the server received an empty string
        // instead of the token path — causing "must be a file" validation errors.

        async _uploadFile(id, prop, file) {
            this._startLoading(id);

            const fd = new FormData();
            fd.append('file', file);

            let token;
            try {
                const resp = await fetch('/livelib/upload', {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': this.token,
                        'X-Libxa-Reactive': 'true',
                    },
                    body: fd,
                });

                const json = await resp.json();

                if (!resp.ok) {
                    throw new Error(json.error || `Upload failed (${resp.status})`);
                }

                token = json.path;
            } catch (err) {
                console.error('[LiveLib] Upload error:', err);
                this._toast(err.message || 'File upload failed.', 'error');
                this._stopLoading(id);
                return;
            }

            // Upload succeeded — now tell the server about the token
            this._sendUpdateProperty(id, prop, token);
        }

        // ── HTTP transport ────────────────────────────────────────────────

        async _send(data) {
            const comp = this.components.get(data.id);
            if (!comp) {
                console.warn('[LiveLib] Component not found:', data.id);
                return;
            }

            const payload = {
                ...data,
                component: comp.component,
                state:     comp.state,
                checksum:  comp.checksum,
            };

            try {
                const requestId = payload.requestId;
                console.log(`[LiveLib] Sending ${payload.type}${payload.method ? (': ' + payload.method) : ''} [ID: ${requestId}]`, payload.state);

                const resp = await fetch(this.endpoint, {
                    method:  'POST',
                    headers: {
                        'Content-Type':    'application/json',
                        'Accept':          'application/json',
                        'X-CSRF-TOKEN':    this.token,
                        'X-Libxa-Reactive':'true',
                    },
                    body: JSON.stringify(payload),
                });

                if (resp.status === 422) {
                    const result = await resp.json();
                    this._handleError(result, payload.id);
                    return;
                }

                if (!resp.ok) {
                    throw new Error(`Server returned ${resp.status}`);
                }

                const result = await resp.json();
                
                // Track request ID in the result so handleMessage knows it
                result._requestId = requestId;

                this._handleMessage(result);

            } catch (err) {
                console.error('[LiveLib] Network error:', err);
                this._toast(err.message || 'Connection lost.', 'error');
                this._stopLoading(data.id);
            }
        }

        // ── Message handling ─────────────────────────────────────────────

        _handleMessage(msg) {
            if (!msg.id) return;

            // ── Request Sequencing ────────────────────────────────────────────
            // Ensure we don't process a stale response that arrived late
            const lastId = this.lastProcessedRequestId.get(msg.id) || 0;
            if (msg._requestId && msg._requestId < lastId) {
                console.warn(`[LiveLib] Discarding stale response for component ${msg.id} (Got: ${msg._requestId}, Last: ${lastId})`);
                this._stopLoading(msg.id);
                return;
            }
            if (msg._requestId) {
                this.lastProcessedRequestId.set(msg.id, msg._requestId);
            }

            if (msg.type === 'patch') {
                this._applyPatch(msg);
            } else if (msg.type === 'error') {
                this._handleError(msg, msg.id);
            }

            // Dispatch browser events queued by the component
            (msg.events || []).forEach(ev => {
                // Built-in: redirect
                if (ev.event === 'll:redirect') {
                    window.location.href = ev.data?.url || '/';
                    return;
                }
                // Built-in: validation errors (update component errors display)
                if (ev.event === 'll:validation-error') {
                    const comp = this.components.get(msg.id);
                    if (comp) this._renderValidationErrors(comp.el, ev.data?.errors || {});
                    return;
                }
                window.dispatchEvent(new CustomEvent(ev.event, { detail: ev.data }));
            });
        }

        _handleError(msg, id) {
            if (msg.errors) {
                console.error('[LiveLib] Validation Error:', msg.message);
                Object.keys(msg.errors).forEach(key => {
                    console.error(`  - ${key}: ${msg.errors[key].join(', ')}`);
                });
            } else {
                console.error('[LiveLib] Server error:', msg.message || 'Unknown error');
            }

            const comp = this.components.get(id);
            if (comp && msg.errors) {
                this._renderValidationErrors(comp.el, msg.errors);
            }

            this._toast(msg.message || 'An error occurred.', 'error');
            this._stopLoading(id);
        }

        _applyPatch(msg) {
            const comp = this.components.get(msg.id);
            if (!comp) return;

            if (msg.html) {
                this._morph(comp.el, msg.html);
            }

            if (msg.state) {
                comp.state    = msg.state;
                comp.checksum = msg.checksum;
            }

            this._bindEvents(comp.el, msg.id);
            this._stopLoading(msg.id);
        }

        // ── Morph ─────────────────────────────────────────────────────────
        //
        // We use innerHTML replacement but carefully preserve the focused
        // element value so typing into a lib:model input doesn't lose characters.

        _morph(root, newHtml) {
            // Remember which element has focus and its current value
            const activeEl       = document.activeElement;
            const activeId       = activeEl?.id || null;
            const activeName     = activeEl?.getAttribute('name') || null;
            const activeVal      = activeEl?.value ?? null;
            const activeSelStart = activeEl?.selectionStart ?? null;
            const activeSelEnd   = activeEl?.selectionEnd   ?? null;

            // Parse new HTML
            const parser = new DOMParser();
            const doc    = parser.parseFromString(newHtml.trim(), 'text/html');
            const newEl  = [...doc.body.childNodes].find(n => n.nodeType === 1);
            
            if (!newEl) {
                console.warn('[LiveLib] Morph failed: No root element found in response HTML.');
                return;
            }

            // ── 1. Reconcile Attributes ───────────────────────────────────────
            // Remove attributes that no longer exist (except data-ll-* ones)
            [...root.attributes].forEach(attr => {
                if (!attr.name.startsWith('data-ll-') && !newEl.hasAttribute(attr.name)) {
                    root.removeAttribute(attr.name);
                }
            });

            // Set/update attributes from the new element (except data-ll-*)
            [...newEl.attributes].forEach(attr => {
                if (!attr.name.startsWith('data-ll-')) {
                    root.setAttribute(attr.name, attr.value);
                }
            });

            // ── 2. Reconcile Content ──────────────────────────────────────────
            // If the new element from the server is basically the same tag as the 
            // current wrapper root, we replace innerHTML.
            root.innerHTML = newEl.innerHTML;

            console.log(`[LiveLib] Patch Applied: ${root.dataset.llComponent} (#${root.dataset.llId})`);

            // ── 3. Restore Focus & Cursor ─────────────────────────────────────
            const restore = (el) => {
                if (!el || el === document.activeElement) return;
                
                el.focus();
                
                // CRITICAL GUARD: Only restore the old value if the server 
                // didn't explicitly change it to something else.
                // If the new DOM already has a different value, the server won.
                const newValueOnDisk = el.value;
                if (activeVal !== null && newValueOnDisk === activeVal) {
                    el.value = activeVal;
                }

                if (activeSelStart !== null && el.setSelectionRange) {
                    try { el.setSelectionRange(activeSelStart, activeSelEnd); } catch (_) {}
                }
            };

            if (activeId) {
                restore(document.getElementById(activeId));
            } else if (activeName) {
                restore(root.querySelector(`[name="${activeName}"]`));
            }
        }

        // ── Validation error display ──────────────────────────────────────

        _renderValidationErrors(root, errors) {
            // Remove old server-rendered error messages
            root.querySelectorAll('[data-ll-error]').forEach(el => el.remove());

            Object.entries(errors).forEach(([field, messages]) => {
                const msgs = Array.isArray(messages) ? messages : [messages];
                const input = root.querySelector(
                    `[lib\\:model="${field}"], [lib\\:model\\.lazy="${field}"], [name="${field}"]`
                );
                if (!input) return;

                const span = document.createElement('span');
                span.dataset.llError = field;
                span.className = 'll-error-message';
                span.textContent = msgs[0] || '';
                span.style.cssText = 'color:#ef4444;font-size:0.75rem;display:block;margin-top:0.2rem';

                input.classList.add('ll-input-error');
                input.insertAdjacentElement('afterend', span);
            });
        }

        // ── Loading state ─────────────────────────────────────────────────

        _startLoading(id) {
            this.loading.add(id);
            const comp = this.components.get(id);
            if (!comp) return;
            this._applyLoadingState(comp.el, true);
        }

        _stopLoading(id) {
            this.loading.delete(id);
            const comp = this.components.get(id);
            if (!comp) return;
            this._applyLoadingState(comp.el, false);
        }

        _applyLoadingState(root, isLoading) {
            root.querySelectorAll('[lib\\:loading]').forEach(el => {
                const cls  = el.getAttribute('lib:loading.class');
                const attr = el.getAttribute('lib:loading.attr');
                const rm   = el.hasAttribute('lib:loading.remove');

                if (isLoading) {
                    if (cls)  cls.split(' ').forEach(c => el.classList.add(c));
                    if (attr) el.setAttribute(attr, '');
                    if (rm)   el.style.display = 'none';
                    else if (!cls && !attr) el.style.removeProperty('display');
                } else {
                    if (cls)  cls.split(' ').forEach(c => el.classList.remove(c));
                    if (attr) el.removeAttribute(attr);
                    if (rm)   el.style.removeProperty('display');
                    else if (!cls && !attr) el.style.display = 'none';
                }
            });

            // lib:loading.target — add/remove class on a different element
            root.querySelectorAll('[lib\\:target]').forEach(el => {
                const targetSel = el.getAttribute('lib:target');
                const targetCls = el.getAttribute('lib:target.class') || 'opacity-50 pointer-events-none';
                const target    = document.querySelector(targetSel);
                if (!target) return;
                targetCls.split(' ').forEach(c => {
                    isLoading ? target.classList.add(c) : target.classList.remove(c);
                });
            });
        }

        // ── Global listeners ─────────────────────────────────────────────

        _setupGlobalListeners() {
            // Auto-mount new components injected into the DOM
            const observer = new MutationObserver(() => this._scanAndMount());
            observer.observe(document.body, { childList: true, subtree: true });

            // Allow PHP to push toast messages via dispatched events
            window.addEventListener('ll:notify',  e => this._toast(e.detail?.message, 'info'));
            window.addEventListener('ll:warn',    e => this._toast(e.detail?.message, 'warn'));
            window.addEventListener('ll:error',   e => this._toast(e.detail?.message, 'error'));
            window.addEventListener('ll:success', e => this._toast(e.detail?.message, 'success'));

            // Inject base styles once
            this._injectStyles();
        }

        // ── Toast notifications ───────────────────────────────────────────

        _toast(message, type = 'info') {
            if (!message) return;
            let container = document.getElementById('ll-toasts');
            if (!container) {
                container = document.createElement('div');
                container.id = 'll-toasts';
                document.body.appendChild(container);
            }
            const el = document.createElement('div');
            el.className = `ll-toast ll-toast-${type}`;
            el.textContent = message;
            container.appendChild(el);
            setTimeout(() => {
                el.classList.add('ll-toast-out');
                setTimeout(() => el.remove(), 350);
            }, 3500);
        }

        // ── Injected styles ───────────────────────────────────────────────

        _injectStyles() {
            if (document.getElementById('ll-styles')) return;
            const s = document.createElement('style');
            s.id = 'll-styles';
            s.textContent = `
                #ll-toasts{position:fixed;top:1rem;right:1rem;z-index:9999;display:flex;flex-direction:column;gap:.4rem;pointer-events:none}
                .ll-toast{padding:.75rem 1.25rem;border-radius:.75rem;background:#fff;border:1px solid #e5e7eb;min-width:220px;max-width:360px;font-family:sans-serif;font-size:.875rem;color:#374151;box-shadow:0 4px 12px rgba(0,0,0,.08);animation:ll-slide-in .25s ease-out;pointer-events:all}
                .ll-toast-info   {border-left:4px solid #6366f1}
                .ll-toast-success{border-left:4px solid #22c55e}
                .ll-toast-warn   {border-left:4px solid #f59e0b}
                .ll-toast-error  {border-left:4px solid #ef4444}
                .ll-toast-out    {animation:ll-slide-out .3s ease-in forwards}
                .ll-input-error  {border-color:#ef4444 !important;outline-color:#ef4444}
                [lib\\:loading]  {display:none!important}
                @keyframes ll-slide-in {from{transform:translateX(110%);opacity:0}to{transform:translateX(0);opacity:1}}
                @keyframes ll-slide-out{from{transform:translateX(0);opacity:1}to{transform:translateX(110%);opacity:0}}
            `;
            document.head.appendChild(s);
        }
    }

    window.LiveLib = new LiveLib();
})();