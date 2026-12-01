(() => {
    'use strict';

    /* ---------- theme toggle ---------- */
    const root = document.documentElement;
    const themeButton = document.getElementById('theme-toggle');
    const applyTheme = (theme) => {
        root.setAttribute('data-theme', theme);
        if (themeButton) {
            themeButton.textContent = theme === 'light' ? 'Тёмная тема' : 'Светлая тема';
        }
    };
    let savedTheme = 'dark';
    try {
        const stored = localStorage.getItem('rapord-theme');
        if (stored === 'light' || stored === 'dark') {
            savedTheme = stored;
        }
    } catch (e) {}
    applyTheme(savedTheme);
    themeButton?.addEventListener('click', () => {
        const next = root.getAttribute('data-theme') === 'light' ? 'dark' : 'light';
        applyTheme(next);
        try {
            localStorage.setItem('rapord-theme', next);
        } catch (e) {}
    });

    /* ---------- copy link ---------- */
    const copyText = async (text) => {
        // Clipboard API needs a secure context (https or localhost). On plain http over a
        // LAN/IP it is unavailable, so fall back to a hidden textarea + execCommand.
        if (navigator.clipboard && window.isSecureContext) {
            try {
                await navigator.clipboard.writeText(text);
                return true;
            } catch (e) {}
        }
        const area = document.createElement('textarea');
        area.value = text;
        area.setAttribute('readonly', '');
        area.style.position = 'fixed';
        area.style.top = '-1000px';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        area.setSelectionRange(0, text.length);
        let ok = false;
        try {
            ok = document.execCommand('copy');
        } catch (e) {
            ok = false;
        }
        document.body.removeChild(area);
        return ok;
    };

    document.querySelectorAll('[data-copy]').forEach((wrap) => {
        const input = wrap.querySelector('[data-copy-input]');
        const button = wrap.querySelector('[data-copy-button]');
        if (!input || !button) {
            return;
        }
        button.addEventListener('click', async () => {
            const value = input.value.trim();
            if (!value) {
                return;
            }
            const ok = await copyText(value);
            const original = button.textContent;
            button.textContent = ok ? 'Скопировано' : 'Не удалось';
            setTimeout(() => {
                button.textContent = original;
            }, 1800);
        });
    });

    /* ---------- document picker counters ---------- */
    const counter = document.getElementById('new-selected-count');
    const syncCount = () => {
        if (!counter) {
            return;
        }
        const picker = document.querySelector('[data-picker="new"]');
        counter.textContent = picker ? picker.querySelectorAll('input[type="checkbox"]:checked').length : 0;
    };
    const bindPickerCheckboxes = () => {
        document.querySelectorAll('[data-picker="new"] input[type="checkbox"]').forEach((box) => {
            box.addEventListener('change', syncCount);
        });
    };
    bindPickerCheckboxes();
    document.querySelector('[data-select-all="new"]')?.addEventListener('click', () => {
        document.querySelectorAll('[data-picker="new"] input[type="checkbox"]').forEach((box) => {
            box.checked = true;
        });
        syncCount();
    });
    document.querySelector('[data-select-none="new"]')?.addEventListener('click', () => {
        document.querySelectorAll('[data-picker="new"] input[type="checkbox"]').forEach((box) => {
            box.checked = false;
        });
        syncCount();
    });
    syncCount();

    // Rebuild the "create chat" document picker from a live snapshot: add newly ready
    // documents, drop ones no longer ready, keep the user's current checkbox choices.
    const syncPicker = (docs) => {
        const picker = document.querySelector('[data-picker="new"]');
        const form = document.querySelector('[data-create-form]');
        const empty = document.querySelector('[data-picker-empty]');
        if (!picker) {
            return;
        }
        const ready = (docs || []).filter((d) => d.status === 'ready');
        const readyIds = new Set(ready.map((d) => d.id));

        // Remove items that are no longer ready.
        picker.querySelectorAll('[data-picker-item]').forEach((item) => {
            if (!readyIds.has(item.getAttribute('data-picker-item'))) {
                item.remove();
            }
        });

        // Add items for newly ready documents.
        ready.forEach((doc) => {
            if (picker.querySelector('[data-picker-item="' + doc.id + '"]')) {
                return;
            }
            const label = document.createElement('label');
            label.className = 'picker-item';
            label.setAttribute('data-picker-item', doc.id);
            const box = document.createElement('input');
            box.type = 'checkbox';
            box.name = 'document_ids[]';
            box.value = doc.id;
            box.addEventListener('change', syncCount);
            const name = document.createElement('span');
            name.className = 'doc-name';
            name.textContent = doc.original_name || '';
            const meta = document.createElement('span');
            meta.className = 'muted small';
            meta.textContent = (doc.chunk_count || 0) + ' фрагм.';
            label.appendChild(box);
            label.appendChild(name);
            label.appendChild(meta);
            picker.appendChild(label);
        });

        const hasReady = ready.length > 0;
        if (form) {
            form.hidden = !hasReady;
        }
        if (empty) {
            empty.hidden = hasReady;
        }
        syncCount();
        if (typeof applySearchFilter === 'function') {
            applySearchFilter();
        }
    };

    /* ---------- document search + AJAX delete ---------- */
    const searchInput = document.querySelector('[data-doc-search]');
    const searchCount = document.querySelector('[data-doc-search-count]');
    const docsBody = document.querySelector('[data-docs-body]');
    const pickerList = document.querySelector('[data-picker="new"]');

    const currentQuery = () => (searchInput ? searchInput.value.trim().toLowerCase() : '');

    const applySearchToRow = (row) => {
        if (!row) {
            return;
        }
        const q = currentQuery();
        const name = row.getAttribute('data-doc-name') || '';
        row.classList.toggle('row-hidden', q !== '' && !name.includes(q));
    };

    const applySearchFilter = () => {
        const q = currentQuery();
        let visible = 0;
        let total = 0;
        if (docsBody) {
            docsBody.querySelectorAll('tr[data-doc-id]').forEach((row) => {
                total += 1;
                const name = row.getAttribute('data-doc-name') || '';
                const show = q === '' || name.includes(q);
                row.classList.toggle('row-hidden', !show);
                if (show) {
                    visible += 1;
                }
            });
        }
        if (pickerList) {
            pickerList.querySelectorAll('[data-picker-item]').forEach((item) => {
                const name = (item.querySelector('.doc-name')?.textContent || '').toLowerCase();
                item.classList.toggle('row-hidden', q !== '' && !name.includes(q));
            });
        }
        if (searchCount) {
            searchCount.textContent = q === '' ? '' : visible + ' из ' + total;
        }
    };

    searchInput?.addEventListener('input', applySearchFilter);

    // AJAX delete: submit the form in the background and drop the row without reloading.
    document.addEventListener('submit', async (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-ajax-delete')) {
            return;
        }
        if (!window.confirm('Удалить документ из базы знаний?')) {
            event.preventDefault();
            return;
        }
        event.preventDefault();
        const row = form.closest('tr[data-doc-id]');
        const button = form.querySelector('button');
        if (button) {
            button.disabled = true;
        }
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            if (row) {
                row.remove();
            }
            applySearchFilter();
        } catch (e) {
            // Fall back to a normal submit so the delete still happens.
            form.removeAttribute('data-ajax-delete');
            form.submit();
        }
    });

    /* ---------- live updates: WebSocket (Docker/Plus) or polling (Free) ---------- */
    const configEl = document.querySelector('[data-ws-config]');
    const table = document.querySelector('[data-docs-table]');
    const body = document.querySelector('[data-docs-body]');
    const emptyHint = document.querySelector('[data-docs-empty]');
    const liveStatus = document.querySelector('[data-live-status]');

    if (!configEl || !table || !body) {
        return;
    }

    let wsConfig = {};
    try {
        wsConfig = JSON.parse(configEl.textContent || '{}');
    } catch (e) {
        return;
    }
    const pollMode = wsConfig.mode === 'poll' || !wsConfig.url;
    if (!pollMode && !wsConfig.url) {
        return;
    }
    if (pollMode && !wsConfig.snapshotUrl) {
        return;
    }

    const setLive = (text) => {
        if (!liveStatus) {
            return;
        }
        if (!text) {
            liveStatus.hidden = true;
            liveStatus.textContent = '';
            return;
        }
        liveStatus.hidden = false;
        liveStatus.textContent = text;
    };

    const setStat = (name, value) => {
        const el = document.querySelector('[data-stat="' + name + '"]');
        if (el && value !== undefined && value !== null) {
            el.textContent = String(value);
        }
    };

    const statusLabels = {
        pending: 'В очереди',
        processing: 'Индексируется',
        ready: 'В базе знаний',
        failed: 'Ошибка',
        deleted: 'Удалён',
    };

    const updateRow = (doc) => {
        let row = body.querySelector('tr[data-doc-id="' + doc.id + '"]');
        if (!row) {
            row = document.createElement('tr');
            row.setAttribute('data-doc-id', doc.id);
            row.innerHTML =
                '<td><span data-doc-name></span>' +
                '<div class="error-text" data-doc-error hidden></div></td>' +
                '<td><span class="status" data-doc-status-label></span></td>' +
                '<td data-doc-chunks></td><td data-doc-pages></td>' +
                '<td data-doc-size></td><td data-doc-links></td>' +
                '<td data-doc-created></td>' +
                '<td class="actions">' +
                '<form class="inline" data-doc-retry hidden><button class="link-button" type="submit">повторить</button></form>' +
                '<form class="inline" data-doc-delete data-ajax-delete><button class="link-button danger" type="submit">удалить</button></form>' +
                '</td>';
            body.prepend(row);
        }
        row.setAttribute('data-doc-status', doc.status || '');
        row.setAttribute('data-doc-name', (doc.original_name || '').toLowerCase());
        row.querySelector('[data-doc-name]').textContent = doc.original_name || '';
        const label = row.querySelector('[data-doc-status-label]');
        label.textContent = doc.status_label || statusLabels[doc.status] || doc.status || '';
        label.className = 'status status-' + (doc.status || '');
        row.querySelector('[data-doc-chunks]').textContent = doc.chunk_count ?? 0;
        row.querySelector('[data-doc-pages]').textContent = doc.pages ?? '—';
        row.querySelector('[data-doc-size]').textContent = doc.size_human || '';
        row.querySelector('[data-doc-links]').textContent = doc.link_count ?? 0;
        row.querySelector('[data-doc-created]').textContent = doc.created_at || '';
        const err = row.querySelector('[data-doc-error]');
        if (doc.error) {
            err.hidden = false;
            err.textContent = doc.error;
        } else {
            err.hidden = true;
            err.textContent = '';
        }
        const retry = row.querySelector('[data-doc-retry]');
        if (retry) {
            retry.hidden = !(doc.status === 'failed' || doc.status === 'pending');
        }
        const del = row.querySelector('[data-doc-delete]');
        if (del) {
            del.action = '/admin/documents/' + doc.id + '/delete';
            del.onsubmit = () => confirm('Удалить документ из базы знаний?');
        }
        if (retry) {
            retry.action = '/admin/documents/' + doc.id + '/retry';
        }
        applySearchToRow(row);
    };

    const applySnapshot = (snapshot) => {
        if (!snapshot) {
            return;
        }
        const docs = Array.isArray(snapshot.documents) ? snapshot.documents : [];
        const seen = new Set();
        docs.forEach((doc) => {
            seen.add(doc.id);
            updateRow(doc);
        });
        // Drop rows for documents that no longer exist.
        body.querySelectorAll('tr[data-doc-id]').forEach((row) => {
            if (!seen.has(row.getAttribute('data-doc-id'))) {
                row.remove();
            }
        });
        const hasDocs = docs.length > 0;
        table.hidden = !hasDocs;
        if (emptyHint) {
            emptyHint.hidden = hasDocs;
        }
        if (snapshot.stats) {
            setStat('ready-count', snapshot.stats.ready_count);
            setStat('chunks', snapshot.stats.chunks);
        }
        if (snapshot.jobs) {
            setStat('jobs-pending', snapshot.jobs.pending);
            setStat('jobs-reserved', snapshot.jobs.reserved);
            setStat('jobs-failed', snapshot.jobs.failed);
        }
        syncPicker(docs);
        applySearchFilter();
    };

    let socket = null;
    let reconnectTimer = null;
    let pollTimer = null;
    let attempts = 0;

    const scheduleReconnect = () => {
        if (reconnectTimer) {
            return;
        }
        attempts += 1;
        const delay = Math.min(15000, 1000 * attempts);
        setLive('Обновления отключены, переподключение через ' + Math.round(delay / 1000) + ' с…');
        reconnectTimer = setTimeout(() => {
            reconnectTimer = null;
            connectWebSocket();
        }, delay);
    };

    /* ---------- polling (alwaysdata Free: no long-running processes) ---------- */
    const pollOnce = async () => {
        let response;
        try {
            response = await fetch(wsConfig.snapshotUrl, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                cache: 'no-store',
            });
        } catch (e) {
            return false;
        }
        if (!response.ok) {
            return false;
        }
        let data;
        try {
            data = await response.json();
        } catch (e) {
            return false;
        }
        if (data && data.type === 'snapshot') {
            applySnapshot(data);
        }
        return true;
    };

    const startPolling = () => {
        const interval = Math.max(1000, Number(wsConfig.intervalMs) || 5000);
        const tick = async () => {
            const ok = await pollOnce();
            setLive(ok ? '' : 'Нет связи с сервером, повторяем…');
            pollTimer = setTimeout(tick, ok ? interval : Math.min(15000, interval * 2));
        };
        tick();
    };

    /* ---------- WebSocket (Docker / alwaysdata Plus) ---------- */
    const connectWebSocket = async () => {
        let ticket;
        try {
            const response = await fetch(wsConfig.tokenUrl || '/admin/ws-token', {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });
            if (!response.ok) {
                throw new Error('token ' + response.status);
            }
            ticket = (await response.json()).ticket;
        } catch (e) {
            scheduleReconnect();
            return;
        }
        const url = wsConfig.url + (wsConfig.url.includes('?') ? '&' : '?') + 'ticket=' + encodeURIComponent(ticket);
        try {
            socket = new WebSocket(url);
        } catch (e) {
            scheduleReconnect();
            return;
        }
        socket.addEventListener('open', () => {
            attempts = 0;
            setLive('Живые обновления включены');
            setTimeout(() => setLive(''), 2500);
        });
        socket.addEventListener('message', (event) => {
            let data;
            try {
                data = JSON.parse(event.data);
            } catch (e) {
                return;
            }
            if (data && data.type === 'snapshot') {
                applySnapshot(data);
            }
        });
        socket.addEventListener('close', () => {
            socket = null;
            scheduleReconnect();
        });
        socket.addEventListener('error', () => {
            try {
                socket.close();
            } catch (e) {}
        });
    };

    if (pollMode) {
        startPolling();
    } else {
        connectWebSocket();
    }

    // Reload the whole page if the tab was suspended (hosts kill idle processes).
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && pollMode && !pollTimer) {
            startPolling();
        }
    });
})();
